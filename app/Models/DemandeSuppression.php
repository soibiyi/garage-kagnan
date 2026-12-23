<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Demande de suppression ou de modification, conservée avec la décision de l'administrateur. */
class DemandeSuppression extends Model
{
    protected $table = 'demandes_suppression';

    public const TYPE_MODIFICATION = 'modification_devis';

    public const TYPES = [
        'dossier' => 'Dossier',
        'devis_direct' => 'Devis direct',
        'facturation' => 'Facturation',
        self::TYPE_MODIFICATION => 'Modification de devis complémentaire',
    ];

    protected $fillable = [
        'type', 'cible_id', 'devis_id', 'libelle', 'contexte', 'motif', 'siege', 'demandeur_id',
        'statut', 'traite_par', 'traite_le', 'reponse',
    ];

    protected function casts(): array
    {
        return [
            'contexte' => 'json:unicode',
            'traite_le' => 'datetime',
        ];
    }

    public function scopeEnAttente($query)
    {
        return $query->where('statut', 'en_attente');
    }

    public function demandeur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'demandeur_id');
    }

    public function traitePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'traite_par');
    }

    public function devisComplementaire(): BelongsTo
    {
        return $this->belongsTo(Devis::class, 'devis_id');
    }
}
