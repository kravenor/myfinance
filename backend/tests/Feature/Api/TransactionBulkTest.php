<?php

namespace Tests\Feature\Api;

use App\Models\Account;
use App\Models\Category;
use App\Models\ExchangeRate;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionBulkTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['currency' => 'EUR']);
        $this->account = Account::factory()->for($this->user)->create(['currency' => 'EUR']);
        $this->actingAs($this->user);
    }

    public function test_requires_authentication(): void
    {
        app('auth')->forgetGuards();
        $this->postJson('/api/transactions/bulk')->assertUnauthorized();
        $this->getJson('/api/transactions/summary')->assertUnauthorized();
    }

    public function test_categorize_skips_incompatible_types(): void
    {
        $category = $this->category();
        $expense = $this->transaction();
        $already = $this->transaction(['category_id' => $category->id]);
        $income = $this->transaction(['type' => 'income']);
        $transfer = $this->transaction(['type' => 'transfer', 'transfer_account_id' => Account::factory()->for($this->user)->create()->id]);

        $this->postJson('/api/transactions/bulk', [
            'action' => 'categorize',
            'ids' => [$expense->id, $already->id, $income->id, $transfer->id],
            'category_id' => $category->id,
        ])->assertOk()->assertExactJson(['data' => ['affected' => 2, 'skipped' => 2]]);

        $this->assertSame($category->id, $expense->fresh()->category_id);
        $this->assertNull($income->fresh()->category_id);
        $this->assertNull($transfer->fresh()->category_id);
    }

    public function test_categorize_with_null_clears_the_category_but_must_be_explicit(): void
    {
        $transaction = $this->transaction(['category_id' => $this->category()->id]);
        $payload = ['action' => 'categorize', 'ids' => [$transaction->id]];

        $this->postJson('/api/transactions/bulk', $payload)->assertUnprocessable()->assertJsonValidationErrors('category_id');
        $this->postJson('/api/transactions/bulk', [...$payload, 'category_id' => null])->assertOk();
        $this->assertNull($transaction->fresh()->category_id);
    }

    public function test_add_tags_keeps_existing_ones(): void
    {
        [$old, $new] = Tag::factory()->count(2)->for($this->user)->create();
        $transaction = $this->transaction();
        $transaction->tags()->attach($old);

        $this->postJson('/api/transactions/bulk', ['action' => 'add_tags', 'ids' => [$transaction->id], 'tag_ids' => [$new->id]])
            ->assertOk()->assertJsonPath('data.affected', 1);

        $this->assertEqualsCanonicalizing([$old->id, $new->id], $transaction->tags()->pluck('tags.id')->all());
    }

    public function test_delete_removes_only_the_selected_ones(): void
    {
        $selected = $this->transaction();
        $kept = $this->transaction();

        $this->postJson('/api/transactions/bulk', ['action' => 'delete', 'ids' => [$selected->id]])->assertOk();

        $this->assertModelMissing($selected);
        $this->assertModelExists($kept);
    }

    public function test_rejects_other_users_data_without_changing_anything(): void
    {
        $other = User::factory()->create();
        $foreign = Transaction::factory()->for($other)->for(Account::factory()->for($other), 'account')->create();
        $own = $this->transaction();

        $this->postJson('/api/transactions/bulk', ['action' => 'delete', 'ids' => [$own->id, $foreign->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('ids');
        $this->assertModelExists($own);
        $this->assertModelExists($foreign);

        $this->postJson('/api/transactions/bulk', [
            'action' => 'categorize', 'ids' => [$own->id], 'category_id' => Category::factory()->for($other)->create()->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('category_id');
        $this->postJson('/api/transactions/bulk', [
            'action' => 'add_tags', 'ids' => [$own->id], 'tag_ids' => [Tag::factory()->for($other)->create()->id],
        ])->assertUnprocessable();
    }

    public function test_rejects_too_many_or_repeated_ids(): void
    {
        $this->postJson('/api/transactions/bulk', ['action' => 'delete', 'ids' => range(1, 201)])
            ->assertUnprocessable()->assertJsonValidationErrors('ids');
        $id = $this->transaction()->id;
        $this->postJson('/api/transactions/bulk', ['action' => 'delete', 'ids' => [$id, $id]])->assertUnprocessable();
    }

    public function test_category_filter_with_and_without_subcategories(): void
    {
        $parent = $this->category();
        $child = $this->category(['parent_id' => $parent->id]);
        $this->transaction(['category_id' => $parent->id]);
        $this->transaction(['category_id' => $child->id]);

        $this->getJson("/api/transactions?category_id={$parent->id}")->assertJsonCount(1, 'data');
        $this->getJson("/api/transactions?category_id={$parent->id}&subcategories=1")->assertJsonCount(2, 'data');
    }

    public function test_uncategorized_filter_excludes_transfers(): void
    {
        $this->transaction(['category_id' => $this->category()->id]);
        $this->transaction(['type' => 'transfer', 'transfer_account_id' => Account::factory()->for($this->user)->create()->id]);
        $expected = $this->transaction();

        $this->getJson('/api/transactions?category_id=none')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $expected->id);
    }

    public function test_summary_follows_the_filters_and_converts_currencies(): void
    {
        ExchangeRate::create(['date' => '2026-01-01', 'currency' => 'USD', 'rate' => 2]);
        $this->transaction(['amount' => 10, 'description' => 'Bar Centrale', 'occurred_at' => '2026-03-01']);
        $this->transaction(['amount' => 10, 'currency' => 'USD', 'description' => 'Bar Broadway', 'occurred_at' => '2026-03-02']);
        $this->transaction(['amount' => 40, 'type' => 'income', 'description' => 'Rimborso bar', 'occurred_at' => '2026-03-03']);
        $this->transaction(['amount' => 99, 'description' => 'Altro', 'occurred_at' => '2026-03-04']);

        $this->getJson('/api/transactions/summary?search=bar')->assertOk()->assertExactJson(['data' => [
            'count' => 3, 'base_currency' => 'EUR', 'income' => '40.00', 'expense' => '15.00', 'net' => '25.00', 'transfers' => null,
        ]]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function transaction(array $attributes = []): Transaction
    {
        return Transaction::factory()->for($this->user)->for($this->account, 'account')->create($attributes);
    }

    /** @param  array<string, mixed>  $attributes */
    private function category(array $attributes = []): Category
    {
        return Category::factory()->for($this->user)->create(['type' => 'expense', ...$attributes]);
    }
}
