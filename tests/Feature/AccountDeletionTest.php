<?php

namespace Tests\Feature;

use App\Models\ContactMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_deletion_anonymizes_contact_data_and_removes_owned_sessions(): void
    {
        $user = User::factory()->create(['password' => Hash::make('secret-password')]);
        $other = User::factory()->create();
        ContactMessage::create([
            'user_id' => $user->id,
            'name' => 'Sensitive Name',
            'email' => 'sensitive@example.com',
            'phone' => '+1 555 0100',
            'category' => 'bug',
            'message' => 'Sensitive diagnostic content',
            'ip' => '192.0.2.10',
            'user_agent' => 'Sensitive Agent',
            'status' => 'new',
        ]);
        foreach ([$user->id, $user->id, $other->id] as $index => $userId) {
            DB::table('sessions')->insert([
                'id' => "session_{$index}_{$userId}",
                'user_id' => $userId,
                'ip_address' => '192.0.2.1',
                'user_agent' => 'Test',
                'payload' => 'serialized',
                'last_activity' => time(),
            ]);
        }

        $response = $this->actingAs($user)->delete('/settings/account', [
            'password' => 'secret-password',
            'confirm_text' => 'delete my account',
        ]);

        $response->assertRedirect('/')->assertSessionHas('clear_local_data', true);
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseHas('contact_messages', [
            'user_id' => null,
            'name' => 'Deleted user',
            'email' => 'deleted-'.$user->id.'@anonymized.invalid',
            'phone' => null,
            'message' => '[Removed during account deletion]',
            'ip' => null,
            'user_agent' => null,
        ]);
        $this->assertDatabaseMissing('contact_messages', ['email' => 'sensitive@example.com']);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $other->id)->count());
    }
}
