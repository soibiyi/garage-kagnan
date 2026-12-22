<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Devis;
use App\Models\Facture;
use App\Models\Intervention;
use App\Models\User;
use App\Models\Vehicule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReceptionExistingDevisDirectClientTest extends TestCase
{
    use RefreshDatabase;

    public function test_receptionniste_can_find_and_receive_a_legacy_direct_quote_client_vehicle(): void
    {
        Storage::fake('public');

        $receptionniste = User::factory()->create([
            'role' => 'receptionniste',
            'siege' => 'SGK',
        ]);
        $client = Client::create([
            'nom' => 'Kouassi',
            'prenom' => 'Aminata',
            'telephone' => '0700000000',
            'siege' => null,
        ]);
        $vehicule = Vehicule::create([
            'client_id' => $client->id,
            'immatriculation' => 'GK-123-AB',
            'marque' => 'Toyota',
            'modele' => 'Hilux',
        ]);
        Intervention::create([
            'vehicule_id' => $vehicule->id,
            'siege' => 'SGK',
            'circuit' => 'devis_direct',
            'kilometrage' => 10000,
            'statut' => 'attente_accord',
        ]);

        $this->actingAs($receptionniste)
            ->get(route('reception.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reception/Create')
                ->has('clients', 1)
                ->where('clients.0.id', $client->id)
                ->where('clients.0.vehicules.0.id', $vehicule->id)
                ->where('clients.0.vehicules.0.interventions.0.siege', 'SGK')
            );

        $response = $this->withHeader('X-Inertia', 'true')
            ->actingAs($receptionniste)
            ->post(route('reception.store'), [
                'client_id' => $client->id,
                'siege' => 'SGK',
                'circuit' => 'normal',
                'immatriculation' => 'GK-123-AB',
                'marque' => 'Toyota',
                'modele' => 'Hilux',
                'kilometrage' => 12000,
                'date_reception' => '2026-11-09',
                'ressenti_client' => 'Le véhicule tire à gauche au freinage.',
                'validation_client' => true,
                'photo_avant' => UploadedFile::fake()->image('avant.jpg'),
                'photo_arriere' => UploadedFile::fake()->image('arriere.jpg'),
                'photo_gauche' => UploadedFile::fake()->image('gauche.jpg'),
                'photo_droite' => UploadedFile::fake()->image('droite.jpg'),
            ]);

        $intervention = Intervention::where('vehicule_id', $vehicule->id)->latest('id')->firstOrFail();
        $response->assertStatus(409)
            ->assertHeader('X-Inertia-Location', route('reception.diagnostic.pdf', $intervention));

        $this->assertSame(1, Vehicule::where('client_id', $client->id)->count());
        $this->assertSame(2, Intervention::where('vehicule_id', $vehicule->id)->count());
        $this->assertDatabaseHas('interventions', [
            'vehicule_id' => $vehicule->id,
            'siege' => 'SGK',
            'circuit' => 'normal',
            'statut' => 'reception',
            'ressenti_client' => 'Le véhicule tire à gauche au freinage.',
            'validation_client' => true,
        ]);

        $this->withoutHeader('X-Inertia')
            ->actingAs($receptionniste)
            ->get(route('reception.diagnostic.pdf', $intervention))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_receptionniste_does_not_receive_a_client_or_vehicle_from_another_siege(): void
    {
        $receptionniste = User::factory()->create([
            'role' => 'receptionniste',
            'siege' => 'SGK',
        ]);
        $client = Client::create([
            'nom' => 'Traore',
            'prenom' => 'Moussa',
            'telephone' => '0711111111',
            'siege' => null,
        ]);
        $vehicule = Vehicule::create([
            'client_id' => $client->id,
            'immatriculation' => 'ZGK-123-AB',
            'marque' => 'Honda',
            'modele' => 'Civic',
        ]);
        Intervention::create([
            'vehicule_id' => $vehicule->id,
            'siege' => 'ZGK',
            'circuit' => 'devis_direct',
            'kilometrage' => 10000,
        ]);

        $this->actingAs($receptionniste)
            ->get(route('reception.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reception/Create')
                ->has('clients', 0)
            );
    }

    public function test_diagnostic_pdf_is_available_to_reception_mechanic_and_charge_client(): void
    {
        $client = Client::create([
            'nom' => 'Konan',
            'prenom' => 'Eric',
            'telephone' => '0700000040',
            'siege' => 'SGK',
        ]);
        $vehicule = Vehicule::create([
            'client_id' => $client->id,
            'immatriculation' => 'SGK-PDF-001',
            'marque' => 'Toyota',
            'modele' => 'Corolla',
        ]);
        $intervention = Intervention::create([
            'vehicule_id' => $vehicule->id,
            'siege' => 'SGK',
            'circuit' => 'normal',
            'kilometrage' => 12000,
            'ressenti_client' => 'Bruit anormal au freinage.',
            'validation_client' => true,
            'date_validation_client' => now(),
            'statut' => 'reception',
        ]);

        foreach (['receptionniste', 'mecanicien', 'charge_client'] as $role) {
            $user = User::factory()->create([
                'role' => $role,
                'siege' => 'SGK',
            ]);

            $this->actingAs($user)
                ->get(route('reception.diagnostic.pdf', $intervention))
                ->assertOk()
                ->assertHeader('content-type', 'application/pdf');
        }
    }

    public function test_diagnostic_pdf_button_data_does_not_require_validation_flag(): void
    {
        $client = Client::create([
            'nom' => 'Kone',
            'prenom' => 'Mamadou',
            'telephone' => '0700000060',
            'siege' => 'SGK',
        ]);
        $vehicule = Vehicule::create([
            'client_id' => $client->id,
            'immatriculation' => 'SGK-RESSENTI-001',
            'marque' => 'Honda',
            'modele' => 'CR-V',
        ]);
        $intervention = Intervention::create([
            'vehicule_id' => $vehicule->id,
            'siege' => 'SGK',
            'circuit' => 'normal',
            'kilometrage' => 18000,
            'ressenti_client' => 'Le moteur cale au démarrage.',
            'validation_client' => false,
            'statut' => 'reception',
        ]);
        $receptionniste = User::factory()->create([
            'role' => 'receptionniste',
            'siege' => 'SGK',
        ]);

        $this->actingAs($receptionniste)
            ->get(route('reception.diagnostic.pdf', $intervention))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_vehicle_status_exposes_quote_and_invoice_with_invoice_priority(): void
    {
            $admin = User::factory()->create([
                'role' => 'admin',
                'siege' => 'SGK',
            ]);
            $client = Client::create([
                'nom' => 'Bamba',
                'prenom' => 'Jean',
                'telephone' => '0700000050',
                'siege' => 'SGK',
            ]);
            $vehicule = Vehicule::create([
                'client_id' => $client->id,
                'immatriculation' => 'SGK-DOC-001',
                'marque' => 'Toyota',
                'modele' => 'RAV4',
            ]);
            $intervention = Intervention::create([
                'vehicule_id' => $vehicule->id,
                'siege' => 'SGK',
                'circuit' => 'normal',
                'kilometrage' => 25000,
                'statut' => 'atelier',
            ]);
            $devis = Devis::create([
                'intervention_id' => $intervention->id,
                'statut' => 'valide',
                'montant_total_ttc' => 100000,
            ]);
            (new Facture)->forceFill([
                'intervention_id' => $intervention->id,
                'devis_id' => $devis->id,
                'numero_facture' => 'SGK-FAC-TEST-001',
                'montant_total' => 100000,
                'montant_paye' => 0,
                'statut' => 'impayee',
            ])->save();

            $this->actingAs($admin)
                ->get(route('admin.vehicules.status'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Admin/Status')
                    ->has('vehicules', 1)
                    ->where('vehicules.0.interventions.0.devis.id', $devis->id)
                    ->where('vehicules.0.interventions.0.facture.numero_facture', 'SGK-FAC-TEST-001')
                );

        $this->actingAs($admin)
            ->get(route('charge_client.vehicules.infos', $vehicule))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ChargeClient/VehiculeInfos')
                ->where('vehicule.interventions.0.devis.id', $devis->id)
                ->where('vehicule.interventions.0.facture.numero_facture', 'SGK-FAC-TEST-001')
            );

        $this->actingAs($admin)
            ->get(route('administration.factures.show', $intervention))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Administration/Factures/Show')
                ->where('dossier.id', $intervention->id)
                ->where('resume.numero', 'F/1/ADMI/' . $devis->id . '/' . $devis->created_at->format('Y'))
            );

        $this->actingAs($admin)
            ->get(route('administration.facturation.show', $intervention))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Administration/FacturationShow')
                ->where('dossier.id', $intervention->id)
                ->where('dossier.devis.id', $devis->id)
            );
    }

    public function test_new_direct_quote_client_is_assigned_to_the_current_siege(): void
    {
        $staff = User::factory()->create([
            'role' => 'charge_client',
            'siege' => 'SGK',
        ]);

        $this->actingAs($staff)
            ->post(route('administration.devis.directs.store'), [
                'nouveau_client_nom' => 'Diallo',
                'nouveau_client_prenom' => 'Awa',
                'nouveau_client_telephone' => '0722222222',
                'nouvelle_marque' => 'Toyota',
                'nouveau_modele' => 'Corolla',
                'nouvelle_immatriculation' => 'SGK-456-CD',
                'kilometrage' => 15000,
                'lignes' => [
                    [
                        'quantite' => 1,
                        'designation' => 'Diagnostic',
                        'pu_net' => 10000,
                    ],
                ],
            ])
            ->assertRedirect(route('dashboard'));

        $client = Client::where('nom', 'Diallo')->firstOrFail();

        $this->assertSame('SGK', $client->siege);
    }

    public function test_receptionniste_can_find_an_online_registered_client_and_receive_again_their_vehicle(): void
    {
        Storage::fake('public');

        $this->postJson('/espace-client/inscription', [
            'prenom' => 'Aminata',
            'nom' => 'Kouassi',
            'telephone' => '0700000030',
            'siege' => 'SGK',
            'password' => 'MotDePasseSolide2026',
            'password_confirmation' => 'MotDePasseSolide2026',
            'vehicle_marque' => 'Toyota',
            'vehicle_modele' => 'Hilux',
            'vehicle_immatriculation' => 'PORTAL-CLIENT-001',
            'vehicle_vin' => 'JT3234567890123456',
            'vehicle_expiration_assurance' => '2027-06-30',
            'vehicle_expiration_sicta' => '2027-09-30',
        ])->assertCreated();

        $client = Client::where('telephone', '0700000030')->firstOrFail();
        $vehicule = $client->vehicules()->firstOrFail();
        $receptionniste = User::factory()->create([
            'role' => 'receptionniste',
            'siege' => 'SGK',
        ]);

        $this->actingAs($receptionniste)
            ->get(route('reception.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reception/Create')
                ->has('clients', 1)
                ->where('clients.0.id', $client->id)
                ->where('clients.0.nom', 'Kouassi')
                ->where('clients.0.prenom', 'Aminata')
                ->where('clients.0.siege', 'SGK')
                ->where('clients.0.vehicules.0.id', $vehicule->id)
                ->where('clients.0.vehicules.0.immatriculation', 'PORTAL-CLIENT-001')
            );

        $response = $this->withHeader('X-Inertia', 'true')
            ->actingAs($receptionniste)
            ->post(route('reception.store'), [
                'client_id' => $client->id,
                'siege' => 'SGK',
                'circuit' => 'normal',
                'immatriculation' => $vehicule->immatriculation,
                'marque' => $vehicule->marque,
                'modele' => $vehicule->modele,
                'vin' => $vehicule->vin,
                'expiration_assurance' => '2027-06-30',
                'expiration_sicta' => '2027-09-30',
                'kilometrage' => 15000,
                'date_reception' => '2026-11-09',
                'ressenti_client' => 'Le moteur perd de la puissance en côte.',
                'validation_client' => true,
                'photo_avant' => UploadedFile::fake()->image('avant.jpg'),
                'photo_arriere' => UploadedFile::fake()->image('arriere.jpg'),
                'photo_gauche' => UploadedFile::fake()->image('gauche.jpg'),
                'photo_droite' => UploadedFile::fake()->image('droite.jpg'),
            ]);

        $intervention = Intervention::where('vehicule_id', $vehicule->id)->latest('id')->firstOrFail();
        $response->assertStatus(409)
            ->assertHeader('X-Inertia-Location', route('reception.diagnostic.pdf', $intervention));

        $this->assertSame(1, Vehicule::where('client_id', $client->id)->count());
        $this->assertDatabaseHas('interventions', [
            'vehicule_id' => $vehicule->id,
            'siege' => 'SGK',
            'circuit' => 'normal',
            'statut' => 'reception',
            'ressenti_client' => 'Le moteur perd de la puissance en côte.',
            'validation_client' => true,
        ]);
    }
}
