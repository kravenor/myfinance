<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Category;
use App\Models\InvestmentHolding;
use App\Models\InvestmentTransaction;
use App\Models\RecurringTransaction;
use App\Models\Tag;
use App\Models\Transaction;
use App\Support\BusinessDay;
use App\Support\Cadence;
use App\Support\FinancialMonth;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Tutti gli importi sono convertiti nella valuta base dell'utente
 * (`user.currency`) tramite {@see CurrencyConverter}, applicando il tasso
 * vigente alla `occurred_at` di ciascuna transazione ("tasso alla data").
 */
class ReportService
{
    public function __construct(
        private readonly CurrencyConverter $converter,
        private readonly InvestmentPriceResolver $priceResolver,
        private readonly HoldingPositionRecalculator $positions,
    ) {}

    /** @var array<string, Carbon> */
    private array $days = [];

    /** @var array<string, string> giorno di inizio mese e data => mese finanziario */
    private array $monthKeys = [];

    /** @var array<int, Collection<int|string, EloquentCollection<int, InvestmentTransaction>>> movimenti per utente e holding, caricati una volta */
    private array $movementsByHolding = [];

    /**
     * Income, expense, net nel range + saldo per conto e patrimonio a fine range,
     * o a $today se il range non è ancora finito: i movimenti futuri non sono nel saldo.
     *
     * @return array<string, mixed>
     */
    public function summary(Carbon $from, Carbon $to, Carbon $today): array
    {
        $balancesAt = $to->min($today);
        $totals = $this->totalsFor($from, $to);
        $income = $totals['income'];
        $expense = $totals['expense'];
        $savingRate = $income > 0 ? ($income - $expense) / $income : 0.0;

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'base_currency' => $this->baseCurrency(),
            'income' => $this->fmt($income),
            'expense' => $this->fmt($expense),
            'net' => $this->fmt($income - $expense),
            'saving_rate' => $this->fmt($savingRate * 100),
            'accounts' => $this->accountBalances($balancesAt),
            'net_worth' => $this->fmt($this->cumulativeBalance($balancesAt)),
        ];
    }

    /**
     * Confronta un periodo con il precedente equivalente (mese vs mese precedente, anno vs anno).
     *
     * @return array<string, mixed>
     */
    public function periodComparison(Carbon $reference, string $unit): array
    {
        if (! in_array($unit, ['month', 'year'], true)) {
            $unit = 'month';
        }

        if ($unit === 'month') {
            [$currentFrom, $currentTo] = FinancialMonth::range($reference);
            // Il giorno prima dell'inizio del ciclo corrente cade nel precedente.
            [$previousFrom, $previousTo] = FinancialMonth::range($currentFrom->copy()->subDay());
        } else {
            $currentFrom = $reference->copy()->startOfYear();
            $currentTo = $reference->copy()->endOfYear();
            $previousFrom = $reference->copy()->subYearNoOverflow()->startOfYear();
            $previousTo = $reference->copy()->subYearNoOverflow()->endOfYear();
        }

        $current = $this->totalsFor($currentFrom, $currentTo);
        $previous = $this->totalsFor($previousFrom, $previousTo);

        return [
            'unit' => $unit,
            'base_currency' => $this->baseCurrency(),
            'current' => [
                'label' => $unit === 'month' ? $currentFrom->format('Y-m') : (string) $currentFrom->year,
                'from' => $currentFrom->toDateString(),
                'to' => $currentTo->toDateString(),
                'income' => $this->fmt($current['income']),
                'expense' => $this->fmt($current['expense']),
                'net' => $this->fmt($current['income'] - $current['expense']),
            ],
            'previous' => [
                'label' => $unit === 'month' ? $previousFrom->format('Y-m') : (string) $previousFrom->year,
                'from' => $previousFrom->toDateString(),
                'to' => $previousTo->toDateString(),
                'income' => $this->fmt($previous['income']),
                'expense' => $this->fmt($previous['expense']),
                'net' => $this->fmt($previous['income'] - $previous['expense']),
            ],
            'delta' => [
                'income' => $this->fmt($current['income'] - $previous['income']),
                'income_pct' => $this->pct($previous['income'], $current['income']),
                'expense' => $this->fmt($current['expense'] - $previous['expense']),
                'expense_pct' => $this->pct($previous['expense'], $current['expense']),
                'net' => $this->fmt(($current['income'] - $current['expense']) - ($previous['income'] - $previous['expense'])),
            ],
        ];
    }

    /**
     * Serie mensile per le top N categorie nel range.
     *
     * @return array<string, mixed>
     */
    public function categoryTrend(Carbon $from, Carbon $to, string $type, int $top = 5): array
    {
        $monthsKeys = array_keys($this->monthBuckets($from, $to));

        $rows = Transaction::query()
            ->where('type', $type)
            ->whereBetween('occurred_at', [$from->toDateString(), $to->toDateString()])
            ->whereNotNull('category_id')
            ->toBase()->get(['category_id', 'amount', 'currency', 'occurred_at']);

        $totalPerCat = [];
        $series = [];
        foreach ($rows as $t) {
            $base = $this->toBase($t);
            $cid = (int) $t->category_id;
            $totalPerCat[$cid] = ($totalPerCat[$cid] ?? 0.0) + $base;
            $key = $this->monthKey($t->occurred_at);
            $series[$cid][$key] = ($series[$cid][$key] ?? 0.0) + $base;
        }

        arsort($totalPerCat);
        $categoryIds = array_slice(array_keys($totalPerCat), 0, $top);
        $categories = Category::query()->whereIn('id', $categoryIds)->get(['id', 'name', 'color'])->keyBy('id');

        return [
            'periods' => $monthsKeys,
            'categories' => collect($categoryIds)->map(fn ($cid) => [
                'category_id' => $cid,
                'category_name' => $categories->get($cid)->name ?? "#{$cid}",
                'category_color' => $categories->get($cid)?->color,
                'values' => array_map(fn ($key) => $this->fmt($series[$cid][$key] ?? 0.0), $monthsKeys),
            ])->all(),
        ];
    }

    /**
     * Tabella categorie × mesi di tutte le categorie del tipo, raggruppate sotto la principale.
     * Le transazioni assegnate direttamente a una principale che ha sottocategorie finiscono
     * nella riga figlia «Altro»; quelle senza categoria in un gruppo con `category_id` null.
     *
     * @return array<string, mixed>
     */
    public function categoryMatrix(Carbon $from, Carbon $to, string $type): array
    {
        $periods = array_keys($this->monthBuckets($from, $to));
        $empty = array_fill_keys($periods, 0.0);

        $cells = [];
        $transactions = Transaction::query()
            ->where('type', $type)
            ->whereBetween('occurred_at', [$from->toDateString(), $to->toDateString()])
            ->toBase()->get(['category_id', 'amount', 'currency', 'occurred_at']);
        foreach ($transactions as $t) {
            $key = $this->monthKey($t->occurred_at);
            if (isset($empty[$key])) {
                $cid = (int) $t->category_id;
                $cells[$cid] ??= $empty;
                $cells[$cid][$key] += $this->toBase($t);
            }
        }

        $categories = Category::query()->whereIn('id', array_keys($cells))->get(['id', 'name', 'color', 'parent_id'])->keyBy('id');
        $parentIds = $categories->pluck('parent_id')->filter()->unique()->diff($categories->keys());
        $categories = $categories->union(Category::query()->whereIn('id', $parentIds)->get(['id', 'name', 'color', 'parent_id'])->keyBy('id'));

        $groups = [];
        foreach ($cells as $cid => $values) {
            $groupId = (int) ($categories->get($cid)->parent_id ?? $cid);
            $groups[$groupId]['own'] ??= $empty;
            if ($groupId === $cid) {
                $groups[$groupId]['own'] = $values;
            } else {
                $groups[$groupId]['children'][$cid] = $values;
            }
        }

        $row = fn (?int $id, string $name, ?string $color, array $values) => [
            'category_id' => $id,
            'category_name' => $name,
            'category_color' => $color,
            'values' => array_map(fn (float $v) => $this->fmt($v), array_values($values)),
            'total' => $this->fmt(array_sum($values)),
        ];
        $byTotal = fn (array $a, array $b) => (float) $b['total'] <=> (float) $a['total'];

        $columns = $empty;
        $rows = [];
        foreach ($groups as $gid => $group) {
            $category = $categories->get($gid);
            $children = [];
            $sum = $group['own'];
            foreach ($group['children'] ?? [] as $cid => $values) {
                $children[] = $row($cid, $categories->get($cid)->name ?? '—', $categories->get($cid)?->color, $values);
                foreach ($values as $key => $v) {
                    $sum[$key] += $v;
                }
            }
            usort($children, $byTotal);
            if ($children !== [] && array_sum($group['own']) != 0.0) {
                $children[] = $row($gid, 'Altro', $category?->color, $group['own']);
            }
            foreach ($sum as $key => $v) {
                $columns[$key] += $v;
            }
            $rows[] = $row($gid ?: null, $gid ? ($category->name ?? '—') : 'Senza categoria', $category?->color, $sum) + ['children' => $children];
        }
        usort($rows, $byTotal);

        return [
            'periods' => $periods,
            'rows' => $rows,
            'totals' => array_map(fn (float $v) => $this->fmt($v), array_values($columns)),
            'total' => $this->fmt(array_sum($columns)),
        ];
    }

    /**
     * Top N transazioni per importo (convertito in valuta base) nel range.
     *
     * @return array<int, array<string, mixed>>
     */
    public function topTransactions(Carbon $from, Carbon $to, string $type, int $limit = 10): array
    {
        $query = Transaction::query()
            ->whereBetween('occurred_at', [$from->toDateString(), $to->toDateString()]);

        if ($type !== '') {
            $query->where('type', $type);
        }

        // Si ordina sull'importo convertito, ma i modelli completi servono solo per le prime N.
        /** @var Collection<int, float> $amounts */
        $amounts = $query->toBase()
            ->get(['id', 'amount', 'currency', 'occurred_at'])
            ->mapWithKeys(fn ($t) => [$t->id => $this->toBase($t)])
            ->sortDesc()
            ->take($limit);

        $rows = Transaction::query()
            ->with(['account:id,name', 'category:id,name'])
            ->whereKey($amounts->keys()->all())
            ->get()
            ->keyBy('id');

        return $amounts->map(fn (float $base, int $id) => [
            'id' => $id,
            'occurred_at' => $rows[$id]->occurred_at->toDateString(),
            'type' => $rows[$id]->type,
            'amount' => $rows[$id]->amount,
            'currency' => $rows[$id]->currency,
            'amount_base' => $this->fmt($base),
            'account_name' => $rows[$id]->account?->name,
            'category_name' => $rows[$id]->category?->name,
            'description' => $rows[$id]->description,
        ])->values()->all();
    }

    /**
     * Proietta i flussi futuri stimati per N mesi a partire dalle ricorrenti attive.
     * In parallelo una seconda proiezione aggiunge a ogni mese il net "storico"
     * delle transazioni non ricorrenti (vedi historicalNonRecurringNet).
     *
     * Entrate, uscite e net sono di tutti i conti; il patrimonio proiettato segue solo
     * quelli inclusi, giroconti da e verso un conto escluso compresi.
     *
     * @return array<int, array<string, mixed>>
     */
    public function cashFlowForecast(int $months = 6): array
    {
        $months = max(1, min(24, $months));
        [$start] = FinancialMonth::range(Carbon::now());
        $end = $start->copy()->addMonthsNoOverflow($months)->subDay()->endOfDay();
        $base = $this->baseCurrency();

        $buckets = $this->monthBuckets($start, $end);
        $deltas = array_fill_keys(array_keys($buckets), ['income' => 0.0, 'expense' => 0.0, 'worth' => 0.0]);
        $included = $this->netWorthAccounts()->modelKeys();

        $recurrings = RecurringTransaction::query()
            ->where('is_active', true)
            ->get();

        foreach ($recurrings as $r) {
            $direction = $this->netWorthDirection($r, $included);
            if ($r->type === 'transfer' && $direction === 0) {
                continue;
            }
            $cursor = $r->next_run_at->copy();
            while ($cursor->lte($end)) {
                if ($r->ends_on && $cursor->gt($r->ends_on)) {
                    break;
                }
                $on = BusinessDay::next($cursor);
                if ($on->gte($start) && $on->lte($end)) {
                    $key = FinancialMonth::key($on);
                    if (isset($deltas[$key])) {
                        $amount = $this->converter->convert((float) $r->amount, $r->currency, $base, $on);
                        $deltas[$key]['worth'] += $direction * $amount;
                        if ($r->type !== 'transfer') {
                            $deltas[$key][$r->type] += $amount;
                        }
                    }
                }
                $cursor = Cadence::advance($cursor, $r->cadence, max(1, (int) $r->interval), $r->starts_on->day);
            }
        }

        $running = $this->cumulativeBalance($start->copy()->subDay());
        $runningWithHistory = $running;
        [$historicalNet, $historicalWorth] = $this->historicalNonRecurringNet($start, $included);
        $out = [];
        foreach ($deltas as $key => $d) {
            $net = $d['income'] - $d['expense'];
            $running += $d['worth'];
            $runningWithHistory += $d['worth'] + $historicalWorth;
            $out[] = [
                'period' => $key,
                'income' => $this->fmt($d['income']),
                'expense' => $this->fmt($d['expense']),
                'net' => $this->fmt($net),
                'projected_net_worth' => $this->fmt($running),
                'historical_net' => $this->fmt($historicalNet),
                'projected_net_worth_with_history' => $this->fmt($runningWithHistory),
            ];
        }

        return $out;
    }

    /**
     * Net mensile tipico delle transazioni non generate da ricorrenti (quelle
     * generate sono già proiettate dalle loro regole), sugli ultimi 12 mesi
     * finanziari chiusi, a partire dal primo mese con dati.
     *
     * ponytail: mediana mensile di entrate e uscite, così una spesa eccezionale
     * non sposta tutta la proiezione; niente stagionalità né trend, aggiungerli
     * se la linea si discosta sistematicamente dal reale.
     *
     * @param  array<int, int>  $included  conti nel patrimonio
     * @return array{float, float} net di tutti i conti, variazione del solo patrimonio
     */
    private function historicalNonRecurringNet(Carbon $currentStart, array $included): array
    {
        [$from] = FinancialMonth::range($currentStart->copy()->subMonthsNoOverflow(12));
        $to = $currentStart->copy()->subDay()->endOfDay();

        $rows = Transaction::query()
            ->whereNull('recurring_transaction_id')
            ->whereBetween('occurred_at', [$from->toDateString(), $to->toDateString()])
            ->orderBy('occurred_at')
            ->toBase()->get(['type', 'amount', 'currency', 'occurred_at', 'account_id', 'transfer_account_id']);

        $worth = $rows->map(function (object $t) use ($included): object {
            $direction = $this->netWorthDirection($t, $included);

            return (object) [...(array) $t, 'type' => [-1 => 'expense', 0 => null, 1 => 'income'][$direction]];
        });

        return [
            $this->medianMonthlyNet($rows->where('type', '!=', 'transfer'), $to),
            $this->medianMonthlyNet($worth->whereNotNull('type'), $to),
        ];
    }

    /**
     * Effetto di un movimento sul patrimonio: +1 lo aumenta, -1 lo riduce, 0 non lo cambia
     * (conto escluso, o giroconto tra due conti dalla stessa parte).
     *
     * @param  RecurringTransaction|object  $t
     * @param  array<int, int>  $included
     */
    private function netWorthDirection($t, array $included): int
    {
        $own = in_array((int) $t->account_id, $included, true) ? 1 : 0;
        if ($t->type !== 'transfer') {
            return $t->type === 'income' ? $own : -$own;
        }

        return (in_array((int) $t->transfer_account_id, $included, true) ? 1 : 0) - $own;
    }

    /** @param  Collection<int, \stdClass>  $rows  entrate e uscite in ordine di data */
    private function medianMonthlyNet(Collection $rows, Carbon $to): float
    {
        if ($rows->isEmpty()) {
            return 0.0;
        }

        $buckets = $this->monthBuckets(Carbon::parse($rows->first()->occurred_at), $to);
        foreach ($rows as $t) {
            $buckets[$this->monthKey($t->occurred_at)][$t->type] += $this->toBase($t);
        }

        $buckets = collect($buckets);

        return (float) $buckets->median('income') - (float) $buckets->median('expense');
    }

    /**
     * @return array{income: float, expense: float}
     */
    private function totalsFor(Carbon $from, Carbon $to): array
    {
        $rows = Transaction::query()
            ->whereIn('type', ['income', 'expense'])
            ->whereBetween('occurred_at', [$from->toDateString(), $to->toDateString()])
            ->toBase()->get(['type', 'amount', 'currency', 'occurred_at']);

        $income = 0.0;
        $expense = 0.0;
        foreach ($rows as $t) {
            $base = $this->toBase($t);
            if ($t->type === 'income') {
                $income += $base;
            } else {
                $expense += $base;
            }
        }

        return ['income' => $income, 'expense' => $expense];
    }

    /**
     * Conteggio, entrate e uscite (in valuta base) di un elenco di transazioni già filtrato.
     * I giroconti contano nel numero ma non negli importi.
     *
     * @param  Builder<Transaction>  $query
     * @return array{count: int, base_currency: string, income: string, expense: string, net: string}
     */
    public function totalsOf(Builder $query, ?int $accountId = null): array
    {
        // Visti da un conto i giroconti ne cambiano il saldo; su tutti i conti si compensano.
        $transfers = $accountId === null ? null : $this->transfersInto($query->clone(), $accountId);
        $rows = $query->toBase()
            ->groupBy('type', 'currency', 'occurred_at')
            ->selectRaw('type, currency, occurred_at, SUM(amount) as amount, COUNT(*) as items')
            ->get();

        $sum = ['income' => 0.0, 'expense' => 0.0, 'transfer' => 0.0];
        foreach ($rows as $row) {
            $sum[$row->type] += $this->toBase($row);
        }

        return [
            'count' => (int) $rows->sum('items'),
            'base_currency' => $this->baseCurrency(),
            'income' => $this->fmt($sum['income']),
            'expense' => $this->fmt($sum['expense']),
            'net' => $this->fmt($sum['income'] - $sum['expense']),
            'transfers' => $transfers === null ? null : $this->fmt($transfers),
        ];
    }

    /**
     * Giroconti ricevuti meno inviati dal conto, in valuta base.
     *
     * @param  Builder<Transaction>  $query
     */
    private function transfersInto(Builder $query, int $accountId): float
    {
        $currency = Account::query()->whereKey($accountId)->value('currency');
        $rows = $query->where('type', 'transfer')->toBase()
            ->get(['account_id', 'amount', 'transfer_amount', 'currency', 'occurred_at']);

        $total = 0.0;
        foreach ($rows as $row) {
            if ((int) $row->account_id === $accountId) {
                $total -= $this->toBase($row);
            } else {
                $row->amount = $row->transfer_amount ?? $row->amount;
                $row->currency = $currency;
                $total += $this->toBase($row);
            }
        }

        return $total;
    }

    private function pct(float $previous, float $current): ?string
    {
        if ($previous === 0.0) {
            return null;
        }

        return $this->fmt((($current - $previous) / $previous) * 100);
    }

    /**
     * Totale transazioni per categoria nel range (convertito in valuta base).
     *
     * @return array<int, array<string, mixed>>
     */
    public function byCategory(Carbon $from, Carbon $to, string $type): array
    {
        $rows = Transaction::query()
            ->where('type', $type)
            ->whereBetween('occurred_at', [$from->toDateString(), $to->toDateString()])
            ->toBase()->get(['category_id', 'amount', 'currency', 'occurred_at']);

        $totals = [];
        foreach ($rows as $t) {
            $key = $t->category_id === null ? 'null' : (string) $t->category_id;
            $totals[$key] = ($totals[$key] ?? 0.0) + $this->toBase($t);
        }
        arsort($totals);

        $ids = collect(array_keys($totals))
            ->reject(fn ($k) => $k === 'null')
            ->map(fn ($k) => (int) $k)
            ->all();
        $categories = Category::query()->whereIn('id', $ids)->get(['id', 'name', 'color'])->keyBy('id');

        return collect($totals)->map(fn ($total, $key) => [
            'category_id' => $key === 'null' ? null : (int) $key,
            'category_name' => $key === 'null' ? 'Senza categoria' : ($categories->get((int) $key)->name ?? '—'),
            'category_color' => $key === 'null' ? null : $categories->get((int) $key)?->color,
            'total' => $this->fmt($total),
        ])->values()->all();
    }

    /**
     * Totale per tag nel range, per tipo (income/expense), convertito in valuta base.
     *
     * @return array<int, array<string, mixed>>
     */
    public function byTag(Carbon $from, Carbon $to, string $type): array
    {
        $rows = Transaction::query()
            ->where('transactions.type', $type)
            ->whereBetween('transactions.occurred_at', [$from->toDateString(), $to->toDateString()])
            ->join('tag_transaction', 'tag_transaction.transaction_id', '=', 'transactions.id')
            ->toBase()
            ->get([
                'tag_transaction.tag_id as tag_id',
                'transactions.amount as amount',
                'transactions.currency as currency',
                'transactions.occurred_at as occurred_at',
            ]);

        $totals = [];
        foreach ($rows as $r) {
            $tagId = (int) $r->tag_id;
            $totals[$tagId] = ($totals[$tagId] ?? 0.0) + $this->toBase($r);
        }
        arsort($totals);

        $tags = Tag::query()
            ->whereIn('id', array_keys($totals))
            ->get(['id', 'name', 'color'])
            ->keyBy('id');

        return collect($totals)->map(fn ($total, $tagId) => [
            'tag_id' => (int) $tagId,
            'tag_name' => $tags[$tagId]->name ?? '—',
            'tag_color' => $tags[$tagId]->color ?? null,
            'total' => $this->fmt($total),
        ])->values()->all();
    }

    /**
     * Serie mensile income/expense nel range (convertita in valuta base).
     *
     * @return array<int, array<string, mixed>>
     */
    public function timeline(Carbon $from, Carbon $to): array
    {
        $transactions = Transaction::query()
            ->whereIn('type', ['income', 'expense'])
            ->whereBetween('occurred_at', [$from->toDateString(), $to->toDateString()])
            ->toBase()->get(['type', 'amount', 'currency', 'occurred_at']);

        $buckets = $this->monthBuckets($from, $to);

        foreach ($transactions as $t) {
            $key = $this->monthKey($t->occurred_at);
            if (! isset($buckets[$key])) {
                continue;
            }
            $buckets[$key][$t->type] += $this->toBase($t);
        }

        return collect($buckets)->map(fn ($v, $k) => [
            'period' => $k,
            'income' => $this->fmt($v['income']),
            'expense' => $this->fmt($v['expense']),
            'net' => $this->fmt($v['income'] - $v['expense']),
        ])->values()->all();
    }

    /**
     * Net worth cumulato (in valuta base) a fine di ogni mese nel range.
     *
     * @return array<int, array<string, mixed>>
     */
    public function netWorth(Carbon $from, Carbon $to): array
    {
        $keys = array_keys($this->monthBuckets($from, $to));
        $ends = array_map(fn (string $key) => FinancialMonth::fromKey($key)[1], $keys);
        $accounts = $this->netWorthAccounts();
        $flows = $this->dailyCashFlows(end($ends));
        $cash = $accounts->mapWithKeys(fn (Account $a) => [$a->id => (float) $a->initial_balance])->all();
        $base = $this->baseCurrency();

        // I movimenti si leggono una volta e si accumulano mese dopo mese, invece di risommare tutto lo storico a ogni punto.
        $out = [];
        $next = 0;
        foreach ($keys as $i => $key) {
            $monthEnd = $ends[$i];
            $limit = $monthEnd->toDateString();
            for (; $next < count($flows) && $flows[$next]['date'] <= $limit; $next++) {
                $accountId = $flows[$next]['account_id'];
                if (isset($cash[$accountId])) {
                    $cash[$accountId] += $flows[$next]['amount'];
                }
            }

            $market = $this->investmentMarketValues($accounts, $monthEnd);
            $out[] = [
                'period' => $key,
                'net_worth' => $this->fmt($accounts->sum(fn (Account $a) => $this->converter->convert(
                    $a->type === 'investment' ? ($market[$a->id] ?? 0.0) : $cash[$a->id],
                    $a->currency,
                    $base,
                    $monthEnd,
                ))),
            ];
        }

        return $out;
    }

    /** @return EloquentCollection<int, Account> conti che concorrono al patrimonio netto */
    private function netWorthAccounts(): EloquentCollection
    {
        return Account::query()->where('include_in_net_worth', true)->orderBy('name')->get();
    }

    /**
     * Variazioni di saldo per conto e giorno fino a $upTo, in ordine di data
     * (stesse regole di {@see rawAccountBalances}).
     *
     * @return list<array{account_id: int, date: string, amount: float}>
     */
    private function dailyCashFlows(Carbon $upTo): array
    {
        $flows = [];
        $collect = function (string $accountColumn, string $sum, array $types) use (&$flows, $upTo): void {
            $rows = Transaction::query()
                ->where('occurred_at', '<=', $upTo->toDateString())
                ->whereIn('type', $types)
                ->whereNotNull($accountColumn)
                ->groupBy($accountColumn, 'occurred_at')
                ->selectRaw("{$accountColumn} as account_ref, occurred_at, {$sum} as total")
                ->toBase()
                ->get();
            foreach ($rows as $row) {
                $flows[] = ['account_id' => (int) $row->account_ref, 'date' => substr($row->occurred_at, 0, 10), 'amount' => (float) $row->total];
            }
        };

        $collect('account_id', "SUM(CASE WHEN type = 'income' THEN amount ELSE -amount END)", ['income', 'expense', 'transfer']);
        $collect('transfer_account_id', 'SUM(COALESCE(transfer_amount, amount))', ['transfer']);
        usort($flows, fn (array $a, array $b) => $a['date'] <=> $b['date']);

        return $flows;
    }

    /**
     * Saldo di ogni conto a una data, nella valuta del conto e in quella base.
     *
     * @return array<int, array<string, mixed>>
     */
    public function balances(Carbon $upTo): array
    {
        return $this->accountBalances($upTo);
    }

    /**
     * Saldo per conto al $upTo: importo nella valuta propria del conto +
     * controvalore nella valuta base (al tasso corrente del $upTo).
     *
     * @return array<int, array<string, mixed>>
     */
    private function accountBalances(Carbon $upTo): array
    {
        $base = $this->baseCurrency();

        return $this->rawAccountBalances($upTo)->map(fn (array $a) => [
            'id' => $a['id'],
            'name' => $a['name'],
            'currency' => $a['currency'],
            'balance' => $this->fmt($a['balance']),
            'balance_base' => $this->fmt($this->converter->convert($a['balance'], $a['currency'], $base, $upTo)),
            'is_archived' => $a['is_archived'],
            'include_in_net_worth' => $a['include_in_net_worth'],
        ])->all();
    }

    /**
     * Saldo grezzo per conto (nella valuta del conto) al $upTo.
     * I transfer in ingresso usano `transfer_amount` (valuta destinazione)
     * con fallback su `amount`. Per i conti `investment` il saldo è invece il
     * valore di mercato delle holding (convertito nella valuta del conto).
     *
     * @return Collection<int, array{id: int, name: string, currency: string, is_archived: bool, include_in_net_worth: bool, balance: float}>
     */
    private function rawAccountBalances(Carbon $upTo): Collection
    {
        $accounts = Account::query()->orderBy('name')->get();
        if ($accounts->isEmpty()) {
            return collect();
        }

        $date = $upTo->toDateString();
        $marketValues = $this->investmentMarketValues($accounts, $upTo);

        $debits = Transaction::query()
            ->where('occurred_at', '<=', $date)
            ->whereIn('type', ['expense', 'transfer'])
            ->selectRaw('account_id, SUM(amount) as total')
            ->groupBy('account_id')
            ->pluck('total', 'account_id');

        $credits = Transaction::query()
            ->where('occurred_at', '<=', $date)
            ->where('type', 'income')
            ->selectRaw('account_id, SUM(amount) as total')
            ->groupBy('account_id')
            ->pluck('total', 'account_id');

        $transfersIn = Transaction::query()
            ->where('occurred_at', '<=', $date)
            ->where('type', 'transfer')
            ->whereNotNull('transfer_account_id')
            ->selectRaw('transfer_account_id, SUM(COALESCE(transfer_amount, amount)) as total')
            ->groupBy('transfer_account_id')
            ->pluck('total', 'transfer_account_id');

        return $accounts->map(fn (Account $a) => [
            'id' => $a->id,
            'name' => $a->name,
            'currency' => $a->currency,
            'is_archived' => $a->is_archived,
            'include_in_net_worth' => $a->include_in_net_worth,
            'balance' => $a->type === 'investment'
                ? ($marketValues[$a->id] ?? 0.0)
                : (float) $a->initial_balance
                    + (float) ($credits[$a->id] ?? 0)
                    - (float) ($debits[$a->id] ?? 0)
                    + (float) ($transfersIn[$a->id] ?? 0),
        ]);
    }

    /**
     * Valore di mercato delle holding per ogni conto investment, nella valuta
     * del conto, al tasso del $upTo.
     *
     * @param  Collection<int, Account>  $accounts
     * @return array<int, float>
     */
    private function investmentMarketValues(Collection $accounts, Carbon $upTo): array
    {
        $investmentIds = $accounts->where('type', 'investment')->pluck('id');
        if ($investmentIds->isEmpty()) {
            return [];
        }

        $currencies = $accounts->pluck('currency', 'id');
        $values = [];

        $holdings = InvestmentHolding::query()->whereIn('account_id', $investmentIds)->get();
        // Nel passato la quantità di oggi non vale: posizione ricostruita dal registro a quella data
        // e, senza quotazione, costo medio di allora (stessa regola di InvestmentHistoryService, ADR 0002 D7).
        $past = $upTo->lt(Carbon::today());
        $movements = $past ? $this->movementsByHolding() : null;
        $this->priceResolver->hydrate($holdings, $upTo, $movements);

        foreach ($holdings as $h) {
            // Holding senza registro (dati non migrati): resta il calcolo sulla quantità corrente.
            if ($past && isset($movements[$h->id])) {
                $position = $this->positions->positionAt($movements[$h->id], $upTo);
                $value = $position['quantity'] > 0
                    ? $position['quantity'] * ($h->resolvedPrice() ?? $position['cost_basis'] / $position['quantity'])
                    : 0.0;
            } else {
                $value = $h->marketValue();
            }

            $accountCurrency = $currencies[$h->account_id] ?? $h->currency;
            $values[$h->account_id] = ($values[$h->account_id] ?? 0.0)
                + $this->converter->convert($value, $h->currency, $accountCurrency, $upTo);
        }

        return $values;
    }

    /** @return Collection<int|string, EloquentCollection<int, InvestmentTransaction>> */
    private function movementsByHolding(): Collection
    {
        return $this->movementsByHolding[(int) Auth::id()] ??= InvestmentTransaction::query()
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get()
            ->groupBy('investment_holding_id')
            ->toBase();
    }

    /**
     * Patrimonio netto (in valuta base) al $upTo = somma dei saldi dei conti
     * inclusi nel patrimonio, convertiti al tasso del $upTo.
     */
    private function cumulativeBalance(Carbon $upTo): float
    {
        $base = $this->baseCurrency();

        return $this->rawAccountBalances($upTo)->where('include_in_net_worth', true)->sum(
            fn (array $a) => $this->converter->convert($a['balance'], $a['currency'], $base, $upTo)
        );
    }

    /**
     * @return array<string, array<string, float>>
     */
    private function monthBuckets(Carbon $from, Carbon $to): array
    {
        [$cursor] = FinancialMonth::range($from);
        [$end] = FinancialMonth::range($to);
        $buckets = [];
        while ($cursor->lte($end)) {
            $buckets[$cursor->format('Y-m')] = ['income' => 0.0, 'expense' => 0.0];
            $cursor->addMonthNoOverflow();
        }

        return $buckets;
    }

    /**
     * Converte una transazione nella valuta base al tasso della sua data.
     *
     * @param  Transaction|object  $t  oggetto con attributi amount, currency, occurred_at
     */
    private function toBase($t): float
    {
        $amount = (float) $t->amount;
        if (strtoupper($t->currency) === $this->baseCurrency()) {
            return $amount;
        }

        return $this->converter->convert($amount, $t->currency, $this->baseCurrency(), $this->day($t->occurred_at));
    }

    /** Mese finanziario di una data, calcolato una volta per giorno distinto. */
    private function monthKey(Carbon|string $date): string
    {
        $day = $this->day($date);

        $startDay = FinancialMonth::startDay();

        return $this->monthKeys[$startDay.'|'.$day->toDateString()] ??= FinancialMonth::key($day, $startDay);
    }

    private function day(Carbon|string $date): Carbon
    {
        return $date instanceof Carbon ? $date : $this->days[$date] ??= Carbon::parse($date);
    }

    private function baseCurrency(): string
    {
        // Sotto auth:sanctum l'utente è sempre presente; currency ha default 'EUR'.
        // Mai in cache: `notifications:scan` usa la stessa istanza per tutti gli utenti.
        return strtoupper(Auth::user()->currency);
    }

    private function fmt(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
