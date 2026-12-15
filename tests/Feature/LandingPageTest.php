<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LandingPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_homepage_explains_the_product_and_offers_clear_next_steps(): void
    {
        $response = $this->get('/');

        $response->assertOk()
            ->assertSee('Personal time accountability', false)
            ->assertSee('See where your time goes.', false)
            ->assertSee('Build a day you’re proud of.', false)
            ->assertSee('Example day', false)
            ->assertSee('Everything you need to understand your day', false)
            ->assertSee('Understand first. Improve second.', false)
            ->assertSee('Accountability, not surveillance.', false)
            ->assertSee('Create your free account', false)
            ->assertSee('Try the 1-hour timer', false)
            ->assertSee('landing-shell', false)
            ->assertSee('id="how-it-works"', false)
            ->assertSee('id="custom-countdown"', false)
            ->assertSee('data-cc-start', false)
            ->assertDontSee('Time Management Pet mascot', false);
    }

    public function test_landing_ctas_point_to_registration_login_and_timer(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('href="'.route('register').'"', false)
            ->assertSee('href="'.route('login').'"', false)
            ->assertSee('href="#custom-countdown"', false);
    }

    public function test_authenticated_dashboard_does_not_use_the_guest_landing_shell(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertDontSee('Personal time accountability', false)
            ->assertDontSee('landing-shell', false)
            ->assertDontSee('Example day', false)
            ->assertSee('Dashboard', false);
    }

    public function test_landing_styles_include_mobile_and_reduced_motion_rules(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));

        expect($css)
            ->toContain('@media (max-width: 640px)')
            ->toContain('@media (max-width: 960px)')
            ->toContain('@media (prefers-reduced-motion: reduce)')
            ->toContain('.landing-app-widgets > section:not(#custom-countdown)');
    }
}
