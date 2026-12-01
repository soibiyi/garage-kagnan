<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Devis;
use App\Models\Intervention;
use App\Models\LigneDevis;
use App\Models\User;
use App\Models\Vehicule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FichePiecesMagasinierTest extends TestCase
{
    use RefreshDatabase;

    public function test_charge_client_can_view_all_parts_and_client_decisions_from_accepted_quotes(): void
    {
        $charge = User::factory()->create(['role' => 'charge_client', 'siege' => 'SGK']);
        $client = Client::create([
            'nom' => 'Kone',
            'prenom' => 'Awa',
            'telephone' => '0700000000',
        ]);
        $vehicule = Vehicule::create([
            'client_id' => $client->id,
            'immatriculation' => 'BC-001',
            'marque' => 'Toyota',
            'modele' => 'Hilux',
        ]);
        $dossier = Intervention::create([
            'vehicule_id' => $vehicule->id,
            'kilometrage' => 10000,
            'siege' => 'SGK',
            'numero_ot' => 'SGK-001',
            'statut' => 'accepte',
        ]);
        $devis = Devis::create([
            'intervention_id' => $dossier->id,
            'statut' => 'accepte',
        ]);

        foreach ([
            ['designation' => 'Plaquettes de frein', 'reference_piece' => 'PLQ-1', 'quantite' => 2, 'type' => 'piece', 'is_accepted' => true],
            ['designation' => 'Filtre à huile', 'reference_piece' => 'FLT-1', 'quantite' => 1, 'type' => 'piece', 'is_accepted' => false],
            ['designation' => 'Main-d’œuvre', 'reference_piece' => null, 'quantite' => 1, 'type' => 'main_d_oeuvre', 'is_accepted' => true],
        ] as $ligne) {
            LigneDevis::create($ligne + [
                'devis_id' => $devis->id,
                'pu_net' => 10000,
                'remise' => 0,
                'montant_ht' => 10000,
                'montant_ttc' => 10000,
                'ne_pas_appliquer_tva' => true,
            ]);
        }

        $this->actingAs($charge)
            ->get(route('administration.devis.fiche-pieces', $dossier->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Administration/FichePiecesMagasinier')
                ->where('fiche.numero', 'FP-OT-'.$dossier->id)
                ->where('fiche.dossier.numero_ot', 'SGK-001')
                ->where('fiche.client.nom', 'Kone Awa')
                ->has('fiche.articles', 3)
                ->where('fiche.articles.0.reference', 'PLQ-1')
                ->where('fiche.articles.0.designation', 'Plaquettes de frein')
                ->where('fiche.articles.0.quantite', 2)
                ->where('fiche.articles.0.acceptee', true)
                ->where('fiche.articles.1.reference', 'FLT-1')
                ->where('fiche.articles.1.acceptee', false)
                ->where('fiche.articles.2.designation', 'Main-d’œuvre')
                ->where('fiche.articles.2.type', 'main_d_oeuvre'));

        $devis->lignes()->where('reference_piece', 'PLQ-1')->update([
            'designation' => 'Plaquettes renforcées',
            'quantite' => 4,
        ]);
        $complement = Devis::create([
            'intervention_id' => $dossier->id,
            'statut' => 'accepte',
            'is_complementaire' => true,
        ]);
        LigneDevis::create([
            'devis_id' => $complement->id,
            'designation' => 'Filtre à air',
            'reference_piece' => 'FLT-2',
            'quantite' => 1,
            'pu_net' => 5000,
            'remise' => 0,
            'montant_ht' => 5000,
            'montant_ttc' => 5000,
            'ne_pas_appliquer_tva' => true,
            'type' => 'piece',
            'is_accepted' => true,
        ]);

        $this->actingAs($charge)
            ->get(route('administration.devis.fiche-pieces', $dossier->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('fiche.devis_ids', [$devis->id, $complement->id])
                ->has('fiche.articles', 4)
                ->where('fiche.articles.0.designation', 'Plaquettes renforcées')
                ->where('fiche.articles.0.quantite', 4)
                ->where('fiche.articles.3.designation', 'Filtre à air'));

        $this->actingAs($charge)
            ->get(route('administration.devis.acceptes'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('dossiers.0.devis_complements.0.id', $complement->id)
                ->where('dossiers.0.devis_complements.0.lignes.0.designation', 'Filtre à air'));

        $administratif = User::factory()->create(['role' => 'administratif', 'siege' => 'SGK']);
        $this->actingAs($administratif)
            ->get(route('administration.devis.fiche-pieces', $dossier->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Administration/FichePiecesMagasinier')
                ->has('fiche.articles', 4));
    }

    public function test_fiche_is_limited_to_quote_roles_and_accepted_quotes(): void
    {
        $client = Client::create(['nom' => 'Test', 'prenom' => 'Client', 'telephone' => '0700000000']);
        $vehicule = Vehicule::create([
            'client_id' => $client->id,
            'immatriculation' => 'BC-002',
            'marque' => 'Toyota',
            'modele' => 'Yaris',
        ]);
        $dossier = Intervention::create([
            'vehicule_id' => $vehicule->id,
            'kilometrage' => 10000,
            'siege' => 'SGK',
            'statut' => 'accepte',
        ]);
        $devis = Devis::create([
            'intervention_id' => $dossier->id,
            'statut' => 'en_attente',
        ]);
        LigneDevis::create([
            'devis_id' => $devis->id,
            'designation' => 'Filtre à air',
            'reference_piece' => 'FLT-2',
            'quantite' => 1,
            'pu_net' => 10000,
            'remise' => 0,
            'montant_ht' => 10000,
            'montant_ttc' => 10000,
            'ne_pas_appliquer_tva' => true,
            'type' => 'piece',
            'is_accepted' => true,
        ]);

        $otherRole = User::factory()->create(['role' => 'mecanicien', 'siege' => 'SGK']);
        $this->actingAs($otherRole)
            ->get(route('administration.devis.fiche-pieces', $dossier->id))
            ->assertForbidden();

        $charge = User::factory()->create(['role' => 'charge_client', 'siege' => 'SGK']);
        $this->actingAs($charge)
            ->get(route('administration.devis.fiche-pieces', $dossier->id))
            ->assertNotFound();
    }
}
