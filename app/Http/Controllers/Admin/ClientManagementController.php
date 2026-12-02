<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Intervention;
use App\Models\Vehicule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class ClientManagementController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $statut = $request->query('statut', 'tous');

        $clients = Client::query()
            ->with(['vehicules' => fn ($q) => $q->latest(), 'portalRequests' => fn ($q) => $q->latest()->limit(5)])
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('nom', 'like', "%{$search}%")
                        ->orWhere('prenom', 'like', "%{$search}%")
                        ->orWhere('telephone', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('portal_identifier', 'like', "%{$search}%");
                });
            })
            ->when($statut !== 'tous', function ($query) use ($statut) {
                if ($statut === 'actifs') {
                    $query->where(function ($q) {
                        $q->where('status', '!=', 'banni')->orWhereNull('status');
                    })->whereNull('banned_at');
                }

                if ($statut === 'bannis') {
                    $query->where(function ($q) {
                        $q->where('status', 'banni')->orWhereNotNull('banned_at');
                    });
                }
            })
            ->orderByDesc('created_at')
            ->get();

        return Inertia::render('Admin/Clients/Index', [
            'clients' => $clients,
            'filters' => [
                'search' => $search,
                'statut' => $statut,
            ],
            'stats' => [
                'total' => Client::count(),
                'actifs' => Client::where(function ($q) {
                    $q->where('status', '!=', 'banni')->orWhereNull('status');
                })->whereNull('banned_at')->count(),
                'bannis' => Client::where(function ($q) {
                    $q->where('status', 'banni')->orWhereNotNull('banned_at');
                })->count(),
            ],
        ]);
    }

    public function show(Client $client)
    {
        $client->load([
            'vehicules.interventions' => fn ($query) => $query->latest('date_reception'),
            'vehicules.interventions.devis',
            'vehicules.interventions.facture',
            'portalRequests' => fn ($query) => $query->latest()->take(20),
            'consignes' => fn ($query) => $query->latest()->take(20),
        ]);

        return Inertia::render('Admin/Clients/Show', [
            'client' => $client,
        ]);
    }

    public function toggleStatus(Client $client)
    {
        if ($client->isBanni()) {
            $client->reactiver();
            $message = 'Compte client réactivé.';
        } else {
            $client->bannir();
            $message = 'Compte client banni.';
        }

        return back()->with('success', $message);
    }

    public function destroy(Client $client)
    {
        $this->supprimerClient($client);

        return back()->with('success', 'Compte client supprimé.');
    }

    public function destroySelection(Request $request)
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct', 'exists:clients,id'],
        ]);

        DB::transaction(function () use ($validated) {
            Client::whereIn('id', $validated['ids'])->get()->each(
                fn (Client $client) => $this->supprimerClient($client)
            );
        });

        $count = count($validated['ids']);

        return back()->with(
            'success',
            $count === 1
                ? 'Compte client supprimé.'
                : "{$count} comptes clients supprimés."
        );
    }

    private function supprimerClient(Client $client): void
    {
        // Élément par élément (dossiers, devis, factures, paiements, véhicules, client) : la base ne supprime
        // plus rien en cascade sans trace, et le super admin peut tout restaurer d'un coup.
        DB::transaction(function () use ($client) {
            Vehicule::where('client_id', $client->id)->get()->each(function (Vehicule $vehicule) {
                Intervention::where('vehicule_id', $vehicule->id)->get()->each->supprimerAvecDependances();
                $vehicule->delete();
            });
            $client->delete();
        });
    }
}
