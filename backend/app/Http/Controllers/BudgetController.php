<?php

namespace App\Http\Controllers;

use App\Http\Requests\Budget\CopyBudgetsRequest;
use App\Http\Requests\Budget\StoreBudgetRequest;
use App\Http\Requests\Budget\UpdateBudgetRequest;
use App\Http\Resources\BudgetResource;
use App\Models\Budget;
use App\Models\User;
use App\Services\BudgetAlertService;
use App\Support\FinancialMonth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BudgetController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Budget::class);

        $query = Budget::query()->orderBy('year')->orderBy('month');

        if ($request->filled('year')) {
            $query->where('year', $request->integer('year'));
        }

        if ($request->filled('month')) {
            $query->where('month', $request->integer('month'));
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->integer('category_id'));
        }

        $paginator = $query->paginate($this->perPage($request, 50));

        $this->attachSpent($paginator->getCollection()->all());

        return BudgetResource::collection($paginator);
    }

    /**
     * Alert dei budget del periodo (warning >= 80%, exceeded >= 100%).
     */
    public function alerts(Request $request, BudgetAlertService $service): JsonResponse
    {
        $this->authorize('viewAny', Budget::class);

        // Il periodo di default è il ciclo finanziario corrente, non il mese di calendario.
        [$currentStart] = FinancialMonth::range(Carbon::now());
        $year = $request->filled('year') ? $request->integer('year') : $currentStart->year;
        $month = $request->filled('month') ? $request->integer('month') : $currentStart->month;

        /** @var User $user */
        $user = $request->user();
        $threshold = (float) $user->notificationPreference('budget_threshold');

        return response()->json(['data' => $service->alerts($year, $month, $threshold)]);
    }

    public function store(StoreBudgetRequest $request): JsonResponse
    {
        $this->authorize('create', Budget::class);

        $budget = Budget::create($request->validated());
        $this->attachSpent([$budget]);

        return (new BudgetResource($budget))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /** Copia nel mese di destinazione i budget del mese di origine, senza toccare le categorie che ne hanno già uno. */
    public function copy(CopyBudgetsRequest $request): JsonResponse
    {
        $this->authorize('create', Budget::class);

        $data = $request->validated();
        $target = ['year' => $data['to_year'], 'month' => $data['to_month']];

        $created = DB::transaction(function () use ($data, $target): int {
            $existing = Budget::query()->where($target)->pluck('category_id');
            $source = Budget::query()
                ->where(['year' => $data['from_year'], 'month' => $data['from_month']])
                ->whereNotIn('category_id', $existing)
                ->get();

            // insertOrIgnore: con due copie sovrapposte la seconda trova i budget già creati, non un errore.
            return Budget::query()->insertOrIgnore($source->map(fn (Budget $budget) => [
                ...$target,
                'user_id' => $budget->user_id,
                'category_id' => $budget->category_id,
                'amount' => $budget->amount,
                'created_at' => now(),
                'updated_at' => now(),
            ])->all());
        });

        return response()->json(['data' => ['created' => $created]]);
    }

    public function show(Budget $budget): BudgetResource
    {
        $this->authorize('view', $budget);

        $this->attachSpent([$budget]);

        return new BudgetResource($budget);
    }

    public function update(UpdateBudgetRequest $request, Budget $budget): BudgetResource
    {
        $this->authorize('update', $budget);

        $budget->update($request->validated());
        $this->attachSpent([$budget]);

        return new BudgetResource($budget);
    }

    public function destroy(Budget $budget): Response
    {
        $this->authorize('delete', $budget);

        $budget->delete();

        return response()->noContent();
    }

    /**
     * @param  array<int, Budget>  $budgets
     */
    private function attachSpent(array $budgets): void
    {
        $service = app(BudgetAlertService::class);

        // Una query per periodo distinto (di solito uno solo: la lista è filtrata per mese).
        foreach (collect($budgets)->groupBy(fn (Budget $b) => $b->year.'-'.$b->month) as $group) {
            $spent = $service->spentByCategory(
                $group->pluck('category_id')->unique()->values()->all(),
                $group->first()->year,
                $group->first()->month,
            );

            foreach ($group as $budget) {
                $budget->setAttribute('spent', $spent[$budget->category_id] ?? 0);
            }
        }
    }
}
