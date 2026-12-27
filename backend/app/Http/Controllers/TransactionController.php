<?php

namespace App\Http\Controllers;

use App\Http\Requests\Transaction\BulkTransactionRequest;
use App\Http\Requests\Transaction\StoreTransactionRequest;
use App\Http\Requests\Transaction\UpdateTransactionRequest;
use App\Http\Resources\TransactionResource;
use App\Models\Account;
use App\Models\Transaction;
use App\Services\BulkTransactionUpdater;
use App\Services\CurrencyConverter;
use App\Services\ReportService;
use App\Support\TransactionFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class TransactionController extends Controller
{
    public function __construct(private readonly CurrencyConverter $converter) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Transaction::class);

        $query = TransactionFilter::apply(Transaction::query(), $request)
            ->with('tags')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id');

        return TransactionResource::collection(
            $query->paginate($this->perPage($request, 25))
        );
    }

    /** Totali dell'elenco con gli stessi filtri di index(), su tutte le pagine. */
    public function summary(Request $request, ReportService $reports): JsonResponse
    {
        $this->authorize('viewAny', Transaction::class);

        return response()->json(['data' => $reports->totalsOf(
            TransactionFilter::apply(Transaction::query(), $request),
            $request->filled('account_id') ? $request->integer('account_id') : null,
        )]);
    }

    /** Stessa modifica su più transazioni: `skipped` conta quelle a cui la categoria non si può applicare. */
    public function bulk(BulkTransactionRequest $request, BulkTransactionUpdater $updater): JsonResponse
    {
        $this->authorize('viewAny', Transaction::class);

        $data = $request->validated();
        $affected = match ($data['action']) {
            'categorize' => $updater->categorize($data['ids'], $data['category_id'] ?? null),
            'add_tags' => $updater->addTags($data['ids'], $data['tag_ids']),
            default => $updater->delete($data['ids']),
        };

        return response()->json(['data' => ['affected' => $affected, 'skipped' => count($data['ids']) - $affected]]);
    }

    public function store(StoreTransactionRequest $request): JsonResponse
    {
        $this->authorize('create', Transaction::class);

        $data = $request->validated();
        $tagIds = $data['tag_ids'] ?? null;
        unset($data['tag_ids']);
        $data = $this->resolveCurrency($data, null);

        $transaction = DB::transaction(function () use ($data, $tagIds) {
            $transaction = Transaction::create($data);

            if ($tagIds !== null) {
                $transaction->tags()->sync($tagIds);
            }

            return $transaction->load('tags');
        });

        return (new TransactionResource($transaction))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(Transaction $transaction): TransactionResource
    {
        $this->authorize('view', $transaction);

        return new TransactionResource($transaction->load('tags'));
    }

    public function update(UpdateTransactionRequest $request, Transaction $transaction): TransactionResource
    {
        $this->authorize('update', $transaction);

        $data = $request->validated();
        $tagIds = array_key_exists('tag_ids', $data) ? $data['tag_ids'] : null;
        unset($data['tag_ids']);
        $data = $this->resolveCurrency($data, $transaction);

        DB::transaction(function () use ($transaction, $data, $tagIds, $request) {
            $transaction->update($data);

            if ($request->has('tag_ids')) {
                $transaction->tags()->sync($tagIds ?? []);
            }
        });

        return new TransactionResource($transaction->load('tags'));
    }

    public function destroy(Transaction $transaction): Response
    {
        $this->authorize('delete', $transaction);

        $transaction->delete();

        return response()->noContent();
    }

    /**
     * Allinea la valuta della transazione a quella del conto sorgente e
     * calcola `transfer_amount` per i transfer (conversione al tasso della
     * data di registrazione se le valute differiscono, salvo override).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function resolveCurrency(array $data, ?Transaction $existing): array
    {
        $accountId = $data['account_id'] ?? $existing?->account_id;
        $account = Account::findOrFail($accountId);
        $data['currency'] = $account->currency;

        $type = $data['type'] ?? $existing?->type;
        $transferAccountId = array_key_exists('transfer_account_id', $data)
            ? $data['transfer_account_id']
            : $existing?->transfer_account_id;

        if ($type !== 'transfer' || ! $transferAccountId) {
            $data['transfer_amount'] = null;

            return $data;
        }

        // Override manuale del tasso: rispettiamo l'importo indicato.
        if (array_key_exists('transfer_amount', $data) && $data['transfer_amount'] !== null) {
            return $data;
        }

        $dest = Account::findOrFail($transferAccountId);
        $amount = (float) ($data['amount'] ?? $existing?->amount);

        if (isset($data['occurred_at'])) {
            $date = Carbon::parse($data['occurred_at']);
        } elseif ($existing !== null) {
            $date = $existing->occurred_at;
        } else {
            $date = Carbon::now();
        }

        $converted = $dest->currency === $account->currency
            ? $amount
            : $this->converter->convert($amount, $account->currency, $dest->currency, $date);

        $data['transfer_amount'] = number_format($converted, 2, '.', '');

        return $data;
    }
}
