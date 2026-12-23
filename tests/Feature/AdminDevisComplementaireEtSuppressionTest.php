<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\DemandeSuppression;
use App\Models\Devis;
use App\Models\Facture;
use App\Models\Intervention;
use App\Models\LigneDevis;
use App\Models\Paiement;
use App\Models\User;
use App\Models\Vehicule;
use App\Support\TotauxFacture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDevisComplementaireEtSuppressionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Intervention $dossier;
    private Devis $principal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
        $client = Client::create(['nom' => 'Kone', 'prenom' => 'Awa', 'telephone' => '0700000000', 'siege' => 'SGK']);
        $vehicule = Vehicule::create(['client_id' => $client->id, 'immatriculation' => 'CMP-001', 'marque' => 'Toyota', 'modele' => 'Hilux']);
        $this->dossier = Intervention::create([
            'vehicule_id' => $vehicule->id,
            'kilometrage' => 10000,
            'siege' => 'SGK',
            'statut' => 'accepte',
        ]);
        $this->principal = $this->devis(false, 100000);
    }

    private function devis(bool $complementaire, int $prix, string $statut = 'accepte'): Devis
    {
        $devis = Devis::create([
            'intervention_id' => $this->dossier->id,
            'statut' => $statut,
            'is_complementaire' => $complementaire,
            'facturation_independante' => $complementaire,
            'petite_fourniture_active' => false,
        ]);
        LigneDevis::create([
            'devis_id' => $devis->id,
            'quantite' => 1,
            'designation' => $complementaire ? 'Complément' : 'Vidange',
            'pu_net' => $prix,
            'remise' => 0,
            'montant_ht' => $prix,
            'montant_ttc' => $prix,
            'ne_pas_appliquer_tva' => true,
            'is_accepted' => true,
            'type' => 'main_d_oeuvre',
        ]);

        return $devis;
    }

    private function ligne(string $designation, int $prix): array
    {
        return ['quantite' => 1, 'designation' => $designation, 'pu_net' => $prix, 'remise' => 0, 'ne_pas_appliquer_tva' => true, 'is_accepted' => true];
    }

    private function encaisser(int $montant, ?Devis $devis = null): void
    {
        $this->actingAs($this->admin)
            ->post(route('administration.factures.encaisser', $this->dossier->id), [
                'devis_id' => ($devis ?? $this->principal)->id,
                'montant' => $montant,
                'mode_paiement' => 'Especes',
                'date_paiement' => now()->toDateString(),
            ])
            ->assertSessionHasNoErrors();
    }

    public function test_only_one_complementary_quote_per_dossier(): void
    {
        $lignes = ['lignes' => [$this->ligne('Plaquettes', 20000)], 'petite_fourniture_active' => false];

        $this->actingAs($this->admin)
            ->post(route('administration.devis.complementaire.store', $this->dossier->id), $lignes)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $this->dossier->devisComplements()->count());

        $complement = $this->dossier->devisComplements()->first();

        // Second essai : refusé, renvoi vers le complément existant
        $this->actingAs($this->admin)
            ->post(route('administration.devis.complementaire.store', $this->dossier->id), $lignes)
            ->assertRedirect(route('administration.facturation.show', ['dossier' => $this->dossier->id, 'devis_id' => $complement->id]))
            ->assertSessionHas('error');
        $this->actingAs($this->admin)
            ->get(route('administration.devis.complementaire.create', $this->dossier->id))
            ->assertRedirect();

        $this->assertSame(1, $this->dossier->devisComplements()->count());
    }

    public function test_admin_modifies_a_validated_complementary_quote_after_a_payment(): void
    {
        $complement = $this->devis(true, 30000);
        $this->encaisser(100000);

        $this->actingAs($this->admin)
            ->get(route('administration.devis.edit', ['dossier' => $this->dossier->id, 'devis_id' => $complement->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('modeEdition', true)
                ->where('devisId', $complement->id)
                ->where('facturation.encaisse', 0)
                ->where('facturation.total_autres_devis', 0));

        $this->actingAs($this->admin)
            ->put(route('administration.devis.update', $this->dossier->id), [
                'devis_id' => $complement->id,
                'lignes' => [$this->ligne('Complément', 30000), $this->ligne('Disques', 20000)],
                'petite_fourniture_active' => false,
            ])
            ->assertSessionHasNoErrors();

        // Le devis principal n'a pas bougé, le complément a 2 lignes
        $this->assertCount(1, $this->principal->fresh()->lignes);
        $this->assertCount(2, $complement->fresh()->lignes);

        $factureInitiale = Facture::where('devis_id', $this->principal->id)->firstOrFail();
        $this->assertEquals(100000, (float) $factureInitiale->montant_total);
        $this->assertEquals(100000, (float) $factureInitiale->montant_paye);
        $this->assertSame('payee', $factureInitiale->statut);

        // Le paiement du devis initial ne bloque pas la modification du devis complémentaire.
        $this->actingAs($this->admin)
            ->put(route('administration.devis.update', $this->dossier->id), [
                'devis_id' => $complement->id,
                'lignes' => [$this->ligne('Complément', 5000)],
                'petite_fourniture_active' => false,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(5000, TotauxFacture::totalDevis($complement->fresh()));
    }

    public function test_non_admin_can_edit_unpaid_complement_after_initial_payment_only(): void
    {
        $complement = $this->devis(true, 30000);
        $this->encaisser(100000);
        $administratif = User::factory()->create(['role' => 'administratif', 'siege' => 'SGK']);

        $this->actingAs($administratif)
            ->get(route('administration.facturation.show', [
                'dossier' => $this->dossier->id,
                'devis_id' => $complement->id,
            ]))
            ->assertInertia(fn ($page) => $page
                ->where('dossier.devis_complements.0.a_paiement', false));

        $this->actingAs($administratif)
            ->get(route('administration.devis.edit', [
                'dossier' => $this->dossier->id,
                'devis_id' => $complement->id,
            ]))
            ->assertOk();

        $this->actingAs($administratif)
            ->put(route('administration.devis.update', $this->dossier->id), [
                'devis_id' => $complement->id,
                'lignes' => [$this->ligne('Complément modifié', 40000)],
                'petite_fourniture_active' => false,
            ])
            ->assertSessionHasNoErrors();

        $this->encaisser(5000, $complement);

        $this->actingAs($administratif)
            ->get(route('administration.facturation.show', [
                'dossier' => $this->dossier->id,
                'devis_id' => $complement->id,
            ]))
            ->assertInertia(fn ($page) => $page
                ->where('dossier.devis_complements.0.a_paiement', true));

        $this->actingAs($administratif)
            ->get(route('administration.devis.edit', [
                'dossier' => $this->dossier->id,
                'devis_id' => $complement->id,
            ]))
            ->assertForbidden();
    }

    public function test_non_admin_sends_modification_request_for_paid_complement_to_admin(): void
    {
        $complement = $this->devis(true, 30000);
        $this->encaisser(10000, $complement);
        $administratif = User::factory()->create(['role' => 'administratif', 'siege' => 'SGK']);
        $routeDemande = route('administration.devis.complementaire.demande-modification', $this->dossier->id);

        $this->actingAs($administratif)
            ->post($routeDemande, ['devis_id' => $complement->id])
            ->assertSessionHasErrors('motif');
        $this->actingAs($administratif)
            ->post($routeDemande, ['devis_id' => $complement->id, 'motif' => '     '])
            ->assertSessionHasErrors('motif');

        $this->actingAs($administratif)
            ->get(route('administration.facturation.show', [
                'dossier' => $this->dossier->id,
                'devis_id' => $complement->id,
            ]))
            ->assertInertia(fn ($page) => $page
                ->where('demandeModificationEnAttente', false)
                ->where('dossier.devis.a_paiement', true));

        $payload = [
            'devis_id' => $complement->id,
            'motif' => 'Corriger la désignation de la pièce facturée.',
        ];
        $this->actingAs($administratif)
            ->post($routeDemande, $payload)
            ->assertSessionHas('success');
        $this->actingAs($administratif)->post($routeDemande, $payload);

        $this->assertSame(1, DemandeSuppression::count());
        $demande = DemandeSuppression::firstOrFail();
        $this->assertSame(DemandeSuppression::TYPE_MODIFICATION, $demande->type);
        $this->assertSame($complement->id, $demande->devis_id);
        $this->assertSame($payload['motif'], $demande->motif);
        $this->assertSame($this->dossier->id, $demande->cible_id);
        $this->assertSame(1, $complement->fresh()->lignes()->count());

        $this->actingAs($administratif)
            ->get(route('administration.facturation.show', [
                'dossier' => $this->dossier->id,
                'devis_id' => $complement->id,
            ]))
            ->assertInertia(fn ($page) => $page
                ->where('demandeModificationEnAttente', true));

        $this->actingAs($this->admin)
            ->get(route('admin.demandes-suppression.index'))
            ->assertInertia(fn ($page) => $page
                ->where('enAttente.0.type_code', DemandeSuppression::TYPE_MODIFICATION)
                ->where('enAttente.0.devis_id', $complement->id)
                ->where('enAttente.0.devis_existe', true));

        $this->actingAs($administratif)
            ->get(route('administration.devis.edit', ['dossier' => $this->dossier->id, 'devis_id' => $complement->id]))
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->post(route('admin.demandes-suppression.approuver-selection'), ['ids' => [$demande->id]])
            ->assertSessionHas('error');
        $this->assertSame('en_attente', $demande->fresh()->statut);

        $this->actingAs($this->admin)
            ->get(route('administration.devis.edit', ['dossier' => $this->dossier->id, 'devis_id' => $complement->id]))
            ->assertOk();

        $this->actingAs($this->admin)
            ->post(route('admin.demandes-suppression.approuver', $demande))
            ->assertRedirect(route('administration.devis.edit', [
                'dossier' => $this->dossier->id,
                'devis_id' => $complement->id,
            ]));
        $this->assertSame('en_attente', $demande->fresh()->statut);

        $this->actingAs($this->admin)
            ->put(route('administration.devis.update', $this->dossier->id), [
                'devis_id' => $complement->id,
                'lignes' => [$this->ligne('Désignation corrigée', 40000)],
                'petite_fourniture_active' => false,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('approuvee', $demande->fresh()->statut);
        $this->assertSame(1, $complement->fresh()->lignes()->count());
        $this->assertDatabaseHas('lignes_devis', [
            'devis_id' => $complement->id,
            'designation' => 'Désignation corrigée',
        ]);
        $this->assertDatabaseHas('interventions', ['id' => $this->dossier->id]);

        $this->actingAs($this->admin)
            ->get(route('admin.demandes-suppression.index'))
            ->assertInertia(fn ($page) => $page
                ->where('traitees.0.type_code', DemandeSuppression::TYPE_MODIFICATION)
                ->where('traitees.0.statut', 'approuvee')
                ->where('traitees.0.devis_existe', true)
                ->has('traitees', 1));
    }

    public function test_modification_request_is_rejected_when_complement_has_no_payment(): void
    {
        $complement = $this->devis(true, 30000);
        $administratif = User::factory()->create(['role' => 'administratif', 'siege' => 'SGK']);

        $this->actingAs($administratif)
            ->post(route('administration.devis.complementaire.demande-modification', $this->dossier->id), [
                'devis_id' => $complement->id,
                'motif' => 'Ajouter une pièce au devis.',
            ])
            ->assertForbidden();

        $this->assertSame(0, DemandeSuppression::count());
    }

    public function test_initial_and_complementary_payments_have_independent_balances(): void
    {
        $complement = $this->devis(true, 30000);

        $this->encaisser(40000, $this->principal);
        $this->encaisser(10000, $complement);

        $factureInitiale = Facture::where('devis_id', $this->principal->id)->firstOrFail();
        $factureComplementaire = Facture::where('devis_id', $complement->id)->firstOrFail();

        $this->assertSame(60000.0, (float) $factureInitiale->fresh()->montant_total - (float) $factureInitiale->fresh()->montant_paye);
        $this->assertSame(20000.0, (float) $factureComplementaire->fresh()->montant_total - (float) $factureComplementaire->fresh()->montant_paye);

        $this->actingAs($this->admin)
            ->get(route('administration.factures.show', [
                'id' => $this->dossier->id,
                'devis_id' => $complement->id,
                'facture_id' => $factureComplementaire->id,
            ]))
            ->assertInertia(fn ($page) => $page
                ->where('resume.total_ttc', 30000)
                ->where('resume.montant_paye', 10000)
                ->where('resume.reste', 20000)
                ->has('facturationOptions', 2)
                ->where('facturationOptions.0.devis_id', $this->principal->id)
                ->where('facturationOptions.1.devis_id', $complement->id)
                ->has('paiements', 1));

        $this->actingAs($this->admin)
            ->get(route('administration.factures.index'))
            ->assertInertia(fn ($page) => $page
                ->has('dossiers.data.0.paiements_par_devis', 2)
                ->where('dossiers.data.0.paiements_par_devis.0.resume.reste', 60000)
                ->where('dossiers.data.0.paiements_par_devis.1.resume.reste', 20000));

        $paiementComplementaire = Paiement::where('facture_id', $factureComplementaire->id)->firstOrFail();
        $this->actingAs($this->admin)
            ->delete(route('administration.factures.paiements.annuler', [
                'id' => $this->dossier->id,
                'paiement' => $paiementComplementaire->id,
                'facture_id' => $factureComplementaire->id,
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame(40000.0, (float) Paiement::where('facture_id', $factureInitiale->id)->sum('montant'));
        $this->assertSame(0.0, (float) Paiement::where('facture_id', $factureComplementaire->id)->sum('montant'));
    }

    public function test_legacy_shared_invoice_history_remains_common(): void
    {
        $complement = $this->devis(true, 30000);
        $complement->update(['facturation_independante' => false]);

        $facture = Facture::forceCreate([
            'intervention_id' => $this->dossier->id,
            'devis_id' => $this->principal->id,
            'numero_facture' => 'FAC-LEGACY-1',
            'montant_total' => 130000,
            'montant_paye' => 50000,
            'statut' => 'partiellement_payee',
            'historique_commun' => true,
        ]);
        Paiement::forceCreate([
            'facture_id' => $facture->id,
            'montant' => 50000,
            'mode_paiement' => 'Especes',
            'date_paiement' => now(),
        ]);

        $this->actingAs($this->admin)
            ->get(route('administration.factures.show', [
                'id' => $this->dossier->id,
                'devis_id' => $this->principal->id,
                'facture_id' => $facture->id,
            ]))
            ->assertInertia(fn ($page) => $page
                ->where('factureHistoriqueCommun', true)
                ->where('resume.total_ttc', 130000)
                ->where('resume.montant_paye', 50000)
                ->where('resume.reste', 80000));

        $this->encaisser(10000, $this->principal);

        $this->assertSame(60000.0, (float) Paiement::where('facture_id', $facture->id)->sum('montant'));
        $this->assertSame(130000.0, (float) $facture->fresh()->montant_total);
    }

    public function test_admin_deletes_a_validated_main_quote_with_its_complement(): void
    {
        $complement = $this->devis(true, 30000);

        $this->actingAs($this->admin)
            ->delete(route('administration.devis.destroy', ['dossier' => $this->dossier->id, 'devis' => $this->principal->id]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertNull(Devis::find($this->principal->id));
        $this->assertNull(Devis::find($complement->id));
        $this->assertSame(0, LigneDevis::count());
        $this->assertSame('atelier', $this->dossier->fresh()->statut);
    }

    public function test_admin_deletes_a_pending_complement_only(): void
    {
        $complement = $this->devis(true, 30000, 'en_attente');

        $this->actingAs($this->admin)
            ->delete(route('administration.devis.destroy', ['dossier' => $this->dossier->id, 'devis' => $complement->id]))
            ->assertSessionHas('success');

        $this->assertNull(Devis::find($complement->id));
        $this->assertNotNull(Devis::find($this->principal->id));
        $this->assertSame('accepte', $this->dossier->fresh()->statut);
    }

    public function test_payment_on_initial_quote_does_not_block_deleting_unpaid_complement(): void
    {
        $complement = $this->devis(true, 30000);
        $this->encaisser(100000);

        $this->actingAs($this->admin)
            ->delete(route('administration.devis.destroy', ['dossier' => $this->dossier->id, 'devis' => $complement->id]))
            ->assertSessionHas('success');
        $this->actingAs($this->admin)
            ->delete(route('administration.devis.destroy', ['dossier' => $this->dossier->id, 'devis' => $this->principal->id]))
            ->assertSessionHas('error');

        $this->assertNull(Devis::find($complement->id));
        $this->assertNotNull(Devis::find($this->principal->id));
    }

    public function test_non_admin_cannot_delete_a_quote(): void
    {
        $administratif = User::factory()->create(['role' => 'administratif', 'siege' => 'SGK']);

        $this->actingAs($administratif)
            ->delete(route('administration.devis.destroy', ['dossier' => $this->dossier->id, 'devis' => $this->principal->id]))
            ->assertForbidden();

        $this->assertNotNull(Devis::find($this->principal->id));
    }
}
