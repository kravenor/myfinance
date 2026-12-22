<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Elenco ed eliminazione dei semestri caricati: un file nazionale ha ~160k righe.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('omi_quotations', function (Blueprint $table) {
            $table->index(['user_id', 'semester']);
        });
    }

    public function down(): void
    {
        Schema::table('omi_quotations', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'semester']);
        });
    }
};
