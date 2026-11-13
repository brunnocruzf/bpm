<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** N01: cancelamento pedido pelo usuário (quem, quando e por quê) e a regra do fluxo "o solicitante pode cancelar". */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('process_instance', function (Blueprint $table) {
            $table->timestamp('cancel_requested_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users');
            $table->text('cancel_reason')->nullable();
            $table->timestamp('cancelled_at')->nullable();
        });
        Schema::table('process_catalog', function (Blueprint $table) {
            $table->boolean('requester_can_cancel')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('process_catalog', fn (Blueprint $table) => $table->dropColumn('requester_can_cancel'));
        Schema::table('process_instance', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['cancel_requested_at', 'cancel_reason', 'cancelled_at']);
        });
    }
};
