<?php

namespace App\Packages;

use App\Forms\FormioSchema;
use App\Models\FormSchemaVersion;
use App\Models\ProcessDefinitionVersion;
use App\Settings\SettingsRepository;
use App\Settings\Types\FormPackagesSettings;
use Throwable;

/**
 * Pacotes de componentes de formulário que cada organização ativa (M05) e que também governam o que é do AX (M17).
 * Ativar ou desativar só muda o que a paleta e os catálogos do editor oferecem: formulários e fluxos que já usam o
 * pacote seguem abrindo, validando e sendo editados, e a saída do FormioSchemaSanitizer não muda (o hash dos
 * formulários publicados fica igual).
 */
final class FormPackages
{
    public const AX2012 = 'ax2012';

    public const ACTION_PLAN = 'action-plan';

    /** Chave do repetidor "Plano de ação" na paleta (datagrid com esta chave). */
    public const ACTION_PLAN_GRID_KEY = 'acoes';

    /**
     * @return array<string, array{title:string, description:string}>
     */
    public static function definitions(): array
    {
        return [
            self::AX2012 => [
                'title' => 'Integração',
                'description' => 'Consulta API e demais componentes que leem sistemas externos cadastrados em Integrações. Exigem uma integração configurada.',
            ],
            self::ACTION_PLAN => [
                'title' => 'Plano de ação',
                'description' => 'Repetidor “ações” com responsável, prazo e execução uma a uma, para etapas de tratativa.',
            ],
        ];
    }

    /**
     * Bloco pronto de cada pacote, como a paleta do editor o insere (B16: o agente insere o mesmo bloco). Hoje só o plano de ação tem
     * bloco; o AX 2012 traz um componente que precisa de fonte e mapeamento (`add_lookup_field`). ESPELHO de `actionPlanGrid` em
     * apps/web/src/components/forms/formio.ts: mudou um, mude o outro.
     *
     * @return array<string, array<string,mixed>> chave do pacote → componente do bloco
     */
    public static function blocks(): array
    {
        $text = fn (string $key, string $label, bool $required = false) => ['type' => 'textfield', 'key' => $key, 'label' => $label, 'input' => true] + ($required ? ['validate' => ['required' => true]] : []);

        return [
            self::ACTION_PLAN => [
                'type' => 'datagrid', 'key' => self::ACTION_PLAN_GRID_KEY, 'label' => 'Plano de ação', 'input' => true, 'addAnother' => 'Adicionar ação', 'validate' => ['required' => true],
                'components' => [
                    $text('acao', 'Ação', true),
                    $text('responsavel', 'Responsável', true),
                    ['type' => 'datetime', 'key' => 'prazo', 'label' => 'Data-prazo', 'input' => true, 'enableTime' => false, 'format' => 'dd/MM/yyyy', 'validate' => ['required' => true]],
                    $text('local', 'Local'),
                    $text('observacoes', 'Observações'),
                ],
            ],
        ];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::definitions());
    }

    /** Organização nova começa sem pacotes; TMSA e a demonstração (que rodam o PO 159) começam com todos (ADR-0019, ADR-0026). */
    public static function defaultActive(): array
    {
        $on = in_array((string) config('bpm.organization.key'), ['tmsa', 'demo'], true);

        return array_fill_keys(self::keys(), $on);
    }

    /** @return list<string> chaves dos pacotes ativos */
    public static function active(): array
    {
        try {
            $value = app(SettingsRepository::class)->value(new FormPackagesSettings);
        } catch (Throwable) {
            return self::keys(); // banco indisponível/migração pendente: nada some da paleta
        }

        return array_values(array_filter(self::keys(), fn (string $k) => ! empty($value['active'][$k])));
    }

    public static function isActive(string $key): bool
    {
        return in_array($key, self::active(), true);
    }

    /**
     * Quantos formulários e fluxos usam cada pacote (versões em rascunho ou publicadas; um formulário conta uma vez).
     *
     * @return array<string, array{forms:int, flows:int}>
     */
    public static function usage(): array
    {
        $forms = array_fill_keys(self::keys(), []);
        $flows = array_fill_keys(self::keys(), []);
        FormSchemaVersion::query()
            ->join('process_definition_version as v', 'v.id', '=', 'form_schema_version.definition_version_id')
            ->whereIn('v.status', [ProcessDefinitionVersion::STATUS_DRAFT, ProcessDefinitionVersion::STATUS_PUBLISHED])
            ->select(['form_schema_version.id', 'form_schema_version.form_key', 'form_schema_version.schema', 'v.catalog_id'])
            ->cursor()
            ->each(function (FormSchemaVersion $form) use (&$forms, &$flows) {
                foreach (self::usedBy((array) $form->schema) as $key) {
                    $forms[$key][$form->getAttribute('catalog_id').'/'.$form->form_key] = true;
                    $flows[$key][(string) $form->getAttribute('catalog_id')] = true;
                }
            });

        $out = [];
        foreach (self::keys() as $key) {
            $out[$key] = ['forms' => count($forms[$key]), 'flows' => count($flows[$key])];
        }

        return $out;
    }

    /**
     * Pacotes cujos componentes aparecem no schema (em qualquer nível, inclusive dentro de grades).
     *
     * @param  array<string,mixed>  $schema
     * @return list<string>
     */
    public static function usedBy(array $schema): array
    {
        $found = [];
        $walk = function (array $components) use (&$walk, &$found): void {
            foreach ($components as $c) {
                $type = (string) ($c['type'] ?? '');
                if ($type === 'axlookup') {
                    $found[self::AX2012] = true;
                }
                if ($type === 'datagrid' && ($c['key'] ?? null) === self::ACTION_PLAN_GRID_KEY) {
                    $found[self::ACTION_PLAN] = true;
                }
                $walk(FormioSchema::children($c));
            }
        };
        $walk((array) ($schema['components'] ?? []));

        return array_keys($found);
    }
}
