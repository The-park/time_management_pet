<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FormProtectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_login_without_a_captcha_answer(): void
    {
        $user = User::factory()->create([
            'email' => 'person@gmail.com',
            'password' => Hash::make('secret-password'),
            'status' => 'active',
        ]);

        $response = $this->post('/login', [
            'email' => 'person@gmail.com',
            'password' => 'secret-password',
        ]);

        $response->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_user_can_register_without_a_captcha_answer(): void
    {
        $response = $this->post('/register', [
            'name' => 'New User',
            'email' => 'new-user@gmail.com',
            'password' => 'Password123!Secure',
            'password_confirmation' => 'Password123!Secure',
            'timezone' => 'UTC',
            'end_of_day_time' => '22:00',
            'wake_up_time' => '07:00',
        ]);

        $response->assertRedirect('/');
        $this->assertDatabaseHas('users', ['email' => 'new-user@gmail.com']);
    }

    public function test_contact_form_accepts_a_message_without_a_captcha_answer(): void
    {
        $response = $this->post('/contact', [
            'name' => 'Person',
            'email' => 'person@gmail.com',
            'category' => 'bug',
            'message' => 'This is a valid contact message.',
        ]);

        $response->assertRedirect(route('contact.show'));
        $this->assertDatabaseHas('contact_messages', ['email' => 'person@gmail.com']);
    }

    public function test_auth_and_contact_views_have_no_captcha_fields(): void
    {
        foreach (['/login', '/register', '/contact'] as $uri) {
            $this->get($uri)
                ->assertOk()
                ->assertDontSee('data-captcha-widget', false)
                ->assertDontSee('captcha_answer', false);
        }
    }

    public function test_captcha_endpoints_are_removed_but_rate_limiters_remain(): void
    {
        $this->get('/captcha/refresh')->assertNotFound();

        $routes = app('router')->getRoutes();
        $this->assertContains('throttle:register', $routes->getByName('register.store')->middleware());
        $this->assertContains('throttle:password-reset', $routes->getByName('password.email')->middleware());
        $this->assertSame('verification.send', config('fortify.limiters.verification'));
    }
}
