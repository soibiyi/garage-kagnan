<?php

namespace Tests\Feature;

use App\Models\Annonce;
use App\Models\Client;
use App\Models\ClientAnnonceLecture;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientBroadcastAnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private function publierMessage(array $overrides = []): Annonce
    {
        return Annonce::create([
            'titre' => 'Information importante',
            'message' => 'Le garage sera fermé samedi.',
            'niveau' => 'info',
            'roles' => ['client'],
            'active' => true,
            ...$overrides,
        ]);
    }

    private function clientPortail(string $telephone): Client
    {
        $client = Client::create([
            'nom' => 'Client',
            'prenom' => 'Test',
            'telephone' => $telephone,
            'siege' => 'SGK',
        ]);

        $client->forceFill(['portal_password_change_required' => false])->save();

        return $client;
    }

    public function test_client_announcements_are_visible_in_the_portal_and_read_state_is_per_client(): void
    {
        $annonce = $this->publierMessage();
        $client = $this->clientPortail('0700000401');
        $autreClient = $this->clientPortail('0700000402');

        $this->actingAs($client, 'client')
            ->getJson(route('espace-client.me'))
            ->assertOk()
            ->assertJsonPath('client.annonces.0.id', $annonce->id)
            ->assertJsonPath('client.annonces.0.titre', 'Information importante')
            ->assertJsonPath('client.annonces.0.lue', false);

        $this->patchJson(route('espace-client.notifications.read', $annonce))
            ->assertNoContent();

        $this->getJson(route('espace-client.notifications'))
            ->assertOk()
            ->assertJsonPath('notifications.0.lue', true);

        $this->assertDatabaseHas('client_annonce_lectures', [
            'annonce_id' => $annonce->id,
            'client_id' => $client->id,
        ]);

        $this->actingAs($autreClient, 'client')
            ->getJson(route('espace-client.notifications'))
            ->assertOk()
            ->assertJsonPath('notifications.0.lue', false);

        $this->assertSame(1, ClientAnnonceLecture::count());
    }

    public function test_clients_who_register_later_receive_active_client_announcements(): void
    {
        $annonce = $this->publierMessage();

        $this->postJson(route('espace-client.register'), [
            'prenom' => 'Nouvelle',
            'nom' => 'Inscrite',
            'telephone' => '0700000403',
            'siege' => 'SGK',
            'password' => 'MotDePasseSolide2026',
            'password_confirmation' => 'MotDePasseSolide2026',
        ])->assertCreated();

        $this->getJson(route('espace-client.me'))
            ->assertOk()
            ->assertJsonPath('client.annonces.0.id', $annonce->id)
            ->assertJsonPath('client.annonces.0.lue', false);
    }

    public function test_client_portal_does_not_show_staff_only_announcements_and_requires_authentication(): void
    {
        $this->publierMessage(['roles' => null]);
        $this->publierMessage(['titre' => 'Annonce équipe', 'roles' => ['mecanicien']]);
        $this->publierMessage(['titre' => 'Message client', 'roles' => ['client']]);

        $this->getJson(route('espace-client.notifications'))
            ->assertUnauthorized();

        $client = $this->clientPortail('0700000404');

        $this->actingAs($client, 'client')
            ->getJson(route('espace-client.notifications'))
            ->assertOk()
            ->assertJsonCount(1, 'notifications')
            ->assertJsonPath('notifications.0.titre', 'Message client');
    }

    public function test_only_superadmin_can_publish_client_messages(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->post(route('superadmin.systeme.annonces.store'), [
                'titre' => 'Message non autorisé',
                'message' => 'Test',
                'niveau' => 'info',
                'roles' => ['client'],
                'active' => true,
            ])
            ->assertForbidden();

        $superAdmin = User::factory()->create(['role' => 'admin']);
        $superAdmin->forceFill(['is_superadmin' => true])->save();

        $this->actingAs($superAdmin)
            ->get(route('superadmin.systeme', ['onglet' => 'annonces', 'cible' => 'client']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('rolesAnnonce.client', 'Clients du portail'));

        $this->actingAs($superAdmin)
            ->post(route('superadmin.systeme.annonces.store'), [
                'titre' => 'Message publié',
                'message' => 'Information pour les clients.',
                'niveau' => 'attention',
                'roles' => ['client'],
                'active' => true,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('annonces', [
            'titre' => 'Message publié',
            'niveau' => 'attention',
        ]);
    }
}
