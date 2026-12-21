<?php

namespace App\Flow;

use App\Engine\EngineCommandDispatcher;
use App\Flow\Scenarios\TestScenarios;
use App\Models\DefinitionVersionEvent;
use App\Models\EngineCommand;
use App\Models\ProcessDefinitionVersion;
use App\Models\User;
use App\Settings\SettingsRepository;
use App\Settings\Types\PublishingSettings;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use App\Support\Correlation;
use Illuminate\Support\Facades\DB;

/**
 * Publicação: valida, congela BPMN XML + etapas + schemas (hash), e agenda o deploy
 * no Flowable via outbox. A versão só aceita instâncias após confirmação do deploy.
 */
class PublishService
{
    public function __construct(
        private readonly FlowValidator $validator,
        private readonly BpmnGenerator $generator,
        private readonly EngineCommandDispatcher $dispatcher,
        private readonly SettingsRepository $settings,
    ) {}

    /**
     * Quem alterou o rascunho: os autores do histórico de edição (ADR-0024) mais quem criou e quem salvou por último,
     * porque rascunhos anteriores a 2026-11-12 não têm histórico.
     *
     * @return list<string>
     */
    public static function authors(ProcessDefinitionVersion $version): array
    {
        // tomar ou devolver a edição (área edit) não altera o rascunho; desfazer, refazer e restaurar alteram
        $ids = DefinitionVersionEvent::where('definition_version_id', $version->id)->where('area', '!=', DefinitionVersionEvent::AREA_EDIT)
            ->whereNotNull('user_id')->distinct()->pluck('user_id')->all();

        return array_values(array_unique(array_filter([...$ids, $version->created_by, $version->updated_by])));
    }

    /** Segregação (M24): com a regra ligada, nenhum autor do rascunho o publica; a recusa diz quem pode. */
    private function assertDistinctPublisher(ProcessDefinitionVersion $version, User $user): void
    {
        if (! $this->settings->value(app(PublishingSettings::class))['requireDistinctPublisher']) {
            return;
        }
        $authors = self::authors($version);
        if (! in_array($user->id, $authors, true)) {
            return;
        }
        $publishers = User::where('is_active', true)->whereNotIn('id', $authors)
            ->where(fn ($q) => $q->whereJsonContains('roles', config('bpm.roles.publisher', 'publisher'))->orWhereJsonContains('roles', config('bpm.roles.admin', 'admin')))
            ->orderBy('name')->limit(6)->pluck('name')->all();
        $who = match (true) {
            $publishers === [] => 'Ninguém fora dos autores tem permissão para publicar. Peça a um administrador para dar a permissão de publicador a outra pessoa.',
            count($publishers) > 5 => 'Podem publicar: '.implode(', ', array_slice($publishers, 0, 5)).' e outros.',
            default => 'Podem publicar: '.implode(', ', $publishers).'.',
        };

        throw new ApiProblem(403, 'Publicação por outra pessoa', 'Você alterou este rascunho, e a regra da organização exige que outra pessoa o publique. '.$who, 'publisher_is_author', [], ['publishers' => array_slice($publishers, 0, 5)]);
    }

    /** @return list<array<string,mixed>> */
    public function validate(ProcessDefinitionVersion $version): array
    {
        $problems = $this->validator->validate(FlowGraph::load($version));
        $version->forceFill(['validation_result' => ['problems' => $problems, 'at' => now('UTC')->toIso8601String()]])->save();

        return $problems;
    }

    public function publish(ProcessDefinitionVersion $version, User $user): ProcessDefinitionVersion
    {
        $version->catalog->assertExecutable('ser publicada');
        if ($version->catalog->isTourExample()) {
            throw ApiProblem::conflict('Neste exemplo do tour não se publica.', 'tour_example_no_publish'); // ADR-0031
        }
        StageService::assertDraft($version);
        $this->assertDistinctPublisher($version, $user);

        $graph = FlowGraph::load($version);
        $problems = $this->validator->validate($graph);
        if (FlowValidator::hasErrors($problems)) {
            throw new ApiProblem(422, 'Não foi possível publicar', 'Corrija os problemas apontados antes de publicar.', 'validation_failed', [], ['problems' => $problems]);
        }

        if ($failing = app(TestScenarios::class)->failingFor($version)) {
            $list = count($failing) > 5 ? implode(', ', array_slice($failing, 0, 5)).' e outros' : implode(', ', $failing);
            throw new ApiProblem(409, 'Cenários falhando', 'Há cenários de teste falhando neste rascunho: '.$list.'. Corrija o fluxo e reexecute os cenários, ou desligue o bloqueio nas configurações do fluxo para publicar assim mesmo.', 'scenarios_failing', [], ['scenarios' => $failing]);
        }

        $xml = $this->generator->generate($graph);
        $formHashes = [];
        foreach ($graph->ordered() as $stage) {
            if ($stage->form) {
                $formHashes[$stage->form->form_key] = $stage->form->hash ?? '';
            }
        }
        ksort($formHashes);
        $hash = hash('sha256', $xml.json_encode($formHashes));

        $command = DB::transaction(function () use ($version, $user, $xml, $hash, $problems) {
            $catalog = $version->catalog;
            $version->forms()->update(['status' => 'published']);
            $version->forceFill([
                'status' => ProcessDefinitionVersion::STATUS_PUBLISHED,
                'bpmn_xml' => $xml,
                'hash' => $hash,
                'validation_result' => ['problems' => $problems, 'at' => now('UTC')->toIso8601String()],
                'published_by' => $user->id,
                'published_at' => now('UTC'),
            ])->save();

            // Versões anteriores deixam de aceitar novas instâncias; as em andamento continuam na versão original.
            ProcessDefinitionVersion::where('catalog_id', $catalog->id)
                ->where('id', '!=', $version->id)
                ->where('status', ProcessDefinitionVersion::STATUS_PUBLISHED)
                ->update(['status' => ProcessDefinitionVersion::STATUS_RETIRED]);
            $catalog->update(['current_published_version_id' => $version->id]);

            $event = AuditLogger::record('version.published', 'process_definition_version', $version->id, ['key' => $catalog->key, 'version' => $version->version, 'hash' => $hash], null, $user, context: ['object_name' => $catalog->name]);

            return EngineCommand::create([
                'causation_id' => $event->id,
                'command' => EngineCommand::DEPLOY,
                'idempotency_key' => 'deploy:'.$version->id,
                'definition_version_id' => $version->id,
                'payload' => [
                    'deploymentName' => substr("{$catalog->key}:v{$version->version}:".substr($hash, 0, 12), 0, 120),
                    'fileName' => "{$catalog->key}.bpmn20.xml",
                ],
                'state' => EngineCommand::PENDING,
                'correlation_id' => Correlation::id(),
                'available_at' => now(),
            ]);
        });

        $this->dispatcher->dispatch($command);
        // os testes em andamento deste rascunho param ("Testar rascunho"); ficam legíveis até expirar
        app(DraftTestService::class)->stopForDraft($version, $user, 'draft_published');

        return $version->fresh();
    }
}
