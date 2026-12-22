<?php

namespace App\Http\Requests\InvestmentHolding;

use App\Models\OmiQuotation;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class UpdateInvestmentHoldingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * `quantity` e `avg_cost` non compaiono: sono derivati dal registro movimenti
     * (`investment-holdings/{id}/transactions`) e un update diretto li
     * sovrascriverebbe fino al ricalcolo successivo.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'account_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::exists('accounts', 'id')->where(
                    fn (Builder $q) => $q->where('user_id', Auth::id())->where('type', 'investment')
                ),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'symbol' => ['sometimes', 'nullable', 'string', 'max:40', Rule::when(
                $this->input('asset_type', $this->route('investment_holding')?->asset_type) === 'real_estate',
                [Rule::in(config('finance.prices.istat.areas'))],
            )],
            // Zona OMI caricata dall'utente (solo immobili): tipologia e stato vanno con la zona.
            // Quella già salvata resta valida anche se i suoi semestri sono stati eliminati.
            'omi_zone' => ['sometimes', 'nullable', 'string', 'max:16', Rule::when(
                $this->input('omi_zone') !== $this->route('investment_holding')?->omi_zone,
                [Rule::exists('omi_quotations', 'link_zona')->where('user_id', $this->user()->id)],
            )],
            'omi_type' => ['sometimes', 'nullable', 'required_with:omi_zone', 'integer', 'min:1', 'max:65535'],
            'omi_state' => ['sometimes', 'nullable', 'required_with:omi_zone', Rule::in(OmiQuotation::STATES)],
            'surface_sqm' => ['sometimes', 'nullable', 'numeric', 'min:1', 'max:999999'],
            'isin' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{2}[A-Z0-9]{9}[0-9]$/'],
            'asset_type' => ['sometimes', 'required', Rule::in(['stock', 'etf', 'fund', 'bond', 'crypto', 'commodity', 'certificate', 'real_estate', 'cash', 'other'])],
            'currency' => ['sometimes', 'string', 'size:3'],
            'last_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'between:0,9999999999999.99999999'],
            'last_price_at' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('isin')) {
            $this->merge(['isin' => strtoupper(trim((string) $this->input('isin')))]);
        }
    }
}
