<?php

namespace App\Settings\Types;

use App\Models\IntegrationConnection;
use App\Models\User;
use App\Settings\SettingType;
use App\Support\ApiProblem;

/**
 * Canal opcional do Teams (N08), por organização: os mesmos avisos que vão por e-mail vão também ao Teams, aos mesmos
 * destinatários, por uma conexão do catálogo de integrações (Microsoft Graph). Guarda só a conexão escolhida e a chave
 * ligar/desligar. A preferência por canal de cada pessoa (M15) entra no ponto marcado em InAppNotifier.
 */
class TeamsSettings extends SettingType
{
    public const KEY = 'notifications.teams';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Notificações no Teams';
    }

    public function defaults(): array
    {
        return ['enabled' => false, 'connectionId' => null];
    }

    /** Conexões que podem enviar mensagem a um usuário: habilitadas e com OAuth2 client credentials. */
    public static function eligibleConnections(): array
    {
        return IntegrationConnection::where('enabled', true)->where('auth_type', 'oauth2_client_credentials')->orderBy('name')->get()
            ->map(fn (IntegrationConnection $c) => ['id' => $c->id, 'name' => $c->name, 'system' => $c->system])->all();
    }

    public function normalize(array $input, array $current, User $by): array
    {
        $enabled = $input['enabled'] ?? null;
        $id = $input['connectionId'] ?? null;
        if (! is_bool($enabled)) {
            throw ApiProblem::validation(['enabled' => ['Informe se os avisos também vão pelo Teams.']]);
        }
        if ($id !== null && (! is_string($id) || ! preg_match('/^[0-9a-f-]{36}$/i', $id))) {
            throw ApiProblem::validation(['connectionId' => ['Escolha uma conexão do catálogo de integrações.']]);
        }
        $eligible = collect(self::eligibleConnections())->pluck('id')->all();
        if ($enabled && ($id === null || ! in_array($id, $eligible, true))) {
            throw ApiProblem::validation(['connectionId' => ['Escolha uma conexão ativa do catálogo, com login de aplicativo (OAuth2), que possa enviar mensagem a um usuário.']]);
        }

        return ['enabled' => $enabled, 'connectionId' => $id !== null && in_array($id, $eligible, true) ? $id : null];
    }

    public function statusAfterSave(array $value): array
    {
        return empty($value['enabled']) ? ['disabled', null] : ['configured', null];
    }

    public function present(array $value): array
    {
        $connection = ! empty($value['connectionId']) ? IntegrationConnection::find($value['connectionId']) : null;

        return [
            'enabled' => (bool) ($value['enabled'] ?? false),
            'connectionId' => $value['connectionId'] ?? null,
            'connection' => $connection ? ['id' => $connection->id, 'name' => $connection->name, 'system' => $connection->system] : null,
            'eligibleConnections' => self::eligibleConnections(),
            // exemplo fixo: a mensagem leva só título, tipo e link; nenhum dado do formulário vai ao Teams
            'preview' => [
                'title' => 'Nova tarefa: 11 — Gerar RACF',
                'subtitle' => 'IRR-000001/26 · Item Reprovado no Recebimento',
                'due' => 'Prazo: 16 de out., 10:05',
                'action' => 'Abrir tarefa',
                'note' => 'A mensagem leva só o título, o tipo e o link. Nenhum dado do formulário vai ao Teams.',
            ],
        ];
    }
}
