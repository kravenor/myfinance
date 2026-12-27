<?php

namespace App\Http\Requests\Transaction;

use App\Models\Transaction;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class BulkTransactionRequest extends FormRequest
{
    /** Quante transazioni al massimo per richiesta: una pagina intera dell'elenco. */
    public const MAX_IDS = 200;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $ownedBy = fn (string $table) => Rule::exists($table, 'id')
            ->where(fn (Builder $q) => $q->where('user_id', Auth::id()));

        return [
            'action' => ['required', 'in:categorize,add_tags,delete'],
            'ids' => ['required', 'array', 'max:'.self::MAX_IDS],
            'ids.*' => ['integer', 'distinct'],
            // Presente anche se null: togliere la categoria deve essere una scelta esplicita.
            'category_id' => ['exclude_unless:action,categorize', 'present', 'nullable', 'integer', $ownedBy('categories')],
            'tag_ids' => ['exclude_unless:action,add_tags', 'required', 'array', 'max:50'],
            'tag_ids.*' => ['integer', $ownedBy('tags')],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            // Una sola query invece di un `exists` per id; il global scope esclude quelli di altri utenti.
            $ids = $this->input('ids');
            if (Transaction::query()->whereKey($ids)->count() !== count($ids)) {
                $validator->errors()->add('ids', 'Alcune transazioni non esistono più: ricarica l\'elenco.');
            }
        });
    }
}
