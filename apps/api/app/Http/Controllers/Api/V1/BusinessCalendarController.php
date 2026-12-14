<?php

namespace App\Http\Controllers\Api\V1;

use App\Authorization\Permissions;
use App\Models\BusinessCalendar;
use App\Models\ProcessCatalog;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class BusinessCalendarController extends ApiController
{
    private function authorizeManage(): void
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
    }

    public function index(): JsonResponse
    {
        $this->authorizeManage();

        return response()->json(['data' => BusinessCalendar::with('holidays')->orderByDesc('is_default')->orderBy('name')->get()->map(fn (BusinessCalendar $calendar) => $this->present($calendar))]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManage();
        $data = $this->validateCalendar($request);

        $calendar = DB::transaction(function () use ($data) {
            $makeDefault = (bool) ($data['isDefault'] ?? false) || ! BusinessCalendar::where('is_default', true)->exists();
            if ($makeDefault) {
                BusinessCalendar::where('is_default', true)->update(['is_default' => false]);
            }
            $calendar = BusinessCalendar::create([
                'name' => trim($data['name']), 'timezone' => $data['timezone'], 'weekdays' => array_values(array_unique($data['weekdays'])),
                'windows' => $this->orderedWindows($data['windows']), 'is_default' => $makeDefault, 'created_by' => $this->user()->id,
            ]);
            $calendar->holidays()->createMany($data['holidays'] ?? []);
            AuditLogger::record('calendar.updated', 'business_calendar', $calendar->id, ['action' => 'created', 'isDefault' => $makeDefault], actor: $this->user(), context: ['object_name' => $calendar->name]);

            return $calendar;
        });

        return response()->json(['calendar' => $this->present($calendar->load('holidays'))], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->authorizeManage();
        $calendar = BusinessCalendar::with('holidays')->find($id) ?? throw ApiProblem::notFound('Calendário não encontrado.');
        $data = $this->validateCalendar($request, partial: true);
        $before = $this->present($calendar);

        DB::transaction(function () use ($calendar, $data) {
            if (! empty($data['isDefault'])) {
                BusinessCalendar::where('is_default', true)->where('id', '!=', $calendar->id)->update(['is_default' => false]);
            }
            $calendar->fill(array_filter([
                'name' => isset($data['name']) ? trim($data['name']) : null,
                'timezone' => $data['timezone'] ?? null,
                'weekdays' => isset($data['weekdays']) ? array_values(array_unique($data['weekdays'])) : null,
                'windows' => isset($data['windows']) ? $this->orderedWindows($data['windows']) : null,
                'is_default' => array_key_exists('isDefault', $data) ? (bool) $data['isDefault'] : null,
            ], fn ($value) => $value !== null));
            $calendar->save();
            if (array_key_exists('holidays', $data)) {
                $calendar->holidays()->delete();
                $calendar->holidays()->createMany($data['holidays']);
            }
            AuditLogger::record('calendar.updated', 'business_calendar', $calendar->id, ['fields' => array_keys($data)], actor: $this->user(), context: ['object_name' => $calendar->name]);
        });

        return response()->json(['calendar' => $this->present($calendar->fresh('holidays'))]);
    }

    public function setDefault(Request $request): JsonResponse
    {
        $this->authorizeManage();
        $data = $request->validate(['calendarId' => ['required', 'uuid', 'exists:business_calendar,id']]);
        $calendar = DB::transaction(function () use ($data) {
            BusinessCalendar::where('is_default', true)->update(['is_default' => false]);
            $calendar = BusinessCalendar::findOrFail($data['calendarId']);
            $calendar->update(['is_default' => true]);
            AuditLogger::record('calendar.updated', 'business_calendar', $calendar->id, ['isDefault' => true], actor: $this->user(), context: ['object_name' => $calendar->name]);

            return $calendar;
        });

        return response()->json(['calendar' => $this->present($calendar->load('holidays'))]);
    }

    public function destroy(string $id): JsonResponse
    {
        $this->authorizeManage();
        $calendar = BusinessCalendar::find($id) ?? throw ApiProblem::notFound('Calendário não encontrado.');
        if (ProcessCatalog::where('calendar_id', $calendar->id)->exists()) {
            throw ApiProblem::conflict('Este calendário está associado a um fluxo. Escolha outro calendário para esse fluxo antes de excluí-lo.', 'calendar_in_use');
        }
        if ($calendar->is_default && BusinessCalendar::where('id', '!=', $calendar->id)->exists()) {
            throw ApiProblem::conflict('Defina outro calendário padrão antes de excluir este calendário.', 'calendar_default');
        }
        $calendar->delete();
        AuditLogger::record('calendar.updated', 'business_calendar', $calendar->id, ['action' => 'deleted'], actor: $this->user(), context: ['object_name' => $calendar->name]);

        return response()->json(status: 204);
    }

    /** @return array<string,mixed> */
    private function validateCalendar(Request $request, bool $partial = false): array
    {
        $presence = $partial ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => [$presence, 'string', 'min:1', 'max:120'],
            'timezone' => [$presence, 'timezone'],
            'weekdays' => [$presence, 'array', 'min:1', 'max:7'],
            'weekdays.*' => ['integer', 'between:1,7'],
            'windows' => [$presence, 'array', 'min:1', 'max:6'],
            'windows.*.start' => ['required', 'date_format:H:i'],
            'windows.*.end' => ['required', 'date_format:H:i'],
            'holidays' => [$partial ? 'sometimes' : 'present', 'array', 'max:500'],
            'holidays.*.date' => ['required', 'date_format:Y-m-d'],
            'holidays.*.kind' => ['required', 'in:fixed,annual'],
            'holidays.*.name' => ['required', 'string', 'min:1', 'max:120'],
            'isDefault' => ['sometimes', 'boolean'],
        ]);
        foreach ((array) ($data['windows'] ?? []) as $i => $window) {
            if ($window['start'] >= $window['end']) {
                throw ApiProblem::validation(["windows.$i" => ['O fim de cada horário deve ser posterior ao início.']]);
            }
        }

        return $data;
    }

    /** @param list<array{start:string,end:string}> $windows @return list<array{start:string,end:string}> */
    private function orderedWindows(array $windows): array
    {
        usort($windows, fn ($a, $b) => $a['start'] <=> $b['start']);
        $previousEnd = null;
        foreach ($windows as $window) {
            if ($previousEnd !== null && $window['start'] < $previousEnd) {
                throw ApiProblem::validation(['windows' => ['Os horários do calendário não podem se sobrepor.']]);
            }
            $previousEnd = $window['end'];
        }

        return $windows;
    }

    /** @return array<string,mixed> */
    private function present(BusinessCalendar $calendar): array
    {
        return [
            'id' => $calendar->id, 'name' => $calendar->name, 'timezone' => $calendar->timezone,
            'weekdays' => $calendar->weekdays ?? [], 'windows' => $calendar->windows ?? [], 'isDefault' => (bool) $calendar->is_default,
            'holidays' => $calendar->holidays->map(fn ($holiday) => ['id' => $holiday->id, 'date' => $holiday->date->format('Y-m-d'), 'kind' => $holiday->kind, 'name' => $holiday->name])->all(),
        ];
    }
}
