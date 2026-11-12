<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // "Testar rascunho": o e-mail vai só ao testador; aqui fica para quem iria na vida real (recipient, endereço,
        // nome) e o assunto original, para a tela do teste mostrar.
        Schema::table('notification_outbox', function (Blueprint $table) {
            $table->json('test_original')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('notification_outbox', function (Blueprint $table) {
            $table->dropColumn('test_original');
        });
    }
};
