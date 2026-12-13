<?php

namespace App\Jobs;

use App\Identity\Google\GoogleDirectorySyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Executa uma importação/prévia do diretório do Google no worker (nunca no request HTTP nem no browser). */
class RunGoogleDirectorySync implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3500;

    public function __construct(public readonly string $runId) {}

    public function handle(GoogleDirectorySyncService $service): void
    {
        $service->execute($this->runId);
    }
}
