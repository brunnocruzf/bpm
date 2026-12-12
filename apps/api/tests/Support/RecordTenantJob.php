<?php

namespace Tests\Support;

use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Job de teste: registra o tenant do contexto em que foi executado. */
class RecordTenantJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** @var list<string|null> */
    public static array $seen = [];

    public function handle(): void
    {
        self::$seen[] = app(TenantContext::class)->has() ? app(TenantContext::class)->id() : null;
    }
}
