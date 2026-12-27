<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;

/** Modifiche su più transazioni scelte dall'elenco. Gli id sono già validati come dell'utente. */
class BulkTransactionUpdater
{
    /**
     * Assegna la categoria (null = la toglie) alle sole transazioni compatibili: stesso tipo
     * della categoria, mai i giroconti. Ritorna quante ne ha trattate.
     *
     * @param  list<int>  $ids
     */
    public function categorize(array $ids, ?int $categoryId): int
    {
        $types = $categoryId === null
            ? ['income', 'expense']
            : [Category::query()->findOrFail($categoryId)->type];

        // Id letti prima: MySQL conta solo le righe cambiate, non quelle che avevano già la categoria.
        $matching = Transaction::query()->whereKey($ids)->whereIn('type', $types)->pluck('id')->all();
        Transaction::query()->whereKey($matching)->update(['category_id' => $categoryId]);

        return count($matching);
    }

    /**
     * @param  list<int>  $ids
     * @param  list<int>  $tagIds
     */
    public function addTags(array $ids, array $tagIds): int
    {
        return DB::transaction(fn (): int => Transaction::query()
            ->whereKey($ids)
            ->get()
            ->each(fn (Transaction $transaction) => $transaction->tags()->syncWithoutDetaching($tagIds))
            ->count());
    }

    /** @param  list<int>  $ids */
    public function delete(array $ids): int
    {
        return Transaction::query()->whereKey($ids)->delete();
    }
}
