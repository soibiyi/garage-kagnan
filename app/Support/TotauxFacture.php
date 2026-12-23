<?php

namespace App\Support;

use App\Models\Devis;
use App\Models\Facture;
use App\Models\Intervention;
use App\Models\Paiement;

/**
 * Total facturé d'un dossier et synchronisation de la facture stockée.
 *
 * Le total est toujours recalculé à partir des lignes acceptées (devis principal
 * + devis complémentaires, petite fourniture comprise) ; la table « factures »
 * n'en garde qu'une copie, à remettre à jour après chaque modification du devis.
 */
class TotauxFacture
{
    /** Total TTC (petite fourniture comprise, arrondi au FCFA) des lignes acceptées. */
    public static function totalAccepte(Intervention $dossier): int
    {
        $dossier->loadMissing(['devis.lignes', 'devisComplements.lignes']);

        return collect([$dossier->devis])->filter()->concat($dossier->devisComplements)
            ->sum(fn (Devis $devis) => self::totalDevis($devis));
    }

    /** Total TTC (petite fourniture comprise) des lignes acceptées d'un seul devis. */
    public static function totalDevis(Devis $devis): int
    {
        $devis->loadMissing('lignes');
        $brut = (float) $devis->lignes->where('is_accepted', true)->sum('montant_ttc');

        return (int) PetiteFourniture::totalFinal($devis, $brut);
    }

    /** Somme des versements déjà enregistrés sur la facture du dossier. */
    public static function encaisse(Intervention $dossier): int
    {
        return (int) round((float) Paiement::whereIn(
            'facture_id',
            Facture::where('intervention_id', $dossier->id)->select('id')
        )->sum('montant'));
    }

    public static function encaisseDevis(Devis $devis): int
    {
        return (int) round((float) Paiement::whereIn(
            'facture_id',
            Facture::where('devis_id', $devis->id)
                ->where('historique_commun', false)
                ->select('id')
        )->sum('montant'));
    }

    public static function factureCommune(Intervention $dossier): ?Facture
    {
        return Facture::where('intervention_id', $dossier->id)
            ->where('historique_commun', true)
            ->first();
    }

    public static function utiliseFacturationCommune(Intervention $dossier, Devis $devis): bool
    {
        if ($devis->is_complementaire && $devis->facturation_independante) {
            return false;
        }

        return self::factureCommune($dossier) !== null
            || $dossier->devisComplements()
                ->where('facturation_independante', false)
                ->exists();
    }

    public static function totalFacturation(Intervention $dossier, Devis $devis): int
    {
        return self::utiliseFacturationCommune($dossier, $devis)
            ? self::totalAccepte($dossier)
            : self::totalDevis($devis);
    }

    public static function encaisseFacturation(Intervention $dossier, Devis $devis): int
    {
        if (! self::utiliseFacturationCommune($dossier, $devis)) {
            return self::encaisseDevis($devis);
        }

        $facture = self::factureCommune($dossier);

        return $facture
            ? (int) round((float) Paiement::where('facture_id', $facture->id)->sum('montant'))
            : self::encaisse($dossier);
    }

    public static function statut(int $total, int $paye): string
    {
        if ($total > 0 && $paye >= $total) {
            return 'payee';
        }

        return $paye > 0 ? 'partiellement_payee' : 'impayee';
    }

    /** Remet le montant total et le statut de la facture en phase avec le devis modifié. */
    public static function resynchroniser(Intervention $dossier, ?Devis $devis = null): void
    {
        if ($devis && self::utiliseFacturationCommune($dossier, $devis)) {
            $facture = self::factureCommune($dossier)
                ?? Facture::where('intervention_id', $dossier->id)->first();
            if (! $facture) {
                return;
            }

            $total = self::totalAccepte($dossier);
            $paye = self::encaisse($dossier);
        } else {
            $facture = $devis
                ? Facture::where('devis_id', $devis->id)->where('historique_commun', false)->first()
                : Facture::where('intervention_id', $dossier->id)->where('historique_commun', false)->first();
            if (! $facture) {
                return;
            }

            $devis ??= $facture->devis;
            if (! $devis) {
                return;
            }

            $total = self::totalDevis($devis);
            $paye = self::encaisseDevis($devis);
        }

        if (! $facture) {
            return;
        }

        $facture->forceFill([
            'montant_total' => $total,
            'montant_paye' => $paye,
            'statut' => self::statut($total, $paye),
        ])->save();
    }
}
