<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class Client extends Authenticatable
{
    use HasFactory;
    use \App\Models\Concerns\Audite;

    /** Seule la suppression est tracée (les connexions au portail modifient souvent la fiche). */
    public function evenementsAudites(): array
    {
        return ['supprime'];
    }

    protected $fillable = [
        'nom', 'prenom', 'telephone', 'nombre_voitures', 'email', 'adresse', 'type_client', 'siege'
    ];

    protected $hidden = [
        'portal_identifier',
        'portal_password',
        'portal_temp_password',
        'portal_password_change_required',
    ];

    protected function casts(): array
    {
        return [
            'portal_password_change_required' => 'boolean',
            'portal_registered' => 'boolean',
            'banned_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::created(function (Client $client): void {
            if (!$client->portal_identifier) {
                if ($client->portal_password) {
                    $client->forceFill([
                        'portal_identifier' => $client->newPortalIdentifier(),
                    ])->saveQuietly();
                } else {
                    $client->generatePortalCredentials();
                }
            }
        });
    }

    public function getAuthPasswordName(): string
    {
        return 'portal_password';
    }

    public function temporaryPortalPassword(): ?string
    {
        return $this->portal_temp_password
            ? Crypt::decryptString($this->portal_temp_password)
            : null;
    }

    public function generatePortalCredentials(): void
    {
        $temporaryPassword = Str::random(16);
        $identifier = $this->newPortalIdentifier();

        $this->forceFill([
            'portal_identifier' => $identifier,
            'portal_password' => Hash::make($temporaryPassword),
            'portal_temp_password' => Crypt::encryptString($temporaryPassword),
            'portal_password_change_required' => true,
        ])->saveQuietly();
    }

    public function replaceTemporaryPortalPassword(): void
    {
        $temporaryPassword = Str::random(16);

        $this->forceFill([
            'portal_password' => Hash::make($temporaryPassword),
            'portal_temp_password' => Crypt::encryptString($temporaryPassword),
            'portal_password_change_required' => true,
        ])->save();
    }

    private function newPortalIdentifier(): string
    {
        do {
            $identifier = 'GK-KEY-'.Str::upper(Str::random(6)).'-ID-'.$this->id;
        } while (self::where('portal_identifier', $identifier)->exists());

        return $identifier;
    }

    public function vehicules()
    {
        return $this->hasMany(Vehicule::class);
    }

    public function portalRequests()
    {
        return $this->hasMany(ClientPortalRequest::class);
    }

    public function consignes()
    {
        return $this->hasMany(Consigne::class)->latest();
    }

    public function interactions()
    {
        return $this->hasMany(InteractionClient::class);
    }

    /**
     * Chargé client rattaché : celui qui a pris le client en charge en premier,
     * c'est-à-dire l'auteur de la PREMIÈRE interaction faite par un chargé client.
     * Utiliser avec : 'chargeClientRattache.user'
     */
    public function chargeClientRattache(): HasOne
    {
        return $this->hasOne(InteractionClient::class)->ofMany(
            ['id' => 'min'],
            fn ($interactions) => $interactions->whereHas(
                'user',
                fn ($users) => $users->where('role', 'charge_client')
            )
        );
    }

    /** Dernière attribution administrative, qui fait autorité sur les anciennes interactions. */
    public function derniereAttributionChargeClient(): HasOne
    {
        return $this->hasOne(InteractionClient::class)->ofMany(
            ['id' => 'max'],
            fn ($interactions) => $interactions->where('type', InteractionClient::TYPE_ATTRIBUTION)
        );
    }

    /** Clients rattachés au siège : par leur fiche ou par un dossier ouvert dans ce siège. */
    public function scopeDuSiegeDe($query, ?string $siege)
    {
        if (empty($siege)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(fn ($clients) => $clients
            ->where('siege', $siege)
            ->orWhereHas('vehicules.interventions', fn ($interventions) => $interventions->where('siege', $siege)));
    }

    /** Clients sans attribution administrative ni suivi par un chargé client du siège. */
    public function scopeOrphelins($query, ?string $siege)
    {
        return $query->duSiegeDe($siege)
            ->whereDoesntHave('derniereAttributionChargeClient')
            ->whereDoesntHave('interactions', fn ($interactions) => $interactions
                ->whereHas('user', fn ($users) => $users
                    ->where('role', 'charge_client')
                    ->where('siege', $siege)));
    }

    /** Clients actuellement attribués à ce chargé, ou historiques sans attribution explicite. */
    public function scopeAttribuesAuChargeClient($query, User $user)
    {
        return $query->where(function ($clients) use ($user) {
            $clients->whereHas(
                'derniereAttributionChargeClient',
                fn ($attribution) => $attribution->where('user_id', $user->id)
            )->orWhere(function ($legacy) use ($user) {
                $legacy->whereDoesntHave('derniereAttributionChargeClient')
                    ->whereHas('interactions', fn ($interactions) => $interactions->where('user_id', $user->id));
            });
        });
    }

    /** Ce qu'un chargé client peut ouvrir : ses clients + les clients orphelins de son siège. */
    public function scopeAccessiblesAuChargeClient($query, User $user)
    {
        return $query->where(fn ($clients) => $clients
            ->attribuesAuChargeClient($user)
            ->orWhere(fn ($orphelins) => $orphelins->orphelins($user->siege)));
    }

    public function isActive(): bool
    {
        return $this->status !== 'banni' && $this->banned_at === null;
    }

    public function isBanni(): bool
    {
        return $this->status === 'banni' || $this->banned_at !== null;
    }

    public function bannir(): void
    {
        $this->forceFill([
            'status' => 'banni',
            'banned_at' => now(),
        ])->save();
    }

    public function reactiver(): void
    {
        $this->forceFill([
            'status' => 'actif',
            'banned_at' => null,
        ])->save();
    }
}