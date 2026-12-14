<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Liberação adiada (pagehide): marca a janela em que a mesma pessoa, recarregando a aba, retoma a edição com
        // um sessionId novo (resumeSessionId). Aba duplicada não passa: a original não saiu, então não há liberação pendente.
        Schema::table('draft_edit_lock', function (Blueprint $table) {
            $table->timestamp('released_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('draft_edit_lock', function (Blueprint $table) {
            $table->dropColumn('released_at');
        });
    }
};
