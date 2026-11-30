<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Devis;
use App\Models\Facture;
use App\Models\Intervention;
use App\Models\LigneDevis;
use App\Models\Paiement;
use App\Models\User;
use App\Models\Vehicule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class DevisAcceptesExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_export_accepted_quotes_with_lines_invoice_and_payment_details(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'siege' => 'SGK']);
        $client = Client::create([
            'nom' => 'Kone',
            'prenom' => 'Awa',
            'telephone' => '0700000000',
            'email' => 'awa@example.test',
            'siege' => 'SGK',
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
            'date_reception' => '2026-11-01',
        ]);

        $devis = Devis::create([
            'intervention_id' => $dossier->id,
            'statut' => 'accepte',
            'montant_diagnostic' => 2000,
            'montant_total_ht' => 20000,
            'montant_total_ttc' => 21600,
            'petite_fourniture_active' => true,
            'petite_fourniture_montant' => 500,
        ]);
        $this->creerLigne($devis, [
            'designation' => 'Plaquettes de frein',
            'reference_piece' => 'PLQ-1',
            'montant_ht' => 10000,
            'montant_ttc' => 10000,
            'is_accepted' => true,
        ]);
        $this->creerLigne($devis, [
            'designation' => 'Filtre refusé',
            'reference_piece' => 'FLT-1',
            'montant_ht' => 5000,
            'montant_ttc' => 5000,
            'is_accepted' => false,
            'statut_ligne' => 'refuse',
        ]);

        $complement = Devis::create([
            'intervention_id' => $dossier->id,
            'statut' => 'accepte',
            'is_complementaire' => true,
            'montant_total_ht' => 4000,
            'montant_total_ttc' => 4000,
        ]);
        $this->creerLigne($complement, [
            'designation' => 'Filtre à air',
            'reference_piece' => 'FLT-2',
            'montant_ht' => 4000,
            'montant_ttc' => 4000,
            'is_accepted' => true,
        ]);
        Devis::create([
            'intervention_id' => $dossier->id,
            'statut' => 'en_attente',
            'is_complementaire' => true,
        ]);

        $facture = Facture::forceCreate([
            'intervention_id' => $dossier->id,
            'devis_id' => $devis->id,
            'numero_facture' => 'FAC-001',
            'date_facture' => '2026-11-10',
            'montant_total' => 14500,
            'montant_paye' => 3000,
            'statut' => 'partiellement_payee',
        ]);
        Paiement::create([
            'facture_id' => $facture->id,
            'enregistre_par' => $admin->id,
            'montant' => 3000,
            'mode_paiement' => 'especes',
            'notes' => 'Acompte initial',
            'date_paiement' => '2026-11-12 10:30:00',
        ]);

        $response = $this->actingAs($admin)
            ->get(route('administration.devis.acceptes.export', ['search' => 'Kone']));

        $response->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $temporaryFile = tempnam(sys_get_temp_dir(), 'devis-acceptes-');
        file_put_contents($temporaryFile, $response->streamedContent());

        try {
            $workbook = IOFactory::load($temporaryFile);
            $this->assertSame(['Devis acceptés', 'Lignes des devis', 'Factures et paiements'], $workbook->getSheetNames());

            $devisSheet = $workbook->getSheetByName('Devis acceptés');
            $this->assertSame('0B0F19', $devisSheet->getStyle('A1')->getFill()->getStartColor()->getRGB());
            $this->assertSame('E11D48', $devisSheet->getStyle('A4')->getFill()->getStartColor()->getRGB());
            $this->assertSame($devis->id, $devisSheet->getCell('A5')->getValue());
            $this->assertSame('Principal', $devisSheet->getCell('B5')->getValue());
            $this->assertSame('accepte', $devisSheet->getCell('C5')->getValue());
            $this->assertSame('Kone Awa', $devisSheet->getCell('L5')->getValue());
            $this->assertSame(10500, $devisSheet->getCell('X5')->getValue());
            $this->assertSame($complement->id, $devisSheet->getCell('A6')->getValue());
            $this->assertSame('Complémentaire', $devisSheet->getCell('B6')->getValue());
            $this->assertSame(1, $devisSheet->getCell('AA5')->getValue());
            $this->assertSame(1, $devisSheet->getCell('AB5')->getValue());

            $lignesSheet = $workbook->getSheetByName('Lignes des devis');
            $this->assertSame('Oui', $lignesSheet->getCell('N5')->getValue());
            $this->assertSame('Non', $lignesSheet->getCell('N6')->getValue());
            $this->assertSame('Filtre refusé', $lignesSheet->getCell('I6')->getValue());

            $paiementsSheet = $workbook->getSheetByName('Factures et paiements');
            $this->assertSame('FAC-001', $paiementsSheet->getCell('D5')->getValue());
            $this->assertSame('partiellement_payee', $paiementsSheet->getCell('F5')->getValue());
            $this->assertSame('2026-11-12 10:30:00', $paiementsSheet->getCell('K5')->getValue());
            $this->assertSame('especes', $paiementsSheet->getCell('M5')->getValue());
            $this->assertSame('Acompte initial', $paiementsSheet->getCell('N5')->getValue());
        } finally {
            unlink($temporaryFile);
        }
    }

    public function test_only_administrators_can_export_accepted_quotes(): void
    {
        $chargeClient = User::factory()->create(['role' => 'charge_client', 'siege' => 'SGK']);

        $this->actingAs($chargeClient)
            ->get(route('administration.devis.acceptes.export'))
            ->assertForbidden();
    }

    public function test_administratif_role_can_export_accepted_quotes(): void
    {
        $administratif = User::factory()->create(['role' => 'administratif', 'siege' => 'SGK']);

        $this->actingAs($administratif)
            ->get(route('administration.devis.acceptes.export'))
            ->assertOk();
    }

    private function creerLigne(Devis $devis, array $attributes): void
    {
        LigneDevis::create(array_merge([
            'devis_id' => $devis->id,
            'quantite' => 1,
            'pu_net' => 10000,
            'remise' => 0,
            'montant_ht' => 10000,
            'montant_ttc' => 10000,
            'ne_pas_appliquer_tva' => true,
            'type' => 'piece',
            'is_accepted' => true,
            'statut_ligne' => 'accepte',
        ], $attributes));
    }
}
