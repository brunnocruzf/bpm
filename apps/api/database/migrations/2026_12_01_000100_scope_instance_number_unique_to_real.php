<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // O número das solicitações de teste (HF-T0001) é por fluxo, e o exemplo do tour é um fluxo por pessoa: duas pessoas têm o
        // mesmo HF-T0001. A unicidade global vale só para as solicitações reais (a numeração oficial); em qualquer caso o número
        // continua único dentro do fluxo.
        Schema::table('process_instance', fn (Blueprint $table) => $table->dropUnique('process_instance_number_unique'));
        DB::statement('CREATE UNIQUE INDEX process_instance_number_real_unique ON process_instance (number) WHERE NOT is_test');
        Schema::table('process_instance', fn (Blueprint $table) => $table->unique(['catalog_id', 'number'], 'process_instance_catalog_number_unique'));
    }

    public function down(): void
    {
        Schema::table('process_instance', fn (Blueprint $table) => $table->dropUnique('process_instance_catalog_number_unique'));
        DB::statement('DROP INDEX process_instance_number_real_unique');
        Schema::table('process_instance', fn (Blueprint $table) => $table->unique('number', 'process_instance_number_unique'));
    }
};
