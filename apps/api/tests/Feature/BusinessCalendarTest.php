<?php

namespace Tests\Feature;

use App\Models\BusinessCalendar;
use App\Runtime\BusinessTimeCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessCalendarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
    }

    public function test_calendar_endpoint_requires_settings_permission_and_persists_default_and_holidays(): void
    {
        $payload = [
            'name' => 'Expediente padrão', 'timezone' => 'America/Sao_Paulo', 'weekdays' => [1, 2, 3, 4, 5],
            'windows' => [['start' => '08:00', 'end' => '12:00'], ['start' => '13:00', 'end' => '18:00']],
            'holidays' => [['date' => '2026-11-20', 'kind' => 'annual', 'name' => 'Consciência Negra']],
        ];

        $this->as('cq')->getJson('/api/v1/business-calendars')->assertForbidden();
        $created = $this->as('admin')->postJson('/api/v1/business-calendars', $payload)->assertCreated();
        $this->assertTrue($created->json('calendar.isDefault'));
        $this->assertSame('annual', $created->json('calendar.holidays.0.kind'));
        $this->as('admin')->getJson('/api/v1/business-calendars')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_eight_business_hours_from_friday_at_17_ends_monday_at_15_and_skips_holiday(): void
    {
        $calendar = BusinessCalendar::create([
            'name' => 'Semana de expediente', 'timezone' => 'America/Sao_Paulo', 'weekdays' => [1, 2, 3, 4, 5],
            'windows' => [['start' => '08:00', 'end' => '18:00']], 'is_default' => true,
        ]);
        $calendar->holidays()->create(['date' => '2026-11-16', 'kind' => 'fixed', 'name' => 'Feriado de teste']);
        $calendar->load('holidays');
        $start = CarbonImmutable::parse('2026-11-13 17:00:00', 'America/Sao_Paulo');
        $calculator = app(BusinessTimeCalculator::class);

        $ordinary = $calculator->dueAt($start, 8, 'business_hours', $calendar)->setTimezone('America/Sao_Paulo');
        $this->assertSame('2026-11-17 15:00', $ordinary->format('Y-m-d H:i'));

        $holidayCalendar = $calendar->fresh('holidays');
        $holidayCalendar->holidays()->delete();
        $holidayCalendar->load('holidays');
        $withoutHoliday = $calculator->dueAt($start, 8, 'business_hours', $holidayCalendar)->setTimezone('America/Sao_Paulo');
        $this->assertSame('2026-11-16 15:00', $withoutHoliday->format('Y-m-d H:i'));
    }
}
