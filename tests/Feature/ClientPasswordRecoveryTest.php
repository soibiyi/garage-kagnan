<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientPasswordRecoveryRequest;
use App\Models\InteractionClient;
use App\Models\User;
use App\Notifications\PasswordRecoveryVerified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientPasswordRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_can_submit_a_password_recovery_request(): void
    {
        $this->postJson('/espace-client/mot-de-passe-oublie', [
            'prenom' => 'Awa',
            'nom' => 'Koné',
            'telephone' => '0700000301',
            'email' => 'awa@example.test',
            'siege' => 'SGK',
            'identifiant_client' => 'GK-KEY-ABC123-ID-1',
            'marque' => 'Toyota',
            'modele' => 'Corolla',
            'immatriculation' => '2381 GK 01',
        ])
            ->assertCreated()
            ->assertJsonPath('message', 'Votre demande a été envoyée aux super administrateurs. Vous serez contacté après vérification.');

        $this->assertDatabaseHas('client_password_recovery_requests', [
            'prenom' => 'Awa',
            'nom' => 'Koné',
            'immatriculation' => '2381 GK 01',
            'status' => 'en_attente',
        ]);
    }

    public function test_superadmin_verification_notifies_the_assigned_charge_client(): void
    {
        $client = Client::create([
            'prenom' => 'Awa',
            'nom' => 'Koné',
            'telephone' => '0700000302',
            'siege' => 'SGK',
        ]);
        $client->vehicules()->create([
            'marque' => 'Toyota',
            'modele' => 'Corolla',
            'immatriculation' => '2381 GK 02',
        ]);

        $charge = User::factory()->create([
            'role' => 'charge_client',
            'siege' => 'SGK',
        ]);
        InteractionClient::create([
            'client_id' => $client->id,
            'user_id' => $charge->id,
            'type' => InteractionClient::TYPE_ATTRIBUTION,
            'objet' => 'Attribution',
        ]);

        $demande = ClientPasswordRecoveryRequest::create([
            'prenom' => 'Awa',
            'nom' => 'Koné',
            'telephone' => '0700000302',
            'siege' => 'SGK',
            'marque' => 'Toyota',
            'modele' => 'Corolla',
            'immatriculation' => '2381 GK 02',
            'status' => 'en_attente',
        ]);

        $superadmin = User::factory()->create([
            'role' => 'admin',
            'is_superadmin' => true,
            'siege' => null,
        ]);

        $this->actingAs($superadmin)
            ->post("/superadmin/recuperations-mot-de-passe/{$demande->id}/verifier", [
                'client_id' => $client->id,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('client_password_recovery_requests', [
            'id' => $demande->id,
            'client_id' => $client->id,
            'status' => 'verifie',
            'verified_by' => $superadmin->id,
        ]);

        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $charge->id,
            'type' => PasswordRecoveryVerified::class,
        ]);
    }
}
