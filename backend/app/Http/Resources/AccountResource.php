<?php

namespace App\Http\Resources;

use App\Models\Account;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Account
 */
class AccountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type,
            'currency' => $this->currency,
            'initial_balance' => $this->initial_balance,
            // Solo con ?with_balance=1: saldo di oggi, nella valuta del conto e in quella dell'utente.
            'balance' => $this->whenHas('balance'),
            'balance_base' => $this->whenHas('balance_base'),
            'color' => $this->color,
            'icon' => $this->icon,
            'is_archived' => $this->is_archived,
            'include_in_net_worth' => $this->include_in_net_worth,
            'is_primary' => $this->is_primary,
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
