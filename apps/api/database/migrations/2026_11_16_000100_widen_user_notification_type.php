<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // "instance_comment_mentioned" tem 26 caracteres e a coluna só aceitava 24: no PostgreSQL o sino da menção falhava
        // em silêncio (o InAppNotifier engole a exceção para não derrubar o e-mail).
        Schema::table('user_notification', function (Blueprint $table) {
            $table->string('type', 40)->change();
        });
    }

    public function down(): void
    {
        // sem volta: encolher a coluna perderia tipos já gravados
    }
};
