<?php

namespace App\Http\Resources;

use App\Models\InvestmentHolding;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin InvestmentHolding
 */
class InvestmentHoldingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $costBasis = $this->costBasis();
        $marketValue = $this->marketValue();
        $pl = $marketValue - $costBasis;

        return [
            'id' => $this->id,
            'account_id' => $this->account_id,
            'name' => $this->name,
            'symbol' => $this->symbol,
            'omi_zone' => $this->omi_zone,
            'omi_type' => $this->omi_type,
            'omi_state' => $this->omi_state,
            'omi_zone_label' => $this->omi_zone ? $this->whenLoaded('omiZone', fn () => $this->omiZone ? trim("{$this->omiZone->comune} {$this->omiZone->zona} {$this->omiZone->zona_descr}") : null) : null,
            'surface_sqm' => $this->surface_sqm,
            // Superficie × €/m² OMI dell'ultimo semestre di zona: solo un confronto, il valore non ne dipende.
            // Le quotazioni OMI sono in euro: per un immobile in altra valuta non si mostra.
            'omi_comparison' => $this->omiComparison(),
            'isin' => $this->isin,
            'asset_type' => $this->asset_type,
            'currency' => $this->currency,
            'quantity' => $this->quantity,
            'avg_cost' => $this->avg_cost,
            'last_price' => $this->last_price,
            'last_price_at' => $this->last_price_at?->toIso8601String(),
            'notes' => $this->notes,
            // Prezzo effettivo usato per il valore di mercato e sua origine:
            // 'auto' (quotazione risolta, con price_as_of) → 'manual' → 'cost'.
            'effective_price' => $this->money($this->effectivePrice()),
            'price_source' => $this->priceSource(),
            'price_as_of' => $this->resolvedAsOf(),
            // Immobili: indice dell'ultimo punto usato, 'omi' (zona) o 'istat' (territorio).
            'price_index' => $this->resolvedIndex(),
            // Valori calcolati nella valuta dell'holding.
            'cost_basis' => $this->money($costBasis),
            'market_value' => $this->money($marketValue),
            'unrealized_pl' => $this->money($pl),
            'unrealized_pl_pct' => $costBasis > 0 ? $this->money($pl / $costBasis * 100) : null,
            // Derivati dal registro movimenti: cassa netta immessa e P/L chiuso sulle vendite.
            'net_invested' => $this->net_invested,
            'realized_pl' => $this->realized_pl,
            'total_fees' => $this->whenAggregated('transactions', 'fees', 'sum', fn ($sum) => $this->money((float) $sum)),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, string|null>|null */
    private function omiComparison(): ?array
    {
        $reference = $this->omiReference();
        if ($reference === null || $this->surface_sqm === null || $this->currency !== 'EUR') {
            return null;
        }

        $surface = (float) $this->surface_sqm;

        return [
            'semester' => $reference->semester->toDateString(),
            'surface_basis' => $reference->sup_nl, // L lorda, N netta
            'min' => $this->money($surface * (float) $reference->compr_min),
            'mid' => $this->money($surface * $reference->mid()),
            'max' => $this->money($surface * (float) $reference->compr_max),
        ];
    }

    private function money(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
