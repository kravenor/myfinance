<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_login_with_valid_credentials(): void
    {
        $user = User::factory()->create([
            'email' => 'mario@example.com',
            'password' => Hash::make('Password123!'),
        ]);

        $response = $this->postJson('/api/auth/login', [
            'email' => 'mario@example.com',
            'password' => 'Password123!',
        ]);

        $response->assertOk()->assertJsonPath('data.email', 'mario@example.com');
        $this->assertAuthenticatedAs($user);
    }

    public function test_user_cannot_login_with_wrong_password(): void
    {
        User::factory()->create([
            'email' => 'mario@example.com',
            'password' => Hash::make('Password123!'),
        ]);

        $response = $this->postJson('/api/auth/login', [
            'email' => 'mario@example.com',
            'password' => 'wrong',
        ]);

        $response->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertGuest();
    }

    public function test_remember_flag_issues_a_persistent_recaller_token(): void
    {
        User::factory()->create([
            'email' => 'mario@example.com',
            'password' => Hash::make('Password123!'),
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'mario@example.com',
            'password' => 'Password123!',
            'remember' => true,
        ])->assertOk();

        $this->assertTrue(Cookie::hasQueued(Auth::guard('web')->getRecallerName()));
    }

    public function test_login_without_remember_does_not_queue_a_recaller_cookie(): void
    {
        User::factory()->create([
            'email' => 'mario@example.com',
            'password' => Hash::make('Password123!'),
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'mario@example.com',
            'password' => 'Password123!',
        ])->assertOk();

        $this->assertFalse(Cookie::hasQueued(Auth::guard('web')->getRecallerName()));
    }

    public function test_login_requires_email_and_password(): void
    {
        $response = $this->postJson('/api/auth/login', []);

        $response->assertUnprocessable()->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_login_is_limited_per_email_across_ips(): void
    {
        User::factory()->create(['email' => 'mario@example.com', 'password' => Hash::make('Password123!')]);
        $this->freezeTime();

        // Un IP diverso per tentativo: il limite email+IP non scatta, quello per sola email sì.
        for ($i = 1; $i <= 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->postJson('/api/auth/login', ['email' => 'mario@example.com', 'password' => 'wrong'])
                ->assertJsonValidationErrors(['email' => __('auth.failed')]);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->postJson('/api/auth/login', ['email' => 'mario@example.com', 'password' => 'Password123!'])
            ->assertJsonValidationErrors(['email' => 'Troppi tentativi di accesso. Riprova tra 15 minuti.']);
        $this->assertGuest();
    }
}
