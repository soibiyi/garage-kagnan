<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\InteractionClient;
use App\Models\User;
use App\Models\Vehicule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VehicleExpiryReminderTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_sees_expired_and_five_day_vehicle_expirations_only(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->createVehicle('ALERT-001', today()->addDays(5)->toDateString(), today()->addDays(6)->toDateString());
        $this->createVehicle('ALERT-002', null, today()->subDay()->toDateString());
        $this->createVehicle('ALERT-003', today()->addDays(6)->toDateString(), null);

        $this->actingAs($admin)
            ->getJson(route('charge_client.vehicules.echeances.notifications'))
            ->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonCount(2, 'notifications')
            ->assertJsonPath('notifications.0.immatriculation', 'ALERT-002')
            ->assertJsonPath('notifications.1.type', 'expiration_assurance')
            ->assertJsonPath('notifications.1.jours_restants', 5);
    }

    public function test_oil_change_alerts_use_yellow_orange_and_red_mileage_tiers(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        foreach ([
            ['OIL-300', 700, 1000],
            ['OIL-200', 800, 1000],
            ['OIL-100', 900, 1000],
            ['OIL-OVERDUE', 1010, 1000],
            ['OIL-301', 699, 1000],
        ] as [$plate, $current, $due]) {
            $this->createVehicle($plate)->update([
                'kilometrage' => $current,
                'kilometrage_prochaine_vidange' => $due,
            ]);
        }

        $this->actingAs($admin)
            ->getJson(route('charge_client.vehicules.echeances.notifications'))
            ->assertOk()
            ->assertJsonCount(4, 'notifications')
            ->assertJsonPath('notifications.0.immatriculation', 'OIL-OVERDUE')
            ->assertJsonPath('notifications.0.niveau', 'rouge')
            ->assertJsonPath('notifications.0.kilometres_restants', -10)
            ->assertJsonPath('notifications.1.immatriculation', 'OIL-100')
            ->assertJsonPath('notifications.1.niveau', 'rouge')
            ->assertJsonPath('notifications.2.immatriculation', 'OIL-200')
            ->assertJsonPath('notifications.2.niveau', 'orange')
            ->assertJsonPath('notifications.3.immatriculation', 'OIL-300')
            ->assertJsonPath('notifications.3.niveau', 'jaune');
    }

    public function test_manual_current_mileage_is_used_for_oil_change_alerts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $vehicule = $this->createVehicle('OIL-CURRENT-MILEAGE');
        $vehicule->update([
            'kilometrage' => 10000,
            'kilometrage_actuel' => 900,
            'kilometrage_prochaine_vidange' => 1000,
        ]);

        $this->actingAs($admin)
            ->getJson(route('charge_client.vehicules.echeances.notifications'))
            ->assertOk()
            ->assertJsonPath('notifications.0.kilometrage_actuel', 900)
            ->assertJsonPath('notifications.0.kilometres_restants', 100)
            ->assertJsonPath('notifications.0.niveau', 'rouge');
    }

    public function test_charge_client_can_open_the_tracking_page_on_the_oil_change_card(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $vehicule = $this->createVehicle('OIL-TRACKING');

        $this->actingAs($admin)
            ->get(route('charge_client.vehicules.echeances.index', [
                'vehicule' => $vehicule->id,
                'type' => 'vidange',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('ChargeClient/VehiculeEcheancesIndex')
                ->where('filtres.vehicule', (string) $vehicule->id)
                ->where('filtres.type', 'vidange'));
    }

    public function test_charge_client_notifications_are_limited_to_assigned_clients(): void
    {
        $chargeClient = User::factory()->create(['role' => 'charge_client', 'siege' => 'SGK']);
        $otherChargeClient = User::factory()->create(['role' => 'charge_client', 'siege' => 'SGK']);
        $assignedClient = $this->createClient('Client attribué');
        $otherClient = $this->createClient('Autre client');
        $this->assign($assignedClient, $chargeClient);
        $this->assign($otherClient, $otherChargeClient);

        $assignedVehicle = $this->createVehicleForClient(
            $assignedClient,
            'ASSIGNED-001',
            today()->addDays(2)->toDateString(),
            null
        );
        $assignedVehicle->update(['kilometrage' => 900, 'kilometrage_prochaine_vidange' => 1000]);
        $otherVehicle = $this->createVehicleForClient(
            $otherClient,
            'OTHER-001',
            today()->addDays(2)->toDateString(),
            null
        );
        $otherVehicle->update(['kilometrage' => 900, 'kilometrage_prochaine_vidange' => 1000]);

        $this->actingAs($chargeClient)
            ->getJson(route('charge_client.vehicules.echeances.notifications'))
            ->assertOk()
            ->assertJsonCount(2, 'notifications')
            ->assertJsonPath('notifications.0.vehicule_id', $assignedVehicle->id)
            ->assertJsonPath('notifications.1.vehicule_id', $assignedVehicle->id)
            ->assertJsonPath('notifications.1.type', 'vidange');

        $this->actingAs($chargeClient)
            ->get(route('charge_client.vehicules.echeances.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('ChargeClient/VehiculeEcheancesIndex')
                ->where('vehicules.total', 1));
    }

    public function test_admin_can_update_a_vehicle_expiration_from_the_tracking_page(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $vehicule = $this->createVehicle('UPDATE-001', null, null);
        $nouvelleDate = today()->addYear()->toDateString();

        $this->actingAs($admin)
            ->patch(route('charge_client.vehicules.echeances.update', $vehicule), [
                'expiration_assurance' => $nouvelleDate,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('vehicules', [
            'id' => $vehicule->id,
            'expiration_assurance' => $nouvelleDate,
        ]);
    }

    private function createVehicle(
        string $immatriculation,
        ?string $expirationAssurance = null,
        ?string $expirationSicta = null
    ): Vehicule {
        return $this->createVehicleForClient(
            $this->createClient('Client '.$immatriculation),
            $immatriculation,
            $expirationAssurance,
            $expirationSicta
        );
    }

    private function createVehicleForClient(
        Client $client,
        string $immatriculation,
        ?string $expirationAssurance = null,
        ?string $expirationSicta = null
    ): Vehicule {
        return Vehicule::create([
            'client_id' => $client->id,
            'immatriculation' => $immatriculation,
            'marque' => 'Toyota',
            'modele' => 'Hilux',
            'expiration_assurance' => $expirationAssurance,
            'expiration_sicta' => $expirationSicta,
        ]);
    }

    private function createClient(string $name): Client
    {
        return Client::create([
            'nom' => $name,
            'prenom' => 'Test',
            'telephone' => '770000000',
            'siege' => 'SGK',
        ]);
    }

    private function assign(Client $client, User $chargeClient): void
    {
        InteractionClient::create([
            'client_id' => $client->id,
            'user_id' => $chargeClient->id,
            'type' => 'appel',
        ]);
    }
}
