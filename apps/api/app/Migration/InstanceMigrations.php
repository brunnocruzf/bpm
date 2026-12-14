<?php

namespace App\Migration;

use App\Engine\FlowableRestClient;
use App\Models\ApprovalRound;
use App\Models\EngineCommand;
use App\Models\InstanceMigration;
use App\Models\InstanceMigrationItem;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion;
use App\Models\TaskDraft;
use App\Models\TaskProjection;
use App\Models\User;
use App\Notifications\Notifier;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use App\Support\Masker;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * N14: migra em lote as solicitações em andamento para a versão recém-publicada, uma a uma: a falha de uma não
 * interrompe as demais, o rascunho da tarefa em preenchimento fica, os prazos já calculados não mudam e dá para
 * desfazer enquanto a versão anterior continuar no motor.
 */
class InstanceMigrations
{
    public const TEXTS = [
        'busy' => 'A solicitação estava processando uma ação do motor. Tente migrar de novo em instantes.',
        'closed' => 'A solicitação já foi encerrada ou cancelada.',
        'moved' => 'A solicitação já não está na versão de origem.',
        'engine_missing' => 'A solicitação não foi encontrada no motor.',
        'stage_missing' => 'A solicitação está numa etapa que não existe na versão de destino.',
    ];

    public function __construct(private readonly FlowableRestClient $engine) {}

    /** Cria a migração com uma linha por solicitação em andamento na versão de origem. */
    public function request(ProcessDefinitionVersion $from, ProcessDefinitionVersion $to, ?User $user): InstanceMigration
    {
        return DB::transaction(function () use ($from, $to, $user) {
            $migration = InstanceMigration::create([
                'catalog_id' => $to->catalog_id, 'from_version_id' => $from->id, 'to_version_id' => $to->id, 'from_version' => $from->version, 'to_version' => $to->version,
                'status' => InstanceMigration::PENDING, 'requested_by' => $user?->id, 'requested_by_name' => $user?->name, 'created_at' => now('UTC'),
            ]);
            foreach (MigrationCheck::running($from)->orderBy('number')->get(['id', 'number']) as $instance) {
                InstanceMigrationItem::create(['migration_id' => $migration->id, 'process_instance_id' => $instance->id, 'number' => $instance->number, 'status' => InstanceMigrationItem::PENDING]);
            }
            AuditLogger::record('migration.requested', 'instance_migration', $migration->id, [
                'fromVersion' => $from->version, 'toVersion' => $to->version, 'total' => $migration->items()->count(),
            ], null, $user, context: ['object_name' => $to->catalog->name]);

            return $migration;
        });
    }

    /** Processa as migrações cuja versão de destino já está no motor. @return int solicitações tratadas */
    public function runPending(int $limit = 50): int
    {
        $done = 0;
        foreach (InstanceMigration::whereIn('status', [InstanceMigration::PENDING, InstanceMigration::RUNNING])->orderBy('created_at')->get() as $migration) {
            $to = ProcessDefinitionVersion::find($migration->to_version_id);
            if (! $to || $to->engine_definition_id === null) {
                continue; // a implantação da versão nova ainda não foi confirmada
            }
            $migration->update(['status' => InstanceMigration::RUNNING, 'started_at' => $migration->started_at ?? now('UTC')]);
            $items = InstanceMigrationItem::where('migration_id', $migration->id)->where('status', InstanceMigrationItem::PENDING)->limit($limit - $done)->get();
            foreach ($items as $item) {
                $this->migrateOne($migration, $item, $to);
                $done++;
            }
            if (! InstanceMigrationItem::where('migration_id', $migration->id)->where('status', InstanceMigrationItem::PENDING)->exists()) {
                $migration->update(['status' => InstanceMigration::DONE, 'finished_at' => now('UTC')]);
                $counts = $this->counts($migration);
                AuditLogger::record('migration.finished', 'instance_migration', $migration->id, ['fromVersion' => $migration->from_version, 'toVersion' => $migration->to_version] + $counts, null, null, context: ['object_name' => $to->catalog->name]);
                app(Notifier::class)->migrationFinished($migration, $counts['failed'] > 0 ? 'failed' : 'done', $counts, null);
            }
            if ($done >= $limit) {
                break;
            }
        }

        return $done;
    }

    /** Tenta de novo as solicitações que falharam. */
    public function retryFailed(InstanceMigration $migration): InstanceMigration
    {
        if ($migration->status === InstanceMigration::UNDONE || $migration->status === InstanceMigration::UNDOING) {
            throw ApiProblem::conflict('Esta migração já foi desfeita.', 'migration_undone');
        }
        InstanceMigrationItem::where('migration_id', $migration->id)->where('status', InstanceMigrationItem::FAILED)->update(['status' => InstanceMigrationItem::PENDING, 'reason' => null]);
        $migration->update(['status' => InstanceMigration::PENDING, 'finished_at' => null]);

        return $migration->fresh();
    }

    private function migrateOne(InstanceMigration $migration, InstanceMigrationItem $item, ProcessDefinitionVersion $to): void
    {
        try {
            $outcome = $this->move($item, $migration->from_version_id, $to, $migration);
            $item->update($outcome + ['processed_at' => now('UTC')]);
        } catch (Throwable $e) {
            $item->update(['status' => InstanceMigrationItem::FAILED, 'reason' => mb_substr('Falha ao migrar: '.Masker::error($e), 0, 500), 'processed_at' => now('UTC')]);
            AuditLogger::record('migration.item_failed', 'process_instance', $item->process_instance_id, ['reason' => $item->reason, 'toVersion' => $to->version], $item->process_instance_id);
        }
    }

    /**
     * Move uma solicitação para outra versão (migrar ou desfazer).
     *
     * @return array{status:string,reason:?string,tasks?:list<array{id:string,oldStageVersionId:string}>,had_draft?:bool}
     */
    private function move(InstanceMigrationItem $item, string $expectedFromId, ProcessDefinitionVersion $target, InstanceMigration $migration, bool $undo = false): array
    {
        $okStatus = $undo ? InstanceMigrationItem::UNDONE : InstanceMigrationItem::MIGRATED;
        $fail = fn (string $code) => ['status' => $undo ? InstanceMigrationItem::UNDO_FAILED : InstanceMigrationItem::FAILED, 'reason' => self::TEXTS[$code]];

        $instance = ProcessInstance::find($item->process_instance_id);
        if (! $instance || in_array($instance->status, [ProcessInstance::COMPLETED, ProcessInstance::CANCELLED], true) || $instance->cancel_requested_at !== null) {
            return $fail('closed');
        }
        if ($instance->definition_version_id !== $expectedFromId) {
            return $fail('moved');
        }
        if (! $instance->engine_process_instance_id) {
            return $fail('engine_missing');
        }
        $busy = TaskProjection::where('process_instance_id', $instance->id)->where('status', TaskProjection::COMPLETING)->exists()
            || EngineCommand::where('process_instance_id', $instance->id)->whereNotIn('state', [EngineCommand::CONFIRMED, EngineCommand::FAILED])->exists();
        if ($busy) {
            return $fail('busy');
        }
        $newStages = ProcessStageVersion::where('definition_version_id', $target->id)->pluck('id', 'stage_key');
        $active = TaskProjection::where('process_instance_id', $instance->id)->whereIn('status', TaskProjection::ACTIVE)->get();
        if ($active->contains(fn (TaskProjection $t) => ! isset($newStages[$t->stage_key]))) {
            return $fail('stage_missing');
        }
        $tasks = $active->map(fn (TaskProjection $t) => ['id' => $t->id, 'oldStageVersionId' => $t->stage_version_id])->all();
        $hadDraft = TaskDraft::whereIn('task_projection_id', $active->pluck('id'))->exists();

        if (! $this->engine->migrateInstance((string) $instance->engine_process_instance_id, (string) $target->engine_definition_id)) {
            return $fail('engine_missing');
        }
        DB::transaction(function () use ($instance, $target, $newStages, $active, $migration, $undo) {
            $instance->update(['definition_version_id' => $target->id]);
            foreach ($active as $task) {
                $task->update(['stage_version_id' => $newStages[$task->stage_key]]);
            }
            foreach (ApprovalRound::where('process_instance_id', $instance->id)->get() as $round) {
                if (isset($newStages[$round->stage_key])) {
                    $round->update(['stage_version_id' => $newStages[$round->stage_key]]);
                }
            }
            AuditLogger::record($undo ? 'instance.migration_undone' : 'instance.migrated', 'process_instance', $instance->id, [
                'fromVersion' => $undo ? $migration->to_version : $migration->from_version, 'toVersion' => $undo ? $migration->from_version : $migration->to_version, 'migrationId' => $migration->id,
            ], $instance->id, context: ['object_name' => $instance->number]);
        });

        if ($undo) {
            return ['status' => $okStatus, 'reason' => null];
        }

        return [
            'status' => $hadDraft ? InstanceMigrationItem::MIGRATED_DRAFT : $okStatus, 'reason' => null,
            'tasks' => $tasks, 'had_draft' => $hadDraft,
        ];
    }

    /** Pode desfazer? Só migração concluída e enquanto a versão anterior existir no motor. */
    public function undoBlock(InstanceMigration $migration): ?string
    {
        if ($migration->status !== InstanceMigration::DONE) {
            return $migration->status === InstanceMigration::UNDONE ? 'undone' : 'not_done';
        }
        $from = ProcessDefinitionVersion::find($migration->from_version_id);
        if (! $from || $from->engine_definition_id === null || ! $this->engine->definitionExists((string) $from->engine_definition_id)) {
            return 'version_gone';
        }

        return InstanceMigrationItem::where('migration_id', $migration->id)->whereIn('status', [InstanceMigrationItem::MIGRATED, InstanceMigrationItem::MIGRATED_DRAFT, InstanceMigrationItem::UNDO_FAILED])->exists() ? null : 'nothing';
    }

    public const UNDO_TEXTS = [
        'undone' => 'Esta migração já foi desfeita.',
        'not_done' => 'A migração ainda não terminou.',
        'version_gone' => 'Não dá para desfazer: a versão anterior não existe mais no motor.',
        'nothing' => 'Nenhuma solicitação foi migrada, então não há o que desfazer.',
    ];

    /** Volta as solicitações migradas para a versão anterior; as que já avançaram além dela ficam como estão, com o motivo. */
    public function undo(InstanceMigration $migration, ?User $user): InstanceMigration
    {
        if ($block = $this->undoBlock($migration)) {
            throw ApiProblem::conflict(self::UNDO_TEXTS[$block], 'migration_undo_'.$block);
        }
        $from = ProcessDefinitionVersion::findOrFail($migration->from_version_id);
        $migration->update(['status' => InstanceMigration::UNDOING]);
        foreach (InstanceMigrationItem::where('migration_id', $migration->id)->whereIn('status', [InstanceMigrationItem::MIGRATED, InstanceMigrationItem::MIGRATED_DRAFT, InstanceMigrationItem::UNDO_FAILED])->get() as $item) {
            try {
                $outcome = $this->move($item, $migration->to_version_id, $from, $migration, undo: true);
                $item->update($outcome + ['processed_at' => now('UTC')]);
            } catch (Throwable $e) {
                $item->update(['status' => InstanceMigrationItem::UNDO_FAILED, 'reason' => mb_substr('Não foi possível desfazer: '.Masker::error($e), 0, 500), 'processed_at' => now('UTC')]);
            }
        }
        $migration->update(['status' => InstanceMigration::UNDONE, 'undone_at' => now('UTC')]);
        AuditLogger::record('migration.undone', 'instance_migration', $migration->id, ['fromVersion' => $migration->from_version, 'toVersion' => $migration->to_version] + $this->counts($migration), null, $user);
        app(Notifier::class)->migrationFinished($migration, 'undone', $this->counts($migration), $user);

        return $migration->fresh();
    }

    /** @return array{migrated:int,migratedDraftKept:int,failed:int,pending:int,undone:int,undoFailed:int,total:int} */
    public function counts(InstanceMigration $migration): array
    {
        $by = InstanceMigrationItem::where('migration_id', $migration->id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return [
            'migrated' => (int) ($by[InstanceMigrationItem::MIGRATED] ?? 0), 'migratedDraftKept' => (int) ($by[InstanceMigrationItem::MIGRATED_DRAFT] ?? 0),
            'failed' => (int) ($by[InstanceMigrationItem::FAILED] ?? 0), 'pending' => (int) ($by[InstanceMigrationItem::PENDING] ?? 0),
            'undone' => (int) ($by[InstanceMigrationItem::UNDONE] ?? 0), 'undoFailed' => (int) ($by[InstanceMigrationItem::UNDO_FAILED] ?? 0),
            'total' => (int) $by->sum(),
        ];
    }

    /** @return array<string,mixed> */
    public function present(InstanceMigration $m, bool $withItems = true): array
    {
        $block = $this->undoBlock($m);
        $out = [
            'id' => $m->id, 'fromVersion' => $m->from_version, 'toVersion' => $m->to_version, 'status' => $m->status,
            'requestedBy' => $m->requested_by_name, 'createdAt' => $m->created_at->toIso8601String(), 'finishedAt' => $m->finished_at?->toIso8601String(), 'undoneAt' => $m->undone_at?->toIso8601String(),
            'counts' => $this->counts($m),
            'canUndo' => $block === null, 'undoBlockedReason' => $block ? self::UNDO_TEXTS[$block] : null,
        ];
        if ($withItems) {
            $out['items'] = $m->items->map(fn (InstanceMigrationItem $i) => [
                'instanceId' => $i->process_instance_id, 'number' => $i->number, 'status' => $i->status, 'reason' => $i->reason,
                'draftKept' => $i->had_draft, 'processedAt' => $i->processed_at?->toIso8601String(),
            ])->all();
        }

        return $out;
    }
}
