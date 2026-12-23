<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\InteractionClient;
use App\Models\User;
use App\Notifications\ClientsAttribues;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Attribution et réattribution manuelles des clients par l'administrateur. */
class ClientAttributionController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'charge_id' => ['required', Rule::exists('users', 'id')->where('role', 'charge_client')],
            'client_ids' => ['required', 'array', 'min:1', 'max:200'],
            'client_ids.*' => ['integer', 'distinct', Rule::exists('clients', 'id')],
        ], [
            'charge_id.required' => 'Choisissez un chargé client.',
            'charge_id.exists' => 'Choisissez un chargé client valide.',
            'client_ids.required' => 'Sélectionnez au moins un client.',
        ]);

        $charge = User::findOrFail($data['charge_id']);
        [$aAttribuer, $aReattribuer] = DB::transaction(function () use ($data, $charge, $request) {
            $clients = Client::query()
                ->whereIn('id', $data['client_ids'])
                ->with([
                    'derniereAttributionChargeClient',
                    'interactions' => fn ($query) => $query
                        ->whereHas('user', fn ($user) => $user->where('role', 'charge_client'))
                        ->select('id', 'client_id', 'user_id', 'type'),
                ])
                ->lockForUpdate()
                ->get(['id', 'nom', 'prenom']);

            $aAttribuer = collect();
            $aReattribuer = collect();

            foreach ($clients as $client) {
                $derniereAttribution = $client->derniereAttributionChargeClient;
                $chargesActuels = $derniereAttribution
                    ? collect([$derniereAttribution->user_id])
                    : $client->interactions->pluck('user_id')->unique();

                if (
                    ($derniereAttribution && (int) $derniereAttribution->user_id === (int) $charge->id)
                    || (! $derniereAttribution && $chargesActuels->count() === 1 && (int) $chargesActuels->first() === (int) $charge->id)
                ) {
                    continue;
                }

                $reattribuer = $chargesActuels->isNotEmpty();
                InteractionClient::create([
                    'client_id' => $client->id,
                    'user_id' => $charge->id,
                    'type' => InteractionClient::TYPE_ATTRIBUTION,
                    'objet' => ($reattribuer ? 'Client réattribué par ' : 'Client attribué par ')
                        . $request->user()->name,
                ]);

                ($reattribuer ? $aReattribuer : $aAttribuer)->push($client);
            }

            return [$aAttribuer, $aReattribuer];
        });

        $clientsModifies = $aAttribuer->concat($aReattribuer)->values();
        if ($clientsModifies->isNotEmpty()) {
            $charge->notify(new ClientsAttribues(
                $clientsModifies->map(fn (Client $c) => [
                    'id' => $c->id,
                    'nom' => trim(($c->prenom ?? '') . ' ' . ($c->nom ?? '')) ?: 'Client',
                ])->values()->all(),
                $request->user()->name,
            ));
        }

        $nbAttribues = $aAttribuer->count();
        $nbReattribues = $aReattribuer->count();
        $nb = $nbAttribues + $nbReattribues;
        $ignores = count($data['client_ids']) - $nb;

        $segments = collect([
            $nbAttribues > 0
                ? sprintf('%d client%s attribué%s', $nbAttribues, $nbAttribues > 1 ? 's' : '', $nbAttribues > 1 ? 's' : '')
                : null,
            $nbReattribues > 0
                ? sprintf('%d client%s réattribué%s', $nbReattribues, $nbReattribues > 1 ? 's' : '', $nbReattribues > 1 ? 's' : '')
                : null,
        ])->filter();

        if ($nb === 0) {
            return back()->with('error', 'Aucun changement : les clients sont déjà attribués à ' . $charge->name . '.');
        }

        $message = $segments->join(' et ') . ' à ' . $charge->name . '.';
        if ($ignores > 0) {
            $message .= sprintf(' %d déjà attribué%s à ce chargé ignoré%s.', $ignores, $ignores > 1 ? 's' : '', $ignores > 1 ? 's' : '');
        }

        return back()->with('success', $message);
    }
}
