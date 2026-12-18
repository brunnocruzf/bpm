<?php

namespace App\Forms;

use App\Identity\EmployeeDirectory;
use App\Integrations\BpmOperations;
use App\Models\IntegrationBinding;
use App\Models\IntegrationEndpoint;
use App\Packages\FormPackages;
use App\Packages\IntegrationPackages;
use App\Support\SystemLabel;

/**
 * Catálogo de extensões TMSA permitidas nos formulários:
 *  - properties.tmsaAuto: campo preenchido pelo servidor (nunca pelo cliente);
 *  - componente "axlookup": consulta a um sistema externo com preenchimento de campos destino.
 */
final class FieldCatalog
{
    public const AUTO_SOURCES = [
        'user.name' => 'Usuário logado — nome',
        'user.area' => 'Usuário logado — área',
        'user.email' => 'Usuário logado — e-mail',
        'user.registration' => 'Usuário logado — matrícula',
        'now.date' => 'Data atual',
        'now.datetime' => 'Data e hora atuais',
        'instance.number' => 'Número da solicitação',
        'instance.requesterName' => 'Solicitante — nome',
        'instance.requesterArea' => 'Solicitante — área',
        'instance.startedAt' => 'Data de abertura',
    ];

    /** sequence:RACF → número anual "RACF-000001/26"; counter:X → contador por instância. */
    public const AUTO_PATTERN = '/^(sequence|counter):[A-Z][A-Z0-9_]{1,19}$/';

    /** requester.matches:<referência> → "sim" quando o solicitante é o usuário da referência (calculado no envio). */
    public const REQUESTER_MATCHES = 'requester.matches:';

    /** Prefixo das consultas publicadas no catálogo de integrações (endpoint GET exposto aos formulários). */
    public const API_PREFIX = 'api:';

    /**
     * Consulta criada no catálogo de integrações: mapeamento personalizado ("map:<chave>") ou
     * publicação direta legada de endpoint ("api:<identificador>").
     */
    public static function isCatalogLookupSource(string $source): bool
    {
        return str_starts_with($source, self::API_PREFIX) || str_starts_with($source, IntegrationBinding::CUSTOM_PREFIX);
    }

    /**
     * Consultas internas: leem o próprio banco do BPM (sem integração externa nem vínculo em Mapeamentos).
     *
     * @return array<string, array{label:string, operation:string, fields:array<string,string>, system:string}>
     */
    public static function internalLookupSources(): array
    {
        return [
            EmployeeDirectory::SOURCE => [
                'label' => 'Matrícula → Colaborador e gestor imediato (usuários do Entra)',
                'operation' => 'directory.employee',
                'fields' => EmployeeDirectory::FIELDS,
                'system' => 'cadastro de usuários',
            ],
        ];
    }

    /**
     * Fontes dos pacotes de integração (resolvem mesmo com o pacote desativado) + consultas internas + endpoints publicados como consulta ("api:<identificador>") + consultas
     * criadas em Integrações → Mapeamentos ("map:<chave>").
     *
     * @return array<string, array{label:string, operation:string, fields:array<string,string>, system?:string}>
     */
    public static function lookupSources(bool $onlyActive = false): array
    {
        $sources = IntegrationPackages::lookupSources($onlyActive) + self::internalLookupSources() + BpmOperations::customLookupSources();
        try {
            foreach (IntegrationEndpoint::with('connection')->where('enabled', true)->where('method', 'GET')->get() as $e) {
                $cfg = (array) ($e->lookup ?? []);
                if (empty($cfg['expose']) || empty($cfg['inputParam']) || empty($cfg['fields'])) {
                    continue;
                }
                $labels = collect((array) ($e->response_fields ?? []))->pluck('label', 'path')->all();
                $fields = [];
                foreach ((array) $cfg['fields'] as $path) {
                    $fields[(string) $path] = (string) ($labels[$path] ?? $path);
                }
                $sources[self::API_PREFIX.$e->key] = ['label' => (string) ($cfg['label'] ?? $e->name).' ('.$e->connection->system.')', 'operation' => 'endpoint:'.$e->key, 'fields' => $fields, 'system' => $e->connection->system];
            }
        } catch (\Throwable) {
            // banco indisponível/migração pendente: somente as fontes fixas
        }

        return $sources;
    }

    public static function isValidAuto(string $value): bool
    {
        if (str_starts_with($value, self::REQUESTER_MATCHES)) {
            return preg_match(FormioSchema::KEY_PATTERN, substr($value, strlen(self::REQUESTER_MATCHES))) === 1;
        }

        return array_key_exists($value, self::AUTO_SOURCES) || preg_match(self::AUTO_PATTERN, $value) === 1;
    }

    /** @return array<string,mixed> */
    public static function describe(): array
    {
        $lookups = [];
        // o catálogo do editor só oferece as fontes dos pacotes ativos; o que já está em formulários continua resolvendo
        foreach (self::lookupSources(true) as $key => $def) {
            // serverOnly: o dado fica só no servidor (nunca vai ao navegador): os IDs internos da consulta de colaborador
            $lookups[] = ['key' => $key, 'label' => $def['label'], 'system' => $def['system'] ?? SystemLabel::API, 'fields' => array_map(
                fn ($k, $v) => ['key' => $k, 'label' => $v, 'serverOnly' => $key === EmployeeDirectory::SOURCE && in_array($k, EmployeeDirectory::USER_REFS, true)],
                array_keys($def['fields']), $def['fields'],
            )];
        }

        return [
            'autoSources' => array_map(fn ($k, $v) => ['key' => $k, 'label' => $v], array_keys(self::AUTO_SOURCES), self::AUTO_SOURCES),
            'autoPatterns' => ['sequence:<CHAVE>', 'counter:<CHAVE>', self::REQUESTER_MATCHES.'<referência>'],
            'lookupSources' => $lookups,
            'componentTypes' => FormioSchema::allowedTypes(),
            'formPackages' => FormPackages::active(),
        ];
    }
}
