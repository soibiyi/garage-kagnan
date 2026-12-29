<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClientPasswordRecoveryRequest extends Model
{
    protected $fillable = [
        'client_id',
        'prenom',
        'nom',
        'telephone',
        'email',
        'siege',
        'identifiant_client',
        'marque',
        'modele',
        'immatriculation',
        'status',
        'verified_by',
        'verified_at',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
        ];
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function verifier()
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
