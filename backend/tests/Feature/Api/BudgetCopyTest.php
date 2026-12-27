<?php

namespace Tests\Feature\Api;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\ExchangeRate;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetCopyTest extends TestCase
{
    use RefreshDatabase;

    private const DECEMBER_TO_JANUARY = ['from_year' => 2026, 'from_month' => 12, 'to_year' => 2027, 'to_month' => 1];

    public function test_requires_authentication(): void
    {
        $this->postJson('/api/budgets/copy', self::DECEMBER_TO_JANUARY)->assertUnauthorized();
    }

    public function test_copies_missing_budgets_and_keeps_existing_ones(): void
    {
        $user = User::factory()->create();
        [$food, $home] = Category::factory()->count(2)->for($user)->create(['type' => 'expense']);
        $this->budget($user, $food, 2026, 12, 300);
        $this->budget($user, $home, 2026, 12, 800);
        $this->budget($user, $home, 2027, 1, 750);

        $other = User::factory()->create();
        $this->budget($other, Category::factory()->for($other)->create(['type' => 'expense']), 2026, 12, 999);

        $this->actingAs($user)->postJson('/api/budgets/copy', self::DECEMBER_TO_JANUARY)
            ->assertOk()->assertExactJson(['data' => ['created' => 1]]);

        $this->assertDatabaseHas('budgets', ['user_id' => $user->id, 'category_id' => $food->id, 'year' => 2027, 'month' => 1, 'amount' => 300]);
        $this->assertDatabaseHas('budgets', ['user_id' => $user->id, 'category_id' => $home->id, 'year' => 2027, 'month' => 1, 'amount' => 750]);
        $this->assertSame(1, Budget::withoutGlobalScopes()->where('user_id', $other->id)->count());

        $this->postJson('/api/budgets/copy', self::DECEMBER_TO_JANUARY)->assertExactJson(['data' => ['created' => 0]]);
    }

    public function test_validates_the_periods(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson('/api/budgets/copy', [...self::DECEMBER_TO_JANUARY, 'to_month' => 13])
            ->assertUnprocessable()->assertJsonValidationErrors('to_month');
    }

    public function test_spent_is_converted_to_the_user_currency(): void
    {
        ExchangeRate::create(['date' => '2026-01-01', 'currency' => 'USD', 'rate' => 2]);
        $user = User::factory()->create(['currency' => 'EUR']);
        $category = Category::factory()->for($user)->create(['type' => 'expense']);
        $this->budget($user, $category, 2026, 6, 100);
        $account = Account::factory()->for($user)->create(['currency' => 'USD']);
        Transaction::factory()->for($user)->for($account, 'account')->create([
            'category_id' => $category->id, 'amount' => 100, 'currency' => 'USD', 'occurred_at' => '2026-06-10',
        ]);

        $this->actingAs($user);
        // 100 $ sono 50 €: metà del budget, nessun avviso.
        $this->getJson('/api/budgets?year=2026&month=6')->assertJsonPath('data.0.spent', '50.00');
        $this->getJson('/api/budgets/alerts?year=2026&month=6')->assertJsonCount(0, 'data');
    }

    private function budget(User $user, Category $category, int $year, int $month, int $amount): void
    {
        Budget::factory()->for($user)->for($category)->create(compact('year', 'month', 'amount'));
    }
}
