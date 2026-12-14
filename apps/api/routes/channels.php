<?php

use App\Models\User;
use App\Tenancy\TenancyConfig;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Broadcast;

/*
| Canais de tempo real (ADR-0028). Todos privados: a assinatura sai de POST /api/v1/broadcasting/auth, que passa
| pelo mesmo login da API (Bearer). Cada pessoa só assina o próprio canal.
|
| Multiempresa (ADR-0039): ligada, o canal leva o tenant (tenants.{tenant}.users.{id}) e só é assinado por quem pertence ao tenant
| do contexto; o nome antigo (users.{id}) deixa de valer. Desligada, vale o nome de sempre.
*/
Broadcast::channel('users.{id}', fn (User $user, string $id) => ! TenancyConfig::fromConfig()->enabled && (string) $user->id === $id);

Broadcast::channel('tenants.{tenant}.users.{id}', fn (User $user, string $tenant, string $id) => TenancyConfig::fromConfig()->enabled
    && app(TenantContext::class)->has()
    && app(TenantContext::class)->id() === $tenant
    && (string) $user->tenant_id === $tenant
    && (string) $user->id === $id);
