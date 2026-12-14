<?php

use App\Models\User;
use Database\Seeders\Blueprints\For023;
use Illuminate\Database\Migrations\Migration;

/** Instala o FOR-023 em bases existentes da TMSA e IMS; a instalação nova usa DatabaseSeeder. */
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(config('bpm.organization.key'), ['tmsa', 'ims'], true) || ! User::query()->exists()) {
            return;
        }

        For023::install();
    }

    public function down(): void
    {
        // O fluxo pode ter instâncias; remoção é feita pela aplicação, nunca pelo rollback da migration.
    }
};
