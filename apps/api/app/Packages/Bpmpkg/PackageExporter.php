<?php

namespace App\Packages\Bpmpkg;

use App\Flow\StageCatalog;
use App\Forms\FieldCatalog;
use App\Forms\FormioSchema;
use App\Identity\EmployeeDirectory;
use App\Models\BpmGroup;
use App\Models\ProcessDefinitionVersion;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use ZipArchive;

/** Monta o pacote .bpmpkg de uma versão (publicada ou rascunho). Nunca leva membros, endereços, segredos nem solicitações. */
class PackageExporter
{
    /** @return array{bytes:string, fileName:string, hash:string} */
    public function export(ProcessDefinitionVersion $version, User $by): array
    {
        $catalog = $version->catalog;
        $catalog->assertExecutable('ser exportada como pacote');
        $stages = $version->stages()->with('form')->orderBy('position')->get();
        $keyById = $stages->pluck('stage_key', 'id');

        $flowStages = [];
        $forms = [];
        $notifications = [];
        $groupRefs = [];
        $integrations = [];
        foreach ($stages as $s) {
            $config = (array) $s->config;
            $notify = $config['notifyAssignee'] ?? null;
            unset($config['notifyAssignee']);
            if (isset($config['visibility']['users'])) {
                // ADR-0029: o UUID de um usuário não existe em outro ambiente; a validação do rascunho importado avisa se sobrar regra sem alvo
                $config['visibility']['users'] = [];
            }
            if (is_array($notify)) {
                $notifications[] = ['stageKey' => $s->stage_key] + $notify;
            }
            foreach (GroupRefs::collect($s->lane, $config) as $g) {
                $groupRefs[$g] = true;
            }
            if (($op = $config['operation'] ?? null) && is_string($op)) {
                $def = StageCatalog::serviceOperations()[$op] ?? null;
                $integrations[$op] = ['operation' => $op, 'kind' => 'task', 'label' => $def['label'] ?? $op, 'inputs' => $def['inputs'] ?? [], 'outputs' => $def['outputs'] ?? []];
            }
            $flowStages[] = ['key' => $s->stage_key, 'elementId' => $s->element_id, 'name' => $s->name, 'type' => $s->stage_type, 'lane' => $s->lane,
                'position' => (int) $s->position, 'description' => $s->description, 'config' => $config];
            if ($s->form) {
                $forms[$s->form->form_key] = ['formKey' => $s->form->form_key, 'stageKey' => $s->stage_key, 'title' => $s->form->title, 'schema' => $s->form->schema];
                foreach (self::lookupSources((array) $s->form->schema) as $source) {
                    $def = FieldCatalog::lookupSources()[$source] ?? null;
                    $integrations[$source] = ['operation' => $source, 'kind' => 'lookup', 'label' => $def['label'] ?? $source, 'inputs' => ['value'], 'outputs' => array_keys($def['fields'] ?? [])];
                }
            }
        }
        $flowTransitions = [];
        foreach ($version->transitions()->orderBy('position')->get() as $t) {
            $flowTransitions[] = ['elementId' => $t->element_id, 'source' => $keyById[$t->source_stage_id] ?? null, 'target' => $keyById[$t->target_stage_id] ?? null,
                'label' => $t->label, 'condition' => $t->condition, 'isDefault' => (bool) $t->is_default, 'position' => (int) $t->position];
        }
        $names = BpmGroup::whereIn('key', array_keys($groupRefs))->pluck('name', 'key');
        $groups = array_map(fn (string $k) => ['key' => $k, 'name' => (string) ($names[$k] ?? $k)], array_keys($groupRefs));

        $files = [
            PackageFormat::FLOW => ['settings' => (array) ($version->settings ?? []), 'stages' => $flowStages, 'transitions' => $flowTransitions],
            PackageFormat::GROUPS => $groups,
            PackageFormat::INTEGRATIONS => array_values($integrations),
            PackageFormat::NOTIFICATIONS => $notifications,
            PackageFormat::SCENARIOS => app(PackageScenarios::class)->export($catalog),
        ];
        foreach ($forms as $key => $form) {
            $files[PackageFormat::FORMS_DIR.$key.'.json'] = $form;
        }
        $contents = array_map(fn ($v) => PackageFormat::json($v), $files);
        $hashes = array_map(fn (string $c) => hash('sha256', $c), $contents);

        $manifest = [
            'format' => PackageFormat::VERSION,
            'productVersion' => (string) config('bpm.version'),
            'exportedAt' => now('UTC')->toIso8601String(),
            'author' => ['name' => $by->name],
            'flow' => ['key' => $catalog->key, 'name' => $catalog->name, 'category' => $catalog->category, 'prefix' => $catalog->instance_prefix, 'description' => $catalog->description, 'version' => $version->version],
            'counts' => ['stages' => count($flowStages), 'forms' => count($forms), 'notifications' => count($notifications), 'scenarios' => count($files[PackageFormat::SCENARIOS])],
            'files' => $hashes,
            'hash' => PackageFormat::hashOf($hashes),
        ];

        $tmp = tempnam(sys_get_temp_dir(), 'bpmpkg');
        $zip = new ZipArchive;
        if ($tmp === false || $zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            throw ApiProblem::unavailable('Não foi possível montar o pacote agora. Tente de novo.', 'package_unavailable');
        }
        $zip->addFromString(PackageFormat::MANIFEST, PackageFormat::json($manifest));
        foreach ($contents as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        AuditLogger::record('flow.package_exported', 'process_catalog', $catalog->id, ['key' => $catalog->key, 'version' => $version->version, 'hash' => $manifest['hash'], 'stages' => count($flowStages), 'forms' => count($forms)], null, $by,
            context: ['object_name' => $catalog->name]);

        return ['bytes' => $bytes, 'fileName' => $catalog->key.'-v'.$version->version.'.'.PackageFormat::EXTENSION, 'hash' => $manifest['hash']];
    }

    /**
     * Fontes de consulta (axlookup) de um formulário, em qualquer nível, menos a interna (existe em todo ambiente).
     *
     * @param  array<string,mixed>  $schema
     * @return list<string>
     */
    public static function lookupSources(array $schema): array
    {
        $out = [];
        $walk = function (array $components) use (&$walk, &$out): void {
            foreach ($components as $c) {
                if (($c['type'] ?? '') === 'axlookup' && is_string($c['lookupSource'] ?? null) && $c['lookupSource'] !== EmployeeDirectory::SOURCE) {
                    $out[$c['lookupSource']] = true;
                }
                $walk(FormioSchema::children($c));
            }
        };
        $walk((array) ($schema['components'] ?? []));

        return array_keys($out);
    }
}
