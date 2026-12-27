<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

abstract class Controller
{
    use AuthorizesRequests;

    /** Righe per pagina dalla query string, tra 1 e 200 (il massimo che chiede il frontend per le select). */
    /**
     * «Oggi» per i saldi: il client manda `as_of` perché il suo giorno può non essere quello del server (UTC).
     */
    protected function asOf(Request $request): Carbon
    {
        $request->validate(['as_of' => ['nullable', 'date']]);

        return $request->filled('as_of') ? Carbon::parse($request->string('as_of'))->startOfDay() : Carbon::today();
    }

    protected function perPage(Request $request, int $default): int
    {
        return min(max($request->integer('per_page', $default), 1), 200);
    }
}
