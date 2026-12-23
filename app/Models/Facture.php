<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Facture extends Model
{
    use \App\Models\Concerns\Audite;

    protected $casts = [
        'date_facture' => 'date',
        'historique_commun' => 'boolean',
    ];

    public function intervention()
    {
        return $this->belongsTo(Intervention::class);
    }

    public function devis()
    {
        return $this->belongsTo(Devis::class);
    }

    public function paiements()
    {
        return $this->hasMany(Paiement::class);
    }
}