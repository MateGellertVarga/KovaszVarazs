<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Közlemények: aktív lista belépett felhasználóknak és admin CRUD. */
class AnnouncementTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2030-07-10 08:00:00', 'Europe/Budapest'));
        Announcement::query()->delete();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeUser(string $role): User
    {
        return User::create([
            'name' => 'Qx ' . $role,
            'email' => uniqid('teszt', true) . '@example.test',
            'password' => 'secret123',
            'role' => $role,
            'is_active' => true,
            'wants_reminder' => false,
        ]);
    }

    public function test_active_requires_login(): void
    {
        Announcement::create(['message' => 'ma', 'starts_on' => '2030-07-10', 'ends_on' => '2030-07-10']);

        $this->getJson('/api/announcements/active')->assertUnauthorized();
    }

    public function test_active_returns_only_announcements_valid_today(): void
    {
        Sanctum::actingAs($this->makeUser('user'));
        Announcement::create(['message' => 'múlt', 'starts_on' => '2030-07-01', 'ends_on' => '2030-07-09']);
        Announcement::create(['message' => 'ma kezdődik', 'starts_on' => '2030-07-10', 'ends_on' => '2030-07-20']);
        Announcement::create(['message' => 'ma ér véget', 'starts_on' => '2030-07-05', 'ends_on' => '2030-07-10']);
        Announcement::create(['message' => 'jövő', 'starts_on' => '2030-07-11', 'ends_on' => '2030-07-30']);

        $this->getJson('/api/announcements/active')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.message', 'ma ér véget')
            ->assertJsonPath('0.starts_on', '2030-07-05')
            ->assertJsonPath('1.message', 'ma kezdődik');
    }

    public function test_admin_can_create_update_list_and_delete(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $id = $this->postJson('/api/announcements', [
            'message' => '  2 hét szabadság, következő sütés ünnepek után  ',
            'starts_on' => '2030-07-08',
            'ends_on' => '2030-07-22',
        ])->assertCreated()
            ->assertJsonPath('message', '2 hét szabadság, következő sütés ünnepek után')
            ->json('id');

        $this->putJson("/api/announcements/{$id}", [
            'message' => 'Szabadság', 'starts_on' => '2030-07-08', 'ends_on' => '2030-07-15',
        ])->assertOk()->assertJsonPath('ends_on', '2030-07-15');

        $this->getJson('/api/announcements')->assertOk()->assertJsonCount(1)->assertJsonPath('0.message', 'Szabadság');

        $this->deleteJson("/api/announcements/{$id}")->assertNoContent();
        $this->assertDatabaseMissing('announcements', ['id' => $id]);
    }

    public function test_validation_rejects_end_before_start_and_empty_message(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $this->postJson('/api/announcements', [
            'message' => '   ', 'starts_on' => '2030-07-10', 'ends_on' => '2030-07-09',
        ])->assertStatus(422)->assertJsonValidationErrors(['message', 'ends_on']);
    }

    public function test_non_admin_cannot_manage(): void
    {
        $this->getJson('/api/announcements')->assertUnauthorized();

        Sanctum::actingAs($this->makeUser('user'));
        $this->postJson('/api/announcements', [
            'message' => 'x', 'starts_on' => '2030-07-10', 'ends_on' => '2030-07-10',
        ])->assertUnauthorized();
        $this->getJson('/api/announcements')->assertUnauthorized();
    }
}
