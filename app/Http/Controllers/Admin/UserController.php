<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Vehicule;
use App\Models\Client;
use App\Models\InteractionClient;
use App\Models\Consigne;
use App\Models\ClientPortalRequest;
use App\Models\DemandeSuppression;
use App\Notifications\AdminInstructionReceived;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use App\Models\Paiement;
use App\Models\Facture;
use App\Models\Intervention;
use Carbon\Carbon;

class UserController extends Controller
{
    private const SESSION_SIEGE = 'admin_siege';

    /**
     * Siège actif de l'administrateur : celui choisi dans le menu déroulant, conservé en session
     * jusqu'à ce qu'il en choisisse un autre. Par défaut : le premier siège de config/sieges.php.
     */
    private function siegeActif(): string
    {
        $codes = array_keys(config('sieges'));
        $siege = session(self::SESSION_SIEGE);

        return in_array($siege, $codes, true) ? $siege : $codes[0];
    }

    /** Enregistre le siège choisi dans le menu déroulant puis revient sur la page courante. */
    public function changerSiege(Request $request)
    {
        $request->validate([
            'siege' => ['required', Rule::in(array_keys(config('sieges')))],
        ]);

        session([self::SESSION_SIEGE => $request->siege]);

        return back();
    }

    /** Un collaborateur n'est accessible que depuis le siège auquel il est rattaché (l'admin est commun). */
    private function verifierAccesCollaborateur(User $user): void
    {
        // Le super administrateur n'existe pas pour un admin : 404, et non 403 qui révélerait le compte
        if ($user->estSuperAdmin() && ! auth()->user()->estSuperAdmin()) {
            abort(404);
        }

        if ($user->role !== 'admin' && $user->siege !== $this->siegeActif()) {
            abort(404);
        }
    }

    private function estRoleAdmin(?string $role): bool
    {
        return in_array($role, ['admin', 'superadmin'], true);
    }

    /**
     * Seul le super administrateur gère les comptes administrateurs (création, modification, suppression,
     * attribution du rôle admin / superadmin). Un admin garde la main sur son propre compte, sans changer de rôle.
     */
    private function verifierDroitsComptesAdmin(?User $cible, ?string $roleDemande): void
    {
        $moi = auth()->user();
        if ($moi->estSuperAdmin()) {
            return;
        }

        $toucheUnAutreAdmin = $cible && $cible->role === 'admin' && $cible->id !== $moi->id;
        $changeSonPropreRole = $cible && $cible->id === $moi->id && $roleDemande !== null && $roleDemande !== 'admin';

        abort_if(
            $toucheUnAutreAdmin || $changeSonPropreRole || ($this->estRoleAdmin($roleDemande) && $cible?->role !== 'admin'),
            403,
            'Seul le super administrateur peut gérer les comptes administrateurs.'
        );
    }

    /** Empêche de retirer le dernier super administrateur. */
    private function estDernierSuperAdmin(User $user): bool
    {
        return $user->estSuperAdmin()
            && User::where('role', 'admin')->where('is_superadmin', true)->count() <= 1;
    }

    /** Paiements, éventuellement limités aux factures des dossiers d'un siège. */
    private function paiementsQuery(?string $siege)
    {
        $query = Paiement::query();

        if ($siege) {
            $query->whereIn(
                'facture_id',
                Facture::whereIn('intervention_id', Intervention::where('siege', $siege)->select('id'))->select('id')
            );
        }

        return $query;
    }

    // Affiche la liste des utilisateurs via Inertia
    public function index()
    {
        // Le super administrateur a ce tableau de bord intégré à son propre accueil
        if (auth()->user()->estSuperAdmin()) {
            session()->reflash(); // garde les messages « Collaborateur créé… » après la double redirection

            return redirect()->route('superadmin.espace-admin');
        }

        return Inertia::render('Admin/Users/Index', $this->donneesTableauDeBord());
    }

    /**
     * Données du tableau de bord administrateur (CA mensuel, voitures, clients, employés du siège actif).
     * Partagées avec l'accueil du super administrateur (SuperAdmin\AccueilController).
     */
    public function donneesTableauDeBord(): array
    {
        $siege = $this->siegeActif();

        $users = User::where(fn ($q) => $q->where('siege', $siege)->orWhere('role', 'admin'))
            ->visiblesPar(auth()->user())
            ->latest()
            ->get();

        $totauxParMois = $this->paiementsQuery($siege)->where('date_paiement', '>=', now()->startOfMonth()->subMonths(11))
            ->get(['montant', 'date_paiement'])
            ->groupBy(fn ($p) => Carbon::parse($p->date_paiement)->format('Y-m'))
            ->map(fn ($groupe) => (float) $groupe->sum('montant'));

        $chiffreAffairesMensuel = collect(range(0, 11))->map(function ($i) use ($totauxParMois) {
            $date = now()->startOfMonth()->subMonths($i);
            $cle = $date->format('Y-m');

            return [
                'cle' => $cle,
                'label' => ucfirst($date->locale('fr')->translatedFormat('F Y')),
                'total' => $totauxParMois[$cle] ?? 0,
            ];
        })->values();

        $stats = [
            'chiffre_affaires_mensuel' => $chiffreAffairesMensuel,
            'nombre_voitures' => Vehicule::when($siege, fn ($q) => $q->whereHas('interventions', fn ($i) => $i->where('siege', $siege)))->count(),
            'nombre_clients' => Client::when($siege, fn ($q) => $q->whereHas('vehicules.interventions', fn ($i) => $i->where('siege', $siege)))->count(),
        ];

        return [
            'users' => $users,
            'stats' => $stats,
            'siegeFiltre' => $siege,
            'aTraiter' => $this->elementsATraiter(),
        ];
    }

    /**
     * Cartes « À traiter » du tableau de bord : clients sans chargé client
     * et demandes de suppression ou de modification en attente de décision.
     */
    private function elementsATraiter(): array
    {
        $orphelins = Client::query()
            ->whereDoesntHave('interactions', fn ($i) => $i->whereHas('user', fn ($u) => $u->where('role', 'charge_client')));

        $demandes = DemandeSuppression::enAttente()
            ->with(['demandeur:id,name,role', 'devisComplementaire:id,intervention_id']);

        return [
            'orphelins' => [
                'total' => (clone $orphelins)->count(),
                'liste' => $orphelins->latest()->limit(5)->get(['id', 'nom', 'prenom', 'telephone', 'siege', 'portal_registered', 'created_at']),
            ],
            'charges' => User::where('role', 'charge_client')->orderBy('name')->get(['id', 'name', 'siege']),
            'suppressions' => [
                'total' => (clone $demandes)->count(),
                'liste' => $demandes->oldest('id')->limit(5)->get()
                    ->map(fn (DemandeSuppression $d) => DemandeSuppressionController::presenter($d)),
            ],
        ];
    }

    // Affiche le formulaire de création
    public function create()
    {
        return Inertia::render('Admin/Users/Create', [
            'siegeActif' => $this->siegeActif(),
        ]);
    }

    // Enregistre le nouvel utilisateur
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'telephone' => 'nullable|string|max:191',
            'email' => 'required|string|email|max:191|unique:users',
            'password' => 'required|string|min:6',
            'role' => 'required|string|in:superadmin,admin,receptionniste,mecanicien,administratif,charge_client,magasinier,depanneur,depaneur,chauffeur,secretaire',
        ], [
            'email.unique' => 'Cette adresse e-mail ne peut pas être utilisée.',
        ]);

        $this->verifierDroitsComptesAdmin(null, $request->role);

        $user = User::create([
            'name' => $request->name,
            'telephone' => $request->telephone,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'role' => $this->estRoleAdmin($request->role) ? 'admin' : $request->role,
            'siege' => $this->estRoleAdmin($request->role) ? null : $this->siegeActif(),
        ]);
        $user->forceFill(['is_superadmin' => $request->role === 'superadmin'])->save();

        return redirect()->route('admin.users.index')->with('success', 'Utilisateur créé avec succès !');
    }

    // Affiche le formulaire de modification d'un collaborateur
    public function edit(User $user)
    {
        $this->verifierAccesCollaborateur($user);
        $this->verifierDroitsComptesAdmin($user, null);

        return Inertia::render('Admin/Users/Edit', [
            'user' => [...$user->toArray(), 'role' => $user->role_affichage],
        ]);
    }

    // Met à jour les informations du collaborateur
    public function update(Request $request, User $user)
    {
        $this->verifierAccesCollaborateur($user);

        $request->validate([
            'name' => 'required|string|max:255',
            'telephone' => 'nullable|string|max:191',
            'email' => ['required', 'string', 'email', 'max:191', Rule::unique('users')->ignore($user->id)],
            'role' => 'required|string|in:superadmin,admin,receptionniste,mecanicien,administratif,charge_client,magasinier,depanneur,depaneur,chauffeur,secretaire',
            'password' => 'nullable|string|min:6',
            'siege' => [Rule::requiredIf(! $this->estRoleAdmin($request->role)), 'nullable', Rule::in(array_keys(config('sieges')))],
        ], [
            'siege.required' => 'Veuillez attribuer un siège à ce collaborateur.',
            'email.unique' => 'Cette adresse e-mail ne peut pas être utilisée.',
        ]);

        $roleActuel = $user->role_affichage;
        $this->verifierDroitsComptesAdmin($user, $request->role === $roleActuel ? null : $request->role);

        if ($request->role !== 'superadmin' && $this->estDernierSuperAdmin($user)) {
            return back()->with('error', 'Il doit toujours rester au moins un super administrateur.');
        }

        if (
            in_array($user->role, ['chauffeur', 'depanneur', 'depaneur'], true)
            && !in_array($request->role, ['chauffeur', 'depanneur', 'depaneur'], true)
            && ClientPortalRequest::where('chauffeur_id', $user->id)
                ->whereIn('statut', ['accepte', 'en_cours', 'en_route_recuperation', 'vehicule_recupere', 'en_route_garage'])
                ->exists()
        ) {
            return back()->with('error', 'Ce chauffeur / dépanneur ne peut pas changer de rôle tant qu’une mission est en cours.');
        }

        $user->update([
            'name' => $request->name,
            'telephone' => $request->telephone,
            'email' => $request->email,
            'role' => $this->estRoleAdmin($request->role) ? 'admin' : $request->role,
            'siege' => $this->estRoleAdmin($request->role) ? null : $request->siege,
            'password' => $request->filled('password') ? Hash::make($request->password) : $user->password,
        ]);
        $user->forceFill(['is_superadmin' => $request->role === 'superadmin'])->save();

        return redirect()->route('admin.users.index')->with('success', 'Collaborateur mis à jour avec succès.');
    }

    // Supprimer un utilisateur
    public function destroy(User $user)
    {
        $this->verifierAccesCollaborateur($user);

        if ($user->id === auth()->id()) {
            return back()->with('error', 'Vous ne pouvez pas supprimer votre propre compte administrateur.');
        }

        $this->verifierDroitsComptesAdmin($user, null);

        if ($this->estDernierSuperAdmin($user)) {
            return back()->with('error', 'Il doit toujours rester au moins un super administrateur.');
        }

        if (
            in_array($user->role, ['chauffeur', 'depanneur', 'depaneur'], true)
            && ClientPortalRequest::where('chauffeur_id', $user->id)
                ->whereIn('statut', ['accepte', 'en_cours', 'en_route_recuperation', 'vehicule_recupere', 'en_route_garage'])
                ->exists()
        ) {
            return back()->with('error', 'Ce chauffeur / dépanneur ne peut pas être supprimé tant qu’une mission est en cours.');
        }

        $user->delete();

        return redirect()->route('admin.users.index')->with('success', 'Collaborateur supprimé avec succès.');
    }

    /**
     * Affiche le suivi des interactions regroupées par Chargé Client et par Client
     */
    public function interactionIndex()
    {
        $siege = $this->siegeActif();

        // Chargement de client.consignes.user pour récupérer les consignes associées au client
        $interactions = InteractionClient::with(['user', 'client.consignes.user', 'vehicule', 'photos'])
            ->whereHas('user', fn ($q) => $q->where('siege', $siege))
            ->latest()
            ->get();

        $chargesClients = $interactions->groupBy('user_id')->map(function ($userInteractions) {
            $user = $userInteractions->first()->user;

            $clientsGroups = $userInteractions->groupBy(function ($interaction) {
                return $interaction->client_id ?? 'sans_client';
            })->map(function ($group) {
                $premierClient = $group->first()->client;
                return [
                    'client' => $premierClient ? [
                        'id' => $premierClient->id,
                        'nom' => $premierClient->nom_complet ?? $premierClient->nom ?? 'Client non spécifié',
                        'telephone' => $premierClient->telephone ?? null,
                        'email' => $premierClient->email ?? null,
                        'consignes' => $premierClient->consignes ?? [],
                    ] : [
                        'id' => null,
                        'nom' => 'Client non spécifié',
                        'consignes' => [],
                    ],
                    'interactions' => $group->values(),
                ];
            })->values();

            return [
                'id' => $user->id ?? null,
                'name' => $user->name ?? 'Chargé client non spécifié',
                'email' => $user->email ?? '',
                'clients_groups' => $clientsGroups,
                'total_interactions' => $userInteractions->count(),
            ];
        })->values();

        return Inertia::render('Admin/Users/InteractionIndex', [
            'chargesClients' => $chargesClients,
            'siegeFiltre' => $siege,
        ]);
    }

    /**
     * Enregistrer une consigne de la direction pour un client
     */
    public function storeConsigne(Request $request, Client $client)
    {
        $request->validate([
            'consigne' => 'required|string|max:2000',
        ]);

        $consigne = Consigne::create([
            'client_id' => $client->id,
            'user_id' => auth()->id(),
            'consigne' => $request->consigne,
        ]);

        $destinataires = User::query()
            ->where('role', 'charge_client')
            // Le siège du client fait foi : le siège sélectionné dans le menu admin
            // peut différer et ne doit pas empêcher la notification.
            ->where('siege', $client->siege ?: $this->siegeActif())
            ->whereIn('id', InteractionClient::query()
                ->where('client_id', $client->id)
                ->select('user_id'))
            ->get();

        $nomClient = trim(($client->prenom ?? '') . ' ' . ($client->nom ?? ''));
        foreach ($destinataires as $destinataire) {
            $destinataire->notify(new AdminInstructionReceived(
                $consigne->id,
                $client->id,
                $nomClient ?: 'Client',
                $consigne->consigne,
            ));
        }

        return back()->with('success', 'Consigne enregistrée avec succès.');
    }

   /**
 * Afficher tous les véhicules avec leur propriétaire, leur chargé client rattaché
 * et leur dernier statut
 */
public function vehiculesStatus()
{
    $siege = $this->siegeActif();

    $vehicules = Vehicule::with([
        'client',
        // Chargé client du siège actif : auteur de la première interaction d'un chargé de CE siège
        'client.interactions' => fn ($i) => $i
            ->select('id', 'client_id', 'user_id')
            ->whereHas('user', fn ($u) => $u
                ->where('role', 'charge_client')
                ->where('siege', $siege))
            ->with('user:id,name')
            ->oldest('id'),
        'interventions' => function ($q) use ($siege) {
            $q->when($siege, fn ($i) => $i->where('siege', $siege))->latest();
        },
        'interventions.devis.lignes',
        'interventions.facture.paiements',
    ])
        ->when($siege, fn ($q) => $q->whereHas('interventions', fn ($i) => $i->where('siege', $siege)))
        ->latest()
        ->get();

    return Inertia::render('Admin/Status', [
        'vehicules' => $vehicules,
        'siegeFiltre' => $siege,
    ]);
}
    /**
     * Historique du chiffre d'affaires par année
     */
    public function chiffreAffaires()
    {
        $user = auth()->user();

        if ($user->role === 'administratif') {
            $siege = $user->siege;
        } else {
            $siege = $this->siegeActif();
        }

        $paiements = $this->paiementsQuery($siege)->get(['montant', 'date_paiement']);

        $annees = $paiements
            ->groupBy(fn ($p) => Carbon::parse($p->date_paiement)->year)
            ->map(function ($groupe, $annee) {
                $parMois = $groupe->groupBy(fn ($p) => Carbon::parse($p->date_paiement)->month);

                return [
                    'annee' => (int) $annee,
                    'total' => (float) $groupe->sum('montant'),
                    'nombre_paiements' => $groupe->count(),
                    'mois' => collect(range(1, 12))->map(fn ($m) => [
                        'numero' => $m,
                        'label' => ucfirst(Carbon::create(2000, $m, 1)->locale('fr')->translatedFormat('F')),
                        'total' => (float) ($parMois->get($m)?->sum('montant') ?? 0),
                    ])->values(),
                ];
            })
            ->sortByDesc('annee')
            ->values();

        return Inertia::render('Admin/ChiffreAffaires', [
            'annees' => $annees,
            'siegeFiltre' => $siege,
        ]);
    }
}