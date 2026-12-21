<?php

namespace App\Reports;

use App\Audit\AuditContext;
use App\Authorization\Permissions;
use App\Models\NotificationMessage;
use App\Models\ProcessCatalog;
use App\Models\ReportJob;
use App\Models\ReportSchedule;
use App\Models\ReportScheduleRun;
use App\Models\User;
use App\Notifications\Notifier;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * M16: relatórios operacionais agendados. A rotina bpm:reports-schedule acha os agendamentos vencidos, calcula o
 * período relativo na data do envio e gera um report_job por destinatário, com a conta dele (assim o download segue a
 * autorização de sempre e quem abre vê só o que pode ver). A permissão reports.operational é conferida na hora do
 * envio: quem a perdeu é pulado e o envio fica "enviado em parte". O e-mail sai quando o arquivo fica pronto e leva
 * só o link, nunca o anexo.
 */
class ReportScheduler
{
    public const MAX_RECIPIENTS = 20;

    public function __construct(private readonly ReportService $reports) {}

    public static function tz(): string
    {
        return (string) config('bpm.sequences.timezone', 'America/Sao_Paulo');
    }

    /** Próximo envio depois de $after, no fuso da organização, devolvido em UTC. */
    public static function nextRun(ReportSchedule $s, CarbonInterface $after): CarbonImmutable
    {
        $local = CarbonImmutable::instance($after)->setTimezone(self::tz());
        [$h, $m] = array_map('intval', explode(':', $s->time));
        if ($s->frequency === 'weekly') {
            $next = $local->setTime($h, $m)->addDays(((int) $s->weekday - $local->dayOfWeekIso + 7) % 7);
            if ($next <= $local) {
                $next = $next->addWeek();
            }
        } else {
            $next = $local->setDate($local->year, $local->month, (int) $s->month_day)->setTime($h, $m);
            if ($next <= $local) {
                $next = $next->addMonthNoOverflow()->setDay((int) $s->month_day);
            }
        }

        return $next->utc();
    }

    /**
     * Período relativo à data do envio (dias inteiros no fuso da organização).
     *
     * @return array{0:CarbonImmutable,1:CarbonImmutable}
     */
    public static function period(string $period, CarbonInterface $at): array
    {
        $day = CarbonImmutable::instance($at)->setTimezone(self::tz())->startOfDay();

        return match ($period) {
            'previous_week' => [$from = $day->startOfWeek(CarbonInterface::MONDAY)->subWeek(), $from->addDays(6)],
            'previous_month' => [$from = $day->startOfMonth()->subMonthNoOverflow(), $from->endOfMonth()->startOfDay()],
            'last_7_days' => [$day->subDays(7), $day->subDay()],
            default => [$day->subDays(30), $day->subDay()],
        };
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public function validate(array $input): array
    {
        $errors = [];
        $name = trim(strip_tags((string) ($input['name'] ?? '')));
        if (mb_strlen($name) < 3 || mb_strlen($name) > 120) {
            $errors['name'][] = 'Informe um nome de 3 a 120 caracteres.';
        }
        $type = (string) ($input['reportType'] ?? '');
        if (! array_key_exists($type, OperationalReports::TYPES)) {
            $errors['reportType'][] = 'Escolha um relatório.';
        }
        $format = (string) ($input['format'] ?? '');
        if (! in_array($format, ['xlsx', 'csv', 'pdf'], true)) {
            $errors['format'][] = 'Escolha o formato: XLSX, CSV ou PDF.';
        }
        $flow = ($input['flowKey'] ?? null) ?: null;
        if ($flow !== null && ! ProcessCatalog::regular()->where('key', (string) $flow)->exists()) {
            $errors['flowKey'][] = 'Fluxo não encontrado.';
        }
        $period = (string) ($input['period'] ?? '');
        if (! array_key_exists($period, ReportSchedule::PERIODS)) {
            $errors['period'][] = 'Escolha o período do relatório.';
        }
        $frequency = (string) ($input['frequency'] ?? '');
        $weekday = filter_var($input['weekday'] ?? null, FILTER_VALIDATE_INT);
        $monthDay = filter_var($input['monthDay'] ?? null, FILTER_VALIDATE_INT);
        if (! in_array($frequency, ['weekly', 'monthly'], true)) {
            $errors['frequency'][] = 'Escolha toda semana ou todo mês.';
        } elseif ($frequency === 'weekly' && ($weekday === false || $weekday < 1 || $weekday > 7)) {
            $errors['weekday'][] = 'Escolha o dia da semana.';
        } elseif ($frequency === 'monthly' && ($monthDay === false || $monthDay < 1 || $monthDay > 28)) {
            $errors['monthDay'][] = 'Escolha um dia do mês de 1 a 28.';
        }
        $time = (string) ($input['time'] ?? '');
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
            $errors['time'][] = 'Informe a hora no formato HH:MM.';
        }
        $ids = array_values(array_unique(array_map('strval', (array) ($input['recipientIds'] ?? []))));
        if ($ids === [] || count($ids) > self::MAX_RECIPIENTS) {
            $errors['recipientIds'][] = 'Escolha de 1 a 20 destinatários.';
        }
        $found = User::whereIn('id', array_filter($ids, fn ($id) => preg_match('/^[0-9a-f\-]{36}$/i', $id) === 1))->get();
        if ($found->count() !== count($ids)) {
            $errors['recipientIds'][] = 'Destinatário não encontrado.';
        }
        foreach ($found as $u) {
            if (! self::eligible($u)) {
                $errors['recipientIds'][] = "{$u->name} não tem permissão de relatórios operacionais.";
            }
        }
        if ($errors) {
            throw ApiProblem::validation($errors);
        }

        return [
            'name' => $name, 'report_type' => $type, 'format' => $format, 'flow_key' => $flow, 'period' => $period, 'frequency' => $frequency,
            'weekday' => $frequency === 'weekly' ? $weekday : null, 'month_day' => $frequency === 'monthly' ? $monthDay : null,
            'time' => $time, 'recipient_ids' => $ids,
        ];
    }

    public static function eligible(User $user): bool
    {
        return $user->is_active !== false && Permissions::allows($user, Permissions::REPORTS_OPERATIONAL);
    }

    /** @param array<string,mixed> $input */
    public function create(User $by, array $input): ReportSchedule
    {
        $attrs = $this->validate($input);

        return DB::transaction(function () use ($by, $attrs) {
            $s = new ReportSchedule([...$attrs, 'status' => ReportSchedule::ACTIVE, 'created_by' => $by->id, 'created_by_name' => $by->name]);
            $s->next_run_at = Carbon::instance(self::nextRun($s, now()));
            $s->save();
            AuditLogger::record('report_schedule.created', 'report_schedule', $s->id, $this->auditData($s), null, $by);

            return $s;
        });
    }

    /** @param array<string,mixed> $input */
    public function update(User $by, ReportSchedule $s, array $input): ReportSchedule
    {
        $attrs = $this->validate($input);
        $before = $this->auditData($s);
        $s->fill($attrs);
        if ($s->status === ReportSchedule::ACTIVE) {
            $s->next_run_at = Carbon::instance(self::nextRun($s, now()));
        }
        $s->save();
        AuditLogger::record('report_schedule.updated', 'report_schedule', $s->id, ['before' => $before, 'after' => $this->auditData($s)], null, $by);

        return $s;
    }

    public function pause(User $by, ReportSchedule $s, bool $paused): ReportSchedule
    {
        $s->update(['status' => $paused ? ReportSchedule::PAUSED : ReportSchedule::ACTIVE, 'next_run_at' => $paused ? null : self::nextRun($s, now())]);
        AuditLogger::record($paused ? 'report_schedule.paused' : 'report_schedule.resumed', 'report_schedule', $s->id, ['name' => $s->name], null, $by);

        return $s;
    }

    /** Rotina: envia os agendamentos vencidos. Envio perdido (servidor parado) sai uma vez só, e o próximo segue a agenda. */
    public function runDue(): int
    {
        $n = 0;
        foreach (ReportSchedule::where('status', ReportSchedule::ACTIVE)->whereNotNull('next_run_at')->where('next_run_at', '<=', now())->get() as $s) {
            $due = $s->next_run_at;
            $claimed = ReportSchedule::whereKey($s->id)->where('next_run_at', $due)->update(['next_run_at' => self::nextRun($s, now()), 'last_run_at' => now()]);
            if ($claimed === 1) {
                AuditContext::as('agendador', fn () => $this->run($s, CarbonImmutable::instance($due)));
                $n++;
            }
        }

        return $n;
    }

    public function run(ReportSchedule $s, CarbonImmutable $scheduledFor): ReportScheduleRun
    {
        [$from, $to] = self::period($s->period, $scheduledFor);
        $run = ReportScheduleRun::create([
            'report_schedule_id' => $s->id, 'scheduled_for' => $scheduledFor, 'period_from' => $from->toDateString(), 'period_to' => $to->toDateString(), 'recipients' => [],
        ]);
        $filters = array_filter(['flowKey' => $s->flow_key, 'openedFrom' => $from->toDateString(), 'openedTo' => $to->toDateString()]);
        $recipients = [];
        $users = User::whereIn('id', $s->recipient_ids)->get()->keyBy('id');
        foreach ($s->recipient_ids as $id) {
            $user = $users[$id] ?? null;
            $entry = ['userId' => $id, 'name' => $user->name ?? 'Usuário removido'];
            if (! $user || $user->is_active === false) {
                $recipients[] = $entry + ['status' => 'skipped', 'reason' => 'conta desativada'];

                continue;
            }
            if (! self::eligible($user)) {
                $recipients[] = $entry + ['status' => 'skipped', 'reason' => 'ficou sem permissão de relatórios operacionais'];

                continue;
            }
            $job = $this->reports->requestOperational($s->report_type, $user, ['filters' => $filters], $s->format, "schedule:{$run->id}:{$user->id}", [
                'scheduleRunId' => $run->id,
                'scheduledReport' => true,
            ]);
            $recipients[] = $entry + ['status' => 'pending', 'reportJobId' => $job->id];
        }
        $pending = collect($recipients)->where('status', 'pending')->count();
        $run->update(['recipients' => $recipients, 'finished_at' => $pending === 0 ? now() : null]);
        AuditLogger::record('report_schedule.run', 'report_schedule', $s->id, [
            'run' => $run->id, 'period' => [$from->toDateString(), $to->toDateString()], 'recipients' => count($recipients),
            'skipped' => collect($recipients)->where('status', 'skipped')->map(fn ($r) => ['userId' => $r['userId'], 'reason' => $r['reason']])->values()->all(),
        ]);

        return $run;
    }

    /** O report_job de um destinatário terminou: pronto → e-mail com o link; falhou → registra no histórico. */
    public function jobFinished(ReportJob $job): void
    {
        $runId = $job->parameters['scheduleRunId'] ?? null;
        if (! $runId) {
            return;
        }
        DB::transaction(function () use ($job, $runId) {
            $run = ReportScheduleRun::with('schedule')->whereKey($runId)->lockForUpdate()->first();
            if (! $run) {
                return;
            }
            $recipients = $run->recipients;
            foreach ($recipients as &$r) {
                if (($r['reportJobId'] ?? null) !== $job->id || $r['status'] !== 'pending') {
                    continue;
                }
                if ($job->status === ReportJob::READY && ($user = User::find($r['userId']))) {
                    $r['status'] = 'sent';
                    $r['notificationId'] = app(Notifier::class)->scheduledReport($job, $run, $user)->id;
                } else {
                    $r['status'] = 'failed';
                    $r['reason'] = 'o relatório não foi gerado';
                }
            }
            unset($r);
            $done = collect($recipients)->where('status', 'pending')->isEmpty();
            $run->update(['recipients' => $recipients, 'finished_at' => $done ? now() : null]);
        });
    }

    /** @return array<string,mixed> */
    public function present(ReportSchedule $s, User $viewer): array
    {
        $users = User::whereIn('id', $s->recipient_ids)->get()->keyBy('id');

        return [
            'id' => $s->id, 'name' => $s->name, 'reportType' => $s->report_type, 'reportLabel' => OperationalReports::TYPES[$s->report_type] ?? $s->report_type,
            'format' => $s->format, 'flowKey' => $s->flow_key, 'flowName' => $s->flow_key ? ProcessCatalog::where('key', $s->flow_key)->value('name') : null,
            'period' => $s->period, 'periodLabel' => ReportSchedule::PERIODS[$s->period] ?? $s->period,
            'frequency' => $s->frequency, 'weekday' => $s->weekday, 'monthDay' => $s->month_day, 'time' => $s->time,
            'recipients' => collect($s->recipient_ids)->map(fn ($id) => ['id' => $id, 'name' => $users[$id]->name ?? 'Usuário removido', 'eligible' => isset($users[$id]) && self::eligible($users[$id])])->all(),
            'status' => $s->status, 'nextRunAt' => $s->next_run_at?->toIso8601String(), 'lastRunAt' => $s->last_run_at?->toIso8601String(),
            'createdByName' => $s->created_by_name, 'canEdit' => self::canEdit($viewer, $s),
        ];
    }

    /**
     * Situação de cada destinatário, com a entrega do e-mail lida do outbox (enviado, nova tentativa, falhou).
     *
     * @return array<string,mixed>
     */
    public function presentRun(ReportScheduleRun $run): array
    {
        $messages = NotificationMessage::whereIn('id', collect($run->recipients)->pluck('notificationId')->filter())->get()->keyBy('id');
        $recipients = collect($run->recipients)->map(function ($r) use ($messages) {
            if ($r['status'] === 'sent' && ($m = $messages[$r['notificationId'] ?? ''] ?? null)) {
                [$r['status'], $r['reason']] = match ($m->state) {
                    NotificationMessage::SENT => ['sent', null],
                    NotificationMessage::FAILED, NotificationMessage::SKIPPED => ['failed', 'o e-mail não foi entregue'],
                    NotificationMessage::RETRYING => ['pending', 'o servidor de e-mail não respondeu; nova tentativa agendada'],
                    default => ['pending', null],
                };
            }

            return ['userId' => $r['userId'], 'name' => $r['name'], 'status' => $r['status'], 'reason' => $r['reason'] ?? null];
        });
        $sent = $recipients->where('status', 'sent')->count();
        $status = match (true) {
            $recipients->contains('status', 'pending') => 'sending',
            $sent === $recipients->count() && $sent > 0 => 'sent',
            $sent === 0 => 'failed',
            default => 'partial',
        };

        return [
            'id' => $run->id, 'scheduledFor' => $run->scheduled_for->toIso8601String(),
            'periodFrom' => $run->period_from->toDateString(), 'periodTo' => $run->period_to->toDateString(),
            'status' => $status, 'sentCount' => $sent, 'recipientCount' => $recipients->count(), 'recipients' => $recipients->values()->all(),
        ];
    }

    public static function canEdit(User $user, ReportSchedule $s): bool
    {
        return $s->created_by === $user->id || $user->isAdmin();
    }

    /** @return array<string,mixed> */
    private function auditData(ReportSchedule $s): array
    {
        return ['name' => $s->name, 'type' => $s->report_type, 'format' => $s->format, 'flow' => $s->flow_key, 'period' => $s->period,
            'frequency' => $s->frequency, 'weekday' => $s->weekday, 'monthDay' => $s->month_day, 'time' => $s->time, 'recipients' => $s->recipient_ids];
    }
}
