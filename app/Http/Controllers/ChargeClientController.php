<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ClientPortalMessage;
use App\Models\ClientPortalRequest;
use App\Models\InteractionClient;
use App\Models\InteractionClientPhoto;
use App\Models\Intervention;
use App\Models\Vehicule;
use App\Support\ExportExcel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class ChargeClientController extends Controller
{
    private function estAdmin(): bool
    {
        return auth()->user()->role === 'admin';
    }

    private function estChargeClient(): bool
    {
        return auth()->user()->role === 'charge_client';
    }

    /** Ses propres clients, ou un client orphelin de son siège (qu'il peut prendre en charge). */
    private function clientAttribueAuChargeClient(Client|int $client): bool
    {
        return Client::query()
            ->whereKey($client instanceof Client ? $client->id : $client)
            ->accessiblesAuChargeClient(auth()->user())
            ->exists();
    }

    /** Contrainte « dossiers de mon siège » pour les relations chargées. */
    private function dossiersDuSiege(): \Closure
    {
        return fn ($q) => $q->duSiege();
    }

    /** Contrainte « véhicules de mon siège ou ayant un dossier dans mon siège » (aucun filtre pour l'admin). */
    private function vehiculesDuSiege(): \Closure
    {
        return fn ($q) => $q->when(
            $this->estChargeClient(),
            fn ($v) => $v->whereIn(
                'client_id',
                Client::query()->accessiblesAuChargeClient(auth()->user())->select('id')
            )
        )->when(
            !$this->estAdmin() && !$this->estChargeClient(),
            fn ($v) => $v->where(function ($vehicules) {
                $vehicules->whereHas('interventions', fn ($interventions) => $interventions->duSiege());

                $siege = auth()->user()->siege;
                if ($siege) {
                    $vehicules->orWhereHas('client', fn ($client) => $client->where('siege', $siege));
                }
            })
        );
    }

    private function interactionsDuChargeClient(): \Closure
    {
        return fn ($q) => $q->when(
            $this->estChargeClient(),
            fn ($interactions) => $interactions->where('user_id', auth()->id())
        );
    }

    /** Refuse (404) l'accès à un véhicule hors siège et sans dossier dans le siège. */
    private function autoriserVehicule(Vehicule $vehicule): void
    {
        if ($this->estAdmin()) {
            return;
        }

        if ($this->estChargeClient()) {
            abort_unless($this->clientAttribueAuChargeClient($vehicule->client_id), 404);

            return;
        }

        $hasDossierAtSiege = $vehicule->interventions()->duSiege()->exists();
        $belongsToSiege = !empty(auth()->user()->siege)
            && $vehicule->client()->where('siege', auth()->user()->siege)->exists();

        abort_unless($hasDossierAtSiege || $belongsToSiege, 404);
    }

    private function autoriserClientPortail(Client $client): void
    {
        abort_unless(in_array(auth()->user()->role, ['admin', 'charge_client'], true), 403);

        if ($this->estAdmin()) {
            return;
        }

        if ($this->estChargeClient()) {
            abort_unless($this->clientAttribueAuChargeClient($client), 404);

            return;
        }

        $hasDossierAtSiege = $client->vehicules()->whereHas(
            'interventions',
            fn ($query) => $query->where('siege', auth()->user()->siege)
        )->exists();
        $belongsToSiege = !empty(auth()->user()->siege) && $client->siege === auth()->user()->siege;

        abort_unless($hasDossierAtSiege || $belongsToSiege, 404);
    }

    // 1. Liste de tous les clients avec leurs véhicules
    public function index(Request $request)
    {
        $search = $request->input('search');

        $user = auth()->user();
        $siege = $user->siege;

        // Chargés clients du siège : chacun a sa carte, ses clients s'affichent quand on clique dessus.
        $chargesClients = \App\Models\User::query()
            ->where('role', 'charge_client')
            ->when(!$this->estAdmin(), fn ($q) => $q->where('siege', $siege))
            ->orderBy('name')
            ->get(['id', 'name', 'siege']);


        $clients = Client::with([
                'vehicules' => $this->vehiculesDuSiege(),
                'vehicules.interventions' => $this->dossiersDuSiege(),
            ])
            // Pour l'admin : les chargés qui suivent chaque client (regroupement par carte)
            ->when($this->estAdmin(), fn ($q) => $q->with([
                'interactions' => fn ($i) => $i->whereIn('user_id', $chargesClients->pluck('id'))
                    ->select('id', 'client_id', 'user_id', 'type'),
                'derniereAttributionChargeClient',
            ]))
            ->when(
                $this->estChargeClient(),
                fn ($q) => $q->whereIn(
                    'id',
                    Client::query()
                        ->attribuesAuChargeClient(auth()->user())
                        ->select('id')
                )
            )
            ->when(!$this->estAdmin() && !$this->estChargeClient(), fn ($q) => $q->where(function ($clients) {
                $clients->whereHas('vehicules.interventions', fn ($i) => $i->duSiege())
                    ->orWhere(function ($sameSiege) {
                        $siege = auth()->user()->siege;

                        if ($siege) {
                            $sameSiege->where('siege', $siege);
                        } else {
                            $sameSiege->whereRaw('1 = 0');
                        }
                    });
            }))
            ->when($search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('nom', 'like', "%{$search}%")
                      ->orWhere('prenom', 'like', "%{$search}%")
                      ->orWhereHas('vehicules.interventions', function ($subQuery) use ($search) {
                          $subQuery->where('numero_ot', 'like', "%{$search}%");
                      });
                });
            })
            ->latest()
            ->get();

        // Clients orphelins : aucun chargé client du siège ne les suit encore.
        // Visibles par tous les chargés du siège ; la première interaction les attribue.
        $orphelins = collect();
        if ($this->estChargeClient() || $this->estAdmin()) {
            $orphelins = Client::with([
                    'vehicules' => $this->vehiculesDuSiege(),
                    'vehicules.interventions' => $this->dossiersDuSiege(),
                ])
                ->when(
                    $this->estAdmin(),
                    // Admin : aucun chargé client (tous sièges confondus) ne suit le client
                    fn ($q) => $q->whereDoesntHave('interactions', fn ($i) => $i->whereHas('user', fn ($u) => $u->where('role', 'charge_client'))),
                    fn ($q) => $q->orphelins($siege)
                )
                ->when($search, fn ($query) => $query->where(fn ($q) => $q
                    ->where('nom', 'like', "%{$search}%")
                    ->orWhere('prenom', 'like', "%{$search}%")
                    ->orWhereHas('vehicules.interventions', fn ($i) => $i->where('numero_ot', 'like', "%{$search}%"))))
                ->latest()
                ->get();
        }

        // Nombre de clients actuellement attribués à chaque chargé (pour les cartes)
        $nbParCharge = $chargesClients->mapWithKeys(fn ($charge) => [
            $charge->id => Client::query()->attribuesAuChargeClient($charge)->count(),
        ]);

        if ($this->estAdmin()) {
            $clients->each(function ($client) {
                $attribution = $client->derniereAttributionChargeClient;
                $client->setAttribute(
                    'charge_ids',
                    $attribution
                        ? collect([$attribution->user_id])
                        : $client->interactions->pluck('user_id')->unique()->values()
                );
                $client->unsetRelation('interactions');
                $client->unsetRelation('derniereAttributionChargeClient');
            });
            $orphelinIds = $orphelins->pluck('id');
            $clients = $clients->reject(fn ($c) => $orphelinIds->contains($c->id));
        } else {
            $clients->each(fn ($client) => $client->setAttribute('charge_ids', [auth()->id()]));
        }

        return Inertia::render('ChargeClient/ClientsIndex', [
            'clients' => $clients->values(),
            'orphelins' => $orphelins->values(),
            'chargesClients' => $chargesClients->map(fn ($charge) => [
                'id' => $charge->id,
                'name' => $charge->name,
                'nb_clients' => (int) ($nbParCharge[$charge->id] ?? 0),
                'siege' => $charge->siege,
                'est_moi' => $charge->id === auth()->id(),
                // Un chargé client n'ouvre que sa propre carte ; l'admin les ouvre toutes.
                'accessible' => $this->estAdmin() || $charge->id === auth()->id(),
            ])->values(),
            'peutVoirGroupes' => $this->estChargeClient() || $this->estAdmin(),
            // Seul l'administrateur attribue les clients non attribués à un chargé client
            'peutAttribuer' => $this->estAdmin(),
            'filters' => $request->only(['search']),
        ]);
    }

    // 2. Détail d'un client spécifique
    public function showClient(Client $client)
    {
        $client->load([
            'vehicules' => $this->vehiculesDuSiege(),
            'vehicules.interventions' => $this->dossiersDuSiege(),
            'vehicules.interventions.devis.lignes',
            'vehicules.interventions.facture.paiements',
            'portalRequests' => fn ($query) => $query->when(
            !$this->estAdmin(),
                fn ($requests) => $requests
                    ->whereNotNull('siege')
                    ->where('siege', auth()->user()->siege)
            )->with(['traitePar:id,name', 'chauffeur:id,name', 'position']),
            'portalRequests.vehicule',
        ]);

        $this->autoriserClientPortail($client);

        return Inertia::render('ChargeClient/ClientShow', [
            'client' => $client,
            'portalAccess' => [
                'identifier' => $client->portal_identifier,
                'temporaryPassword' => $client->temporaryPortalPassword(),
                'passwordChangeRequired' => $client->portal_password_change_required,
            ],
        ]);
    }

        // Page « Demandes » : dépannages, convoyages et messages du client
    public function demandes(Client $client)
    {
        $this->autoriserClientPortail($client);

        $client->load([
            'portalRequests' => fn ($query) => $query
                ->where('type', '!=', 'rendez_vous')
                ->when(
                    !$this->estAdmin(),
                    fn ($requests) => $requests
                        ->whereNotNull('siege')
                        ->where('siege', auth()->user()->siege)
                )
                ->with([
                    'vehicule:id,marque,modele,immatriculation',
                    'chauffeur:id,name',
                    'position',
                ])
                ->latest(),
        ]);

        return Inertia::render('ChargeClient/Clients/ClientDemandes', [
            'client' => $client,
        ]);
    }

    public function acceptPortalAppointment(Client $client, ClientPortalRequest $portalRequest)
    {
        $this->autoriserClientPortail($client);
        abort_unless(
            $portalRequest->client_id === $client->id
                && $portalRequest->type === 'rendez_vous',
            404
        );

        abort_unless(
            $this->estAdmin() || $portalRequest->siege === auth()->user()->siege,
            404
        );

        $updated = ClientPortalRequest::query()
            ->whereKey($portalRequest->id)
            ->where('statut', 'en_attente')
            ->update([
                'statut' => 'accepte',
                'traite_par' => auth()->id(),
                'traite_le' => now(),
                'updated_at' => now(),
            ]);

        abort_unless($updated, 409, 'Cette demande a déjà été traitée.');

        return back()->with('success', 'Le rendez-vous a été accepté et le client en sera informé.');
    }

    public function portalMessages(Request $request, Client $client)
    {
        $this->autoriserClientPortail($client);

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
            ->whereIn('id', $messages->where('sender_type', 'client')->pluck('id'))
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

    public function portalRequestPosition(Client $client, ClientPortalRequest $portalRequest)
    {
        $this->autoriserClientPortail($client);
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
            'garage_position' => $portalRequest->garage_lat !== null ? [
                'lat' => (float) $portalRequest->garage_lat,
                'lng' => (float) $portalRequest->garage_lng,
            ] : null,
            'destination_position' => $portalRequest->destination_lat !== null ? [
                'lat' => (float) $portalRequest->destination_lat,
                'lng' => (float) $portalRequest->destination_lng,
            ] : null,
            'statut' => $portalRequest->statut,
        ]);
    }

    public function sendPortalMessage(Request $request, Client $client)
    {
        $this->autoriserClientPortail($client);

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
        ]);

        $message = ClientPortalMessage::create([
            'client_id' => $client->id,
            'user_id' => auth()->id(),
            'sender_type' => 'staff',
            'message' => trim($validated['message']),
        ]);

        return response()->json([
            'message' => [
                'id' => $message->id,
                'sender_type' => $message->sender_type,
                'sender_name' => auth()->user()->name,
                'message' => $message->message,
                'created_at' => $message->created_at,
            ],
        ], 201);
    }

    public function resetPortalPassword(Client $client)
    {
        $this->autoriserClientPortail($client);

        $client->replaceTemporaryPortalPassword();

        return back()->with('success', 'Un nouveau mot de passe provisoire a été généré.');
    }

    // 3. Fiche d'un véhicule (accueil : 3 cartes + échéances)
    public function showVehicule(Vehicule $vehicule)
    {
        $this->autoriserVehicule($vehicule);

        $vehicule->load([
            'client',
            'interventions' => $this->dossiersDuSiege(),
            'interventions.devis.lignes',
            'interventions.facture.paiements',
            'interventions.mecanicien',
            'interventions.receptionniste',
            'interactions' => fn ($query) => $this->interactionsDuChargeClient()($query)->with(['user:id,name', 'photos']),
        ]);

        return Inertia::render('ChargeClient/VehiculeShow', [
            'vehicule' => $vehicule
        ]);
    }

    public function updateVehiculeEcheances(Request $request, Vehicule $vehicule)
    {
        abort_unless(in_array(auth()->user()->role, ['admin', 'charge_client', 'secretaire'], true), 403);
        $this->autoriserVehicule($vehicule);

        $validated = $request->validate([
            'expiration_assurance' => ['nullable', 'date_format:Y-m-d'],
            'expiration_sicta' => ['nullable', 'date_format:Y-m-d'],
            'kilometrage_actuel' => ['nullable', 'integer', 'min:0', 'max:99999999999'],
            'kilometrage_derniere_vidange' => ['nullable', 'integer', 'min:0'],
            'kilometrage_prochaine_vidange' => ['nullable', 'integer', 'min:0'],
        ]);

        $vehicule->update($validated);

        return back()->with('success', 'Les échéances et le kilométrage du véhicule ont été mis à jour.');
    }

    public function echeancesVehicules(Request $request)
    {
        abort_unless(in_array(auth()->user()->role, ['admin', 'charge_client', 'secretaire'], true), 403);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'vehicule' => ['nullable', 'integer', 'min:1'],
            'type' => ['nullable', 'in:expiration_assurance,expiration_sicta,vidange'],
        ]);

        $vehicules = (auth()->user()->role === 'secretaire'
            ? Vehicule::query()->where(function ($vehicules) {
                $vehicules->whereHas('interventions', fn ($interventions) => $interventions->duSiege());

                $siege = auth()->user()->siege;
                if ($siege) {
                    $vehicules->orWhereHas('client', fn ($client) => $client->where('siege', $siege));
                }
            })
            : $this->vehiculesEcheancesAccessibles())
            ->with('client:id,nom,prenom')
            ->withMax('interventions', 'kilometrage')
            ->when($filters['vehicule'] ?? null, fn ($query, $id) => $query->whereKey($id))
            ->when($filters['search'] ?? null, function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->where('immatriculation', 'like', "%{$search}%")
                        ->orWhere('marque', 'like', "%{$search}%")
                        ->orWhere('modele', 'like', "%{$search}%")
                        ->orWhereHas('client', fn ($client) => $client
                            ->where('nom', 'like', "%{$search}%")
                            ->orWhere('prenom', 'like', "%{$search}%"));
                });
            })
            ->orderBy('immatriculation')
            ->paginate(30)
            ->withQueryString();

        return Inertia::render('ChargeClient/VehiculeEcheancesIndex', [
            'vehicules' => $vehicules,
            'filtres' => [
                'search' => $filters['search'] ?? '',
                'vehicule' => $filters['vehicule'] ?? null,
                'type' => $filters['type'] ?? null,
            ],
        ]);
    }

    public function exporterEcheancesVehicules(Request $request)
    {
        abort_unless(in_array(auth()->user()->role, ['admin', 'charge_client'], true), 403);

        $filters = $request->validate([
            'statut' => ['nullable', 'in:tous,expiration_assurance,expiration_sicta,vidange'],
            'date_debut' => ['nullable', 'date_format:Y-m-d'],
            'date_fin' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_debut'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $statut = $filters['statut'] ?? 'tous';
        $dateDebut = $filters['date_debut'] ?? null;
        $dateFin = $filters['date_fin'] ?? null;

        $vehicules = $this->vehiculesEcheancesAccessibles()
            ->with('client:id,nom,prenom,telephone')
            ->withMax('interventions', 'kilometrage')
            ->when($filters['search'] ?? null, function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->where('immatriculation', 'like', "%{$search}%")
                        ->orWhere('marque', 'like', "%{$search}%")
                        ->orWhere('modele', 'like', "%{$search}%")
                        ->orWhereHas('client', fn ($client) => $client
                            ->where('nom', 'like', "%{$search}%")
                            ->orWhere('prenom', 'like', "%{$search}%")
                            ->orWhere('telephone', 'like', "%{$search}%"));
                });
            })
            ->when($statut === 'expiration_assurance', function ($query) use ($dateDebut, $dateFin) {
                $query->whereNotNull('expiration_assurance');
                if ($dateDebut) $query->whereDate('expiration_assurance', '>=', $dateDebut);
                if ($dateFin) $query->whereDate('expiration_assurance', '<=', $dateFin);
            })
            ->when($statut === 'expiration_sicta', function ($query) use ($dateDebut, $dateFin) {
                $query->whereNotNull('expiration_sicta');
                if ($dateDebut) $query->whereDate('expiration_sicta', '>=', $dateDebut);
                if ($dateFin) $query->whereDate('expiration_sicta', '<=', $dateFin);
            })
            ->when($statut === 'tous' && ($dateDebut || $dateFin), function ($query) use ($dateDebut, $dateFin) {
                $query->where(function ($query) use ($dateDebut, $dateFin) {
                    $query->where(function ($query) use ($dateDebut, $dateFin) {
                        $query->whereNotNull('expiration_assurance');
                        if ($dateDebut) $query->whereDate('expiration_assurance', '>=', $dateDebut);
                        if ($dateFin) $query->whereDate('expiration_assurance', '<=', $dateFin);
                    })->orWhere(function ($query) use ($dateDebut, $dateFin) {
                        $query->whereNotNull('expiration_sicta');
                        if ($dateDebut) $query->whereDate('expiration_sicta', '>=', $dateDebut);
                        if ($dateFin) $query->whereDate('expiration_sicta', '<=', $dateFin);
                    });
                });
            })
            ->orderBy('immatriculation')
            ->get();

        $lignes = $vehicules->flatMap(function (Vehicule $vehicule) use ($statut, $dateDebut, $dateFin) {
            $types = $statut === 'tous'
                ? ($dateDebut || $dateFin
                    ? ['expiration_assurance', 'expiration_sicta']
                    : ['expiration_assurance', 'expiration_sicta', 'vidange'])
                : [$statut];

            return collect($types)->map(function (string $type) use ($vehicule) {
                if ($type === 'vidange') {
                    $prochaine = $vehicule->kilometrage_prochaine_vidange;
                    $actuel = $vehicule->kilometrage_actuel ?? max(
                        (int) $vehicule->kilometrage,
                        (int) $vehicule->interventions_max_kilometrage,
                        (int) $vehicule->kilometrage_derniere_vidange
                    );
                    $reste = $prochaine === null ? null : (int) $prochaine - (int) $actuel;
                    $statutTexte = $prochaine === null
                        ? 'Kilométrage non renseigné'
                        : ($reste < 0
                            ? 'Vidange dépassée'
                            : ($reste <= 300 ? 'Vidange proche' : 'À jour'));

                    return [
                        'statut' => 'Vidange',
                        'immatriculation' => $vehicule->immatriculation ?: '-',
                        'vehicule' => trim("{$vehicule->marque} {$vehicule->modele}"),
                        'client' => trim("{$vehicule->client?->prenom} {$vehicule->client?->nom}"),
                        'telephone' => $vehicule->client?->telephone ?: '-',
                        'date_echeance' => '',
                        'etat' => $statutTexte,
                        'kilometrage_actuel' => $vehicule->kilometrage_actuel ?? $actuel,
                        'kilometrage_derniere' => $vehicule->kilometrage_derniere_vidange ?? '',
                        'kilometrage_prochaine' => $vehicule->kilometrage_prochaine_vidange ?? '',
                    ];
                }

                $date = $vehicule->{$type};
                $jours = $date ? (int) today()->diffInDays(\Carbon\Carbon::parse($date), false) : null;
                $etat = $jours === null
                    ? 'Date non renseignée'
                    : ($jours < 0
                        ? 'Expirée'
                        : ($jours === 0
                            ? 'Expire aujourd’hui'
                            : ($jours <= 5 ? 'Expire bientôt' : 'À jour')));

                return [
                    'statut' => $type === 'expiration_assurance' ? 'Assurance' : 'Visite technique',
                    'immatriculation' => $vehicule->immatriculation ?: '-',
                    'vehicule' => trim("{$vehicule->marque} {$vehicule->modele}"),
                    'client' => trim("{$vehicule->client?->prenom} {$vehicule->client?->nom}"),
                    'telephone' => $vehicule->client?->telephone ?: '-',
                    'date_echeance' => $date ?: '',
                    'etat' => $etat,
                    'kilometrage_actuel' => $vehicule->kilometrage_actuel ?? '',
                    'kilometrage_derniere' => $vehicule->kilometrage_derniere_vidange ?? '',
                    'kilometrage_prochaine' => $vehicule->kilometrage_prochaine_vidange ?? '',
                ];
            })->filter(function (array $ligne) use ($statut) {
                return $statut !== 'tous' || $ligne['statut'] === 'Assurance'
                    || $ligne['statut'] === 'Visite technique'
                    || $ligne['statut'] === 'Vidange';
            });
        })->values();

        $periode = $dateDebut || $dateFin
            ? (($dateDebut ?: 'Début') . ' → ' . ($dateFin ?: 'Fin'))
            : 'Toutes les dates';

        return ExportExcel::telecharger('echeances-vehicules', "Extraction du {$periode}", [[
            'titre' => 'Échéances des véhicules',
            'colonnes' => [
                'statut' => 'Statut',
                'immatriculation' => 'Immatriculation',
                'vehicule' => 'Véhicule',
                'client' => 'Client',
                'telephone' => 'Téléphone',
                'date_echeance' => 'Date d’échéance',
                'etat' => 'État',
                'kilometrage_actuel' => 'Kilométrage actuel',
                'kilometrage_derniere' => 'Dernière vidange',
                'kilometrage_prochaine' => 'Prochaine vidange',
            ],
            'lignes' => $lignes->all(),
        ]]);
    }

    public function notificationsEcheancesVehicules()
    {
        abort_unless(in_array(auth()->user()->role, ['admin', 'charge_client'], true), 403);

        $dateLimite = today()->addDays(5)->toDateString();
        $vehicules = $this->vehiculesEcheancesAccessibles()
            ->with('client:id,nom,prenom')
            ->withMax('interventions', 'kilometrage')
            ->where(function ($query) use ($dateLimite) {
                $query->whereDate('expiration_assurance', '<=', $dateLimite)
                    ->orWhereDate('expiration_sicta', '<=', $dateLimite)
                    ->orWhereNotNull('kilometrage_prochaine_vidange');
            })
            ->get([
                'id',
                'client_id',
                'immatriculation',
                'expiration_assurance',
                'expiration_sicta',
                'kilometrage',
                'kilometrage_actuel',
                'kilometrage_derniere_vidange',
                'kilometrage_prochaine_vidange',
            ]);

        $notifications = $vehicules->flatMap(function (Vehicule $vehicule) {
            $notificationsDates = collect([
                'expiration_assurance' => 'Assurance',
                'expiration_sicta' => 'Visite technique (SICTA)',
            ])->map(function (string $libelle, string $champ) use ($vehicule) {
                $date = $vehicule->getRawOriginal($champ);
                if (!$date) {
                    return null;
                }

                $dateExpiration = \Illuminate\Support\Carbon::parse($date)->startOfDay();
                $joursRestants = (int) today()->diffInDays($dateExpiration, false);
                if ($joursRestants > 5) {
                    return null;
                }

                return [
                    'id' => "{$vehicule->id}-{$champ}",
                    'vehicule_id' => $vehicule->id,
                    'immatriculation' => $vehicule->immatriculation,
                    'client' => trim(($vehicule->client?->prenom ?? '') . ' ' . ($vehicule->client?->nom ?? '')),
                    'type' => $champ,
                    'libelle' => $libelle,
                    'date' => $dateExpiration->toDateString(),
                    'jours_restants' => $joursRestants,
                ];
            })->filter();

            $kilometrageProchaineVidange = $vehicule->getRawOriginal('kilometrage_prochaine_vidange');
            if ($kilometrageProchaineVidange === null) {
                return $notificationsDates;
            }

            $kilometrageActuelEnregistre = $vehicule->getRawOriginal('kilometrage_actuel');
            $kilometrageActuel = $kilometrageActuelEnregistre !== null
                ? (int) $kilometrageActuelEnregistre
                : max(
                    (int) $vehicule->kilometrage,
                    (int) $vehicule->interventions_max_kilometrage,
                    (int) $vehicule->kilometrage_derniere_vidange
                );
            $kilometresRestants = (int) $kilometrageProchaineVidange - $kilometrageActuel;

            if ($kilometresRestants > 300) {
                return $notificationsDates;
            }

            $niveau = match (true) {
                $kilometresRestants <= 100 => 'rouge',
                $kilometresRestants <= 200 => 'orange',
                default => 'jaune',
            };

            return $notificationsDates->push([
                'id' => "{$vehicule->id}-vidange",
                'vehicule_id' => $vehicule->id,
                'immatriculation' => $vehicule->immatriculation,
                'client' => trim(($vehicule->client?->prenom ?? '') . ' ' . ($vehicule->client?->nom ?? '')),
                'type' => 'vidange',
                'libelle' => 'Vidange à prévoir',
                'kilometrage_actuel' => $kilometrageActuel,
                'kilometrage_prochaine_vidange' => (int) $kilometrageProchaineVidange,
                'kilometres_restants' => $kilometresRestants,
                'niveau' => $niveau,
            ]);
        })->sortBy(fn ($notification) => $notification['type'] === 'vidange'
            ? $notification['kilometres_restants']
            : $notification['jours_restants'])->values();

        return response()->json([
            'notifications' => $notifications,
            'count' => $notifications->count(),
        ]);
    }

    private function vehiculesEcheancesAccessibles()
    {
        return Vehicule::query()->when(
            $this->estChargeClient(),
            fn ($query) => $query->whereIn(
                'client_id',
                Client::query()->accessiblesAuChargeClient(auth()->user())->select('id')
            )
        );
    }

    // 3 bis. Page dédiée : infos du véhicule
    public function infosVehicule(Vehicule $vehicule)
    {
        $this->autoriserVehicule($vehicule);

        $vehicule->load([
            'client',
            'interventions' => fn ($query) => $this->dossiersDuSiege()($query)
                ->with(['devis.lignes', 'facture.paiements']),
        ]);

        return Inertia::render('ChargeClient/VehiculeInfos', [
            'vehicule' => $vehicule
        ]);
    }

    // 3 ter. Page dédiée : suivi des relances
    public function relancesVehicule(Vehicule $vehicule)
    {
        $this->autoriserVehicule($vehicule);

        // Chargement de client.consignes.user pour afficher les consignes admin sur la vue des relances
        $vehicule->load([
            'client.consignes.user',
            'interactions' => fn ($query) => $this->interactionsDuChargeClient()($query)->with(['user:id,name', 'photos']),
        ]);

        return Inertia::render('ChargeClient/VehiculeRelances', [
            'vehicule' => $vehicule
        ]);
    }

    // 3 quater. Page dédiée : interventions, devis et règlements
    public function interventionsVehicule(Vehicule $vehicule)
    {
        $this->autoriserVehicule($vehicule);

        $vehicule->load([
            'client',
            'interventions' => $this->dossiersDuSiege(),
            'interventions.devis.lignes',
            'interventions.facture.paiements',
        ]);

        return Inertia::render('ChargeClient/VehiculeInterventions', [
            'vehicule' => $vehicule
        ]);
    }

    // 4. Mettre à jour le statut d'une intervention
    public function updateStatut(Request $request, Intervention $intervention)
    {
        if ($this->estChargeClient()) {
            $clientId = $intervention->vehicule()->value('client_id');
            abort_unless($clientId && $this->clientAttribueAuChargeClient($clientId), 404);
        }

        abort_unless($intervention->estVisiblePar(auth()->user()), 404);

        $data = $request->validate([
            'statut' => 'required|string',
        ]);

        $updates = ['statut' => $data['statut']];

        if ($data['statut'] === 'livre' && $intervention->statut !== 'livre') {
            $updates['statut_avant_livraison'] = $intervention->statut;
        } elseif ($data['statut'] !== 'livre') {
            $updates['statut_avant_livraison'] = null;
        }

        $intervention->update($updates);

        return back()->with('success', 'Statut de l’intervention mis à jour avec succès.');
    }

    public function annulerLivraison(Request $request, Intervention $intervention)
    {
        abort_unless($this->estAdmin(), 403);

        $statutsAutorises = 'reception,en_essai,diagnostic,devis,atelier,en_cours,attente_accord,accepte,facture,termine';
        $data = $request->validate([
            'statut' => $intervention->statut_avant_livraison === null
                ? "required|in:{$statutsAutorises}"
                : "nullable|in:{$statutsAutorises}",
        ]);

        DB::transaction(function () use ($intervention, $data) {
            $intervention = Intervention::query()->lockForUpdate()->findOrFail($intervention->id);
            abort_unless($intervention->statut === 'livre', 422);

            $statutRetour = $intervention->statut_avant_livraison ?? ($data['statut'] ?? null);
            abort_if($statutRetour === null, 422);

            $intervention->update([
                'statut' => $statutRetour,
                'statut_avant_livraison' => null,
            ]);
        });

        return back()->with('success', 'La livraison a été annulée et le statut de l’intervention a été rétabli.');
    }

    // 5. Enregistre une interaction au sujet d'un véhicule
    public function storeInteraction(Request $request, Vehicule $vehicule)
    {
        $this->autoriserVehicule($vehicule);

        $data = $request->validate([
            'type'                => 'required|in:appel,whatsapp,sms,email,visite,autre',
            'objet'               => 'required|string|max:255',
            'notes'               => 'nullable|string|max:2000',
            'accord_convenu'      => 'nullable|string|max:2000',
            'date_relance_prevue' => 'nullable|date|after_or_equal:today',
            'photos'              => 'nullable|array|max:6',
            'photos.*'            => 'image|mimes:jpg,jpeg,png,webp|max:5120',
        ], [
            'photos.max'      => '6 photos maximum par interaction.',
            'photos.*.image'  => 'Seules les photos sont acceptées (JPG, PNG, WEBP).',
            'photos.*.mimes'  => 'Seules les photos sont acceptées (JPG, PNG, WEBP).',
            'photos.*.max'    => 'Chaque photo ne doit pas dépasser 5 Mo.',
            'photos.*.uploaded' => "Une photo n'a pas pu être téléversée (taille maximale du serveur dépassée ?).",
        ]);

        $interaction = InteractionClient::create(collect($data)->except('photos')->all() + [
            'client_id'   => $vehicule->client_id,
            'vehicule_id' => $vehicule->id,
            'user_id'     => auth()->id(),
        ]);

        foreach ($request->file('photos', []) as $photo) {
            $interaction->photos()->create([
                'path'   => $photo->store('interactions/'.$interaction->id, 'local'),
                'nom'    => mb_substr($photo->getClientOriginalName(), 0, 255),
                'mime'   => $photo->getMimeType(),
                'taille' => $photo->getSize(),
            ]);
        }

        return back()->with('success', 'Interaction enregistrée.');
    }

    // 6. Affiche une photo jointe à une interaction (admin, auteur, ou personne ayant accès au véhicule)
    public function interactionPhoto(InteractionClientPhoto $photo)
    {
        $interaction = $photo->interaction;

        if (! $this->estAdmin() && $interaction->user_id !== auth()->id()) {
            abort_unless($interaction->vehicule, 404);
            $this->autoriserVehicule($interaction->vehicule);
        }

        abort_unless(Storage::disk('local')->exists($photo->path), 404);

        return Storage::disk('local')->response($photo->path, $photo->nom, [
            'Content-Type'  => $photo->mime ?: 'image/jpeg',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
