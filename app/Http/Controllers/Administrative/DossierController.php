<?php

namespace App\Http\Controllers\Administrative;

use App\Http\Controllers\Controller;
use App\Models\Intervention;
use App\Models\Devis;
use App\Models\LigneDevis;
use App\Models\Facture;
use App\Models\Paiement;
use App\Models\Client;
use App\Models\Vehicule;
use App\Models\DemandeSuppression;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\Stock;
use App\Support\PetiteFourniture;
use App\Support\ExportExcel;
use App\Support\TotauxFacture;
use App\Support\Audit;

class DossierController extends Controller
{
    /** Refuse (404) l'accès à un dossier d'un autre siège. */
    private function autoriser(Intervention $dossier): void
    {
        abort_unless($dossier->estVisiblePar(auth()->user()), 404);
    }

    /**
     * Redirection après une action sur les devis (création, modification, validation) :
     * le chargé de suivi client retourne sur son propre dashboard,
     * les autres rôles reviennent à la liste d'origine.
     */
    private function redirectApresAction(
        string $message,
        string $routeParDefaut = 'administration.facturation.index',
        array $routeParameters = []
    )
    {
        $route = auth()->user()->role === 'charge_client'
            ? 'dashboard'
            : $routeParDefaut;

        return redirect()->route($route, $routeParameters)->with('success', $message);
    }

    public function index()
    {
        $dossiers = Intervention::duSiege()->with(['vehicule.client', 'mecanicien', 'receptionniste'])
            ->where('statut', 'atelier') 
            ->latest()
            ->get();

        return Inertia::render('Administration/DossiersIndex', [
            'dossiers' => $dossiers
        ]);
    }

    public function facturationIndex()
    {
        $interventions = Intervention::duSiege()
            ->with(['vehicule.client', 'devis', 'devisComplements', 'mecanicien'])
            ->whereIn('statut', ['attente_accord', 'accepte'])
            ->latest()
            ->get();

        $dossiers = $interventions->flatMap(function (Intervention $intervention) {
            return collect([$intervention->devis])
                ->filter()
                ->concat($intervention->devisComplements)
                ->filter(fn (Devis $devis) => $devis->statut === 'en_attente')
                ->map(function (Devis $devis) use ($intervention) {
                    $dossier = clone $intervention;
                    $dossier->setRelation('devis', $devis);
                    $dossier->setAttribute('devis_id', $devis->id);

                    return $dossier;
                });
        })->values();

        return Inertia::render('Administration/FacturationIndex', [
            'dossiers' => $dossiers
        ]);
    }

    // Affichage du détail de facturation d'un dossier spécifique
    public function facturationShow(Request $request, Intervention $dossier)
    {
        $this->autoriser($dossier);

        $dossier->load(['vehicule.client', 'devis.lignes', 'devisComplements.lignes']);
        $devis = $request->filled('devis_id')
            ? $dossier->devisComplements->firstWhere('id', (int) $request->input('devis_id'))
                ?? ($dossier->devis?->id === (int) $request->input('devis_id') ? $dossier->devis : null)
            : $dossier->devis;
        abort_unless($devis, 404);
        $dossier->devisComplements->each(fn (Devis $devisComplement) => $devisComplement->setAttribute(
            'a_paiement',
            $this->aDejaUnPaiement($dossier, $devisComplement)
        ));
        $demandeModificationEnAttente = $devis->is_complementaire && DemandeSuppression::enAttente()
            ->where('type', DemandeSuppression::TYPE_MODIFICATION)
            ->where('devis_id', $devis->id)
            ->exists();
        $facture = Facture::where('intervention_id', $dossier->id)->first();
        $dossier->setRelation('devis', $devis);
        $dossier->setAttribute(
            'devis_initial_id',
            $devis->is_complementaire
                ? Devis::query()
                    ->where('intervention_id', $dossier->id)
                    ->where('is_complementaire', false)
                    ->value('id')
                : null
        );

        return Inertia::render('Administration/FacturationShow', [
            'dossier' => $dossier,
            'devisId' => $devis->id,
            'demandeModificationEnAttente' => $demandeModificationEnAttente,
            'dateFacture' => $facture?->date_facture?->toDateString()
                ?? $devis->created_at?->toDateString(),
        ]);
    }

    public function demanderModificationDevisComplementaire(Request $request, Intervention $dossier)
    {
        $this->autoriser($dossier);

        abort_if($this->estAdmin(), 403);

        if (is_string($request->input('motif'))) {
            $request->merge(['motif' => trim($request->input('motif'))]);
        }

        $data = $request->validate([
            'devis_id' => ['required', 'integer'],
            'motif' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        $devis = Devis::query()
            ->where('intervention_id', $dossier->id)
            ->where('is_complementaire', true)
            ->whereKey($data['devis_id'])
            ->firstOrFail();

        abort_unless(
            $devis->statut === 'accepte' && $this->aDejaUnPaiement($dossier, $devis),
            403,
            'Une demande de modification est nécessaire uniquement pour un devis complémentaire déjà payé.'
        );

        $demandeExistante = DemandeSuppression::enAttente()
            ->where('type', DemandeSuppression::TYPE_MODIFICATION)
            ->where('devis_id', $devis->id)
            ->exists();

        if ($demandeExistante) {
            return back()->with('success', 'Une demande de modification est déjà en attente pour ce devis complémentaire.');
        }

        DemandeSuppression::create([
            'type' => DemandeSuppression::TYPE_MODIFICATION,
            'cible_id' => $dossier->id,
            'devis_id' => $devis->id,
            'libelle' => 'Modification du devis complémentaire #' . $devis->id,
            'contexte' => Audit::contexte($dossier) + [
                'devis_id' => $devis->id,
                'devis_statut' => $devis->statut,
            ],
            'motif' => mb_substr(trim($data['motif']), 0, 2000),
            'siege' => $dossier->siege,
            'demandeur_id' => $request->user()->id,
        ]);

        return back()->with('success', 'Demande de modification envoyée à l’administrateur.');
    }

    public function updateDevisValidation(Request $request, Intervention $dossier)
    {
        $this->autoriser($dossier);

        $request->validate([
            'devis_id' => ['nullable', 'integer'],
        ]);
        $devis = $request->filled('devis_id')
            ? Devis::query()
                ->where('intervention_id', $dossier->id)
                ->whereKey($request->input('devis_id'))
                ->firstOrFail()
            : $dossier->devis;
        abort_unless($devis, 404);
        $devisComplementaire = $devis->is_complementaire;
        $etaitAccepte = $devis->statut === 'accepte';

        // Devis déjà accepté : après un versement, seul un administrateur change encore le choix du client
        if ($etaitAccepte && !$this->estAdmin() && $this->aDejaUnPaiement($dossier, $devis)) {
            return back()->with('error', 'Un paiement a déjà été enregistré : seul un administrateur peut encore modifier le choix du client.');
        }

        $request->validate([
            'lignes_acceptees' => 'array',
            'lignes_acceptees.*' => [
                'integer',
                Rule::exists('lignes_devis', 'id')->where('devis_id', $devis->id),
            ],
        ]);

        DB::transaction(function () use ($request, $dossier, $devis, $devisComplementaire) {
            $idsAcceptes = $request->input('lignes_acceptees', []);

            foreach ($devis->lignes as $ligne) {
                $ligne->update([
                    'is_accepted' => in_array($ligne->id, $idsAcceptes)
                ]);
            }

            $devis->update(['statut' => 'accepte']);

            if (!$devisComplementaire) {
                $dossier->update(['statut' => 'accepte']);
            }

            // Facture déjà payée en partie : total contrôlé puis facture remise à jour
            $this->controlerEtResynchroniserFacture($dossier, $devis);
        });

        // Redirection : dashboard du chargé de suivi client, sinon liste d'attente
        return $etaitAccepte
            ? $this->redirectApresAction('Choix du client mis à jour avec succès.', 'administration.devis.acceptes')
            : $this->redirectApresAction(
                'Choix du client enregistré avec succès.',
                $devisComplementaire ? 'administration.facturation.index' : 'administration.devis.acceptes'
            );
    }

    public function show(Intervention $dossier)
    {
        $this->autoriser($dossier);

        $dossier->load(['vehicule.client', 'mecanicien', 'receptionniste']);

        return Inertia::render('Administration/DossierShow', [
            'dossier' => $dossier
        ]);
    }

    public function storeDevis(Request $request, Intervention $dossier)
    {
        return $this->enregistrerDevis($request, $dossier);
    }

    public function createDevisComplementaire(Intervention $dossier)
    {
        $this->autoriser($dossier);
        abort_unless($dossier->devis()->exists(), 404);
        abort_if(in_array($dossier->statut, ['annule', 'livre'], true), 403);

        if ($existant = $this->complementExistant($dossier)) {
            return $existant;
        }

        $dossier->load(['vehicule.client', 'mecanicien', 'receptionniste']);

        return Inertia::render('Administration/DossierShow', [
            'dossier' => $dossier,
            'complementaire' => true,
        ]);
    }

    public function storeDevisComplementaire(Request $request, Intervention $dossier)
    {
        $this->autoriser($dossier);
        abort_unless($dossier->devis()->exists(), 404);
        abort_if(in_array($dossier->statut, ['annule', 'livre'], true), 403);

        if ($existant = $this->complementExistant($dossier)) {
            return $existant;
        }

        return $this->enregistrerDevis($request, $dossier, true);
    }

    /**
     * Un seul devis complémentaire par dossier : s'il existe déjà, on renvoie vers lui
     * (il reste modifiable) au lieu d'en créer un second.
     */
    private function complementExistant(Intervention $dossier)
    {
        $complement = $dossier->devisComplements()->first();
        if (! $complement) {
            return null;
        }

        return redirect()
            ->route('administration.facturation.show', ['dossier' => $dossier->id, 'devis_id' => $complement->id])
            ->with('error', 'Ce dossier a déjà un devis complémentaire (un seul par dossier). Modifiez-le plutôt que d’en créer un nouveau.');
    }

    private function enregistrerDevis(Request $request, Intervention $dossier, bool $complementaire = false)
    {
        $this->autoriser($dossier);

        $request->validate([
            'lignes' => 'required|array|min:1',
            'lignes.*.quantite' => 'required|numeric|min:0',
            'lignes.*.designation' => 'required|string',
            'lignes.*.pu_net' => 'required|numeric|min:0',
            'lignes.*.remise' => 'nullable|numeric|min:0|max:100', // pourcentage
            'lignes.*.reference_piece' => 'nullable|string',
            'lignes.*.ne_pas_appliquer_tva' => 'nullable|boolean',
            'lignes.*.famille' => 'nullable|string|max:100',
            'lignes.*.sous_famille' => 'nullable|string|max:100',
            'petite_fourniture_active' => 'nullable|boolean',
            'petite_fourniture_montant' => 'nullable|integer|min:0',
        ]);

        DB::transaction(function () use ($request, $dossier, $complementaire) {
            // Création de l'entête du devis
            $devis = Devis::create([
                'intervention_id' => $dossier->id,
                'createur_id' => auth()->id(),
                'statut' => 'en_attente',
                'is_complementaire' => $complementaire,
                'facturation_independante' => $complementaire,
            ]);

            // Enregistrement des lignes du devis
            $this->creerLignesDevis($devis, $request->lignes);
            $this->appliquerPetiteFourniture($devis, $request);

            if (!$complementaire) {
                $dossier->update(['statut' => 'attente_accord']);
            }
        });

        return $this->redirectApresAction(
            $complementaire ? 'Devis complémentaire enregistré avec succès.' : 'Devis enregistré avec succès.',
            $complementaire ? 'administration.facturation.show' : 'administration.dossiers.index',
            $complementaire ? ['dossier' => $dossier->id] : []
        );
    }

    /** Le dossier a-t-il déjà reçu au moins un versement (même un premier versement partiel) ? */
    private function aDejaUnPaiement(Intervention $dossier, ?Devis $devis = null): bool
    {
        if ($devis && ! TotauxFacture::utiliseFacturationCommune($dossier, $devis)) {
            return Paiement::whereIn(
                'facture_id',
                Facture::where('devis_id', $devis->id)->select('id')
            )->exists();
        }

        $factureCommune = TotauxFacture::factureCommune($dossier);
        if ($factureCommune) {
            return Paiement::where('facture_id', $factureCommune->id)->exists();
        }

        return Paiement::whereIn(
            'facture_id',
            Facture::where('intervention_id', $dossier->id)->select('id')
        )->exists();
    }

    /** Seul un administrateur (ou le super administrateur) modifie une facture déjà en partie payée. */
    private function estAdmin(): bool
    {
        return auth()->user()?->role === 'admin';
    }

    /**
     * Après modification d'une facture déjà payée en partie : le nouveau total ne peut pas
     * descendre sous ce qui a déjà été encaissé (annule la transaction en cours sinon),
     * puis la facture stockée est remise à jour (montant total, statut payée / partielle).
     */
    private function controlerEtResynchroniserFacture(Intervention $dossier, Devis $devis): void
    {
        $dossier->unsetRelation('devis')->unsetRelation('devisComplements');
        $total = TotauxFacture::totalFacturation($dossier, $devis);
        $encaisse = TotauxFacture::encaisseFacturation($dossier, $devis);

        if ($encaisse > 0 && $total < $encaisse) {
            throw ValidationException::withMessages([
                'lignes' => sprintf(
                    'Le nouveau total (%s F) serait inférieur au montant déjà encaissé (%s F). Gardez au moins %s F de lignes acceptées.',
                    number_format($total, 0, ',', ' '),
                    number_format($encaisse, 0, ',', ' '),
                    number_format($encaisse, 0, ',', ' ')
                ),
            ]);
        }

        TotauxFacture::resynchroniser($dossier, $devis);
    }

    /**
     * Un devis peut être modifié :
     *  - tant qu'il est en attente de validation client ;
     *  - une fois accepté, tant qu'AUCUN paiement n'a été enregistré ;
     *  - après un versement, uniquement par un administrateur.
     */
    private function verifierDevisModifiable(Intervention $dossier, ?Devis $devis): void
    {
        abort_unless($devis, 404);

        // Le devis principal suit le statut du dossier ; un devis complémentaire a son propre statut
        $enAttente = $devis->statut === 'en_attente'
            && ($devis->is_complementaire || $dossier->statut === 'attente_accord');

        $accepte = $devis->statut === 'accepte'
            && (
                $devis->is_complementaire
                || $dossier->statut === 'accepte'
                || ($this->estAdmin() && $this->aDejaUnPaiement($dossier, $devis))
            );

        abort_unless($enAttente || $accepte, 403, 'Ce devis ne peut plus être modifié.');

        abort_if(
            $accepte && ! $this->estAdmin() && $this->aDejaUnPaiement($dossier, $devis),
            403,
            'Un paiement a déjà été enregistré : seul un administrateur peut encore modifier cette facture.'
        );
    }

    // MODIFICATION : affiche le formulaire de devis pré-rempli avec les lignes existantes
    /** Devis visé : celui passé en « devis_id » (principal ou complémentaire du dossier), sinon le devis principal. */
    private function devisCible(Intervention $dossier, $devisId): ?Devis
    {
        if (! $devisId) {
            return $dossier->devis;
        }

        return Devis::query()
            ->where('intervention_id', $dossier->id)
            ->whereKey((int) $devisId)
            ->firstOrFail();
    }

    // MODIFICATION : affiche le formulaire de devis pré-rempli avec les lignes existantes
    // (devis principal, ou devis complémentaire avec ?devis_id=)
    public function editDevis(Request $request, Intervention $dossier)
    {
        $this->autoriser($dossier);
        $devis = $this->devisCible($dossier, $request->query('devis_id'));
        $this->verifierDevisModifiable($dossier, $devis);

        $dossier->load(['vehicule.client', 'mecanicien', 'receptionniste', 'devis.lignes', 'devisComplements.lignes']);
        $devis->load('lignes');

        // Devis déjà accepté : même page que « Traiter » (cases à cocher), avec ajout / suppression de lignes
        if ($devis->statut === 'accepte') {
            $factureCommune = TotauxFacture::utiliseFacturationCommune($dossier, $devis);
            $totalAutres = collect([$dossier->devis])->filter()->concat($dossier->devisComplements)
                ->reject(fn (Devis $d) => $d->id === $devis->id)
                ->sum(fn (Devis $d) => TotauxFacture::totalDevis($d));
            if (! $factureCommune) {
                $totalAutres = 0;
            }

            $dossier->setRelation('devis', $devis);

            return Inertia::render('Administration/FacturationShow', [
                'dossier' => $dossier,
                'devisId' => $devis->id,
                'dateFacture' => Facture::where('devis_id', $devis->id)->value('date_facture')
                    ?? $devis->created_at?->toDateString(),
                'modeEdition' => true,
                // Facture déjà payée en partie (modification réservée à l'admin) : montant encaissé
                // et total des autres devis, pour afficher le nouveau reste à payer.
                'facturation' => [
                    'encaisse' => TotauxFacture::encaisseFacturation($dossier, $devis),
                    'total_autres_devis' => $totalAutres,
                ],
            ]);
        }

        return Inertia::render('Administration/DossierShow', [
            'dossier' => $dossier,
            'devis'   => $devis,
        ]);
    }

    // MODIFICATION : remplace les lignes du devis, le statut du dossier ne change pas
    public function updateDevis(Request $request, Intervention $dossier)
    {
        $this->autoriser($dossier);
        $request->validate(['devis_id' => ['nullable', 'integer']]);
        $devis = $this->devisCible($dossier, $request->input('devis_id'));
        $this->verifierDevisModifiable($dossier, $devis);

        $request->validate([
            'lignes' => 'required|array|min:1',
            'lignes.*.is_accepted' => 'nullable|boolean',
            'lignes.*.quantite' => 'required|numeric|min:0',
            'lignes.*.designation' => 'required|string',
            'lignes.*.pu_net' => 'required|numeric|min:0',
            'lignes.*.remise' => 'nullable|numeric|min:0|max:100', // pourcentage
            'lignes.*.reference_piece' => 'nullable|string',
            'lignes.*.ne_pas_appliquer_tva' => 'nullable|boolean',
            'lignes.*.famille' => 'nullable|string|max:100',
            'lignes.*.sous_famille' => 'nullable|string|max:100',
            'petite_fourniture_active' => 'nullable|boolean',
            'petite_fourniture_montant' => 'nullable|integer|min:0',
        ]);

        // Devis déjà accepté (sans paiement) : il reste accepté, le dossier reste dans les devis validés
        $etaitAccepte = $devis->statut === 'accepte';

        $lignes = $request->lignes;

        if ($etaitAccepte) {
            // Cases cochées / décochées envoyées avec les lignes (une ligne sans valeur est acceptée)
            foreach ($lignes as $k => $ligne) {
                $lignes[$k]['is_accepted'] = (bool) ($ligne['is_accepted'] ?? true);
            }
        } else {
            // Devis en attente : l'acceptation se fait plus tard sur la page de facturation
            foreach ($lignes as $k => $ligne) {
                unset($lignes[$k]['is_accepted']);
            }
        }

        DB::transaction(function () use ($request, $dossier, $devis, $lignes) {
            // Aucun paiement (ou devis non encore validé) : on peut remplacer les lignes
            // Une par une : chaque ligne supprimée est tracée (audit) et peut être restaurée par le super admin
            $devis->lignes()->get()->each->delete();
            $this->creerLignesDevis($devis, $lignes);
            $this->appliquerPetiteFourniture($devis, $request);
            $devis->touch();

            // Facture existante (versement déjà reçu) : total contrôlé puis facture remise à jour
            $this->controlerEtResynchroniserFacture($dossier, $devis);

            if ($this->estAdmin()) {
                DemandeSuppression::enAttente()
                    ->where('type', DemandeSuppression::TYPE_MODIFICATION)
                    ->where('devis_id', $devis->id)
                    ->update([
                        'statut' => 'approuvee',
                        'traite_par' => auth()->id(),
                        'traite_le' => now(),
                        'reponse' => 'Devis complémentaire modifié par l’administrateur.',
                        'updated_at' => now(),
                    ]);
            }
        });

        // Devis complémentaire : retour sur sa fiche
        if ($devis->is_complementaire) {
            return $this->redirectApresAction(
                'Devis complémentaire modifié avec succès.',
                'administration.facturation.show',
                ['dossier' => $dossier->id, 'devis_id' => $devis->id]
            );
        }

        if ($etaitAccepte) {
            return $this->redirectApresAction('Devis modifié avec succès.', 'administration.devis.acceptes');
        }

        return $this->redirectApresAction('Devis modifié avec succès.');
    }

    /**
     * SUPPRESSION TOTALE d'un devis (administrateur uniquement), validé ou non.
     *  - devis complémentaire : lui seul est supprimé, la facture est recalculée ;
     *  - devis principal : il est supprimé avec ses devis complémentaires, et le dossier
     *    revient à l'atelier (ou est annulé pour un devis direct).
     * Refusé si le total restant devient inférieur aux versements déjà encaissés.
     * Chaque suppression est tracée (audit) et restaurable par le super administrateur.
     */
    public function destroyDevis(Intervention $dossier, Devis $devis)
    {
        $this->autoriser($dossier);
        abort_unless($this->estAdmin(), 403, 'Seul un administrateur peut supprimer un devis.');
        abort_unless((int) $devis->intervention_id === (int) $dossier->id, 404);

        $principal = ! $devis->is_complementaire;
        $factureIndependante = $devis->is_complementaire && $devis->facturation_independante;
        $encaisse = $factureIndependante
            ? TotauxFacture::encaisseDevis($devis)
            : TotauxFacture::encaisse($dossier);
        $totalRestant = $principal
            ? 0
            : ($factureIndependante
                ? 0
                : TotauxFacture::totalAccepte($dossier) - TotauxFacture::totalDevis($devis));

        if ($encaisse > 0 && $totalRestant < $encaisse) {
            return back()->with('error', sprintf(
                'Suppression impossible : %s F ont déjà été encaissés sur ce dossier et le total restant serait de %s F. Retirez d’abord les versements concernés.',
                number_format($encaisse, 0, ',', ' '),
                number_format($totalRestant, 0, ',', ' ')
            ));
        }

        DB::transaction(function () use ($dossier, $devis, $principal, $encaisse) {
            $aSupprimer = $principal
                ? Devis::where('intervention_id', $dossier->id)->get()
                : collect([$devis]);

            // Un par un : chaque ligne et chaque devis supprimés sont tracés (audit)
            foreach ($aSupprimer as $d) {
                if ($d->is_complementaire && $d->facturation_independante) {
                    Facture::where('devis_id', $d->id)->get()->each(function (Facture $facture) {
                        Paiement::where('facture_id', $facture->id)->get()->each->delete();
                        $facture->delete();
                    });
                }
                $d->lignes()->get()->each->delete();
                $d->delete();
            }

            if ($principal) {
                if (in_array($dossier->statut, ['attente_accord', 'accepte'], true)) {
                    $dossier->update(['statut' => $dossier->circuit === 'devis_direct' ? 'annule' : 'atelier']);
                }

                // Plus aucun devis et aucun versement : la facture n'a plus lieu d'être
                if ($encaisse === 0) {
                    Facture::where('intervention_id', $dossier->id)->get()->each->delete();
                }
            }

            if (! $principal) {
                TotauxFacture::resynchroniser($dossier, $devis);
            }
        });

        $message = $principal
            ? 'Devis supprimé avec ses devis complémentaires.'
            : 'Devis complémentaire supprimé.';

        return $principal
            ? redirect()->route('administration.devis.acceptes')->with('success', $message)
            : redirect()->route('administration.facturation.show', $dossier->id)->with('success', $message);
    }

    // NOUVELLE MÉTHODE : Vue globale de tous les devis pour l'administration
    public function devisIndex()
    {
        $dossiers = Intervention::duSiege()->with(['vehicule.client', 'devis.lignes', 'mecanicien', 'receptionniste'])
            ->has('devis')
            ->latest()
            ->get();

        return Inertia::render('Administration/DevisIndex', [
            'dossiers' => $dossiers
        ]);
    }

    // NOUVELLE VUE : Devis validés par le client (circuit normal et devis directs, avec recherche)
    public function devisAcceptesIndex(Request $request)
    {
        $search = $request->input('search');

        $dossiers = $this->devisAcceptesQuery($search)->latest()->get();

        $idsDevisInitiaux = $dossiers->pluck('devis.id')->filter();
        $facturesInitiales = Facture::whereIn('devis_id', $idsDevisInitiaux)
            ->orWhere(function ($query) use ($dossiers) {
                $query->where('historique_commun', true)
                    ->whereIn('intervention_id', $dossiers->pluck('id'));
            })
            ->pluck('id');
        $facturesInitialesAvecPaiement = Paiement::whereIn('facture_id', $facturesInitiales)
            ->pluck('facture_id')
            ->unique();
        $dossiersAyantPaiementInitial = Facture::whereIn('id', $facturesInitialesAvecPaiement)
            ->pluck('intervention_id');

        $dossiers->each(fn ($d) => $d->setAttribute(
            'a_paiement',
            $dossiersAyantPaiementInitial->contains($d->id)
        ));

        return Inertia::render('Administration/DevisAcceptesIndex', [
            'dossiers' => $dossiers,
            'filters' => $request->only(['search']),
        ]);
    }

    private function devisAcceptesQuery(?string $search = null, bool $chargerFactures = false)
    {
        $query = Intervention::duSiege()
            ->with(['vehicule.client', 'devis.lignes', 'devisComplements.lignes', 'mecanicien'])
            ->where('statut', 'accepte')
            ->when($search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('numero_ot', 'like', "%{$search}%")
                        ->orWhereHas('vehicule.client', function ($subQuery) use ($search) {
                            $subQuery->where('nom', 'like', "%{$search}%")
                                ->orWhere('prenom', 'like', "%{$search}%");
                        });
                });
            });

        if ($chargerFactures) {
            $query->with('facture.paiements.enregistrePar');
        }

        return $query;
    }

    public function exporterDevisAcceptes(Request $request)
    {
        abort_unless(in_array($request->user()->role, ['admin', 'administratif'], true), 403);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $dossiers = $this->devisAcceptesQuery($filters['search'] ?? null, true)->latest()->get();
        $devisRows = [];
        $ligneRows = [];
        $factureRows = [];

        foreach ($dossiers as $dossier) {
            $devisAcceptes = collect([$dossier->devis])
                ->concat($dossier->devisComplements)
                ->filter(fn (?Devis $devis) => $devis?->statut === 'accepte')
                ->values();

            if ($devisAcceptes->isEmpty()) {
                continue;
            }

            $vehicule = $dossier->vehicule;
            $client = $vehicule?->client;
            $facture = $dossier->facture;
            $paiements = $facture?->paiements ?? collect();
            $totalPaye = (float) $paiements->sum('montant');
            $numeroDevis = $devisAcceptes->pluck('id')->implode(', ');

            foreach ($devisAcceptes as $devis) {
                $lignesAcceptees = $devis->lignes->filter(fn (LigneDevis $ligne) => (bool) $ligne->is_accepted);
                $lignesRefusees = $devis->lignes->reject(fn (LigneDevis $ligne) => (bool) $ligne->is_accepted);

                $devisRows[] = [
                    'devis_id' => $devis->id,
                    'type_devis' => $devis->is_complementaire ? 'Complémentaire' : 'Principal',
                    'statut_devis' => $devis->statut,
                    'cree_le' => $devis->created_at?->format('Y-m-d H:i:s'),
                    'modifie_le' => $devis->updated_at?->format('Y-m-d H:i:s'),
                    'dossier_id' => $dossier->id,
                    'numero_ot' => $dossier->numero_ot,
                    'statut_dossier' => $dossier->statut,
                    'circuit' => $dossier->circuit,
                    'date_reception' => $dossier->date_reception?->format('Y-m-d'),
                    'kilometrage' => $dossier->kilometrage,
                    'client' => trim(($client?->nom ?? '') . ' ' . ($client?->prenom ?? '')),
                    'telephone' => $client?->telephone,
                    'email' => $client?->email,
                    'immatriculation' => $vehicule?->immatriculation,
                    'marque' => $vehicule?->marque,
                    'modele' => $vehicule?->modele,
                    'vin' => $vehicule?->vin,
                    'siege' => $dossier->siege,
                    'mecanicien' => $dossier->mecanicien?->name,
                    'montant_diagnostic' => (float) $devis->montant_diagnostic,
                    'montant_total_ht' => (float) $devis->montant_total_ht,
                    'montant_total_ttc' => (float) $devis->montant_total_ttc,
                    'montant_ttc_accepte' => TotauxFacture::totalDevis($devis),
                    'petite_fourniture_active' => $devis->petite_fourniture_active ? 'Oui' : 'Non',
                    'petite_fourniture_montant' => $devis->petite_fourniture_montant,
                    'lignes_acceptees' => $lignesAcceptees->count(),
                    'lignes_refusees' => $lignesRefusees->count(),
                    'numero_facture' => $facture?->numero_facture,
                    'date_facture' => $facture?->date_facture?->format('Y-m-d'),
                    'statut_facture' => $facture?->statut,
                    'total_facture' => $facture ? (float) $facture->montant_total : null,
                    'montant_paye' => $facture ? $totalPaye : null,
                    'solde' => $facture ? max(0, (float) $facture->montant_total - $totalPaye) : null,
                ];

                foreach ($devis->lignes as $ligne) {
                    $ligneRows[] = [
                        'devis_id' => $devis->id,
                        'type_devis' => $devis->is_complementaire ? 'Complémentaire' : 'Principal',
                        'statut_devis' => $devis->statut,
                        'dossier_id' => $dossier->id,
                        'numero_ot' => $dossier->numero_ot,
                        'client' => trim(($client?->nom ?? '') . ' ' . ($client?->prenom ?? '')),
                        'immatriculation' => $vehicule?->immatriculation,
                        'reference_piece' => $ligne->reference_piece,
                        'designation' => $ligne->designation,
                        'type_ligne' => $ligne->type,
                        'famille' => $ligne->famille,
                        'sous_famille' => $ligne->sous_famille,
                        'statut_ligne' => $ligne->statut_ligne,
                        'acceptee_client' => $ligne->is_accepted ? 'Oui' : 'Non',
                        'quantite' => (float) $ligne->quantite,
                        'prix_unitaire' => (float) $ligne->pu_net,
                        'remise' => (float) $ligne->remise,
                        'montant_ht' => (float) $ligne->montant_ht,
                        'montant_ttc' => (float) $ligne->montant_ttc,
                        'sans_tva' => $ligne->ne_pas_appliquer_tva ? 'Oui' : 'Non',
                    ];
                }
            }

            if ($facture) {
                $paiementsAExporter = $paiements->isEmpty() ? collect([null]) : $paiements;

                foreach ($paiementsAExporter as $paiement) {
                    $factureRows[] = [
                        'dossier_id' => $dossier->id,
                        'numero_ot' => $dossier->numero_ot,
                        'devis_ids' => $numeroDevis,
                        'numero_facture' => $facture->numero_facture,
                        'date_facture' => $facture->date_facture?->format('Y-m-d'),
                        'statut_facture' => $facture->statut,
                        'total_facture' => (float) $facture->montant_total,
                        'montant_paye' => $totalPaye,
                        'solde' => max(0, (float) $facture->montant_total - $totalPaye),
                        'paiement_id' => $paiement?->id,
                        'date_paiement' => $paiement && $paiement->date_paiement
                            ? \Illuminate\Support\Carbon::parse($paiement->date_paiement)->format('Y-m-d H:i:s')
                            : null,
                        'montant_paiement' => $paiement ? (float) $paiement->montant : null,
                        'mode_paiement' => $paiement?->mode_paiement,
                        'notes' => $paiement?->notes,
                        'enregistre_par' => $paiement?->enregistrePar?->name,
                    ];
                }
            }
        }

        return ExportExcel::telecharger('devis-acceptes', 'Export du ' . now()->format('d/m/Y H:i'), [
            [
                'titre' => 'Devis acceptés',
                'colonnes' => [
                    'devis_id' => 'N° devis',
                    'type_devis' => 'Type de devis',
                    'statut_devis' => 'Statut devis',
                    'cree_le' => 'Créé le',
                    'modifie_le' => 'Modifié le',
                    'dossier_id' => 'N° dossier',
                    'numero_ot' => 'N° OT',
                    'statut_dossier' => 'Statut dossier',
                    'circuit' => 'Circuit',
                    'date_reception' => 'Date réception',
                    'kilometrage' => 'Kilométrage',
                    'client' => 'Client',
                    'telephone' => 'Téléphone',
                    'email' => 'E-mail',
                    'immatriculation' => 'Immatriculation',
                    'marque' => 'Marque',
                    'modele' => 'Modèle',
                    'vin' => 'VIN',
                    'siege' => 'Siège',
                    'mecanicien' => 'Mécanicien',
                    'montant_diagnostic' => 'Diagnostic (FCFA)',
                    'montant_total_ht' => 'Total HT (FCFA)',
                    'montant_total_ttc' => 'Total TTC enregistré (FCFA)',
                    'montant_ttc_accepte' => 'Total TTC accepté (FCFA)',
                    'petite_fourniture_active' => 'Petite fourniture active',
                    'petite_fourniture_montant' => 'Petite fourniture (FCFA)',
                    'lignes_acceptees' => 'Lignes acceptées',
                    'lignes_refusees' => 'Lignes refusées',
                    'numero_facture' => 'N° facture',
                    'date_facture' => 'Date facture',
                    'statut_facture' => 'Statut facture',
                    'total_facture' => 'Total facture (FCFA)',
                    'montant_paye' => 'Payé (FCFA)',
                    'solde' => 'Solde (FCFA)',
                ],
                'lignes' => $devisRows,
            ],
            [
                'titre' => 'Lignes des devis',
                'colonnes' => [
                    'devis_id' => 'N° devis',
                    'type_devis' => 'Type de devis',
                    'statut_devis' => 'Statut devis',
                    'dossier_id' => 'N° dossier',
                    'numero_ot' => 'N° OT',
                    'client' => 'Client',
                    'immatriculation' => 'Immatriculation',
                    'reference_piece' => 'Référence',
                    'designation' => 'Désignation',
                    'type_ligne' => 'Type de ligne',
                    'famille' => 'Famille',
                    'sous_famille' => 'Sous-famille',
                    'statut_ligne' => 'Statut ligne',
                    'acceptee_client' => 'Acceptée par le client',
                    'quantite' => 'Quantité',
                    'prix_unitaire' => 'Prix unitaire (FCFA)',
                    'remise' => 'Remise (FCFA)',
                    'montant_ht' => 'Montant HT (FCFA)',
                    'montant_ttc' => 'Montant TTC (FCFA)',
                    'sans_tva' => 'Sans TVA',
                ],
                'lignes' => $ligneRows,
            ],
            [
                'titre' => 'Factures et paiements',
                'colonnes' => [
                    'dossier_id' => 'N° dossier',
                    'numero_ot' => 'N° OT',
                    'devis_ids' => 'Devis acceptés',
                    'numero_facture' => 'N° facture',
                    'date_facture' => 'Date facture',
                    'statut_facture' => 'Statut facture',
                    'total_facture' => 'Total facture (FCFA)',
                    'montant_paye' => 'Payé (FCFA)',
                    'solde' => 'Solde (FCFA)',
                    'paiement_id' => 'N° paiement',
                    'date_paiement' => 'Date paiement',
                    'montant_paiement' => 'Montant paiement (FCFA)',
                    'mode_paiement' => 'Mode paiement',
                    'notes' => 'Notes / modalités',
                    'enregistre_par' => 'Enregistré par',
                ],
                'lignes' => $factureRows,
            ],
        ]);
    }

    public function fichePiecesMagasinier(Intervention $dossier)
    {
        $user = auth()->user();
        abort_unless(in_array($user->role, ['admin', 'administratif', 'charge_client'], true), 403);
        $this->autoriser($dossier);

        $dossier->load(['vehicule.client', 'devis.lignes', 'devisComplements.lignes']);
        abort_unless($dossier->statut === 'accepte', 404);

        $devisAcceptes = collect([$dossier->devis])
            ->concat($dossier->devisComplements)
            ->filter(fn (?Devis $devis) => $devis?->statut === 'accepte')
            ->values();
        abort_unless($devisAcceptes->isNotEmpty(), 404);

        $articles = $devisAcceptes
            ->flatMap(fn (Devis $devis) => $devis->lignes
                ->map(fn (LigneDevis $ligne) => [
                    'reference' => $ligne->reference_piece,
                    'designation' => $ligne->designation,
                    'type' => $ligne->type,
                    'quantite' => $ligne->quantite,
                    'acceptee' => (bool) $ligne->is_accepted,
                ]))
            ->values();

        $client = $dossier->vehicule->client;

        return Inertia::render('Administration/FichePiecesMagasinier', [
            'fiche' => [
                'numero' => 'FP-OT-' . $dossier->id,
                'date' => now()->format('d/m/Y'),
                'devis_ids' => $devisAcceptes->pluck('id')->values(),
                'dossier' => [
                    'numero_ot' => $dossier->numero_ot,
                    'immatriculation' => $dossier->vehicule->immatriculation,
                    'vehicule' => trim($dossier->vehicule->marque . ' ' . $dossier->vehicule->modele),
                ],
                'client' => [
                    'nom' => trim(($client?->nom ?? '') . ' ' . ($client?->prenom ?? '')),
                    'telephone' => $client?->telephone,
                ],
                'articles' => $articles,
            ],
        ]);
    }

    // NOUVELLE VUE : Historique global de tous les devis (acceptés et refusés)
    public function devisHistoriqueIndex()
    {
        $dossiers = Intervention::duSiege()->with(['vehicule.client', 'devis.lignes', 'mecanicien'])
            ->has('devis')
            ->latest()
            ->get();

        return Inertia::render('Administration/DevisHistoriqueIndex', [
            'dossiers' => $dossiers
        ]);
    }

    // Affiche la liste des devis directs avec le résumé des paiements pour actualiser le statut "Soldé"
    public function devisDirectIndex()
    {
        $devisDirects = Intervention::duSiege()->with(['vehicule.client', 'devis.lignes', 'receptionniste'])
            ->where('circuit', 'devis_direct')
            ->latest()
            ->get();

        // Récupérer les factures associées pour calculer le statut de paiement
        $factures = Facture::whereIn('intervention_id', $devisDirects->pluck('id'))
            ->get()
            ->keyBy('intervention_id');

        $devisDirects->each(function ($d) use ($factures) {
            $facture = $factures->get($d->id);
            $paye = (int) round((float) optional($facture)->montant_paye);

            $total = $d->devis
                ? PetiteFourniture::totalFinal($d->devis, (float) $d->devis->lignes->sum('montant_ttc'))
                : 0;

            $d->setAttribute('resume_paiement', [
                'total_ttc'    => $total,
                'montant_paye' => $paye,
                'reste'        => max($total - $paye, 0),
                'soldee'       => $total > 0 && $paye >= $total,
            ]);
        });

        return Inertia::render('Administration/DevisDirectIndex', [
            'devisDirects' => $devisDirects
        ]);
    }

    // Affiche le formulaire de création d'un devis direct
    public function devisDirectCreate()
    {
        $user = auth()->user();
        $siege = $user->siege ?: array_key_first(config('sieges'));
        $clients = Client::query()
            ->where(function ($query) use ($siege) {
                $query->where('siege', $siege)
                    ->orWhereHas('vehicules.interventions', fn ($interventions) => $interventions->where('siege', $siege));
            })
            ->with(['vehicules' => function ($vehicules) use ($siege) {
                $vehicules->where(function ($query) use ($siege) {
                    $query->whereHas('client', fn ($client) => $client->where('siege', $siege))
                        ->orWhereHas('interventions', fn ($interventions) => $interventions->where('siege', $siege));
                })->orderBy('immatriculation');
            }])
            ->orderBy('nom')
            ->orderBy('prenom')
            ->get(['id', 'nom', 'prenom', 'telephone', 'siege']);

        return Inertia::render('Administration/DevisDirectCreate', [
            'clients' => $clients
        ]);
    }

    public function storeDevisDirect(Request $request)
    {
        $request->validate([
            'client_id' => 'nullable|required_with:vehicule_id|exists:clients,id',
            'vehicule_id' => 'nullable|exists:vehicules,id',
            'nouveau_client_nom' => 'required_without:client_id|nullable|string|max:255',
            'nouveau_client_prenom' => 'required_without:client_id|nullable|string|max:255',
            'nouveau_client_telephone' => 'nullable|string|max:50',
            'nouvelle_marque' => 'required_without:vehicule_id|nullable|string|max:255',
            'nouveau_modele' => 'required_without:vehicule_id|nullable|string|max:255',
            'nouvelle_immatriculation' => 'nullable|string|max:50',
            'kilometrage' => 'nullable|integer|min:0',
            'remarques' => 'nullable|string',
            'lignes' => 'required|array|min:1',
            'lignes.*.quantite' => 'required|numeric|min:0',
            'lignes.*.designation' => 'required|string',
            'lignes.*.pu_net' => 'required|numeric|min:0',
            'lignes.*.remise' => 'nullable|numeric|min:0|max:100', // pourcentage
            'lignes.*.reference_piece' => 'nullable|string',
            'lignes.*.ne_pas_appliquer_tva' => 'nullable|boolean',
            'lignes.*.famille' => 'nullable|string|max:100',
            'lignes.*.sous_famille' => 'nullable|string|max:100',
            'petite_fourniture_active' => 'nullable|boolean',
            'petite_fourniture_montant' => 'nullable|integer|min:0',
        ], [
            'nouveau_client_nom.required_without' => 'Le nom du client est obligatoire.',
            'nouveau_client_prenom.required_without' => 'Le prénom du client est obligatoire.',
            'nouvelle_marque.required_without' => 'La marque du véhicule est obligatoire.',
            'nouveau_modele.required_without' => 'Le modèle du véhicule est obligatoire.',
            'kilometrage.integer' => 'Le kilométrage doit être un nombre entier.',
            'kilometrage.min' => 'Le kilométrage ne peut pas être négatif.',
        ]);

        $user = auth()->user();
        if ($user->role !== 'admin' && empty($user->siege)) {
            return back()->with('error', "Aucun siège ne vous est attribué. Contactez l'administrateur.");
        }
        $siege = $user->siege ?: array_key_first(config('sieges'));

        DB::transaction(function () use ($request, $siege) {
            $clientId = $request->input('client_id');
            $client = null;

            if ($clientId) {
                $client = Client::query()
                    ->whereKey($clientId)
                    ->where(function ($query) use ($siege) {
                        $query->where('siege', $siege)
                            ->orWhereHas('vehicules.interventions', fn ($interventions) => $interventions->where('siege', $siege));
                    })
                    ->first();

                if (!$client) {
                    throw ValidationException::withMessages([
                        'client_id' => 'Ce client ne peut pas être utilisé depuis votre siège.',
                    ]);
                }
            }

            if ($request->filled('vehicule_id')) {
                $vehicule = Vehicule::query()
                    ->whereKey($request->vehicule_id)
                    ->where('client_id', $client->id)
                    ->where(function ($query) use ($siege) {
                        $query->whereHas('client', fn ($clientQuery) => $clientQuery->where('siege', $siege))
                            ->orWhereHas('interventions', fn ($interventions) => $interventions->where('siege', $siege));
                    })
                    ->first();

                if (!$vehicule) {
                    throw ValidationException::withMessages([
                        'vehicule_id' => 'Ce véhicule n’est pas associé au client sélectionné.',
                    ]);
                }
            } else {
                if (!$client) {
                    $client = Client::create([
                        'nom' => $request->nouveau_client_nom,
                        'prenom' => $request->nouveau_client_prenom,
                        'telephone' => $request->nouveau_client_telephone ?: '00000000',
                        'siege' => $siege,
                    ]);
                }

                $immat = $request->filled('nouvelle_immatriculation')
                    ? strtoupper(trim($request->nouvelle_immatriculation))
                    : null;

                if ($immat) {
                    $immatNormalisee = preg_replace('/[^A-Z0-9]/', '', $immat);
                    $expressionImmat = "UPPER(immatriculation)";
                    foreach ([' ', '-', '.', '/', '_'] as $caractere) {
                        $expressionImmat = "REPLACE({$expressionImmat}, '{$caractere}', '')";
                    }

                    $vehiculeExistant = Vehicule::whereRaw("{$expressionImmat} = ?", [$immatNormalisee])
                        ->with('client')
                        ->first();

                    if ($vehiculeExistant) {
                        throw ValidationException::withMessages([
                            'nouvelle_immatriculation' => "Cette immatriculation est déjà enregistrée pour {$vehiculeExistant->client->nom} {$vehiculeExistant->client->prenom}. Sélectionnez ce client et son véhicule existant.",
                        ]);
                    }
                }

                $vehicule = Vehicule::create([
                    'client_id' => $client->id,
                    'marque' => $request->nouvelle_marque,
                    'modele' => $request->nouveau_modele,
                    'immatriculation' => $immat ?: 'TEMP-' . uniqid(),
                ]);
            }

            $dossier = Intervention::create([
                'vehicule_id' => $vehicule->id,
                'circuit' => 'devis_direct',
                'siege' => $siege,
                'kilometrage' => (int) $request->input('kilometrage', 0),
                'date_reception' => now(),
                'receptionniste_id' => auth()->id(),
                'statut' => 'attente_accord',
                'remarques_eventuelles' => $request->remarques ?? 'Devis direct comptoir.',
            ]);

            $devis = Devis::create([
                'intervention_id' => $dossier->id,
                'createur_id' => auth()->id(),
                'statut' => 'en_attente',
            ]);

            $this->creerLignesDevis($devis, $request->lignes);

            $this->appliquerPetiteFourniture($devis, $request);
        });

        return $this->redirectApresAction('Devis direct enregistré avec succès.', 'administration.devis.directs.index');
    }

    /**
 * Autocomplétion des pièces pour les devis (dossier et devis direct).
 *
 * Niveau 1 : pièces du stock correspondant au véhicule (marque / modèle),
 *            par désignation ou référence.
 * Niveau 2 : si aucune pièce pour ce véhicule, familles / sous-familles trouvées
 *            en base pour cette désignation (tous véhicules), sans prix ni référence.
 *
 * Chaque résultat porte un champ "source" : 'vehicule' ou 'famille'.
 */
public function rechercherPieces(Request $request, ?Intervention $dossier = null)
{
    if ($dossier) {
        $this->autoriser($dossier);
    }

    $marque = $request->input('marque');
    $modele = $request->input('modele');

    if ($dossier && $dossier->vehicule) {
        $marque = $marque ?: $dossier->vehicule->marque;
        $modele = $modele ?: $dossier->vehicule->modele;
    }

    $query = trim((string) $request->input('q', ''));

    // Niveau 1 : pièces du stock pour ce véhicule
    $stocks = Stock::query()
        ->when($marque, function ($q) use ($marque) {
            $q->where('marque', 'LIKE', "%{$marque}%");
        })
        ->when($modele, function ($q) use ($modele) {
            $q->where('modele', 'LIKE', "%{$modele}%");
        })
        ->when($query !== '', function ($q) use ($query) {
            $q->where(function ($sub) use ($query) {
                $sub->where('designation_piece', 'LIKE', "%{$query}%")
                    ->orWhere('reference', 'LIKE', "%{$query}%");
            });
        })
        ->limit(15)
        ->get()
        ->map(fn ($s) => array_merge($s->toArray(), ['source' => 'vehicule']));

    if ($stocks->isNotEmpty()) {
        return response()->json($stocks->values());
    }

    // Niveau 2 : rien pour ce véhicule → familles / sous-familles de la base.
    // Inutile sans texte saisi, ou sans véhicule (le niveau 1 a déjà cherché partout).
    if ($query === '' || (!$marque && !$modele)) {
        return response()->json([]);
    }

    $familles = Stock::query()
        ->where('designation_piece', 'LIKE', "%{$query}%")
        ->whereNotNull('famille')
        ->where('famille', '!=', '')
        ->select('famille', 'sous_famille', DB::raw('COUNT(*) as nb_pieces'))
        ->groupBy('famille', 'sous_famille')
        ->orderByDesc('nb_pieces')
        ->limit(5)
        ->get()
        ->map(fn ($f) => [
            'id'                => 'fam-' . md5($f->famille . '|' . $f->sous_famille),
            'designation_piece' => null,
            'reference'         => null,
            'famille'           => $f->famille,
            'sous_famille'      => $f->sous_famille,
            'nb_pieces'         => $f->nb_pieces,
            'source'            => 'famille',
        ]);

    return response()->json($familles->values());
}
    /**
     * Petite fourniture : montant saisi (obligatoirement appliqué) ou 3 % automatique.
     * Une saisie manuelle verrouille la case : elle ne peut plus être décochée.
     */
    private function appliquerPetiteFourniture(Devis $devis, Request $request): void
    {
        $manuel = $request->filled('petite_fourniture_montant');

        $devis->forceFill([
            'petite_fourniture_montant' => $manuel ? (int) $request->input('petite_fourniture_montant') : null,
            'petite_fourniture_active'  => $manuel ? true : $request->boolean('petite_fourniture_active', true),
        ])->save();
    }

    private function creerLignesDevis(Devis $devis, array $lignes): void
    {
        foreach ($lignes as $ligne) {
            $qte = $ligne['quantite'] ?? 1;
            $pu = $ligne['pu_net'] ?? 0;
            $remise = $ligne['remise'] ?? 0;

            // La remise est un POURCENTAGE du montant de la ligne (qté × PU)
            $remise = min(max((float) $remise, 0), 100);
            $ht = ($qte * $pu) * (1 - $remise / 100);
            $nePasAppliquerTva = $ligne['ne_pas_appliquer_tva'] ?? false;
            // Taux de TVA réglé par le super administrateur (18 % par défaut)
            $ttc = $nePasAppliquerTva ? $ht : $ht * (1 + \App\Support\Parametres::tauxTva());

            $famille = !empty($ligne['famille']) ? $ligne['famille'] : null;
            $sousFamille = ($famille && !empty($ligne['sous_famille'])) ? $ligne['sous_famille'] : null;

            // Renseigné uniquement lors de la modification d'un devis déjà accepté
            $acceptation = array_key_exists('is_accepted', $ligne)
                ? ['is_accepted' => (bool) $ligne['is_accepted']]
                : [];

            LigneDevis::create($acceptation + [
                'devis_id' => $devis->id,
                'quantite' => $qte,
                'designation' => $ligne['designation'],
                'reference_piece' => $ligne['reference_piece'] ?? null,
                'pu_net' => $pu,
                'remise' => $remise,
                'montant_ht' => $ht,
                'montant_ttc' => $ttc,
                'ne_pas_appliquer_tva' => $nePasAppliquerTva,
                'type' => !empty($ligne['reference_piece']) ? 'piece' : 'main_d_oeuvre',
                'famille' => $famille,
                'sous_famille' => $sousFamille,
            ]);
        }
    }
}