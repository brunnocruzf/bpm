<?php

namespace App\Jobs;

use App\Flow\Scenarios\TestScenarios;
use App\Models\ProcessCatalog;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Conduz a reexecução dos cenários (M04) enquanto ninguém consulta a tela: o motor responde de forma assíncrona, então a
 * cada poucos segundos avança um passo e se reenfileira até todas terminarem.
 */
class AdvanceScenarioRuns implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $catalogId, public readonly string $userId)
    {
        $this->onQueue('engine');
    }

    public function handle(TestScenarios $scenarios): void
    {
        $catalog = ProcessCatalog::find($this->catalogId);
        $user = User::find($this->userId);
        if (! $catalog || ! $user) {
            return;
        }
        $scenarios->advanceFor($catalog, $user);
        if ($scenarios->hasActive($catalog, $user)) {
            self::dispatch($this->catalogId, $this->userId)->delay(now()->addSeconds(2));
        }
    }
}
