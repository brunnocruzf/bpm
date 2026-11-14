<?php

namespace App\Integrations\Rest;

use App\Integrations\IntegrationUnavailable;
use App\Models\IntegrationEndpoint;

/**
 * M18: política de repetição automática de um endpoint. Leitura (GET) repete pela política, sem exigir nada.
 * Escrita só repete com cabeçalho de idempotência configurado: o servidor de destino reconhece a repetição e não duplica
 * o efeito. Sem cabeçalho, a escrita nunca é repetida automaticamente (resultado incerto exige conferência manual).
 * Só as chamadas em segundo plano (etapas automáticas) repetem; a consulta de um formulário não segura a tela.
 */
final class RetryPolicy
{
    public const MAX_ATTEMPTS = 5;

    public const MAX_WAIT_SECONDS = 30;

    /** Códigos HTTP que a pessoa pode escolher repetir. */
    public const STATUSES = [408, 425, 429, 500, 502, 503, 504];

    public const DEFAULTS = ['attempts' => 2, 'waitSeconds' => 2, 'statuses' => [408, 429, 500, 502, 503, 504], 'onNoResponse' => true];

    /** @var list<int> */
    public readonly array $statuses;

    /** @param list<int> $statuses */
    public function __construct(
        public readonly int $attempts,
        public readonly int $waitSeconds,
        array $statuses,
        public readonly bool $onNoResponse,
        public readonly bool $hasKey,
        public readonly bool $isWrite,
    ) {
        $this->statuses = $statuses;
    }

    public static function of(IntegrationEndpoint $endpoint): self
    {
        $p = array_merge(self::DEFAULTS, array_intersect_key((array) ($endpoint->retry_policy ?? []), self::DEFAULTS));

        return new self(
            max(0, min(self::MAX_ATTEMPTS, (int) $p['attempts'])),
            max(0, min(self::MAX_WAIT_SECONDS, (int) $p['waitSeconds'])),
            array_values(array_map('intval', array_intersect((array) $p['statuses'], self::STATUSES))),
            (bool) $p['onNoResponse'],
            (string) $endpoint->idempotency_header !== '',
            $endpoint->isWrite(),
        );
    }

    /** Tentativas extras que valem para este endpoint. */
    public function extraAttempts(): int
    {
        return $this->isWrite && ! $this->hasKey ? 0 : $this->attempts;
    }

    /** always = leitura que repete; with_key = escrita com chave; never = não repete. */
    public function mode(): string
    {
        return match (true) {
            $this->attempts === 0 => 'never',
            ! $this->isWrite => 'always',
            $this->hasKey => 'with_key',
            default => 'never',
        };
    }

    public function shouldRetry(IntegrationUnavailable $e): bool
    {
        if ($e->httpStatus !== null) {
            return in_array($e->httpStatus, $this->statuses, true);
        }

        return $this->onNoResponse && in_array($e->reason, ['timeout', 'connection_failed'], true);
    }

    /** @return array{attempts:int, waitSeconds:int, statuses:list<int>, onNoResponse:bool} */
    public function toArray(): array
    {
        return ['attempts' => $this->attempts, 'waitSeconds' => $this->waitSeconds, 'statuses' => $this->statuses, 'onNoResponse' => $this->onNoResponse];
    }
}
