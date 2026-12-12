<?php

namespace App\Flow;

use App\Audit\AuditDiff;
use App\Forms\FormioSchema;
use App\Forms\FormioSchemaSanitizer;
use App\Models\FormSchemaVersion;
use App\Models\ProcessDefinitionVersion;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

/** Persistência de schemas Form.io (somente em rascunho; publicados são imutáveis). */
class FormSchemaService
{
    /** @var list<array{code:string, stageKey:string, message:string}> */
    private array $warnings = [];

    public function __construct(
        private readonly FormioSchemaSanitizer $sanitizer,
        private readonly StageService $stages,
    ) {}

    /** @param array<string,mixed> $schema */
    public function save(FormSchemaVersion $form, array $schema, ?string $title, User $user, ?int $lockVersion = null): FormSchemaVersion
    {
        $version = $form->definitionVersion;
        $this->warnings = [];
        StageService::assertDraft($version, $lockVersion);
        $clean = $this->sanitizer->sanitize($schema);
        // salvamento automático: o mesmo conteúdo não muda nada (nem lockVersion, nem auditoria, nem histórico)
        $newTitle = $title !== null && trim($title) !== '' ? mb_substr(strip_tags(trim($title)), 0, 160) : $form->title;
        if (FormioSchema::hash($clean) === $form->hash && $newTitle === $form->title && json_encode($clean) === json_encode($form->schema)) {
            return $form;
        }

        return DB::transaction(function () use ($form, $clean, $title, $user, $version) {
            $beforeFields = array_map(fn ($f) => $f['type'].': '.$f['label'], FormioSchema::fieldMap((array) $form->schema));
            $beforeTitle = $form->title;
            $beforeHash = $form->hash;
            $form->schema = $clean;
            $form->hash = FormioSchema::hash($clean);
            if ($title !== null && trim($title) !== '') {
                $form->title = mb_substr(strip_tags(trim($title)), 0, 160);
            }
            $form->save();
            $this->stages->touch($version, $user);
            AuditLogger::record('form.saved', 'form_schema_version', $form->id, [
                'formKey' => $form->form_key,
                'fields' => array_keys(FormioSchema::fieldMap($clean)),
                'hash' => $form->hash,
            ], diff: AuditDiff::between(
                ['title' => $beforeTitle, 'hash' => $beforeHash, 'fields' => $beforeFields],
                ['title' => $form->title, 'hash' => $form->hash, 'fields' => array_map(fn ($f) => $f['type'].': '.$f['label'], FormioSchema::fieldMap($clean))],
            ), context: ['object_name' => $form->title, 'form_schema_version_id' => $form->id]);
            $this->dropSimpleApprovalIfNoLongerValid($form, $version, $user);

            return $form;
        });
    }

    /**
     * Avisos do último salvamento (ex.: a etapa deixou de ser aprovação simples).
     *
     * @return list<array{code:string, stageKey:string, message:string}>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** M12: o formulário que ganhou outro campo obrigatório desliga a aprovação simples da etapa e o editor é avisado. */
    private function dropSimpleApprovalIfNoLongerValid(FormSchemaVersion $form, ProcessDefinitionVersion $version, User $user): void
    {
        $stage = $form->stage;
        if (! $stage || $stage->configValue('simpleApproval') !== true) {
            return;
        }
        $stage->setRelation('form', $form);
        $check = SimpleApproval::forMarkedStage($stage);
        if ($check['ok']) {
            return;
        }
        $config = (array) $stage->config;
        unset($config['simpleApproval']);
        $stage->config = $config;
        $stage->save();
        AuditLogger::record('stage.updated', 'process_stage_version', $stage->id, ['fields' => ['config'], 'simpleApprovalOff' => $check['reason']],
            context: ['object_name' => $stage->name, 'stage_key' => $stage->stage_key, 'flow_key' => $version->catalog->key ?? null, 'definition_version' => $version->version]);
        $this->warnings[] = [
            'code' => 'simple_approval_off',
            'stageKey' => $stage->stage_key,
            'message' => 'Esta etapa deixou de ser aprovação simples: '.SimpleApproval::REASONS[(string) $check['reason']],
        ];
    }

    /** "Usar como modelo": copia o schema de outro formulário, gerando schema independente. */
    public function copyFrom(FormSchemaVersion $target, FormSchemaVersion $source, User $user): FormSchemaVersion
    {
        if ($target->id === $source->id) {
            throw ApiProblem::validation(['source' => ['Selecione outro formulário como modelo.']]);
        }

        return $this->save($target, $source->schema, null, $user);
    }
}
