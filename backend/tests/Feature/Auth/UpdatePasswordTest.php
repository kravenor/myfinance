<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Tests\TestCase;

class UpdatePasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_change_password_with_correct_current_password(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('OldPassword123!'),
        ]);

        $response = $this->actingAs($user)->putJson('/api/auth/password', [
            'current_password' => 'OldPassword123!',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ]);

        $response->assertOk();
        $this->assertTrue(Hash::check('NewPassword123!', $user->fresh()->password));
    }

    public function test_user_cannot_change_password_with_wrong_current_password(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('OldPassword123!'),
        ]);

        $response = $this->actingAs($user)->putJson('/api/auth/password', [
            'current_password' => 'wrong',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ]);

        $response->assertUnprocessable();
        $this->assertTrue(Hash::check('OldPassword123!', $user->fresh()->password));
    }

    public function test_current_password_guesses_are_rate_limited(): void
    {
        $user = User::factory()->create(['password' => Hash::make('OldPassword123!')]);
        $guess = ['current_password' => 'wrong', 'password' => 'NewPassword123!', 'password_confirmation' => 'NewPassword123!'];

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($user)->putJson('/api/auth/password', $guess)->assertUnprocessable();
        }

        $this->actingAs($user)->putJson('/api/auth/password', ['current_password' => 'OldPassword123!'] + $guess)
            ->assertTooManyRequests();
    }

    public function test_leaked_password_is_rejected_in_production(): void
    {
        // Solo il validator: una richiesta HTTP in production attiverebbe TrustHosts, che fissa gli host per tutti i test seguenti.
        $this->app['env'] = 'production';
        $leaked = strtoupper(sha1('NewPassword123!'));
        Http::fake(['api.pwnedpasswords.com/range/'.substr($leaked, 0, 5) => Http::response(substr($leaked, 5).":42\r\n")]);

        $validator = Validator::make(['password' => 'NewPassword123!'], ['password' => Password::defaults()]);

        $this->assertStringContainsString('comparsa in una fuga di dati', $validator->errors()->first('password'));
    }
}
