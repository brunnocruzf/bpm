<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $raw = DB::table('app_setting')->where('key', 'catalog.categories')->value('value');
        $items = $raw ? (json_decode($raw, true)['items'] ?? []) : [];
        $items = $items ?: ['Qualidade', 'Compras', 'Operações', 'Financeiro', 'Outros'];
        DB::table('process_catalog')->whereNull('tour_owner_id')->whereNotIn('category', $items)->update(['category' => 'Outros']);
    }

    public function down(): void
    {
        // Normalização de dados irreversível: não há como inferir o rótulo legado original.
    }
};
