<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ClientPasswordRecoveryRequest;
use App\Models\User;
use App\Notifications\PasswordRecoveryVerified;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PasswordRecoveryController extends Controller
{
    public function index()
    {
        $demandes = ClientPasswordRecoveryRequest::query()
            ->with(['client:id,nom,prenom,telephone,siege,portal_identifier', 'verifier:id,name'])
            ->latest()
            ->get()
            ->map(fn (ClientPasswordRecoveryRequest $demande) => [
                'id' => $demande->id,
                'prenom' => $demande->prenom,
                'nom' => $demande->nom,
                'telephone' => $demande->telephone,
                'email' => $demande->email,
                'siege' => $demande->siege,
                'identifiant_client' => $demande->identifiant_client,
                'marque' => $demande->marque,
                'modele' => $demande->modele,
                'immatriculation' => $demande->immatriculation,
                'status' => $demande->status,
                'rejection_reason' => $demande->rejection_reason,
                'created_at' => $demande->created_at,
                'verified_at' => $demande->verified_at,
                'verifier' => $demande->verifier?->name,
                'client' => $demande->client ? [
                    'id' => $demande->client->id,
                    'nom' => $demande->client->nom,
                    'prenom' => $demande->client->prenom,
                    'telephone' => $demande->client->telephone,
                    'siege' => $demande->client->siege,
                    'portal_identifier' => $demande->client->portal_identifier,
                ] : null,
                'suggestions' => $this->suggestions($demande),
            ]);

        return Inertia::render('SuperAdmin/RecuperationsMotDePasse', [
            'demandes' => $demandes,
        ]);
    }

    public function verifier(Request $request, ClientPasswordRecoveryRequest $demande)
    {
        $validated = $request->validate([
            'client_id' => ['required', 'integer', 'exists:clients,id'],
        ]);

        abort_unless($demande->status === 'en_attente', 409, 'Cette demande a déjà été traitée.');

        $client = Client::query()
            ->with('derniereAttributionChargeClient')
            ->findOrFail($validated['client_id']);

        $demande->forceFill([
            'client_id' => $client->id,
            'status' => 'verifie',
            'verified_by' => $request->user()->id,
            'verified_at' => now(),
            'rejection_reason' => null,
        ])->save();

        $chargeId = $client->derniereAttributionChargeClient?->user_id;
        $destinataires = $chargeId
            ? User::query()->whereKey($chargeId)->where('role', 'charge_client')->get()
            : User::query()->where('role', 'charge_client')->where('siege', $client->siege)->get();

        $nomClient = trim($client->prenom.' '.$client->nom) ?: 'Client';
        foreach ($destinataires as $destinataire) {
            $destinataire->notify(new PasswordRecoveryVerified($demande->id, $client->id, $nomClient));
        }

        return back()->with('success', 'Demande vérifiée. Le chargé client concerné a été informé.');
    }

    public function rejeter(Request $request, ClientPasswordRecoveryRequest $demande)
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        abort_unless($demande->status === 'en_attente', 409, 'Cette demande a déjà été traitée.');

        $demande->forceFill([
            'status' => 'rejete',
            'verified_by' => $request->user()->id,
            'verified_at' => now(),
            'rejection_reason' => $validated['reason'] ?? null,
        ])->save();

        return back()->with('success', 'La demande a été rejetée.');
    }

    private function suggestions(ClientPasswordRecoveryRequest $demande)
    {
        return Client::query()
            ->where(fn ($query) => $query
                ->where('telephone', $demande->telephone)
                ->orWhere(fn ($query) => $query
                    ->where('nom', 'like', $demande->nom)
                    ->where('prenom', 'like', $demande->prenom))
                ->orWhereHas('vehicules', fn ($query) => $query
                    ->where('immatriculation', 'like', $demande->immatriculation)))
            ->with(['vehicules:id,client_id,marque,modele,immatriculation'])
            ->limit(10)
            ->get()
            ->map(fn (Client $client) => [
                'id' => $client->id,
                'nom' => $client->nom,
                'prenom' => $client->prenom,
                'telephone' => $client->telephone,
                'siege' => $client->siege,
                'portal_identifier' => $client->portal_identifier,
                'vehicules' => $client->vehicules->map(fn ($vehicule) => [
                    'marque' => $vehicule->marque,
                    'modele' => $vehicule->modele,
                    'immatriculation' => $vehicule->immatriculation,
                ]),
            ]);
    }
}
