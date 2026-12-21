<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * N37 (Back-end 2): revisões imutáveis (`flow_doc_revision`), decisões de revisão (`flow_doc_review`)
 * e colunas de controle de acesso Opção B (D4) em `flow_doc_profile`.
 *
 * Multiempresa: revisão e decisão são DE TENANT. tenant_id NOT NULL, política tenant_isolation (RLS) e FK composta
 * (tenant_id, coluna) gêmea de cada FK simples (`bpm:tenancy verify-fks`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flow_doc_profile', function (Blueprint $table) {
            $table->jsonb('editors')->default('[]')->after('owner_id'); // UUIDs que estreitam designer/admin
            $table->jsonb('reviewers')->default('[]')->after('editors'); // [{type: user|group, id}]
            $table->boolean('readers_restricted')->default(false)->after('reviewers'); // false = todos autenticados; true = apenas reader_groups
            $table->jsonb('reader_groups')->default('[]')->after('readers_restricted'); // bpm_groups.key
        });

        Schema::create('flow_doc_revision', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenant')->restrictOnDelete();
            $table->foreignUuid('catalog_id')->constrained('process_catalog')->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('status', 20); // pending | current | returned | withdrawn | superseded
            $table->string('title', 120);
            $table->string('area', 60);
            $table->foreignUuid('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('author_name', 160);
            $table->string('reviewer_type', 16); // user | group
            $table->string('reviewer_id', 64); // UUID de usuário ou bpm_groups.key
            $table->string('reviewer_name', 160);
            $table->text('xml');
            $table->jsonb('profile')->default('{}');
            $table->jsonb('elements')->default('{}');
            $table->string('hash', 64); // SHA-256 canônico de xml + profile + elements
            $table->unsignedInteger('superseded_by')->nullable();
            $table->timestamp('requested_at');
            $table->timestamps();

            $table->unique(['catalog_id', 'number']);
            $table->index(['catalog_id', 'status']);
        });

        // Invariantes no banco (PostgreSQL e SQLite): no máximo uma vigente e no máximo um pedido pendente por documento.
        DB::statement("CREATE UNIQUE INDEX flow_doc_revision_one_current ON flow_doc_revision (catalog_id) WHERE status = 'current'");
        DB::statement("CREATE UNIQUE INDEX flow_doc_revision_one_pending ON flow_doc_revision (catalog_id) WHERE status = 'pending'");

        Schema::create('flow_doc_review', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenant')->restrictOnDelete();
            $table->foreignUuid('revision_id')->unique()->constrained('flow_doc_revision')->cascadeOnDelete();
            $table->string('action', 20); // approved | returned | withdrawn
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decided_by_name', 160);
            $table->text('comment')->nullable();
            $table->timestamp('decided_at');
            $table->timestamp('created_at')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            $expr = "(tenant_id = nullif(current_setting('app.tenant_id', true), '')::uuid or current_setting('app.rls_bypass', true) = 'on')";
            foreach (['flow_doc_revision', 'flow_doc_review'] as $table) {
                DB::statement("ALTER TABLE \"{$table}\" ENABLE ROW LEVEL SECURITY");
                DB::statement("CREATE POLICY tenant_isolation ON \"{$table}\" USING {$expr} WITH CHECK {$expr}");
            }
            $fks = [
                ['flow_doc_revision', 'catalog_id', 'process_catalog'], ['flow_doc_revision', 'author_id', 'users'],
                ['flow_doc_review', 'revision_id', 'flow_doc_revision'], ['flow_doc_review', 'decided_by', 'users'],
            ];
            foreach ($fks as [$child, $col, $parent]) {
                DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS \"{$parent}_tenant_id_id_unique\" ON \"{$parent}\" (tenant_id, id)");
                DB::statement("ALTER TABLE \"{$child}\" ADD CONSTRAINT \"{$child}_{$col}_tenant_fk\" FOREIGN KEY (tenant_id, \"{$col}\") REFERENCES \"{$parent}\" (tenant_id, id)");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('flow_doc_review');
        DB::statement('DROP INDEX IF EXISTS flow_doc_revision_one_pending');
        DB::statement('DROP INDEX IF EXISTS flow_doc_revision_one_current');
        Schema::dropIfExists('flow_doc_revision');
        Schema::table('flow_doc_profile', function (Blueprint $table) {
            $table->dropColumn(['editors', 'reviewers', 'readers_restricted', 'reader_groups']);
        });
    }
};
