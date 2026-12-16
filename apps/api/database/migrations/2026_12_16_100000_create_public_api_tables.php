<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // API pública (N07) é DE TENANT: a conta de serviço pertence a um usuário de um tenant, e assinaturas e
        // entregas de webhook referem fluxos e instâncias dele. O token é procurado no contexto do host (ResolveTenant
        // roda antes), então a chave de um tenant não abre a API de outro.
        Schema::create('service_account', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenant')->restrictOnDelete();
            $table->foreignUuid('user_id')->unique()->constrained('users');
            $table->string('token_hash', 64)->unique();
            $table->json('scopes');
            $table->json('flow_ids');
            $table->json('allowed_ips');
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestamps();
        });
        Schema::create('public_api_request', function (Blueprint $table) {
            $table->foreignUuid('tenant_id')->constrained('tenant')->restrictOnDelete();
            $table->foreignUuid('account_id')->constrained('service_account');
            $table->string('key_hash', 64);
            $table->string('fingerprint', 64);
            $table->uuid('resource_id');
            $table->primary(['account_id', 'key_hash']);
        });
        Schema::create('webhook_subscription', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenant')->restrictOnDelete();
            $table->string('name', 120);
            $table->text('url');
            $table->string('secret_ref');
            $table->json('events');
            $table->json('flow_ids');
            $table->boolean('enabled');
            $table->timestamps();
        });
        Schema::create('webhook_delivery', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenant')->restrictOnDelete();
            $table->foreignUuid('subscription_id')->constrained('webhook_subscription');
            $table->uuid('catalog_id');
            $table->string('event', 40);
            $table->string('event_key');
            $table->text('destination');
            $table->text('body');
            $table->string('status', 20);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->timestampTz('available_at');
            $table->uuid('lease')->nullable();
            $table->timestamps();
            $table->unique(['subscription_id', 'event_key']);
            $table->index(['status', 'available_at']);
        });

        Schema::table('attachment', fn (Blueprint $table) => $table->uuid('public_flow_id')->nullable());
        Schema::table('task_projection', fn (Blueprint $table) => $table->timestampTz('webhook_overdue_at')->nullable());

        if (DB::getDriverName() === 'pgsql') {
            $expr = "(tenant_id = nullif(current_setting('app.tenant_id', true), '')::uuid or current_setting('app.rls_bypass', true) = 'on')";
            foreach (['service_account', 'public_api_request', 'webhook_subscription', 'webhook_delivery'] as $table) {
                DB::statement("ALTER TABLE \"{$table}\" ENABLE ROW LEVEL SECURITY");
                DB::statement("CREATE POLICY tenant_isolation ON \"{$table}\" USING {$expr} WITH CHECK {$expr}");
            }
        }
    }

    public function down(): void
    {
        Schema::table('attachment', fn (Blueprint $table) => $table->dropColumn('public_flow_id'));
        Schema::table('task_projection', fn (Blueprint $table) => $table->dropColumn('webhook_overdue_at'));
        Schema::dropIfExists('webhook_delivery');
        Schema::dropIfExists('webhook_subscription');
        Schema::dropIfExists('public_api_request');
        Schema::dropIfExists('service_account');
    }
};
