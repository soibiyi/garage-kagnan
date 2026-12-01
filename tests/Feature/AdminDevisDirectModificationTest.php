<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Devis;
use App\Models\Facture;
use App\Models\Intervention;
use App\Models\LigneDevis;
use App\Models\User;
use App\Models\Vehicule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDevisDirectModificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_add_and_remove_items_from_a_pending_direct_quote(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        [$intervention, $devis] = $this->createDirectQuote();
        $ancienneLigne = $this->createLine($devis, 'Ancienne pièce', 'OLD-1', 10000);

        $this->actingAs($admin)
            ->get(route('administration.devis.directs.edit', $intervention))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Administration/DossierShow')
                ->where('devis.id', $devis->id)
                ->has('devis.lignes', 1));

        $this->actingAs($admin)
            ->put(route('administration.devis.directs.update', $intervention), [
                'lignes' => [
                    $this->lineData('Nouvelle batterie', 'BAT-2', 25000),
                    $this->lineData('Main-d’œuvre', null, 5000),
                ],
                'petite_fourniture_active' => false,
            ])
            ->assertRedirect(route('administration.devis.directs.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('lignes_devis', ['id' => $ancienneLigne->id]);
        $this->assertDatabaseHas('lignes_devis', [
            'devis_id' => $devis->id,
            'designation' => 'Nouvelle batterie',
            'reference_piece' => 'BAT-2',
            'type' => 'piece',
        ]);
        $this->assertDatabaseHas('lignes_devis', [
            'devis_id' => $devis->id,
            'designation' => 'Main-d’œuvre',
            'type' => 'main_d_oeuvre',
        ]);
        $this->assertDatabaseHas('interventions', [
            'id' => $intervention->id,
            'statut' => 'attente_accord',
        ]);
    }

    public function test_admin_can_update_accepted_direct_quote_and_invoice_total(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        [$intervention, $devis] = $this->createDirectQuote('accepte');
        $this->createLine($devis, 'Ancienne pièce', 'OLD-2', 40000, true);
        Facture::forceCreate([
            'intervention_id' => $intervention->id,
            'devis_id' => $devis->id,
            'numero_facture' => 'DIRECT-' . $intervention->id,
            'montant_total' => 40000,
            'montant_paye' => 0,
            'statut' => 'impayee',
        ]);

        $this->actingAs($admin)
            ->get(route('administration.devis.directs.edit', $intervention))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Administration/FacturationShow')
                ->where('modeEdition', true)
                ->where('dossier.circuit', 'devis_direct'));

        $this->actingAs($admin)
            ->put(route('administration.devis.directs.update', $intervention), [
                'devis_id' => $devis->id,
                'lignes' => [
                    $this->lineData('Nouvelle pièce', 'NEW-1', 60000, true),
                    $this->lineData('Nouvelle main-d’œuvre', null, 10000, true),
                ],
                'petite_fourniture_active' => false,
            ])
            ->assertRedirect(route('administration.devis.directs.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('lignes_devis', [
            'devis_id' => $devis->id,
            'designation' => 'Ancienne pièce',
        ]);
        $this->assertDatabaseHas('factures', [
            'intervention_id' => $intervention->id,
            'montant_total' => 70000,
            'montant_paye' => 0,
            'statut' => 'impayee',
        ]);
    }

    public function test_non_admin_cannot_edit_a_direct_quote_through_direct_edit_routes(): void
    {
        $chargeClient = User::factory()->create(['role' => 'charge_client', 'siege' => 'SGK']);
        [$intervention, $devis] = $this->createDirectQuote();
        $this->createLine($devis, 'Pièce protégée', 'LOCK-1', 10000);

        $this->actingAs($chargeClient)
            ->get(route('administration.devis.directs.edit', $intervention))
            ->assertForbidden();

        $this->actingAs($chargeClient)
            ->put(route('administration.devis.directs.update', $intervention), [
                'lignes' => [$this->lineData('Modification interdite', 'LOCK-2', 1000)],
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('lignes_devis', [
            'devis_id' => $devis->id,
            'designation' => 'Pièce protégée',
        ]);
    }

    private function createDirectQuote(string $statut = 'attente_accord'): array
    {
        $client = Client::create([
            'nom' => 'Client devis direct',
            'prenom' => 'Test',
            'telephone' => '0700000000',
            'siege' => 'SGK',
        ]);
        $vehicule = Vehicule::create([
            'client_id' => $client->id,
            'immatriculation' => 'DIRECT-001',
            'marque' => 'Toyota',
            'modele' => 'Hilux',
        ]);
        $intervention = Intervention::create([
            'vehicule_id' => $vehicule->id,
            'circuit' => 'devis_direct',
            'siege' => 'SGK',
            'kilometrage' => 10000,
            'statut' => $statut,
        ]);
        $devis = Devis::create([
            'intervention_id' => $intervention->id,
            'statut' => $statut === 'accepte' ? 'accepte' : 'en_attente',
            'petite_fourniture_active' => false,
        ]);

        return [$intervention, $devis];
    }

    private function lineData(string $designation, ?string $reference, int $prix, bool $acceptee = false): array
    {
        return [
            'quantite' => 1,
            'designation' => $designation,
            'reference_piece' => $reference,
            'pu_net' => $prix,
            'remise' => 0,
            'ne_pas_appliquer_tva' => true,
            'is_accepted' => $acceptee,
        ];
    }

    private function createLine(Devis $devis, string $designation, string $reference, int $prix, bool $acceptee = false): LigneDevis
    {
        return LigneDevis::create([
            'devis_id' => $devis->id,
            'designation' => $designation,
            'reference_piece' => $reference,
            'quantite' => 1,
            'pu_net' => $prix,
            'remise' => 0,
            'montant_ht' => $prix,
            'montant_ttc' => $prix,
            'ne_pas_appliquer_tva' => true,
            'is_accepted' => $acceptee,
            'type' => 'piece',
        ]);
    }
}
