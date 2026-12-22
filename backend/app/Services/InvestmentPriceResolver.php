<?php

namespace App\Services;

use App\Models\InstrumentPrice;
use App\Models\InvestmentHolding;
use App\Models\InvestmentTransaction;
use App\Models\OmiQuotation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Risolve il prezzo automatico (da `instrument_prices`) per le holding e lo
 * imposta sul model convertito nella valuta dell'holding. Le holding senza
 * `symbol` o senza quotazione mantengono il prezzo manuale (`last_price`) o,
 * in assenza, il costo medio — fallback gestito da InvestmentHolding::effectivePrice().
 *
 * Tenant-agnostico per design: le quotazioni sono un fatto globale per symbol,
 * indipendente dall'utente che detiene la holding.
 */
class InvestmentPriceResolver
{
    public function __construct(
        private readonly CurrencyConverter $converter,
        private readonly RealEstateIndex $realEstateIndex,
    ) {}

    /**
     * Ultime serie caricate, riusate finché gli holding sono gli stessi: i report
     * chiamano hydrate() una volta per mese con le stesse posizioni.
     *
     * @var array{0: string, 1: Collection<array-key, mixed>, 2: Collection<int, Collection<int, OmiQuotation>>, 3: Collection<int, Collection<int, InstrumentPrice>>}|null
     */
    private ?array $series = null;

    /**
     * Imposta su ogni holding la quotazione automatica più recente con
     * `as_of <= $asOf` (default: oggi), convertita nella valuta dell'holding.
     *
     * @param  Collection<int, InvestmentHolding>  $holdings
     * @param  Collection<int|string, mixed>|null  $movements  per id di holding e ordinati per data, se il chiamante li ha già
     */
    public function hydrate(Collection $holdings, ?Carbon $asOf = null, ?Collection $movements = null): void
    {
        $asOf ??= Carbon::now();

        if ($holdings->pluck('symbol')->filter()->isEmpty()) {
            return;
        }

        [, $quotesBySymbol, $omi, $indexes] = $this->seriesFor($holdings);
        $movements ??= $this->movements($holdings->filter->isIndexed());

        foreach ($holdings as $holding) {
            // Riferimento per il confronto con la superficie: la media OMI di zona al semestre di asOf.
            if ($holding->surface_sqm !== null) {
                $holding->usingOmiReference(($omi[$holding->id] ?? collect())->last(fn (OmiQuotation $q) => $q->semester->lte($asOf)));
            }

            $quotes = $holding->isIndexed()
                ? $indexes[$holding->id]
                : ($holding->symbol ? ($quotesBySymbol[$holding->priceKey()] ?? collect()) : collect());
            $quote = $quotes->last(fn (InstrumentPrice $p) => $p->as_of->lte($asOf));

            if ($quote === null) {
                continue;
            }

            if ($holding->isIndexed()) {
                $price = $holding->indexedPrice($quotes, $asOf, $movements[$holding->id] ?? []);
                if ($price !== null) {
                    $holding->usingResolvedPrice($price, $quote->as_of->toDateString(), $quote->provider);
                }

                continue;
            }

            $holding->usingResolvedPrice(
                $this->converter->convert(
                    (float) $quote->price,
                    $quote->currency,
                    $holding->currency,
                    $quote->as_of,
                ),
                $quote->as_of->toDateString(),
            );
        }
    }

    /**
     * @param  Collection<int, InvestmentHolding>  $holdings
     * @return array{0: string, 1: Collection<array-key, mixed>, 2: Collection<int, Collection<int, OmiQuotation>>, 3: Collection<int, Collection<int, InstrumentPrice>>}
     */
    private function seriesFor(Collection $holdings): array
    {
        $key = $holdings->map(fn (InvestmentHolding $h) => implode('|', [$h->id, $h->asset_type, $h->symbol, $h->omi_zone, $h->omi_type, $h->omi_state]))->implode(';');
        if ($this->series !== null && $this->series[0] === $key) {
            return $this->series;
        }

        // ponytail: carica tutte le quote dei symbol e tiene la più recente <= asOf.
        // Ok per poche decine di symbol; con storico ampio passare a una subquery MAX(as_of).
        // Anche le quote successive ad asOf: l'indice degli immobili si raccorda sulla serie intera.
        $quotes = InstrumentPrice::query()
            ->whereIn('symbol', $holdings->pluck('symbol')->filter()->unique()->values())
            ->orderBy('as_of')
            ->get()
            ->groupBy(fn (InstrumentPrice $p) => InstrumentPrice::key($p->provider, $p->symbol));
        $omi = $this->realEstateIndex->omiQuotations($holdings);

        return $this->series = [$key, $quotes, $omi, $this->realEstateIndex->series($holdings, $quotes, $omi)];
    }

    /**
     * Movimenti degli holding indicizzati, il cui costo si rivaluta acquisto per acquisto.
     * Senza scope utente: gli id arrivano dalla collection già filtrata dal chiamante.
     *
     * @param  Collection<int, InvestmentHolding>  $holdings
     * @return Collection<int|string, mixed>
     */
    private function movements(Collection $holdings): Collection
    {
        if ($holdings->isEmpty()) {
            return collect();
        }

        return InvestmentTransaction::withoutGlobalScopes()
            ->whereIn('investment_holding_id', $holdings->pluck('id'))
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get()
            ->groupBy('investment_holding_id');
    }

    /**
     * Prezzo automatico per una singola holding (valuta dell'holding), o null
     * se non c'è quotazione per il suo symbol.
     */
    public function priceFor(InvestmentHolding $holding, ?Carbon $asOf = null): ?float
    {
        $this->hydrate(collect([$holding]), $asOf);

        return $holding->resolvedPrice();
    }
}
