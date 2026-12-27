<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** Filtri dell'elenco transazioni, condivisi con i totali: i due non possono divergere. */
final class TransactionFilter
{
    /** Valore di `category_id` per le entrate e uscite senza categoria (i giroconti non ne hanno mai una). */
    public const UNCATEGORIZED = 'none';

    /**
     * @param  Builder<Transaction>  $query
     * @return Builder<Transaction>
     */
    public static function apply(Builder $query, Request $request): Builder
    {
        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);

        if ($request->filled('account_id')) {
            $accountId = $request->integer('account_id');
            $query->where(fn (Builder $q) => $q->where('account_id', $accountId)->orWhere('transfer_account_id', $accountId));
        }

        if ($request->input('category_id') === self::UNCATEGORIZED) {
            $query->whereNull('category_id')->where('type', '!=', 'transfer');
        } elseif ($request->filled('category_id')) {
            $categoryId = $request->integer('category_id');
            $ids = $request->boolean('subcategories')
                ? Category::query()->where('parent_id', $categoryId)->pluck('id')->push($categoryId)->all()
                : [$categoryId];
            $query->whereIn('category_id', $ids);
        }

        if ($request->filled('type')) {
            $query->where('type', $request->string('type'));
        }

        foreach (preg_split('/\s+/', (string) $request->string('search'), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $term) {
            $query->where('description', 'like', '%'.addcslashes($term, '%_\\').'%');
        }

        if ($request->filled('from')) {
            $query->whereDate('occurred_at', '>=', $request->date('from'));
        }

        if ($request->filled('to')) {
            $query->whereDate('occurred_at', '<=', $request->date('to'));
        }

        if ($request->filled('tag_id')) {
            $query->whereHas('tags', fn (Builder $q) => $q->where('tags.id', $request->integer('tag_id')));
        }

        return $query;
    }
}
