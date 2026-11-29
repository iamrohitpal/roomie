<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\Group;
use App\Models\Roommate;
use App\Models\User;
use App\Services\FirebaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class ApiV1Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Mock FirebaseService so tests don't make external HTTP calls
        $mock = Mockery::mock(FirebaseService::class);
        $mock->shouldReceive('notifyGroup')->andReturn(true);
        $this->app->instance(FirebaseService::class, $mock);
    }

    public function test_otp_auth_flow_and_profile_update(): void
    {
        $sendRes = $this->postJson('/api/v1/auth/send-otp', ['phone' => '9876543210']);
        $sendRes->assertOk()->assertJsonStructure(['message', 'phone', 'debug_otp']);

        $otp = $sendRes->json('debug_otp');

        $badRes = $this->postJson('/api/v1/auth/verify-otp', [
            'phone' => '9876543210',
            'otp' => '000000',
        ]);
        $badRes->assertStatus(422);

        $verifyRes = $this->postJson('/api/v1/auth/verify-otp', [
            'phone' => '9876543210',
            'otp' => $otp,
        ]);
        $verifyRes->assertOk()
            ->assertJsonPath('needs_profile_setup', true)
            ->assertJsonStructure(['token', 'user', 'groups']);

        $token = $verifyRes->json('token');

        $profileRes = $this->withToken($token)->postJson('/api/v1/auth/profile', [
            'name' => 'Rohit Pal',
        ]);
        $profileRes->assertOk()->assertJsonPath('user.name', 'Rohit Pal');

        $meRes = $this->withToken($token)->getJson('/api/v1/auth/me');
        $meRes->assertOk()->assertJsonPath('user.name', 'Rohit Pal');

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
    }

    public function test_group_creation_join_clear_and_csv_export(): void
    {
        $owner = User::create(['phone' => '9000000001', 'name' => 'Owner']);
        $member = User::create(['phone' => '9000000002', 'name' => 'Member']);

        Sanctum::actingAs($owner);
        $createRes = $this->postJson('/api/v1/groups', ['name' => 'Flat 402']);
        $createRes->assertCreated()->assertJsonPath('group.is_owner', true);

        $groupId = $createRes->json('group.id');
        $inviteCode = $createRes->json('group.invite_code');

        Sanctum::actingAs($member);
        $this->postJson('/api/v1/groups/join', ['invite_code' => 'INVALID'])->assertStatus(422);

        $joinRes = $this->postJson('/api/v1/groups/join', ['invite_code' => $inviteCode]);
        $joinRes->assertOk()
            ->assertJsonPath('already_member', false)
            ->assertJsonPath('group.id', $groupId);

        // Non-owner cannot clear data
        $this->postJson("/api/v1/groups/{$groupId}/clear-data")->assertStatus(403);

        // Owner can clear data and export CSV
        Sanctum::actingAs($owner);
        $this->postJson("/api/v1/groups/{$groupId}/clear-data")->assertOk();
        $this->get("/api/v1/groups/{$groupId}/export-csv")->assertOk();
    }

    public function test_expenses_splits_edit_window_delete_and_settlements(): void
    {
        $owner = User::create(['phone' => '9111111111', 'name' => 'Alice']);
        $member = User::create(['phone' => '9222222222', 'name' => 'Bob']);

        $group = Group::create([
            'name' => 'Villa 12',
            'invite_code' => 'VILLA1',
            'created_by' => $owner->id,
        ]);
        $group->users()->attach($owner->id, ['role' => 'admin']);
        $group->users()->attach($member->id, ['role' => 'member']);

        $r1 = Roommate::create(['group_id' => $group->id, 'user_id' => $owner->id, 'name' => 'Alice', 'phone' => $owner->phone]);
        $r2 = Roommate::create(['group_id' => $group->id, 'user_id' => $member->id, 'name' => 'Bob', 'phone' => $member->phone]);

        Sanctum::actingAs($owner);
        $headers = ['X-Group-Id' => (string) $group->id];

        // Mismatched splits fail
        $this->withHeaders($headers)->postJson('/api/v1/expenses', [
            'description' => 'Dinner',
            'amount' => 500,
            'date' => '2026-11-29',
            'splits' => [$r1->id => 200, $r2->id => 200],
        ])->assertStatus(422);

        // Valid expense
        $expRes = $this->withHeaders($headers)->postJson('/api/v1/expenses', [
            'description' => 'Groceries',
            'amount' => 600,
            'date' => '2026-11-29',
            'category' => 'Food',
            'splits' => [$r1->id => 300, $r2->id => 300],
        ]);
        $expRes->assertCreated()->assertJsonPath('expense.can_edit', true);
        $expenseId = $expRes->json('expense.id');

        // Dashboard reflects balances
        $dashRes = $this->withHeaders($headers)->getJson('/api/v1/dashboard');
        $dashRes->assertOk()
            ->assertJsonPath('total_spending', 600)
            ->assertJsonPath('my_balance', 300);

        // Member cannot edit owner's expense and cannot delete it
        Sanctum::actingAs($member);
        $this->withHeaders($headers)->putJson("/api/v1/expenses/{$expenseId}", [
            'description' => 'Hacked',
            'amount' => 600,
            'date' => '2026-11-29',
            'splits' => [$r1->id => 300, $r2->id => 300],
        ])->assertStatus(403);
        $this->withHeaders($headers)->deleteJson("/api/v1/expenses/{$expenseId}")->assertStatus(403);

        // Settlement reduces balance
        $this->withHeaders($headers)->postJson('/api/v1/settlements', [
            'sender_id' => $r2->id,
            'receiver_id' => $r1->id,
            'amount' => 300,
            'date' => '2026-11-29',
        ])->assertCreated();

        Sanctum::actingAs($owner);
        $dashAfter = $this->withHeaders($headers)->getJson('/api/v1/dashboard');
        $dashAfter->assertOk()->assertJsonPath('my_balance', 0);

        // Owner can edit within 10 min, and cannot after 11 min
        $this->withHeaders($headers)->putJson("/api/v1/expenses/{$expenseId}", [
            'description' => 'Updated Groceries',
            'amount' => 600,
            'date' => '2026-11-29',
            'splits' => [$r1->id => 300, $r2->id => 300],
        ])->assertOk();

        Expense::where('id', $expenseId)->update(['created_at' => now()->subMinutes(12)]);
        $this->withHeaders($headers)->putJson("/api/v1/expenses/{$expenseId}", [
            'description' => 'Too Late',
            'amount' => 600,
            'date' => '2026-11-29',
            'splits' => [$r1->id => 300, $r2->id => 300],
        ])->assertStatus(403);

        // Owner can delete
        $this->withHeaders($headers)->deleteJson("/api/v1/expenses/{$expenseId}")->assertOk();
    }

    public function test_fcm_token_update_and_delete(): void
    {
        $user = User::create(['phone' => '9333333333', 'name' => 'FCM User']);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/fcm-token', ['token' => 'device-token-123'])->assertOk();
        $this->assertEquals('device-token-123', $user->fresh()->fcm_token);

        $this->postJson('/api/v1/fcm-token/delete')->assertOk();
        $this->assertNull($user->fresh()->fcm_token);
    }
}
