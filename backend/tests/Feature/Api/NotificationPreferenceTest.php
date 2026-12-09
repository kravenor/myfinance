<?php

namespace Tests\Feature\Api;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\BudgetThresholdNotification;
use App\Notifications\NotificationAddressChangedNotification;
use App\Notifications\TestEmailNotification;
use App\Services\NotificationScanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class NotificationPreferenceTest extends TestCase
{
    use RefreshDatabase;

    private function sampleAlert(): array
    {
        return [
            'budget_id' => 1, 'category_id' => 1, 'category_name' => 'Spesa', 'category_color' => null,
            'year' => 2026, 'month' => 6, 'amount' => '100.00', 'spent' => '150.00', 'percent' => 150.0, 'status' => 'exceeded',
        ];
    }

    private function budgetSpending(User $user, float $amount, float $spent): void
    {
        $now = Carbon::now();
        $account = Account::factory()->for($user)->create();
        $category = Category::factory()->for($user)->create(['type' => 'expense']);
        Budget::factory()->for($user)->for($category, 'category')->create([
            'year' => $now->year, 'month' => $now->month, 'amount' => $amount,
        ]);
        Transaction::factory()->for($user)->for($account, 'account')->for($category, 'category')->create([
            'type' => 'expense', 'amount' => $spent, 'occurred_at' => $now->toDateString(),
        ]);
    }

    public function test_me_includes_default_preferences(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.notification_preferences.email', true)
            ->assertJsonPath('data.notification_preferences.budget_threshold', 80);
    }

    public function test_update_merges_and_persists_preferences(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->putJson('/api/notification-preferences', ['email' => false, 'budget_threshold' => 70])
            ->assertOk()
            ->assertJsonPath('data.email', false)
            ->assertJsonPath('data.budget_threshold', 70)
            ->assertJsonPath('data.savings_goals', true); // default preservato

        $this->assertFalse($user->fresh()->notificationPreference('email'));
    }

    public function test_update_validates_threshold_and_email(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->putJson('/api/notification-preferences', ['budget_threshold' => 150, 'email_address' => 'nope'])
            ->assertJsonValidationErrors(['budget_threshold', 'email_address']);
    }

    public function test_via_respects_email_preference(): void
    {
        config(['finance.notifications.mail' => true]);
        $notification = new BudgetThresholdNotification($this->sampleAlert());

        $off = User::factory()->create(['notification_preferences' => ['email' => false]]);
        $this->assertSame(['database'], $notification->via($off));

        $on = User::factory()->create(['notification_preferences' => ['email' => true]]);
        $this->assertEqualsCanonicalizing(['database', 'mail'], $notification->via($on));
    }

    public function test_route_notification_for_mail_uses_custom_address(): void
    {
        $notification = new BudgetThresholdNotification($this->sampleAlert());

        $custom = User::factory()->create(['notification_preferences' => ['email_address' => 'custom@example.test']]);
        $this->assertSame('custom@example.test', $custom->routeNotificationForMail($notification));

        $plain = User::factory()->create(['email' => 'account@example.test']);
        $this->assertSame('account@example.test', $plain->routeNotificationForMail($notification));
    }

    public function test_scanner_skips_disabled_type(): void
    {
        config(['finance.notifications.mail' => false]);
        $user = User::factory()->create(['notification_preferences' => ['budget' => false]]);
        $this->budgetSpending($user, 100, 150); // sforato, ma budget disabilitato
        $this->actingAs($user);

        app(NotificationScanner::class)->scan($user);

        $this->assertSame(0, $user->notifications()->count());
    }

    public function test_scanner_respects_custom_budget_threshold(): void
    {
        config(['finance.notifications.mail' => false]);
        // soglia 50%: una spesa al 60% è "warning" (sarebbe "ok" alla soglia di default 80%)
        $user = User::factory()->create(['notification_preferences' => ['budget_threshold' => 50, 'savings_goals' => false]]);
        $this->budgetSpending($user, 100, 60);
        $this->actingAs($user);

        app(NotificationScanner::class)->scan($user);

        $this->assertSame(1, $user->notifications()->where('data->level', 'warning')->count());
    }

    public function test_threshold_100_notifies_only_exceeded_budgets(): void
    {
        config(['finance.notifications.mail' => false]);
        $user = User::factory()->create(['notification_preferences' => ['budget_threshold' => 100, 'savings_goals' => false]]);
        $this->budgetSpending($user, 100, 99);
        $this->actingAs($user);
        $scanner = app(NotificationScanner::class);

        $scanner->scan($user);
        $this->assertSame(0, $user->notifications()->count());

        $this->budgetSpending($user, 100, 150);
        $scanner->scan($user);
        $this->assertSame(0, $user->notifications()->where('data->level', 'warning')->count());
        $this->assertSame(1, $user->notifications()->where('data->level', 'exceeded')->count());
    }

    public function test_test_email_reports_log_mailer_and_sends_with_smtp(): void
    {
        $user = User::factory()->create(['email' => 'mario@example.test']);

        config(['mail.default' => 'log']);
        $this->actingAs($user)->postJson('/api/notification-preferences/test-email')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Il server scrive le email nel log (MAIL_MAILER=log): per ora non arrivano a nessuno.');

        config(['mail.default' => 'array']);
        Notification::fake();
        $this->actingAs($user)->postJson('/api/notification-preferences/test-email')
            ->assertOk()
            ->assertJsonPath('message', 'Email di prova inviata a mario@example.test.');
        Notification::assertSentTo($user, TestEmailNotification::class);
    }

    public function test_changing_the_address_requires_the_password_and_alerts_the_old_one(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'account@example.test', 'password' => Hash::make('Password123!')]);

        $this->actingAs($user)->putJson('/api/notification-preferences', ['email_address' => 'altro@example.test'])
            ->assertJsonValidationErrors('current_password');
        $this->actingAs($user)->putJson('/api/notification-preferences', ['email_address' => 'altro@example.test', 'current_password' => 'sbagliata'])
            ->assertJsonValidationErrors('current_password');
        $this->assertNull($user->fresh()->notificationPreference('email_address'));
        Notification::assertNothingSent();

        $this->actingAs($user)->putJson('/api/notification-preferences', ['email_address' => 'altro@example.test', 'current_password' => 'Password123!'])
            ->assertOk()->assertJsonMissingPath('data.current_password');

        $this->assertSame('altro@example.test', $user->fresh()->notificationPreference('email_address'));
        Notification::assertSentOnDemand(
            NotificationAddressChangedNotification::class,
            fn ($notification, array $channels, object $notifiable) => $notifiable->routes['mail'] === 'account@example.test',
        );
    }

    public function test_password_check_is_throttled(): void
    {
        $user = User::factory()->create(['password' => Hash::make('Password123!')]);

        // Con la sola sessione non si deve poter indovinare la password a 300 tentativi al minuto.
        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($user)->putJson('/api/notification-preferences', ['current_password' => "sbagliata-$i"])
                ->assertUnprocessable();
        }
        $this->actingAs($user)->putJson('/api/notification-preferences', ['current_password' => 'Password123!'])
            ->assertTooManyRequests();
    }

    public function test_other_preferences_and_the_same_address_need_no_password(): void
    {
        Notification::fake();
        $user = User::factory()->create(['notification_preferences' => ['email_address' => 'altro@example.test']]);

        $this->actingAs($user)->putJson('/api/notification-preferences', ['budget' => false, 'email_address' => ' Altro@example.test '])
            ->assertOk();

        Notification::assertNothingSent();
    }
}
