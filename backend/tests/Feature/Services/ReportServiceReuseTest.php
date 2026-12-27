<?php

namespace Tests\Feature\Services;

use App\Models\Account;
use App\Models\ExchangeRate;
use App\Models\InvestmentHolding;
use App\Models\InvestmentTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** `notifications:scan` usa una sola istanza per tutti gli utenti: niente deve passare dall'uno all'altro. */
class ReportServiceReuseTest extends TestCase
{
    use RefreshDatabase;

    public function test_currency_and_month_start_follow_the_authenticated_user(): void
    {
        ExchangeRate::create(['date' => '2026-01-01', 'currency' => 'USD', 'rate' => 2]);
        $reports = app(ReportService::class);
        $from = Carbon::parse('2026-05-01');
        $to = Carbon::parse('2026-06-30');

        $this->actingAs($this->userWithExpense(['currency' => 'EUR', 'month_start_day' => 1]));
        $this->assertSame('EUR', $reports->periodComparison($to, 'month')['base_currency']);
        $this->assertSame('100.00', $this->expenses($reports->timeline($from, $to))['2026-06']);

        $this->actingAs($this->userWithExpense(['currency' => 'USD', 'month_start_day' => 27]));
        $this->assertSame('USD', $reports->periodComparison($to, 'month')['base_currency']);
        // 100 € = 200 $; il 10/6 con inizio il 27 appartiene al mese di maggio.
        $this->assertSame('200.00', $this->expenses($reports->timeline($from, $to))['2026-05']);
    }

    public function test_past_holdings_values_belong_to_the_authenticated_user(): void
    {
        $this->travelTo('2026-06-15');
        $reports = app(ReportService::class);
        $past = Carbon::parse('2026-05-31');

        foreach ([2, 3] as $quantity) {
            $user = User::factory()->create(['currency' => 'EUR']);
            $holding = InvestmentHolding::factory()->for($user)
                ->for(Account::factory()->for($user)->create(['type' => 'investment', 'currency' => 'EUR', 'initial_balance' => 0]), 'account')
                ->create(['quantity' => 50, 'avg_cost' => 10, 'last_price' => null, 'last_price_at' => null]);
            InvestmentTransaction::factory()->for($user)->create([
                'investment_holding_id' => $holding->id, 'occurred_at' => '2026-04-10', 'quantity' => $quantity, 'price' => 10, 'fees' => 0,
            ]);

            $this->actingAs($user);
            $this->assertSame(number_format($quantity * 10, 2, '.', ''), $reports->balances($past)[0]['balance']);
        }
    }

    /** @param  array<string, mixed>  $attributes */
    private function userWithExpense(array $attributes): User
    {
        $user = User::factory()->create($attributes);
        Transaction::factory()->for($user)->for(Account::factory()->for($user), 'account')->create([
            'amount' => 100, 'currency' => 'EUR', 'occurred_at' => '2026-06-10',
        ]);

        return $user;
    }

    /**
     * @param  array<int, array<string, mixed>>  $timeline
     * @return array<string, string>
     */
    private function expenses(array $timeline): array
    {
        return array_column($timeline, 'expense', 'period');
    }
}
