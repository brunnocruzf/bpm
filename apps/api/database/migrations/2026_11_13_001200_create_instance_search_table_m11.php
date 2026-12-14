<?php

use App\Runtime\InstanceSearch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // M11: busca global. Uma linha por solicitação e por "onde achar": protocolo, solicitante ou campo marcado como
        // pesquisável (o valor mais recente). Solicitação de teste nunca entra. O filtro de quem vê é sempre Access::visibleInstances.
        Schema::create('instance_search', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('process_instance_id')->constrained('process_instance')->cascadeOnDelete();
            $table->string('kind', 12); // number | requester | field
            $table->string('field_key', 80)->default('');
            $table->string('label', 120)->nullable();
            $table->string('value', 300);
            $table->string('normalized', 300);
            $table->timestamps();
            $table->unique(['process_instance_id', 'kind', 'field_key']);
        });

        if (DB::getDriverName() === 'pgsql') {
            // pg_trgm é extensão confiável (PG 13+): o dono da base cria sem superusuário
            DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
            DB::statement('CREATE INDEX instance_search_normalized_trgm ON instance_search USING gin (normalized gin_trgm_ops)');
        } else {
            Schema::table('instance_search', fn (Blueprint $table) => $table->index('normalized'));
        }

        // solicitações existentes: protocolo e solicitante (nenhum campo é pesquisável antes desta versão)
        DB::table('process_instance')->where('is_test', false)->orderBy('id')->select(['id', 'number', 'requester_name'])
            ->chunk(500, function ($rows) {
                $now = now();
                $insert = [];
                foreach ($rows as $r) {
                    foreach (['number' => $r->number, 'requester' => $r->requester_name] as $kind => $value) {
                        if ((string) $value !== '') {
                            $insert[] = ['id' => (string) Str::uuid(), 'process_instance_id' => $r->id, 'kind' => $kind, 'field_key' => '', 'label' => null,
                                'value' => mb_substr((string) $value, 0, 300), 'normalized' => InstanceSearch::normalize((string) $value), 'created_at' => $now, 'updated_at' => $now];
                        }
                    }
                }
                DB::table('instance_search')->insert($insert);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('instance_search');
    }
};
