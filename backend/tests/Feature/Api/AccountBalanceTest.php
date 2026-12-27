<?php

namespace Tests\Feature\Api;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\ExchangeRate;
use App\Models\RecurringTransaction;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountBalanceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 12:00:00');
        $this->user = User::factory()->create(['currency' => 'EUR']);
        $this->actingAs($this->user);
    }

    public function test_index_exposes_todays_balance_only_on_request(): void
    {
        $account = $this->account(['initial_balance' => 100]);
        $this->transaction($account, 'income', 50, '2026-06-10');
        $this->transaction($account, 'expense', 20, '2026-06-15');
        // Già registrata ma non ancora avvenuta: non è nel saldo di oggi.
        $this->transaction($account, 'expense', 70, '2026-06-20');

        $this->getJson('/api/accounts?with_balance=1')->assertOk()->assertJsonPath('data.0.balance', '130.00');
        $this->getJson('/api/accounts')->assertOk()->assertJsonMissingPath('data.0.balance');
    }

    public function test_balance_is_converted_to_the_user_currency(): void
    {
        ExchangeRate::create(['date' => '2026-06-01', 'currency' => 'USD', 'rate' => 2]);
        $this->account(['currency' => 'USD', 'initial_balance' => 100]);

        $this->getJson('/api/accounts?with_balance=1')
            ->assertJsonPath('data.0.balance', '100.00')
            ->assertJsonPath('data.0.balance_base', '50.00');
    }

    public function test_excluded_account_does_not_count_in_net_worth(): void
    {
        $this->account(['initial_balance' => 1000]);
        $excluded = $this->account(['initial_balance' => 300, 'include_in_net_worth' => false]);
        $this->transaction($excluded, 'income', 40, '2026-05-10');

        $this->getJson('/api/reports/summary')->assertJsonPath('data.net_worth', '1000.00')->assertJsonCount(2, 'data.accounts');
        $points = $this->getJson('/api/reports/net-worth')->assertOk()->json('data');
        $this->assertSame(['1000.00'], array_values(array_unique(array_column($points, 'net_worth'))));
    }

    public function test_archived_account_still_counts_in_net_worth(): void
    {
        $this->account(['initial_balance' => 1000]);
        $this->account(['initial_balance' => 300, 'is_archived' => true]);

        $this->getJson('/api/reports/summary')->assertJsonPath('data.net_worth', '1300.00');
    }

    public function test_net_worth_series_accumulates_movements_and_transfers(): void
    {
        ExchangeRate::create(['date' => '2026-01-01', 'currency' => 'USD', 'rate' => 2]);
        $bank = $this->account(['initial_balance' => 1000]);
        $foreign = $this->account(['initial_balance' => 0, 'currency' => 'USD']);
        $this->transaction($bank, 'expense', 100, '2026-04-30');
        $this->transaction($bank, 'income', 30, '2026-05-01');
        $this->transaction($bank, 'transfer', 200, '2026-06-02', ['transfer_account_id' => $foreign->id, 'transfer_amount' => 380]);

        $points = collect($this->getJson('/api/reports/net-worth?from=2026-03-01&to=2026-06-30')->json('data'));

        // Giugno: 730 € sul conto + 380 $ a 0,5 = 920 €.
        $this->assertSame(
            ['2026-03' => '1000.00', '2026-04' => '900.00', '2026-05' => '930.00', '2026-06' => '920.00'],
            $points->pluck('net_worth', 'period')->all(),
        );
    }

    public function test_archiving_the_primary_account_moves_the_flag_to_an_active_one(): void
    {
        // Date distinte: il sostituto è il più vecchio, e il più vecchio qui è archiviato.
        $primary = $this->account(['created_at' => '2026-01-01']);
        $archived = $this->account(['is_archived' => true, 'created_at' => '2026-01-02']);
        $active = $this->account(['created_at' => '2026-01-03']);
        $this->assertTrue($primary->fresh()->is_primary);

        $this->patchJson("/api/accounts/{$primary->id}", ['is_archived' => true])->assertOk()->assertJsonPath('data.is_primary', false);

        $this->assertFalse($archived->fresh()->is_primary);
        $this->assertTrue($active->fresh()->is_primary);
    }

    public function test_deleting_the_primary_account_never_promotes_an_archived_one(): void
    {
        $primary = $this->account();
        $archived = $this->account(['is_archived' => true]);

        $this->deleteJson("/api/accounts/{$primary->id}")->assertNoContent();
        $this->assertFalse($archived->fresh()->is_primary);
    }

    public function test_summary_shows_the_same_balance_as_the_accounts_page(): void
    {
        $account = $this->account(['initial_balance' => 100]);
        $this->transaction($account, 'expense', 70, '2026-06-20');

        $this->getJson('/api/reports/summary')
            ->assertJsonPath('data.expense', '70.00')
            ->assertJsonPath('data.accounts.0.balance', '100.00')
            ->assertJsonPath('data.net_worth', '100.00');
        // A periodo finito vale la fine del periodo, non oggi.
        $this->getJson('/api/reports/summary?from=2026-05-01&to=2026-05-31')->assertJsonPath('data.net_worth', '100.00');
    }

    public function test_as_of_uses_the_client_day(): void
    {
        $account = $this->account();
        $this->transaction($account, 'income', 5, '2026-06-16');

        $this->getJson('/api/accounts?with_balance=1')->assertJsonPath('data.0.balance', '0.00');
        $this->getJson('/api/accounts?with_balance=1&as_of=2026-06-16')->assertJsonPath('data.0.balance', '5.00');
        $this->getJson('/api/reports/summary?as_of=2026-06-16')->assertJsonPath('data.net_worth', '5.00');
        $this->getJson('/api/accounts?with_balance=1&as_of=abc')->assertUnprocessable();
    }

    public function test_net_worth_series_follows_the_financial_month(): void
    {
        $this->user->update(['month_start_day' => 10]);
        $account = $this->account(['initial_balance' => 100]);
        // Il 5 giugno appartiene al mese di maggio (10/5 - 9/6).
        $this->transaction($account, 'income', 50, '2026-06-05');
        $this->transaction($account, 'income', 7, '2026-06-10');

        $points = collect($this->getJson('/api/reports/net-worth?from=2026-04-10&to=2026-07-09')->json('data'));
        $this->assertSame(['2026-04' => '100.00', '2026-05' => '150.00', '2026-06' => '157.00'], $points->pluck('net_worth', 'period')->all());
    }

    public function test_projection_ignores_flows_of_excluded_accounts(): void
    {
        $this->account(['initial_balance' => 1000]);
        $excluded = $this->account(['include_in_net_worth' => false]);
        $this->recurring($excluded, 'income', 200);
        $this->transaction($excluded, 'income', 300, '2026-05-10');

        $points = $this->projection();
        $this->assertSame(['200.00', '200.00'], array_column($points, 'income'));
        $this->assertSame(['1000.00', '1000.00'], array_column($points, 'projected_net_worth'));
        $this->assertSame(['1000.00', '1000.00'], array_column($points, 'projected_net_worth_with_history'));
        $this->assertSame('300.00', $points[0]['historical_net']);
    }

    public function test_projection_counts_transfers_leaving_the_net_worth(): void
    {
        $bank = $this->account(['initial_balance' => 1000]);
        $savings = $this->account();
        $excluded = $this->account(['include_in_net_worth' => false]);
        $this->recurring($bank, 'transfer', 100, $excluded);
        $this->recurring($bank, 'transfer', 40, $savings);
        $this->transaction($bank, 'transfer', 10, '2026-05-10', ['transfer_account_id' => $excluded->id]);

        $points = $this->projection();
        // 990 di partenza, -100 al mese; lo storico toglie altri 10.
        $this->assertSame(['890.00', '790.00'], array_column($points, 'projected_net_worth'));
        $this->assertSame(['880.00', '770.00'], array_column($points, 'projected_net_worth_with_history'));
        $this->assertSame(['0.00', '0.00'], array_column($points, 'expense'));
    }

    public function test_transaction_totals_of_an_account_explain_its_balance(): void
    {
        ExchangeRate::create(['date' => '2026-01-01', 'currency' => 'USD', 'rate' => 2]);
        $bank = $this->account(['initial_balance' => 50]);
        $foreign = $this->account(['currency' => 'USD']);
        $this->transaction($bank, 'expense', 10, '2026-06-01');
        $this->transaction($foreign, 'transfer', 60, '2026-06-02', ['transfer_account_id' => $bank->id, 'transfer_amount' => 29]);
        $this->transaction($bank, 'transfer', 5, '2026-06-03', ['transfer_account_id' => $foreign->id]);

        // 50 - 10 + 29 - 5 = 64, il saldo del conto.
        $this->getJson("/api/transactions/summary?account_id={$bank->id}")
            ->assertJsonPath('data.count', 3)->assertJsonPath('data.net', '-10.00')->assertJsonPath('data.transfers', '24.00');
        $balances = collect($this->getJson('/api/accounts?with_balance=1')->json('data'))->pluck('balance', 'id');
        $this->assertSame('64.00', $balances[$bank->id]);
        $this->getJson('/api/transactions/summary')->assertJsonPath('data.transfers', null);
    }

    public function test_report_totals_match_the_linked_transactions(): void
    {
        $this->user->update(['month_start_day' => 27]);
        $account = $this->account();
        $parent = Category::factory()->for($this->user)->create(['type' => 'expense']);
        $child = Category::factory()->for($this->user)->create(['type' => 'expense', 'parent_id' => $parent->id]);
        $tag = Tag::factory()->for($this->user)->create();
        foreach ([[$parent->id, 10, '2026-05-27'], [$child->id, 20, '2026-06-26'], [null, 40, '2026-06-10'], [$parent->id, 80, '2026-06-27']] as [$category, $amount, $date]) {
            $this->transaction($account, 'expense', $amount, $date, ['category_id' => $category]);
        }
        Transaction::query()->where('amount', 20)->sole()->tags()->attach($tag);
        Budget::create(['category_id' => $parent->id, 'year' => 2026, 'month' => 6, 'amount' => 100]);

        $period = 'type=expense&from=2026-05-27&to=2026-06-26';
        $linked = fn (string $query) => $this->getJson("/api/transactions/summary?{$period}&{$query}")->assertOk()->json('data.expense');

        $rows = $this->getJson("/api/reports/by-category?{$period}")->json('data');
        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertSame($row['total'], $linked('category_id='.($row['category_id'] ?? 'none')));
        }
        $this->assertSame($this->getJson("/api/reports/by-tag?{$period}")->json('data.0.total'), $linked("tag_id={$tag->id}"));

        $budget = $this->getJson('/api/budgets?year=2026&month=6')->json('data.0');
        // Con inizio il 27 il budget di giugno va dal 27/6 al 26/7.
        $spent = $this->getJson("/api/transactions/summary?type=expense&from=2026-06-27&to=2026-07-26&category_id={$parent->id}&subcategories=1")->json('data.expense');
        $this->assertEqualsWithDelta((float) $budget['spent'], (float) $spent, 0.001);
    }

    public function test_invalid_dates_are_rejected_not_a_server_error(): void
    {
        $this->getJson('/api/transactions?from=abc')->assertUnprocessable();
        $this->getJson('/api/transactions/summary?to=abc')->assertUnprocessable();
    }

    public function test_an_archived_account_cannot_become_primary(): void
    {
        $primary = $this->account();
        $archived = $this->account(['is_archived' => true]);

        $this->patchJson("/api/accounts/{$archived->id}", ['is_primary' => true])->assertOk()->assertJsonPath('data.is_primary', false);
        $this->assertTrue($primary->fresh()->is_primary);
    }

    /** @param  array<string, mixed>  $attributes */
    private function account(array $attributes = []): Account
    {
        return Account::factory()->for($this->user)->create([
            'type' => 'bank', 'currency' => 'EUR', 'initial_balance' => 0, 'is_archived' => false, ...$attributes,
        ]);
    }

    private function recurring(Account $account, string $type, float $amount, ?Account $to = null): void
    {
        RecurringTransaction::factory()->for($this->user)->for($account, 'account')->create([
            'type' => $type, 'amount' => $amount, 'transfer_account_id' => $to?->id,
            'starts_on' => '2026-06-24', 'next_run_at' => '2026-06-24',
        ]);
    }

    /** @return array<int, array<string, string>> */
    private function projection(): array
    {
        return $this->getJson('/api/reports/cash-flow-forecast?months=2')->assertOk()->json('data');
    }

    /** @param  array<string, mixed>  $attributes */
    private function transaction(Account $account, string $type, float $amount, string $date, array $attributes = []): void
    {
        Transaction::factory()->for($this->user)->for($account, 'account')->create([
            'type' => $type, 'amount' => $amount, 'occurred_at' => $date, 'currency' => $account->currency, ...$attributes,
        ]);
    }
}
