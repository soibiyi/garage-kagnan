<?php

namespace App\Http\Controllers;

use App\Models\InteractionClient;
use App\Models\Vehicule;
use App\Notifications\AdminInstructionReceived;
use App\Notifications\ClientsAttribues;
use App\Notifications\PasswordRecoveryVerified;
use Illuminate\Http\Request;

/**
 * Bulle de notifications du chargé client : consignes de l'administrateur
 * et clients qui viennent de lui être attribués.
 */
class ChargeClientInstructionNotificationController extends Controller
{
    public const TYPES = [AdminInstructionReceived::class, ClientsAttribues::class, PasswordRecoveryVerified::class];

    public function index(Request $request)
    {
        abort_unless($request->user()->role === 'charge_client' || ($request->user() instanceof \App\Models\User && $request->user()->estSuperAdmin()), 403);

        $dateExpiration = now()->subHours(72);

        $request->user()
            ->notifications()
            ->whereIn('type', self::TYPES)
            ->whereNotNull('read_at')
            ->where('read_at', '<=', $dateExpiration)
            ->delete();

        $notifications = $request->user()
            ->notifications()
            ->whereIn('type', self::TYPES)
            ->where(fn ($query) => $query
                ->whereNull('read_at')
                ->orWhere('read_at', '>', $dateExpiration))
            ->latest()
            ->limit(50)
            ->get()
            ->map(fn ($notification) => [
                'id' => $notification->id,
                'data' => $notification->data,
                'url' => $this->urlSuivi($request->user()->id, $notification->data),
                'created_at' => $notification->created_at,
                'read_at' => $notification->read_at,
            ]);

        $unreadCount = $request->user()
            ->unreadNotifications()
            ->whereIn('type', self::TYPES)
            ->count();

        return response()->json([
            'notifications' => $notifications,
            'unread_count' => $unreadCount,
        ]);
    }

    /**
     * Page « Suivi des relances / interactions » du véhicule concerné : le dernier véhicule
     * sur lequel ce chargé client a interagi avec le client, sinon le premier véhicule du client.
     */
    private function urlSuivi(int $userId, array $data): ?string
    {
        if (($data['kind'] ?? null) === 'password_recovery' && ! empty($data['client_id'])) {
            return route('charge_client.clients.show', $data['client_id']);
        }

        // Attribution : fiche du client s'il est seul, sinon la liste des clients du chargé
        if (($data['kind'] ?? null) === 'attribution') {
            return ($data['nb'] ?? 0) === 1 && ! empty($data['client_id'])
                ? route('charge_client.clients.show', $data['client_id'])
                : route('charge_client.clients.index');
        }

        $clientId = $data['client_id'] ?? null;
        if (! $clientId) {
            return null;
        }

        $vehiculeId = InteractionClient::query()
            ->where('client_id', $clientId)
            ->where('user_id', $userId)
            ->whereNotNull('vehicule_id')
            ->latest()
            ->value('vehicule_id')
            ?? Vehicule::query()->where('client_id', $clientId)->orderBy('id')->value('id');

        return $vehiculeId
            ? route('charge_client.vehicules.relances', $vehiculeId)
            : route('charge_client.clients.show', $clientId);
    }

    public function markRead(Request $request, string $notification)
    {
        abort_unless($request->user()->role === 'charge_client' || ($request->user() instanceof \App\Models\User && $request->user()->estSuperAdmin()), 403);

        $record = $request->user()
            ->notifications()
            ->whereIn('type', self::TYPES)
            ->whereKey($notification)
            ->firstOrFail();
        if ($record->read_at === null) {
            $record->markAsRead();
        }

        return response()->noContent();
    }
}
