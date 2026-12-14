<?php

namespace App\Packages\Bpmpkg;

use App\Flow\Scenarios\TestScenarios;
use App\Models\DraftTestScenario;
use App\Models\ProcessCatalog;
use App\Models\User;

/** Cenários de teste (M04) que viajam no pacote. */
class PackageScenarios
{
    /** @return list<array<string,mixed>> */
    public function export(ProcessCatalog $catalog): array
    {
        return DraftTestScenario::where('catalog_id', $catalog->id)->orderBy('name')->get()->map(fn (DraftTestScenario $s) => [
            'name' => $s->name, 'start' => $s->start, 'steps' => $s->steps, 'expected' => $s->expected, 'sourceVersion' => $s->source_version, 'createdByName' => $s->created_by_name,
        ])->all();
    }

    /** @param list<array<string,mixed>> $scenarios */
    public function import(ProcessCatalog $catalog, array $scenarios, User $by): int
    {
        $count = 0;
        $room = TestScenarios::max() - DraftTestScenario::where('catalog_id', $catalog->id)->count();
        foreach ($scenarios as $s) {
            // entrada não confiável: só entra o que tem a forma de um cenário, dentro do limite e sem repetir nome
            if ($room <= 0 || ! is_string($s['name'] ?? null) || ! is_array($s['start']['data'] ?? null) || ! is_string($s['start']['stageKey'] ?? null)
                || ! is_array($s['steps'] ?? null) || ! is_array($s['expected']['path'] ?? null) || mb_strlen($s['name']) < 3 || mb_strlen($s['name']) > 120
                || DraftTestScenario::where('catalog_id', $catalog->id)->where('name', $s['name'])->exists()) {
                continue;
            }
            DraftTestScenario::create([
                'catalog_id' => $catalog->id, 'name' => $s['name'], 'start' => ['stageKey' => $s['start']['stageKey'], 'data' => $s['start']['data']],
                'steps' => array_values($s['steps']), 'expected' => $s['expected'], 'source_version' => is_int($s['sourceVersion'] ?? null) ? $s['sourceVersion'] : null,
                'created_by' => $by->id, 'created_by_name' => $by->name,
            ]);
            $room--;
            $count++;
        }

        return $count;
    }
}
