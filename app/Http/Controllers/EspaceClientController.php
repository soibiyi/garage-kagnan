<?php

namespace App\Http\Controllers;

use App\Models\Annonce;
use App\Models\Client;
use App\Models\ClientAnnonceLecture;
use App\Models\ClientPasswordRecoveryRequest;
use App\Models\ClientPortalMessage;
use App\Models\ClientPortalRequest;
use App\Models\Consigne;
use App\Models\Devis;
use App\Models\Facture;
use App\Models\InteractionClient;
use App\Models\Vehicule;
use App\Support\PetiteFourniture;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class EspaceClientController extends Controller
{
    private function autoriserClientDuCharge(Client $client): void
    {
        $user = auth()->user();
        abort_unless(in_array($user->role, ['admin', 'charge_client'], true), 403);

        if ($user->role === 'admin') {
            return;
        }

        // Ses clients, ou un client orphelin de son siège (pas encore pris en charge)
        abort_unless(
            Client::query()->whereKey($client->id)->accessiblesAuChargeClient($user)->exists(),
            404
        );
    }

    // Page publique de présentation et de connexion.
    public function index()
    {
        return Inertia::render('EspaceClient/Index', [
            'sieges' => config('sieges'),
        ]);
    }

    // Tableau de bord du client
    public function dashboard()
    {
        return Inertia::render('EspaceClient/Dashboard');
    }

    /* ------------------------------------------------------------------ */
    /* Vues du chargé client : fiche client séparée en 3 pages             */
    /* ------------------------------------------------------------------ */

    // Messages : conversation avec le client
public function chat(Request $request, Client $client)
{
    $this->autoriserClientDuCharge($client);

    ClientPortalMessage::query()
        ->where('client_id', $client->id)
        ->where('sender_type', 'client')
        ->whereNull('read_at')
        ->update(['read_at' => now()]);

    $instructionId = $request->query('instruction');
    $instruction = null;
    if ($instructionId !== null) {
        $request->validate(['instruction' => ['required', 'integer']]);
        $instruction = Consigne::query()
            ->whereKey($instructionId)
            ->where('client_id', $client->id)
            ->with('user:id,name')
            ->firstOrFail();
    }

    return Inertia::render('ChargeClient/Clients/ClientChat', [   // garde ton chemin Inertia
        'client' => $client->only(['id', 'nom', 'prenom', 'telephone']),
        'adminInstruction' => $instruction ? [
            'consigne' => $instruction->consigne,
            'auteur' => $instruction->user->name ?? 'Administrateur',
            'created_at' => $instruction->created_at,
        ] : null,
    ]);
}
    // Rendez-vous : demandes de rendez-vous à accepter
    public function rendezVous(Client $client)
    {
        $this->autoriserClientDuCharge($client);

        $client->load(['portalRequests' => fn ($query) => $query
            ->where('type', 'rendez_vous')
            ->with('vehicule:id,marque,modele,immatriculation')
            ->latest(),
        ]);

        return Inertia::render('ChargeClient/Clients/ClientRendezVous', [
            'client' => $client,
        ]);
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'identifier' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        Auth::guard('client')->logout();

        $client = Client::where('portal_identifier', strtoupper(trim($credentials['identifier'])))->first();

        if (!$client || !$client->portal_password || !Hash::check($credentials['password'], $client->portal_password)) {
            return response()->json(['message' => 'Identifiant ou mot de passe incorrect.'], 422);
        }

        if ($client->isBanni()) {
            return response()->json(['message' => 'Ce compte client a été banni. Contactez le garage.'], 403);
        }

        Auth::guard('client')->login($client);
        $request->session()->regenerate();

        return response()->json([
            'must_change_password' => $client->portal_password_change_required,
        ]);
    }

    public function requestPasswordRecovery(Request $request)
    {
        $validated = $request->validate([
            'prenom' => ['required', 'string', 'max:255'],
            'nom' => ['required', 'string', 'max:255'],
            'telephone' => ['required', 'string', 'max:191'],
            'email' => ['nullable', 'email', 'max:191'],
            'siege' => ['required', 'string', Rule::in(array_keys(config('sieges')))],
            'identifiant_client' => ['nullable', 'string', 'max:100'],
            'marque' => ['required', 'string', 'max:100'],
            'modele' => ['required', 'string', 'max:100'],
            'immatriculation' => ['required', 'string', 'max:50'],
        ]);

        ClientPasswordRecoveryRequest::create([
            ...$validated,
            'identifiant_client' => ! empty($validated['identifiant_client'])
                ? strtoupper(trim($validated['identifiant_client']))
                : null,
            'immatriculation' => strtoupper(trim($validated['immatriculation'])),
            'status' => 'en_attente',
        ]);

        return response()->json([
            'message' => 'Votre demande a été envoyée aux super administrateurs. Vous serez contacté après vérification.',
        ], 201);
    }

    public function register(Request $request)
    {
        $validated = $request->validate([
            'prenom' => ['required', 'string', 'max:255'],
            'nom' => ['required', 'string', 'max:255'],
            'telephone' => ['required', 'string', 'max:191'],
            'siege' => ['required', 'string', Rule::in(array_keys(config('sieges')))],
            'email' => ['nullable', 'email', 'max:191'],
            'password' => ['required', 'string', 'min:10', 'confirmed'],
            'add_vehicle' => ['sometimes', 'boolean'],
            'vehicle_marque' => ['nullable', 'string', 'max:100'],
            'vehicle_modele' => ['nullable', 'required_if:add_vehicle,1', 'required_with:vehicle_marque,vehicle_immatriculation,vehicle_vin,vehicle_expiration_assurance,vehicle_expiration_sicta', 'string', 'max:100'],
            'vehicle_immatriculation' => ['nullable', 'required_if:add_vehicle,1', 'required_with:vehicle_marque,vehicle_modele,vehicle_vin,vehicle_expiration_assurance,vehicle_expiration_sicta', 'string', 'max:50', 'unique:vehicules,immatriculation'],
            'vehicle_vin' => ['nullable', 'required_if:add_vehicle,1', 'required_with:vehicle_marque,vehicle_modele,vehicle_immatriculation,vehicle_expiration_assurance,vehicle_expiration_sicta', 'string', 'max:100', 'unique:vehicules,vin'],
            'vehicle_expiration_assurance' => ['nullable', 'required_if:add_vehicle,1', 'required_with:vehicle_marque,vehicle_modele,vehicle_immatriculation,vehicle_vin,vehicle_expiration_sicta', 'date'],
            'vehicle_expiration_sicta' => ['nullable', 'required_if:add_vehicle,1', 'required_with:vehicle_marque,vehicle_modele,vehicle_immatriculation,vehicle_vin,vehicle_expiration_assurance', 'date'],
        ]);

        $client = DB::transaction(function () use ($validated) {
            $client = new Client;
            $client->forceFill([
                'prenom' => $validated['prenom'],
                'nom' => $validated['nom'],
                'telephone' => $validated['telephone'],
                'siege' => $validated['siege'],
                'email' => $validated['email'] ?? null,
                'portal_password' => Hash::make($validated['password']),
                'portal_temp_password' => null,
                'portal_password_change_required' => false,
                'portal_registered' => true,
            ])->save();

            if (!empty($validated['vehicle_modele'])) {
                $client->vehicules()->create([
                    'marque' => $validated['vehicle_marque'] ?? null,
                    'modele' => $validated['vehicle_modele'],
                    'immatriculation' => $validated['vehicle_immatriculation'],
                    'vin' => strtoupper(trim($validated['vehicle_vin'])),
                    'expiration_assurance' => $validated['vehicle_expiration_assurance'],
                    'expiration_sicta' => $validated['vehicle_expiration_sicta'],
                ]);
            }

            return $client;
        });

        Auth::guard('client')->login($client);
        $request->session()->regenerate();

        return response()->json(['identifier' => $client->portal_identifier], 201);
    }

    public function logout(Request $request)
    {
        Auth::guard('client')->logout();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function me()
    {
        $client = Auth::guard('client')->user();

        if (!$client) {
            return response()->json(['message' => 'Authentification requise.'], 401);
        }

        if ($client->portal_password_change_required) {
            return response()->json(['message' => 'Le changement du mot de passe est obligatoire.'], 423);
        }

        $client->load([
            'chargeClientRattache.user:id,name,telephone',
            'derniereAttributionChargeClient.user:id,name,telephone',
            'vehicules.reparationsExternes',
            'vehicules.interventions' => fn ($query) => $query
                ->with(['devis.lignes', 'devisComplements.lignes', 'factures.paiements'])
                ->latest('date_reception'),
            'portalRequests.vehicule',
            'portalRequests.chauffeur:id,name',
            'portalRequests.position',
        ]);
        $chargeClient = $client->derniereAttributionChargeClient ?? $client->chargeClientRattache;

        return response()->json([
            'client' => [
                'id' => $client->id,
                'identifier' => $client->portal_identifier,
                'annonces' => $this->annoncesPortail($client),
                'nom' => $client->nom,
                'prenom' => $client->prenom,
                'telephone' => $client->telephone,
                'charge_client' => $chargeClient?->user ? [
                    'id' => $chargeClient->user->id,
                    'name' => $chargeClient->user->name,
                    'telephone' => $chargeClient->user->telephone,
                ] : null,
                'email' => $client->email,
                'adresse' => $client->adresse,
                'siege' => [
                    'code' => $client->siege,
                    'nom' => config("sieges.{$client->siege}", $client->siege),
                ],
                'demandes' => $client->portalRequests->map(fn (ClientPortalRequest $demande) => [
                    'id' => $demande->id,
                    'type' => $demande->type,
                    'details' => $demande->details,
                    'statut' => $demande->statut,
                    'created_at' => $demande->created_at,
                    'traite_le' => $demande->traite_le,
                    'chauffeur' => $demande->chauffeur ? [
                        'id' => $demande->chauffeur->id,
                        'name' => $demande->chauffeur->name,
                    ] : null,
                    'prix_estime' => $demande->prix_estime,
                    'tarif_reference' => $demande->tarif_reference,
                    'client_position' => $demande->client_lat !== null ? [
                        'lat' => $demande->client_lat,
                        'lng' => $demande->client_lng,
                    ] : null,
                    'garage_position' => $demande->garage_lat !== null ? [
                        'lat' => $demande->garage_lat,
                        'lng' => $demande->garage_lng,
                    ] : null,
                    'destination_position' => $demande->destination_lat !== null ? [
                        'lat' => $demande->destination_lat,
                        'lng' => $demande->destination_lng,
                    ] : null,
                    'vehicule' => $demande->vehicule ? [
                        'marque' => $demande->vehicule->marque,
                        'modele' => $demande->vehicule->modele,
                        'immatriculation' => $demande->vehicule->immatriculation,
                    ] : null,
                ]),
                'vehicules' => $client->vehicules->map(fn ($vehicule) => [
                    'id' => $vehicule->id,
                    'marque' => $vehicule->marque,
                    'modele' => $vehicule->modele,
                    'immatriculation' => $vehicule->immatriculation,
                    'vin' => $vehicule->vin,
                    'expiration_assurance' => $vehicule->expiration_assurance?->toDateString(),
                    'expiration_sicta' => $vehicule->expiration_sicta?->toDateString(),
                    'kilometrage' => $vehicule->kilometrage,
                    'reparations_externes' => $vehicule->reparationsExternes->map(fn ($reparation) => [
                        'id' => $reparation->id,
                        'date_reparation' => $reparation->date_reparation?->toDateString(),
                        'lieu' => $reparation->lieu,
                        'description' => $reparation->description,
                        'kilometrage' => $reparation->kilometrage,
                        'montant' => $reparation->montant,
                    ]),
                    'interventions' => $vehicule->interventions->map(function ($intervention) {
                        $factures = $intervention->factures;
                        $facturePrincipale = $intervention->devis
                            ? $factures->firstWhere('devis_id', $intervention->devis->id)
                            : null;
                        $facturePrincipale ??= $factures->firstWhere('historique_commun', true);

                        return [
                        'id' => $intervention->id,
                        'numero_ot' => $intervention->numero_ot,
                        'date_reception' => $intervention->date_reception,
                        'kilometrage' => $intervention->kilometrage,
                        'mecanicien_id' => $intervention->mecanicien_id,
                        'statut' => $intervention->statut,
                        'rapport' => $intervention->rapport_mecanicien,
                        'reception' => [
                            'personne_a_contacter' => $intervention->personne_a_contacter,
                            'circuit' => $intervention->circuit,
                            'essai_effectue' => (bool) $intervention->essai_effectue || $intervention->statut === 'livre',
                            'niveau_carburant' => $intervention->niveau_carburant,
                            'intervalle_niveau_carburant' => $intervention->intervalle_niveau_carburant,
                            'remarques' => $intervention->remarques_eventuelles,
                            'enjoliveurs' => $intervention->enjoliveurs,
                            'equipements' => [
                                'allume_cigare' => (bool) $intervention->allume_cigare,
                                'rk7' => (bool) $intervention->rk7,
                                'rcd' => (bool) $intervention->rcd,
                                'essuie_glace_av' => (bool) $intervention->essuie_glace_av,
                                'essuie_glace_ar' => (bool) $intervention->essuie_glace_ar,
                                'retro_ext_gauche' => (bool) $intervention->retro_ext_gauche,
                                'retro_ext_droit' => (bool) $intervention->retro_ext_droit,
                                'retro_int' => (bool) $intervention->retro_int,
                                'cric' => (bool) $intervention->cric,
                                'manivelle' => (bool) $intervention->manivelle,
                                'roue_secours' => (bool) $intervention->roue_secours,
                                'trousse' => (bool) $intervention->trousse,
                                'pare_brise_fissure' => (bool) $intervention->pare_brise_fissure,
                            ],
                            'photos' => collect([
                                'Avant' => $intervention->photo_avant,
                                'Arrière' => $intervention->photo_arriere,
                                'Côté gauche' => $intervention->photo_gauche,
                                'Côté droit' => $intervention->photo_droite,
                            ])->merge(collect($intervention->photos_supplementaires)
                                ->mapWithKeys(fn ($path, $index) => ['Supplémentaire '.($index + 1) => $path]))
                                ->filter()->map(fn ($path, $label) => [
                                'label' => $label,
                                'url' => Storage::disk('public')->url($path),
                            ])->values(),
                        ],
                        'devis' => $intervention->devis
                            ? $this->serialiserDevisClient($intervention->devis, $facturePrincipale)
                            : null,
                        'devis_complementaires' => $intervention->devisComplements->map(function (Devis $devis) use ($factures) {
                            $facture = $factures->firstWhere('devis_id', $devis->id);
                            if (! $facture && ! $devis->facturation_independante) {
                                $facture = $factures->firstWhere('historique_commun', true);
                            }

                            return $this->serialiserDevisClient($devis, $facture);
                        }),
                        'factures' => $factures->map(function (Facture $facture) use ($intervention) {
                            $devis = $intervention->devisComplements->firstWhere('id', $facture->devis_id);

                            return $this->serialiserFactureClient($facture, (bool) $devis);
                        }),
                        'facture' => $facturePrincipale ? $this->serialiserFactureClient($facturePrincipale) : null,
                    ];
                    }),
                ]),
            ],
        ]);
    }

    public function notificationsPortail()
    {
        $client = Auth::guard('client')->user();

        if (! $client) {
            return response()->json(['message' => 'Authentification requise.'], 401);
        }

        if ($client->portal_password_change_required) {
            return response()->json(['message' => 'Le changement du mot de passe est obligatoire.'], 423);
        }

        return response()->json(['notifications' => $this->annoncesPortail($client)]);
    }

    public function marquerAnnonceLue(Annonce $annonce)
    {
        $client = Auth::guard('client')->user();

        if (! $client) {
            return response()->json(['message' => 'Authentification requise.'], 401);
        }

        if ($client->portal_password_change_required) {
            return response()->json(['message' => 'Le changement du mot de passe est obligatoire.'], 423);
        }

        abort_unless(
            Annonce::query()
                ->enCours()
                ->whereKey($annonce->id)
                ->whereJsonContains('roles', 'client')
                ->exists(),
            404
        );

        ClientAnnonceLecture::updateOrCreate(
            ['annonce_id' => $annonce->id, 'client_id' => $client->id],
            ['read_at' => now()]
        );

        return response()->noContent();
    }

    private function annoncesPortail(Client $client)
    {
        return Annonce::query()
            ->enCours()
            ->whereJsonContains('roles', 'client')
            ->withExists(['lectures as lue' => fn ($query) => $query->where('client_id', $client->id)])
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (Annonce $annonce) => [
                'id' => $annonce->id,
                'titre' => $annonce->titre,
                'message' => $annonce->message,
                'niveau' => $annonce->niveau,
                'created_at' => $annonce->created_at,
                'lue' => (bool) $annonce->lue,
            ]);
    }

    private function serialiserDevisClient(Devis $devis, ?Facture $facture = null): array
    {
        return [
            'id' => $devis->id,
            'statut' => $devis->statut,
            'is_complementaire' => $devis->is_complementaire,
            'facturation_independante' => $devis->facturation_independante,
            'facture' => $facture ? $this->serialiserFactureClient($facture) : null,
            'montant_diagnostic' => $devis->montant_diagnostic,
            'montant_total_ht' => $devis->montant_total_ht,
            'montant_total_ttc' => $devis->montant_total_ttc,
            'petite_fourniture_active' => (bool) $devis->petite_fourniture_active,
            'petite_fourniture_montant' => $devis->petite_fourniture_montant,
            'created_at' => $devis->created_at,
            'lignes' => $devis->lignes->map(fn ($ligne) => [
                'id' => $ligne->id,
                'designation' => $ligne->designation,
                'reference_piece' => $ligne->reference_piece,
                'quantite' => $ligne->quantite,
                'pu_net' => $ligne->pu_net,
                'remise' => $ligne->remise,
                'montant_ht' => $ligne->montant_ht,
                'montant_ttc' => $ligne->montant_ttc,
                'ne_pas_appliquer_tva' => (bool) $ligne->ne_pas_appliquer_tva,
                'famille' => $ligne->famille,
                'sous_famille' => $ligne->sous_famille,
                'is_accepted' => (bool) $ligne->is_accepted,
            ]),
        ];
    }

    private function serialiserFactureClient(Facture $facture, bool $devisComplementaire = false): array
    {
        return [
            'id' => $facture->id,
            'devis_id' => $facture->devis_id,
            'numero_facture' => $facture->numero_facture,
            'devis_complementaire' => $devisComplementaire,
            'montant_total' => $facture->montant_total,
            'montant_paye' => $facture->montant_paye,
            'statut' => $facture->statut,
            'historique_commun' => (bool) $facture->historique_commun,
            'paiements' => $facture->paiements->map(fn ($paiement) => [
                'montant' => $paiement->montant,
                'mode_paiement' => $paiement->mode_paiement,
                'date_paiement' => $paiement->date_paiement,
                'notes' => $paiement->notes,
            ]),
        ];
    }

    public function updateQuoteSelection(Request $request, Devis $devis)
    {
        $client = Auth::guard('client')->user();

        if (!$client) {
            return response()->json(['message' => 'Authentification requise.'], 401);
        }

        if ($client->portal_password_change_required) {
            return response()->json(['message' => 'Le changement du mot de passe est obligatoire.'], 423);
        }

        $validated = $request->validate([
            'lignes_acceptees' => ['present', 'array'],
            'lignes_acceptees.*' => ['integer', 'distinct'],
        ]);

        return DB::transaction(function () use ($client, $devis, $validated) {
            $devis = Devis::query()
                ->with(['intervention', 'lignes'])
                ->lockForUpdate()
                ->findOrFail($devis->id);

            $intervention = $devis->intervention;
            abort_unless(
                $intervention
                    ->vehicule()
                    ->where('client_id', $client->id)
                    ->exists(),
                404
            );

            $facturesCibles = Facture::query()->where('intervention_id', $intervention->id);
            if ($devis->is_complementaire && $devis->facturation_independante) {
                $facturesCibles->where('devis_id', $devis->id)
                    ->where('historique_commun', false);
            } else {
                $facturesCibles->where(function ($query) use ($devis) {
                    $query->where('devis_id', $devis->id)
                        ->orWhere('historique_commun', true);
                });
            }
            $hasPayments = $facturesCibles->whereHas('paiements')->exists();
            $devisNonValide = $devis->statut === 'en_attente'
                && ($devis->is_complementaire
                    ? in_array($intervention->statut, ['attente_accord', 'accepte'], true)
                    : in_array($intervention->statut, ['attente_accord', 'accepte'], true) && !$hasPayments);

            abort_unless(
                $devisNonValide,
                409,
                'Ce devis a déjà été validé et ne peut plus être modifié.'
            );

            $acceptedIds = array_map('intval', $validated['lignes_acceptees']);
            $quoteLineIds = $devis->lignes->modelKeys();
            abort_if(
                array_diff($acceptedIds, $quoteLineIds),
                422,
                'Une ou plusieurs lignes ne correspondent pas à ce devis.'
            );

            foreach ($devis->lignes as $ligne) {
                $ligne->update([
                    'is_accepted' => in_array($ligne->id, $acceptedIds, true),
                ]);
            }

            $devis->update(['statut' => 'accepte']);
            $intervention->update(['statut' => 'accepte']);

            $facture = Facture::with('paiements')->where('intervention_id', $intervention->id)->first();
            if ($facture) {
                $total = Devis::with('lignes')
                    ->where('intervention_id', $intervention->id)
                    ->get()
                    ->sum(function (Devis $devis) {
                        $brut = (float) $devis->lignes->where('is_accepted', true)->sum('montant_ttc');

                        return PetiteFourniture::totalFinal($devis, $brut);
                    });
                $paye = (int) round((float) $facture->paiements->sum('montant'));
                $facture->forceFill([
                    'montant_total' => $total,
                    'montant_paye' => $paye,
                    'statut' => $total > 0 && $paye >= $total
                        ? 'payee'
                        : ($paye > 0 ? 'partiellement_payee' : 'impayee'),
                ])->save();
            }

            return response()->json(['message' => 'Votre choix a été enregistré.']);
        });
    }

    public function storePortalRequest(Request $request)
    {
        $client = Auth::guard('client')->user();

        if (!$client) {
            return response()->json(['message' => 'Authentification requise.'], 401);
        }

        if ($client->portal_password_change_required) {
            return response()->json(['message' => 'Le changement du mot de passe est obligatoire.'], 423);
        }

        $validated = $request->validate([
            'type' => ['required', Rule::in(['message', 'rendez_vous', 'depannage', 'convoyage'])],
            'vehicule_id' => ['nullable', 'integer'],
            'message' => ['nullable', 'required_if:type,message', 'string', 'max:2000'],
            'prestation' => ['nullable', 'required_if:type,rendez_vous', 'string', 'max:150'],
            'date_souhaitee' => ['nullable', 'required_if:type,rendez_vous', 'date', 'after_or_equal:today'],
            'lieu' => ['nullable', 'string', 'max:500'],
            'lieu_depart' => ['nullable', 'string', 'max:500'],
            'precision' => ['nullable', 'string', 'max:2000'],
            'client_lat' => ['nullable', 'required_if:type,depannage,convoyage', 'numeric', 'between:-90,90'],
            'client_lng' => ['nullable', 'required_if:type,depannage,convoyage', 'numeric', 'between:-180,180'],
            'gps_consent' => ['exclude_unless:type,depannage,convoyage', 'required', 'accepted'],
            'categorie_tarif' => ['nullable', 'required_if:type,depannage', Rule::in(['voiture_particuliere', 'autre'])],
        ]);

        abort_if(
            in_array($validated['type'], ['depannage', 'convoyage'], true) && empty($client->siege),
            422,
            'Aucun siège n’est associé à votre compte. Contactez le garage avant de demander une mission.'
        );

        if (!empty($validated['vehicule_id'])) {
            abort_unless(
                $client->vehicules()->whereKey($validated['vehicule_id'])->exists(),
                404
            );
        }

        $details = match ($validated['type']) {
            'message' => ['message' => $validated['message']],
            'rendez_vous' => [
                'prestation' => $validated['prestation'],
                'date_souhaitee' => $validated['date_souhaitee'],
                'precision' => $validated['precision'] ?? null,
            ],
            'depannage' => [
                'lieu' => $validated['lieu'] ?? null,
                'precision' => $validated['precision'] ?? null,
                'categorie_tarif' => $validated['categorie_tarif'],
            ],
            'convoyage' => [
                'lieu_depart' => $validated['lieu_depart'] ?? null,
                'precision' => $validated['precision'] ?? null,
            ],
        };

        $prixEstime = null;
        $tarifReference = null;
        if (
            $validated['type'] === 'depannage'
            && in_array($client->siege, config('depannage.abidjan_sieges', []), true)
            && $validated['categorie_tarif'] === 'voiture_particuliere'
        ) {
            $heureAbidjan = now()->timezone('Africa/Abidjan')->format('H:i');
            $periode = $heureAbidjan >= config('depannage.nuit_debut') || $heureAbidjan < config('depannage.jour_debut')
                ? 'nuit'
                : 'jour';
            $prixEstime = config("depannage.tarifs.depannage.voiture_particuliere.{$periode}");
            $tarifReference = config('depannage.reference');
        }

        $demande = $client->portalRequests()->create([
            'vehicule_id' => $validated['vehicule_id'] ?? null,
            'siege' => $client->siege,
            'type' => $validated['type'],
            'details' => array_filter($details, fn ($value) => $value !== null && $value !== ''),
            'statut' => 'en_attente',
            'client_lat' => $validated['client_lat'] ?? null,
            'client_lng' => $validated['client_lng'] ?? null,
            'garage_lat' => in_array($validated['type'], ['depannage', 'convoyage'], true) ? 5.3133718 : null,
            'garage_lng' => in_array($validated['type'], ['depannage', 'convoyage'], true) ? -4.0893739 : null,
            'destination_lat' => in_array($validated['type'], ['depannage', 'convoyage'], true) ? 5.3133718 : null,
            'destination_lng' => in_array($validated['type'], ['depannage', 'convoyage'], true) ? -4.0893739 : null,
            'gps_consent_at' => in_array($validated['type'], ['depannage', 'convoyage'], true) ? now() : null,
            'prix_estime' => $prixEstime,
            'tarif_reference' => $tarifReference,
        ]);

        $message = in_array($validated['type'], ['depannage', 'convoyage'], true)
            ? 'Votre demande a été transmise aux chauffeurs de votre siège.'
            : 'Votre demande a été transmise au Garage Kagnan. Elle reste en attente de confirmation.';

        return response()->json([
            'message' => $message,
            'request' => [
                'id' => $demande->id,
                'statut' => $demande->statut,
                'prix_estime' => $demande->prix_estime,
                'tarif_reference' => $demande->tarif_reference,
            ],
        ], 201);
    }

    public function requestPosition(ClientPortalRequest $portalRequest)
    {
        $client = Auth::guard('client')->user();

        if (!$client) {
            return response()->json(['message' => 'Authentification requise.'], 401);
        }

        if ($client->portal_password_change_required) {
            return response()->json(['message' => 'Le changement du mot de passe est obligatoire.'], 423);
        }

        abort_unless($portalRequest->client_id === $client->id, 404);
        abort_unless(
            in_array($portalRequest->statut, ['accepte', 'en_cours', 'en_route_recuperation', 'vehicule_recupere', 'en_route_garage', 'vehicule_arrive_au_garage'], true),
            409,
            'Le suivi est disponible uniquement pendant une mission active.'
        );

        $position = $portalRequest->position;

        return response()->json([
            'position' => $position ? [
                'lat' => (float) $position->latitude,
                'lng' => (float) $position->longitude,
                'updated_at' => $position->updated_at,
            ] : null,
            'client_position' => $portalRequest->client_lat !== null ? [
                'lat' => (float) $portalRequest->client_lat,
                'lng' => (float) $portalRequest->client_lng,
            ] : null,
            'destination_position' => $portalRequest->destination_lat !== null ? [
                'lat' => (float) $portalRequest->destination_lat,
                'lng' => (float) $portalRequest->destination_lng,
            ] : null,
            'garage_position' => $portalRequest->garage_lat !== null ? [
                'lat' => (float) $portalRequest->garage_lat,
                'lng' => (float) $portalRequest->garage_lng,
            ] : null,
            'statut' => $portalRequest->statut,
        ]);
    }

    public function portalMessages(Request $request)
    {
        $client = Auth::guard('client')->user();

        if (!$client) {
            return response()->json(['message' => 'Authentification requise.'], 401);
        }

        if ($client->portal_password_change_required) {
            return response()->json(['message' => 'Le changement du mot de passe est obligatoire.'], 423);
        }

        $validated = $request->validate([
            'after_id' => ['nullable', 'integer', 'min:0'],
        ]);

        $query = ClientPortalMessage::query()
            ->where('client_id', $client->id)
            ->with('user:id,name');
        if (array_key_exists('after_id', $validated)) {
            $query->where('id', '>', $validated['after_id']);
        }
        $messages = $query->orderByDesc('id')->limit(100)->get()->reverse()->values();

        ClientPortalMessage::query()
            ->whereIn('id', $messages->where('sender_type', 'staff')->pluck('id'))
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json([
            'messages' => $messages->map(fn (ClientPortalMessage $message) => [
                'id' => $message->id,
                'sender_type' => $message->sender_type,
                'sender_name' => $message->sender_type === 'client'
                    ? trim($client->prenom.' '.$client->nom)
                    : ($message->user?->name ?? 'Garage Kagnan'),
                'message' => $message->message,
                'created_at' => $message->created_at,
            ]),
        ]);
    }

    public function sendPortalMessage(Request $request)
    {
        $client = Auth::guard('client')->user();

        if (!$client) {
            return response()->json(['message' => 'Authentification requise.'], 401);
        }

        if ($client->portal_password_change_required) {
            return response()->json(['message' => 'Le changement du mot de passe est obligatoire.'], 423);
        }

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
        ]);

        $message = ClientPortalMessage::create([
            'client_id' => $client->id,
            'sender_type' => 'client',
            'message' => trim($validated['message']),
        ]);

        return response()->json([
            'message' => [
                'id' => $message->id,
                'sender_type' => $message->sender_type,
                'sender_name' => trim($client->prenom.' '.$client->nom),
                'message' => $message->message,
                'created_at' => $message->created_at,
            ],
        ], 201);
    }

    public function addVehicle(Request $request)
    {
        $client = Auth::guard('client')->user();

        if (!$client) {
            return response()->json(['message' => 'Authentification requise.'], 401);
        }

        if ($client->portal_password_change_required) {
            return response()->json(['message' => 'Le changement du mot de passe est obligatoire.'], 423);
        }

        $validated = $request->validate([
            'marque' => ['nullable', 'string', 'max:100'],
            'modele' => ['required', 'string', 'max:100'],
            'immatriculation' => ['required', 'string', 'max:50', 'unique:vehicules,immatriculation'],
            'vin' => ['required', 'string', 'max:100', 'unique:vehicules,vin'],
            'expiration_assurance' => ['required', 'date'],
            'expiration_sicta' => ['required', 'date'],
        ]);
        $validated['vin'] = strtoupper(trim($validated['vin']));

        $vehicle = $client->vehicules()->create($validated);

        return response()->json([
            'vehicle' => [
                'id' => $vehicle->id,
                'marque' => $vehicle->marque,
                'modele' => trim(($vehicle->marque ? $vehicle->marque.' ' : '').$vehicle->modele),
                'modele_court' => $vehicle->modele,
                'immat' => $vehicle->immatriculation,
                'vin' => $vehicle->vin,
                'expiration_assurance' => $vehicle->expiration_assurance?->toDateString(),
                'expiration_sicta' => $vehicle->expiration_sicta?->toDateString(),
                'kilometrage' => $vehicle->kilometrage,
                'reparations_externes' => [],
            ],
        ], 201);
    }

    public function updateVehicle(Request $request, Vehicule $vehicule)
    {
        $client = Auth::guard('client')->user();

        if (!$client) {
            return response()->json(['message' => 'Authentification requise.'], 401);
        }

        if ($client->portal_password_change_required) {
            return response()->json(['message' => 'Le changement du mot de passe est obligatoire.'], 423);
        }

        abort_unless($client->vehicules()->whereKey($vehicule->id)->exists(), 404);

        $validated = $request->validate([
            'expiration_assurance' => ['required', 'date'],
            'expiration_sicta' => ['required', 'date'],
            'kilometrage' => ['required', 'integer', 'min:0', 'max:99999999999'],
        ]);

        $vehicule->update($validated);

        return response()->json([
            'vehicle' => [
                'id' => $vehicule->id,
                'expiration_assurance' => $vehicule->expiration_assurance?->toDateString(),
                'expiration_sicta' => $vehicule->expiration_sicta?->toDateString(),
                'kilometrage' => $vehicule->kilometrage,
            ],
        ]);
    }

    public function addExternalRepair(Request $request, Vehicule $vehicule)
    {
        $client = Auth::guard('client')->user();

        if (!$client) {
            return response()->json(['message' => 'Authentification requise.'], 401);
        }

        if ($client->portal_password_change_required) {
            return response()->json(['message' => 'Le changement du mot de passe est obligatoire.'], 423);
        }

        abort_unless($client->vehicules()->whereKey($vehicule->id)->exists(), 404);

        $validated = $request->validate([
            'date_reparation' => ['required', 'date', 'before_or_equal:today'],
            'lieu' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:2000'],
            'kilometrage' => ['nullable', 'integer', 'min:0', 'max:99999999999'],
            'montant' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
        ]);

        $reparation = $vehicule->reparationsExternes()->create($validated);

        return response()->json([
            'repair' => [
                'id' => $reparation->id,
                'date_reparation' => $reparation->date_reparation?->toDateString(),
                'lieu' => $reparation->lieu,
                'description' => $reparation->description,
                'kilometrage' => $reparation->kilometrage,
                'montant' => $reparation->montant,
            ],
        ], 201);
    }

    public function changePassword(Request $request)
    {
        $client = Auth::guard('client')->user();

        if (!$client) {
            return response()->json(['message' => 'Authentification requise.'], 401);
        }

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:10', 'confirmed'],
        ]);

        if (!Hash::check($validated['current_password'], $client->portal_password)) {
            return response()->json(['message' => 'Le mot de passe provisoire est incorrect.'], 422);
        }

        $client->forceFill([
            'portal_password' => Hash::make($validated['password']),
            'portal_temp_password' => null,
            'portal_password_change_required' => false,
        ])->save();

        return response()->noContent();
    }

    public function updateProfile(Request $request)
    {
        $client = Auth::guard('client')->user();

        if (!$client) {
            return response()->json(['message' => 'Authentification requise.'], 401);
        }

        if ($client->portal_password_change_required) {
            return response()->json(['message' => 'Le changement du mot de passe est obligatoire.'], 423);
        }

        $validated = $request->validate([
            'nom' => ['required', 'string', 'max:255'],
            'prenom' => ['required', 'string', 'max:255'],
            'telephone' => ['required', 'string', 'max:191'],
            'email' => ['nullable', 'email', 'max:191'],
            'adresse' => ['nullable', 'string', 'max:2000'],
        ]);

        $client->update($validated);

        return response()->json(['message' => 'Profil mis à jour.']);
    }



    // Refuser une demande de rendez-vous
public function refuseRequest(Client $client, ClientPortalRequest $portalRequest)
{
    $this->autoriserClientDuCharge($client);

    abort_unless($portalRequest->client_id === $client->id, 404);
    abort_unless(
        $portalRequest->type === 'rendez_vous' && $portalRequest->statut === 'en_attente',
        409,
        'Ce rendez-vous a déjà été traité.'
    );

    $portalRequest->forceFill([
        'statut' => 'refuse',
        'traite_le' => now(),
    ])->save();

    return back();
}

// Messages clients non lus, tous clients confondus (pour la cloche du layout)
public function messagesNonLus()
{
    abort_unless(auth()->user()->role === 'charge_client' || (auth()->user() instanceof \App\Models\User && auth()->user()->estSuperAdmin()), 403);

    $groupes = ClientPortalMessage::query()
        ->where('sender_type', 'client')
        ->whereNull('read_at')
        // Messages de ses clients + des clients orphelins du siège (nouveaux comptes en ligne)
        ->whereIn('client_id', Client::query()
            ->accessiblesAuChargeClient(auth()->user())
            ->select('id'))
        ->select('client_id', DB::raw('COUNT(*) as nb'), DB::raw('MAX(id) as dernier_id'))
        ->groupBy('client_id')
        ->get();

    if ($groupes->isEmpty()) {
        return response()->json(['total' => 0, 'conversations' => []]);
    }

    $clients = Client::whereIn('id', $groupes->pluck('client_id'))
        ->get(['id', 'nom', 'prenom'])
        ->keyBy('id');
    $derniers = ClientPortalMessage::whereIn('id', $groupes->pluck('dernier_id'))
        ->get(['id', 'message', 'created_at'])
        ->keyBy('id');

    $conversations = $groupes
        ->map(fn ($g) => [
            'client_id' => (int) $g->client_id,
            'nom' => $clients[$g->client_id]->nom ?? '',
            'prenom' => $clients[$g->client_id]->prenom ?? '',
            'nb' => (int) $g->nb,
            'dernier_id' => (int) $g->dernier_id,
            'apercu' => \Illuminate\Support\Str::limit($derniers[$g->dernier_id]->message ?? '', 80),
            'created_at' => $derniers[$g->dernier_id]->created_at ?? null,
        ])
        ->sortByDesc('dernier_id')
        ->values();

    return response()->json([
        'total' => $conversations->sum('nb'),
        'conversations' => $conversations,
    ]);
}

// Rendez-vous en attente, tous clients confondus (pour la cloche du layout)
public function rendezVousEnAttente()
{
    abort_unless(auth()->user()->role === 'charge_client' || (auth()->user() instanceof \App\Models\User && auth()->user()->estSuperAdmin()), 403);

    $rendezVous = ClientPortalRequest::query()
        ->where('type', 'rendez_vous')
        ->where('statut', 'en_attente')
        ->whereIn('client_id', Client::query()
            ->accessiblesAuChargeClient(auth()->user())
            ->select('id'))
        ->with('client:id,nom,prenom')
        ->latest('id')
        ->get();

    return response()->json([
        'total' => $rendezVous->count(),
        'rendez_vous' => $rendezVous->map(fn (ClientPortalRequest $demande) => [
            'id' => (int) $demande->id,
            'client_id' => (int) $demande->client_id,
            'nom' => $demande->client->nom ?? '',
            'prenom' => $demande->client->prenom ?? '',
            'prestation' => $demande->details['prestation'] ?? '',
            'date_souhaitee' => $demande->details['date_souhaitee'] ?? null,
            'precision' => $demande->details['precision'] ?? null,
            'created_at' => $demande->created_at,
        ]),
    ]);
}
}