<?php

namespace App\Settings\Types;

use App\Models\User;
use App\Settings\SettingType;
use App\Support\ApiProblem;

/**
 * Governança da publicação de fluxos (M24): com a segregação ligada, quem alterou o rascunho não o publica.
 * Antes era só BPM_REQUIRE_DISTINCT_PUBLISHER; a variável continua como valor inicial, enquanto nada for gravado aqui.
 */
class PublishingSettings extends SettingType
{
    public const KEY = 'flows.publishing';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Publicação de fluxos';
    }

    public function defaults(): array
    {
        return ['requireDistinctPublisher' => (bool) config('bpm.publish.require_distinct_publisher')];
    }

    public function normalize(array $input, array $current, User $by): array
    {
        $value = $input['requireDistinctPublisher'] ?? null;
        if (! is_bool($value)) {
            throw ApiProblem::validation(['requireDistinctPublisher' => ['Informe se a publicação exige outra pessoa.']]);
        }

        return ['requireDistinctPublisher' => $value];
    }

    public function statusAfterSave(array $value): array
    {
        return ['configured', null];
    }
}
