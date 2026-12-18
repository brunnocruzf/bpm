<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\NotificationMessage;
use App\Models\ReportJob;
use App\Models\ReportSchedule;
use App\Models\ReportScheduleRun;
use App\Models\User;
use App\Reports\ReportScheduler;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeMail;
use Tests\TestCase;

/** M16: relatório operacional agendado, enviado por e-mail com link (nunca anexo) a quem tem permissão na hora. */
class ReportScheduleTest extends TestCase
{
    use RefreshDatabase;

    private FakeMail $mail;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('bpm.reports.disk'));
        $this->seedIdentity();
        $this->mail = FakeMail::install();
        $this->as('admin')->putJson('/api/v1/admin/settings/email', ['provider' => 'mailpit', 'fromAddress' => 'bpm@tmsa.example'])->assertOk();
        Carbon::setTestNow('2026-11-13 15:00:00'); // sexta-feira, 12:00 em Brasília
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string,mixed> */
    private function body(array $over = []): array
    {
        return $over + [
            'name' => 'Pendências por grupo', 'reportType' => 'pending', 'format' => 'xlsx', 'flowKey' => null, 'period' => 'previous_week',
            'frequency' => 'weekly', 'weekday' => 1, 'time' => '08:00',
            'recipientIds' => [$this->dev('gestor')->id, $this->dev('auditor')->id, $this->dev('admin')->id],
        ];
    }

    public function test_weekly_schedule_sends_links_only_to_who_still_has_permission(): void
    {
        $created = $this->as('gestor')->postJson('/api/v1/report-schedules', $this->body())->assertCreated();
        $created->assertJsonPath('nextRunAt', '2026-11-16T11:00:00+00:00')->assertJsonPath('periodLabel', 'semana anterior')
            ->assertJsonPath('reportLabel', 'Pendências por grupo e responsável')->assertJsonPath('recipients.1.eligible', true);
        $id = $created->json('id');
        $this->assertTrue(AuditEvent::where('action', 'report_schedule.created')->where('entity_id', $id)->exists());

        // o auditor perde a permissão antes do envio
        User::where('username', 'auditor')->update(['roles' => []]);
        Carbon::setTestNow('2026-11-16 11:00:30');
        $this->artisan('bpm:reports-schedule')->assertSuccessful();
        $this->artisan('bpm:reports-schedule')->assertSuccessful(); // mesma janela: não repete

        $run = ReportScheduleRun::sole();
        $this->assertSame(['2026-11-09', '2026-11-15'], [$run->period_from->toDateString(), $run->period_to->toDateString()]);
        $jobs = ReportJob::orderBy('requested_by_name')->get();
        $this->assertEqualsCanonicalizing([$this->dev('gestor')->id, $this->dev('admin')->id], $jobs->pluck('requested_by')->all(), 'um arquivo por destinatário, com a conta dele');
        $this->assertSame(['openedFrom' => '2026-11-09', 'openedTo' => '2026-11-15'], $jobs->first()->parameters['filters']);
        $this->assertSame('2026-11-23T11:00:00+00:00', ReportSchedule::find($id)->next_run_at->toIso8601String());

        $this->drainReports();
        $messages = NotificationMessage::where('event', 'report.scheduled')->get();
        $this->assertCount(2, $messages);
        $message = $messages->firstWhere('recipient_user_id', $this->dev('gestor')->id);
        $this->assertSame('[Btech] Pendências por grupo — semana de 09/11 a 15/11/2026', $message->subject);
        $job = $jobs->firstWhere('requested_by', $this->dev('gestor')->id);
        $job->refresh();
        $this->assertSame(7, (int) $job->finished_at->diffInDays($job->expires_at));
        $this->assertStringContainsString('/reports?job='.$job->id, $message->body);
        $this->assertStringContainsString('Gisele — Gestão de processos incluiu você neste agendamento', $message->body);

        $this->drainNotifications();
        $this->assertEqualsCanonicalizing(['gestor@bpm.btech.local', 'admin@bpm.btech.local'], $this->mail->recipients());
        $this->assertSame([], $this->mail->sent[0]->inline, 'nada anexado');

        $history = $this->as('gestor')->getJson("/api/v1/report-schedules/{$id}/runs")->assertOk()->json('data.0');
        $this->assertSame(['partial', 2, 3], [$history['status'], $history['sentCount'], $history['recipientCount']]);
        $auditor = collect($history['recipients'])->firstWhere('userId', $this->dev('auditor')->id);
        $this->assertSame(['skipped', 'ficou sem permissão de relatórios operacionais'], [$auditor['status'], $auditor['reason']]);

        // o link abre com a conta de quem recebeu, e o download é auditado; outra pessoa não abre
        $this->as('gestor')->get("/api/v1/reports/{$job->id}/download")->assertOk();
        $this->assertTrue(AuditEvent::where('action', 'report.downloaded')->where('entity_id', $job->id)->exists());
        $this->as('cq')->getJson("/api/v1/reports/{$job->id}/download")->assertNotFound();
    }

    public function test_validation_permission_and_ownership(): void
    {
        $this->as('cq')->getJson('/api/v1/report-schedules')->assertForbidden();
        $this->as('gestor')->postJson('/api/v1/report-schedules', $this->body(['recipientIds' => [$this->dev('cq')->id]]))
            ->assertStatus(422)->assertJsonPath('errors.recipientIds.0', 'Carla — CQ Recebimento não tem permissão de relatórios operacionais.');
        $this->as('gestor')->postJson('/api/v1/report-schedules', $this->body(['weekday' => null, 'time' => '25:00', 'period' => 'ontem', 'name' => 'x']))
            ->assertStatus(422)->assertJsonValidationErrors(['weekday', 'time', 'period', 'name']);
        $this->as('gestor')->postJson('/api/v1/report-schedules', $this->body(['frequency' => 'monthly', 'monthDay' => 31]))
            ->assertStatus(422)->assertJsonPath('errors.monthDay.0', 'Escolha um dia do mês de 1 a 28.');
        $this->assertSame(['id', 'name', 'area'], array_keys($this->as('gestor')->getJson('/api/v1/report-schedules/recipients')->json('data.0')));
        $this->assertNotContains($this->dev('cq')->id, array_column($this->as('gestor')->getJson('/api/v1/report-schedules/recipients')->json('data'), 'id'));

        $id = $this->as('gestor')->postJson('/api/v1/report-schedules', $this->body())->assertCreated()->json('id');
        $this->as('auditor')->getJson('/api/v1/report-schedules')->assertOk()->assertJsonCount(0, 'data');
        $this->as('auditor')->putJson("/api/v1/report-schedules/{$id}", $this->body())->assertNotFound();
        $this->as('admin')->getJson('/api/v1/report-schedules')->assertJsonCount(1, 'data');

        // pausar e retomar
        $this->as('gestor')->postJson("/api/v1/report-schedules/{$id}/pause")->assertOk()->assertJsonPath('status', 'paused')->assertJsonPath('nextRunAt', null);
        Carbon::setTestNow('2026-11-16 11:01:00');
        $this->artisan('bpm:reports-schedule')->assertSuccessful();
        $this->assertSame(0, ReportScheduleRun::count());
        $this->as('gestor')->postJson("/api/v1/report-schedules/{$id}/resume")->assertOk()->assertJsonPath('nextRunAt', '2026-11-23T11:00:00+00:00');

        // editar muda a agenda
        $this->as('gestor')->putJson("/api/v1/report-schedules/{$id}", $this->body(['frequency' => 'monthly', 'monthDay' => 1, 'time' => '07:00', 'period' => 'previous_month']))
            ->assertOk()->assertJsonPath('nextRunAt', '2026-12-01T10:00:00+00:00');
        $this->assertTrue(AuditEvent::where('action', 'report_schedule.updated')->exists());
    }

    public function test_failed_report_is_recorded_in_the_history(): void
    {
        $id = $this->as('gestor')->postJson('/api/v1/report-schedules', $this->body(['recipientIds' => [$this->dev('gestor')->id]]))->json('id');
        Carbon::setTestNow('2026-11-16 11:00:00');
        $this->artisan('bpm:reports-schedule')->assertSuccessful();
        config(['bpm.reports.max_bytes' => 1]); // força "too_large", falha definitiva
        $this->drainReports();
        $history = $this->as('gestor')->getJson("/api/v1/report-schedules/{$id}/runs")->json('data.0');
        $this->assertSame('failed', $history['status']);
        $this->assertSame('o relatório não foi gerado', $history['recipients'][0]['reason']);
        $this->assertSame(0, NotificationMessage::where('event', 'report.scheduled')->count());
    }

    public function test_periods_and_next_runs_follow_the_organization_timezone(): void
    {
        $at = CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC'); // terça, 07:00 em Brasília
        $fmt = fn (array $p) => [$p[0]->toDateString(), $p[1]->toDateString()];
        $this->assertSame(['2026-11-01', '2026-11-30'], $fmt(ReportScheduler::period('previous_month', $at)));
        $this->assertSame(['2026-11-23', '2026-11-29'], $fmt(ReportScheduler::period('previous_week', $at)));
        $this->assertSame(['2026-11-24', '2026-11-30'], $fmt(ReportScheduler::period('last_7_days', $at)));
        $this->assertSame(['2026-11-01', '2026-11-30'], $fmt(ReportScheduler::period('last_30_days', $at)));

        $monthly = new ReportSchedule(['frequency' => 'monthly', 'month_day' => 1, 'time' => '07:00']);
        $this->assertSame('2027-01-01T10:00:00+00:00', ReportScheduler::nextRun($monthly, $at)->toIso8601String(), 'no exato minuto já conta como enviado');
        $weekly = new ReportSchedule(['frequency' => 'weekly', 'weekday' => 5, 'time' => '17:00']);
        $this->assertSame('2026-12-04T20:00:00+00:00', ReportScheduler::nextRun($weekly, $at)->toIso8601String());
    }
}
