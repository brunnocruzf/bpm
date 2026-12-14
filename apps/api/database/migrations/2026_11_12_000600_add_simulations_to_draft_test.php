<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // "Testar rascunho": respostas e falhas simuladas das integrações e tempos avançados, para a linha do tempo.
        Schema::table('draft_test', function (Blueprint $table) {
            $table->json('simulations')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('draft_test', function (Blueprint $table) {
            $table->dropColumn('simulations');
        });
    }
};
