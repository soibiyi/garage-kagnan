<?php

namespace App\Http\Controllers\Administrative;

use App\Http\Controllers\Controller;
use App\Models\Devis;
use App\Models\Facture;
use App\Models\Intervention;
use App\Models\Paiement;
use App\Support\PetiteFourniture;
use App\Support\Suppressions;
use App\Support\TotauxFacture;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FactureController extends Controller
{
    private function devisDuDossier(Intervention $dossier)
    {
        $dossier->loadMissing(['devis.lignes', 'devisComplements.lignes']);

        return collect([$dossier->devis])->filter()->concat($dossier->devisComplements);
    }

    /** Total TTC (avec petite fourniture auto 3 % ou saisie, arrondi au FCFA) des lignes acceptées. */
    private function totalAccepte(Intervention $dossier): int
    {
        return TotauxFacture::totalAccepte($dossier);
    }

    /** Numéro de facture propre au devis concerné. */
    private function numeroFacture(Intervention $dossier, ?\App\Models\Devis $devis): ?string
    {
        if (! $devis) {
            return null;
        }

        return 'F/1/ADMI/' . $devis->id . '/' . $devis->created_at->format('Y');
    }

    /** Résumé de paiement : total facturé, payé, reste, %, soldée. */
    private function resume(Intervention $dossier, ?\App\Models\Devis $devis, ?Facture $facture, int $paye): array
    {
        $commun = $facture?->historique_commun
            || ($devis && TotauxFacture::utiliseFacturationCommune($dossier, $devis));
        $total = $facture?->historique_commun
            ? (int) round((float) $facture->montant_total)
            : ($commun ? $this->totalAccepte($dossier) : ($devis ? TotauxFacture::totalDevis($devis) : 0));
        $paye = max($paye, 0);
        $petiteFourniture = 0;
        if ($commun) {
            $petiteFourniture = $this->devisDuDossier($dossier)->sum(function ($devis) {
                $brut = (float) $devis->lignes->where('is_accepted', true)->sum('montant_ttc');

                return PetiteFourniture::montant($devis, $brut);
            });
        } elseif ($devis) {
            $brut = (float) $devis->lignes->where('is_accepted', true)->sum('montant_ttc');
            $petiteFourniture = PetiteFourniture::montant($devis, $brut);
        }

        return [
            'numero'       => $facture?->numero_facture ?? $this->numeroFacture($dossier, $devis),
            'total_ttc'    => $total,
            'petite_fourniture' => $petiteFourniture,
            'montant_paye' => $paye,
            'reste'        => max($total - $paye, 0),
            'pourcentage'  => $total > 0 ? min(100, (int) round($paye * 100 / $total)) : 0,
            'soldee'       => $total > 0 && $paye >= $total,
        ];
    }

    /**
     * Facturation options for a dossier. Legacy invoices remain a single shared
     * entry; new complementary quotes each receive their own entry.
     */
    private function optionsPaiement(Intervention $dossier, $factures): array
    {
        $dossier->loadMissing(['devis.lignes', 'devisComplements.lignes']);
        $legacy = $factures->firstWhere('historique_commun', true);

        if (! $legacy && $dossier->devisComplements->contains(fn ($devis) => ! $devis->facturation_independante)) {
            $legacy = $factures->first();
            $paye = $legacy
                ? (int) round((float) Paiement::where('facture_id', $legacy->id)->sum('montant'))
                : 0;

            return [[
                'label' => 'Facture commune historique',
                'devis_id' => $dossier->devis?->id,
                'facture_id' => $legacy?->id,
                'historique_commun' => true,
                'resume' => $this->resume($dossier, $dossier->devis, $legacy, $paye),
            ]];
        }

        $options = [];
        if ($legacy) {
            $paye = (int) round((float) Paiement::where('facture_id', $legacy->id)->sum('montant'));
            $options[] = [
                'label' => 'Facture commune historique',
                'devis_id' => $dossier->devis?->id,
                'facture_id' => $legacy->id,
                'historique_commun' => true,
                'resume' => $this->resume($dossier, $dossier->devis, $legacy, $paye),
            ];
        }

        $devisList = collect([$dossier->devis])->filter()->concat($dossier->devisComplements);
        foreach ($devisList as $devis) {
            if ($legacy && (! $devis->is_complementaire || ! $devis->facturation_independante)) {
                continue;
            }

            $facture = $factures->first(fn ($candidate) =>
                (int) $candidate->devis_id === (int) $devis->id && ! $candidate->historique_commun
            );
            $paye = $facture
                ? (int) round((float) Paiement::where('facture_id', $facture->id)->sum('montant'))
                : 0;
            $options[] = [
                'label' => $devis->is_complementaire ? 'Devis complémentaire' : 'Devis initial',
                'devis_id' => $devis->id,
                'facture_id' => $facture?->id,
                'historique_commun' => false,
                'resume' => $this->resume($dossier, $devis, $facture, $paye),
            ];
        }

        return $options;
    }

    /** Statut stocké dans la table factures. */
    private function statutFacture(int $total, int $paye): string
    {
        return TotauxFacture::statut($total, $paye);
    }

    /**
     * Liste des dossiers dont le devis est accepté, avec l'avancement du paiement.
     */
    public function index(Request $request)
    {
        $search = $request->input('search');

        $dossiers = Intervention::duSiege()->with(['vehicule.client', 'devis.lignes', 'devisComplements.lignes', 'mecanicien'])
            ->facturables()
            ->when($search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('numero_ot', 'like', "%{$search}%")
                      ->orWhereHas('vehicule.client', function ($subQuery) use ($search) {
                          $subQuery->where('nom', 'like', "%{$search}%")
                                   ->orWhere('prenom', 'like', "%{$search}%");
                      });
                });
            })
            ->latest()
            ->paginate(25)
            ->withQueryString();

        $factures = Facture::whereIn('intervention_id', collect($dossiers->items())->pluck('id'))
            ->get()
            ->groupBy('intervention_id');

        collect($dossiers->items())->each(function ($d) use ($factures) {
            $options = $this->optionsPaiement($d, $factures->get($d->id, collect()));
            $total = (int) collect($options)->sum(fn ($option) => $option['resume']['total_ttc']);
            $paye = (int) collect($options)->sum(fn ($option) => $option['resume']['montant_paye']);
            $d->setAttribute('paiements_par_devis', $options);
            $d->setAttribute('resume_paiement', [
                'total_ttc' => $total,
                'montant_paye' => $paye,
                'reste' => max($total - $paye, 0),
                'pourcentage' => $total > 0 ? min(100, (int) round($paye * 100 / $total)) : 0,
                'soldee' => count($options) > 0 && collect($options)->every(fn ($option) => $option['resume']['soldee']),
            ]);
            $initial = collect($options)->first(fn ($option) =>
                $option['historique_commun'] || $option['devis_id'] === $d->devis?->id
            );
            $d->setAttribute('a_paiement', (bool) ($initial && $initial['resume']['montant_paye'] > 0));
        });

        return Inertia::render('Administration/Factures/Index', [
            'dossiers' => $dossiers,
            'filters'  => $request->only(['search']),
        ]);
    }

    /**
     * Exportation native au format CSV compatible Excel respectant le modèle de créance.
     */
    public function export(Request $request): StreamedResponse
    {
        $fileName = 'tableau_de_creance_' . date('Y-m-d') . '.csv';

        $dossiers = Intervention::duSiege()->with(['vehicule.client', 'devis.lignes'])
            ->facturables()
            ->latest()
            ->get();

        $factures = Facture::whereIn('intervention_id', $dossiers->pluck('id'))
            ->get()
            ->groupBy('intervention_id');

        $headers = [
            "Content-type"        => "text/csv; charset=UTF-8",
            "Content-Disposition" => "attachment; filename=$fileName",
            "Pragma"              => "no-cache",
            "Cache-Control"       => "must-revalidate, post-check=0, pre-check=0",
            "Expires"             => "0"
        ];

        $callback = function() use ($dossiers, $factures) {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));

            fputcsv($file, [
                "Numéro Facture",
                "Immatriculation",
                "Client",
                "Date facture",
                "CHIFFRE D'AFFAIRE HORS REMISE TTC",
                "REMISE",
                "CHIFFRE D'AFFAIRE NET TTC",
                "ENCAISSEMENT",
                "CREANCE",
                "MODE DE PAIEMENT"
            ], ";");

            foreach ($dossiers as $dossier) {
                $facturesDossier = $factures->get($dossier->id, collect());
                $options = $this->optionsPaiement($dossier, $facturesDossier);
                $totalTtc = (int) collect($options)->sum(fn ($option) => $option['resume']['total_ttc']);
                $encaissement = (int) collect($options)->sum(fn ($option) => $option['resume']['montant_paye']);
                $resume = [
                    'total_ttc' => $totalTtc,
                    'montant_paye' => $encaissement,
                    'reste' => max($totalTtc - $encaissement, 0),
                ];

                $numeroFacture = collect($options)->pluck('resume.numero')->filter()->implode(', ')
                    ?: ($dossier->numero_ot ?? ('#' . $dossier->id));
                $immatriculation = $dossier->vehicule?->immatriculation ?? '';
                
                $clientNom = $dossier->vehicule?->client?->nom ?? '';
                $clientPrenom = $dossier->vehicule?->client?->prenom ?? $dossier->vehicule?->client?->name ?? '';
                $client = trim("{$clientNom} {$clientPrenom}") ?: 'N/A';

                $dateFacture = optional(
                    $facturesDossier->sortByDesc('date_facture')->first()?->date_facture
                        ?? $dossier->devis?->created_at
                        ?? $dossier->created_at
                )->format('d/m/Y') ?? '';
                $totalTtc = $resume['total_ttc'];
                $remise = 0;
                $netTtc = $totalTtc - $remise;
                $creance = $resume['reste'];

                $dernierPaiement = $facturesDossier->isNotEmpty()
                    ? Paiement::whereIn('facture_id', $facturesDossier->pluck('id'))->latest('date_paiement')->first()
                    : null;
                $modePaiement = $dernierPaiement?->mode_paiement ?? 'ESPECES';

                fputcsv($file, [
                    $numeroFacture,
                    $immatriculation,
                    $client,
                    $dateFacture,
                    $totalTtc,
                    $remise > 0 ? $remise : '',
                    $netTtc,
                    $encaissement,
                    $creance,
                    $modePaiement
                ], ";");
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Détail d'un dossier + historique des versements.
     */
    public function show(Request $request, $id)
    {
        $dossier = Intervention::duSiege()->with(['vehicule.client', 'devis.lignes', 'devisComplements.lignes'])->findOrFail($id);
        $devisList = collect([$dossier->devis])->filter()->concat($dossier->devisComplements);
        $devis = $request->filled('devis_id')
            ? $devisList->firstWhere('id', (int) $request->query('devis_id'))
            : $dossier->devis;
        abort_unless($devis, 404);

        $factures = Facture::where('intervention_id', $dossier->id)->get();
        $facture = $request->filled('facture_id')
            ? $factures->firstWhere('id', (int) $request->query('facture_id'))
            : null;
        abort_if($request->filled('facture_id') && ! $facture, 404);
        abort_if($facture && ! $facture->historique_commun && (int) $facture->devis_id !== (int) $devis->id, 404);

        if (! $facture) {
            $facture = TotauxFacture::utiliseFacturationCommune($dossier, $devis)
                ? (TotauxFacture::factureCommune($dossier) ?? $factures->first())
                : $factures->first(fn ($candidate) =>
                    (int) $candidate->devis_id === (int) $devis->id && ! $candidate->historique_commun
                );
        }
        $historiqueCommun = $facture?->historique_commun
            || TotauxFacture::utiliseFacturationCommune($dossier, $devis);
        $options = $this->optionsPaiement($dossier, $factures);
        $dossier->setRelation('devis', $devis);

        $paiements = $facture
            ? Paiement::with('enregistrePar:id,name')
                ->where('facture_id', $facture->id)
                ->orderBy('date_paiement')
                ->orderBy('id')
                ->get()
                ->map(fn ($p) => [
                    'id' => $p->id,
                    'date_paiement' => $p->date_paiement,
                    'montant' => (int) round((float) $p->montant),
                    'mode_paiement' => $p->mode_paiement,
                    'notes' => $p->notes,
                    'enregistre_par_nom' => optional($p->enregistrePar)->name,
                ])
            : collect();

        return Inertia::render('Administration/Factures/Show', [
            'dossier'   => $dossier,
            'devisId' => $devis->id,
            'devisLibelle' => $devis->is_complementaire ? 'Devis complémentaire' : 'Devis initial',
            'factureId' => $facture?->id,
            'factureHistoriqueCommun' => $historiqueCommun,
            'facturationOptions' => $options,
            'paiements' => $paiements,
            'resume'    => $this->resume($dossier, $devis, $facture, (int) $paiements->sum('montant')),
            'dateFacture' => $facture?->date_facture?->toDateString()
                ?? $devis->created_at?->toDateString(),
        ]);
    }

    /**
     * Enregistre un versement.
     */
    public function storeEncaissement(Request $request, $id)
    {
        $request->validate([
            'devis_id' => 'required|integer',
            'facture_id' => 'nullable|integer',
            'montant' => 'required|integer|min:1',
            'mode_paiement' => 'required|string|in:Especes,Carte Bancaire,Virement,Orange Money,MTN Money,Moov Money,Chèque,Wave,Djamo',
            'notes' => 'nullable|string|max:255',
            'date_paiement' => 'required|date|before_or_equal:today',
        ]);

        $erreur = null;

        DB::transaction(function () use ($request, $id, &$erreur) {
            $dossier = Intervention::duSiege()->lockForUpdate()->findOrFail($id);
            $dossier->load(['devis.lignes', 'devisComplements.lignes']);
            $devis = collect([$dossier->devis])->filter()->concat($dossier->devisComplements)
                ->firstWhere('id', (int) $request->devis_id);
            abort_unless($devis, 404);

            $commun = TotauxFacture::utiliseFacturationCommune($dossier, $devis);
            $total = $commun ? $this->totalAccepte($dossier) : TotauxFacture::totalDevis($devis);

            if ($total <= 0) {
                $erreur = "Aucune ligne acceptée à facturer pour ce devis.";
                return;
            }

            $facture = $request->filled('facture_id')
                ? Facture::where('intervention_id', $dossier->id)->lockForUpdate()->findOrFail($request->facture_id)
                : null;

            if ($facture) {
                abort_if($facture->historique_commun && ! $commun, 404);
                abort_if(! $facture->historique_commun && (int) $facture->devis_id !== (int) $devis->id, 404);
                if ($commun) {
                    $facture->historique_commun = true;
                }
            }

            if (! $facture && $commun) {
                $facture = TotauxFacture::factureCommune($dossier)
                    ?? Facture::where('intervention_id', $dossier->id)->lockForUpdate()->first();
                if ($facture) {
                    $facture->historique_commun = true;
                }
            }

            if (! $facture && ! $commun) {
                $facture = Facture::where('devis_id', $devis->id)
                    ->where('historique_commun', false)
                    ->lockForUpdate()
                    ->first();
            }

            if (!$facture) {
                $facture = (new Facture)->forceFill([
                    'intervention_id' => $dossier->id,
                    'devis_id'        => $commun ? $dossier->devis->id : $devis->id,
                    'historique_commun' => $commun,
                    'numero_facture'  => $this->numeroFacture($dossier, $commun ? $dossier->devis : $devis),
                    'montant_total'   => $total,
                    'montant_paye'    => 0,
                    'statut'          => 'impayee',
                ]);
            }

            $facture->forceFill([
                'montant_total' => $total,
            ])->save();

            $dejaPaye = (int) round((float) Paiement::where('facture_id', $facture->id)->sum('montant'));
            $reste = max($total - $dejaPaye, 0);

            if ($reste <= 0) {
                $erreur = "Cette facture est déjà soldée.";
                return;
            }
            if ((int) $request->montant > $reste) {
                $erreur = "Le montant dépasse le reste à payer (" . number_format($reste, 0, ',', ' ') . " F).";
                return;
            }

            $datePaiement = Carbon::parse($request->date_paiement)->setTimeFrom(now());

            (new Paiement)->forceFill([
                'facture_id'     => $facture->id,
                'enregistre_par' => auth()->id(),
                'montant'        => (int) $request->montant,
                'mode_paiement'  => $request->mode_paiement,
                'notes'          => $request->notes,
                'date_paiement'  => $datePaiement,
            ])->save();

            $nouveauPaye = $dejaPaye + (int) $request->montant;

            $donneesFacture = [
                'montant_total' => $total,
                'montant_paye'  => $nouveauPaye,
                'statut'        => $this->statutFacture($total, $nouveauPaye),
            ];
            if (!$facture->date_facture && $dejaPaye === 0) {
                $donneesFacture['date_facture'] = $datePaiement->toDateString();
            }

            $facture->forceFill($donneesFacture)->save();
        });

        if ($erreur) {
            return back()->withErrors(['montant' => $erreur]);
        }

        return back()->with('success', 'Versement enregistré avec succès.');
    }

    /**
     * Annule un versement (administrateur uniquement) et recalcule la facture.
     */
    public function annulerPaiement(Request $request, $id, Paiement $paiement)
    {
        abort_unless($request->user()->role === 'admin', 403, 'Seul un administrateur peut annuler un paiement.');

        DB::transaction(function () use ($request, $id, $paiement) {
            $dossier = Intervention::duSiege()->lockForUpdate()->findOrFail($id);
            $dossier->load(['devis.lignes', 'devisComplements.lignes']);

            $facture = $request->filled('facture_id')
                ? Facture::where('intervention_id', $dossier->id)->lockForUpdate()->findOrFail($request->facture_id)
                : Facture::where('intervention_id', $dossier->id)->lockForUpdate()->findOrFail($paiement->facture_id);

            abort_unless($paiement->facture_id === $facture->id, 404);

            $paiement->delete();

            $nouveauPaye = (int) round((float) Paiement::where('facture_id', $facture->id)->sum('montant'));
            $total = $facture->historique_commun
                ? $this->totalAccepte($dossier)
                : TotauxFacture::totalDevis($facture->devis);

            $facture->forceFill([
                'montant_total' => $total,
                'montant_paye' => $nouveauPaye,
                'statut' => $this->statutFacture($total, $nouveauPaye),
            ]);

            if ($nouveauPaye === 0) {
                $facture->date_facture = null;
                $facture->statut = 'impayee';
            }

            $facture->save();
        });

        return back()->with('success', 'Paiement annulé avec succès.');
    }

    /**
     * Supprime un devis direct.
     */
    public function destroy(Request $request, $id)
    {
        $dossier = Intervention::duSiege()->findOrFail($id);
        $type = Suppressions::estDevisDirect($dossier) ? 'devis_direct' : 'facturation';

        if (!Suppressions::estAdmin($request->user())) {
            return Suppressions::traiter($type, $dossier, $request->input('motif'), $request->user());
        }

        Suppressions::executer($type, $dossier);

        return redirect()->route('administration.factures.index')
            ->with('success', $type === 'devis_direct'
                ? 'Le devis direct et ses versements ont été supprimés.'
                : 'Le dossier de facturation et ses versements ont été supprimés.');
    }
}