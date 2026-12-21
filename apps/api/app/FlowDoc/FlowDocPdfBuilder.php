<?php

namespace App\FlowDoc;

use App\Models\FlowDocProfile;
use App\Models\FlowDocRevision;
use App\Models\ProcessCatalog;
use App\Reports\ReportDocument;
use DOMDocument;
use DOMElement;

/**
 * Monta o `ReportDocument` (somente texto, sem imagem do diagrama — D9) de um documento de processo
 * para renderização em PDF pelo `NativeReportRenderer` (F3).
 */
final class FlowDocPdfBuilder
{
    private const STATUS_LABELS = [
        FlowDocRevision::STATUS_CURRENT => 'Vigente',
        FlowDocRevision::STATUS_PENDING => 'Em revisão',
        FlowDocRevision::STATUS_RETURNED => 'Devolvida',
        FlowDocRevision::STATUS_WITHDRAWN => 'Retirada',
        FlowDocRevision::STATUS_SUPERSEDED => 'Substituída',
    ];

    private const REF_KIND_LABELS = [
        'document' => 'Documento',
        'knowledge' => 'Base de conhecimento',
        'link' => 'Link externo',
    ];

    /**
     * @param  array<string,mixed>  $profile
     * @param  array<string,array<string,mixed>>  $elements
     */
    public function build(
        ProcessCatalog $catalog,
        ?FlowDocProfile $docProfile,
        ?FlowDocRevision $revision,
        string $token,
        string $xml,
        array $profile,
        array $elements,
    ): ReportDocument {
        $tz = (string) config('bpm.sequences.timezone', 'America/Sao_Paulo');
        $fileName = $catalog->key.'-'.$token;
        $title = $catalog->name.($revision ? ' — Rev. '.$revision->number : ' — Rascunho');
        $doc = new ReportDocument($title, $fileName);

        $doc->heading($catalog->name);
        if ($catalog->description) {
            $doc->paragraph($catalog->description, 'muted');
        }

        $owner = $docProfile?->owner;
        $ownerName = $owner !== null ? $owner->name : 'Não informado';
        $mappingLabel = match ($profile['mapping'] ?? null) {
            'as-is' => 'Como é hoje (as-is)',
            'to-be' => 'Como deve ser (to-be)',
            default => '—',
        };
        $metaRows = [
            ['Código', ($profile['code'] ?? '') !== '' ? (string) $profile['code'] : '—'],
            ['Área', $revision ? $revision->area : $catalog->category],
            ['Dono do processo', $ownerName],
            ['Situação do mapeamento', $mappingLabel],
            ['Revisão', $revision
                ? 'Rev. '.$revision->number.' — '.$revision->title.' ('.(self::STATUS_LABELS[$revision->status] ?? $revision->status).')'
                : 'Rascunho em edição'],
        ];
        if ($revision) {
            $metaRows[] = ['Enviada por', $revision->author_name.' em '.$revision->requested_at->setTimezone($tz)->format('d/m/Y H:i')];
            if ($revision->review && $revision->review->action === 'approved') {
                $metaRows[] = ['Aprovada por', $revision->review->decided_by_name.' em '.$revision->review->decided_at->setTimezone($tz)->format('d/m/Y H:i')];
            }
        }
        $doc->keyValues($metaRows);
        $doc->paragraph('Este PDF reúne apenas o texto da documentação do processo. Para incluir o desenho do fluxo, exporte o diagrama à parte em SVG ou PNG.', 'muted');

        $catalogNames = $this->resolveCatalogNames($profile, $elements);
        $this->appendProfile($doc, $profile, $catalogNames);
        $this->appendElements($doc, $xml, $elements, $catalogNames);

        return $doc;
    }

    /**
     * Resolve nomes amigáveis no catálogo para `executableKey` e `detailKey` em uma única consulta.
     *
     * @param  array<string,mixed>  $profile
     * @param  array<string,array<string,mixed>>  $elements
     * @return array<string,string>
     */
    private function resolveCatalogNames(array $profile, array $elements): array
    {
        $keys = [];
        $execKey = $profile['executableKey'] ?? null;
        if (is_string($execKey) && $execKey !== '') {
            $keys[] = $execKey;
        }
        foreach ($elements as $data) {
            $detailKey = $data['detailKey'] ?? null;
            if (is_string($detailKey) && $detailKey !== '') {
                $keys[] = $detailKey;
            }
        }
        if ($keys === []) {
            return [];
        }

        return ProcessCatalog::whereIn('key', array_values(array_unique($keys)))
            ->pluck('name', 'key')
            ->all();
    }

    /**
     * @param  array<string,mixed>  $profile
     * @param  array<string,string>  $catalogNames
     */
    private function appendProfile(ReportDocument $doc, array $profile, array $catalogNames): void
    {
        $doc->heading('Documentação do processo', 2);
        $textFields = [
            'objective',
            'scope',
            'trigger',
            'outputs',
            'rules',
            'kpis',
        ];
        $any = false;
        foreach ($textFields as $field) {
            $val = trim((string) ($profile[$field] ?? ''));
            if ($val === '') {
                continue;
            }
            $any = true;
            $doc->heading(FlowDocLabels::field($field, false), 3)->paragraph($val);
        }

        $summaryKv = [];
        foreach (['involvedAreas', 'systems', 'tags', 'executableKey', 'nextReviewOn'] as $field) {
            $raw = $profile[$field] ?? null;
            $formatted = match ($field) {
                'executableKey' => is_string($raw) && $raw !== '' ? ($catalogNames[$raw] ?? $raw) : null,
                'nextReviewOn' => FlowDocLabels::date($raw),
                default => FlowDocLabels::value($raw),
            };
            if ($formatted !== null && $formatted !== '') {
                $summaryKv[] = [FlowDocLabels::field($field, false), $formatted];
            }
        }
        if ($summaryKv !== []) {
            $any = true;
            $doc->keyValues($summaryKv);
        }

        $risks = (array) ($profile['risks'] ?? []);
        if ($risks !== []) {
            $any = true;
            $doc->heading(FlowDocLabels::field('risks', false), 3)->table(
                [['label' => 'Risco', 'width' => 0.5], ['label' => 'Controle', 'width' => 0.5]],
                array_map(fn (array $r) => [(string) ($r['risk'] ?? ''), (string) ($r['control'] ?? '')], $risks),
            );
        }

        $glossary = (array) ($profile['glossary'] ?? []);
        if ($glossary !== []) {
            $any = true;
            $doc->heading(FlowDocLabels::field('glossary', false), 3)->table(
                [['label' => 'Termo', 'width' => 0.3], ['label' => 'Definição', 'width' => 0.7]],
                array_map(fn (array $g) => [(string) ($g['term'] ?? ''), (string) ($g['definition'] ?? '')], $glossary),
            );
        }

        $related = (array) ($profile['related'] ?? []);
        if ($related !== []) {
            $any = true;
            $doc->heading(FlowDocLabels::field('related', false), 3)->table(
                [['label' => 'Título', 'width' => 0.35], ['label' => 'Tipo', 'width' => 0.25], ['label' => 'Referência', 'width' => 0.4]],
                array_map(fn (array $r) => [
                    (string) ($r['title'] ?? ''),
                    self::REF_KIND_LABELS[$r['kind'] ?? ''] ?? (string) ($r['kind'] ?? ''),
                    (string) ($r['ref'] ?? ''),
                ], $related),
            );
        }

        if (! $any) {
            $doc->paragraph('Nenhum campo da documentação do processo foi preenchido.', 'muted');
        }
    }

    /**
     * @param  array<string,array<string,mixed>>  $elements
     * @param  array<string,string>  $catalogNames
     */
    private function appendElements(ReportDocument $doc, string $xml, array $elements, array $catalogNames): void
    {
        $dom = FlowDocXml::load($xml);
        $index = FlowDocXml::elements($dom);
        $edges = [];
        foreach (FlowDocXml::edges($dom) as $edge) {
            $edges[$edge['id']] = $edge;
        }
        $positions = $this->positions($dom);
        $ordered = array_values($index);
        usort($ordered, function (array $a, array $b) use ($positions): int {
            $pa = $positions[$a['id']] ?? null;
            $pb = $positions[$b['id']] ?? null;
            if ($pa !== null && $pb !== null) {
                return ($pa[0] <=> $pb[0]) ?: ($pa[1] <=> $pb[1]);
            }
            if ($pa !== null) {
                return -1;
            }
            if ($pb !== null) {
                return 1;
            }

            return 0;
        });

        $doc->heading('Elementos do diagrama', 2);
        $shown = 0;
        foreach ($ordered as $el) {
            $id = $el['id'];
            $data = (array) ($elements[$id] ?? []);
            if ($el['description'] !== '' && trim((string) ($data['description'] ?? '')) === '') {
                $data['description'] = $el['description'];
            }
            // Conexões sem documentação própria não poluem o texto; nós/pools/raias sempre entram.
            if ($el['kind'] === 'flow' && $data === []) {
                continue;
            }
            $shown++;
            $typeLabel = FlowDocLabels::type($el['type']);
            $title = $el['name'] !== '' ? $el['name'] : $typeLabel;
            if ($el['kind'] === 'flow' && isset($edges[$id]) && $el['name'] === '') {
                $srcEl = $index[$edges[$id]['source']] ?? null;
                $tgtEl = $index[$edges[$id]['target']] ?? null;
                $src = ($srcEl['name'] ?? '') !== '' ? $srcEl['name'] : FlowDocLabels::type($srcEl['type'] ?? null);
                $tgt = ($tgtEl['name'] ?? '') !== '' ? $tgtEl['name'] : FlowDocLabels::type($tgtEl['type'] ?? null);
                $title = $src.' → '.$tgt;
            }
            $heading = $title === $typeLabel ? $title : $title.' ('.$typeLabel.')';
            $doc->heading($heading, 3);

            $kv = [];
            if ($el['laneName'] !== null && $el['laneName'] !== '') {
                $kv[] = ['Raia', $el['laneName']];
            }
            $responsible = trim((string) ($data['responsible'] ?? ''));
            if ($responsible !== '') {
                $kv[] = ['Responsável', $responsible];
            } elseif ($el['kind'] === 'activity' && $el['laneName'] !== null && $el['laneName'] !== '') {
                $kv[] = ['Responsável', $el['laneName'].' (herdado da raia)'];
            }

            foreach (array_keys(FlowDocFields::ELEMENT) as $field) {
                if ($field === 'responsible' || $field === 'docs') {
                    continue;
                }
                $raw = $data[$field] ?? null;
                $formatted = $field === 'detailKey'
                    ? (is_string($raw) && $raw !== '' ? ($catalogNames[$raw] ?? $raw) : null)
                    : FlowDocLabels::value($raw);
                if ($formatted !== null && $formatted !== '') {
                    $kv[] = [FlowDocLabels::field($field, true), $formatted];
                }
            }
            if ($kv !== []) {
                $doc->keyValues($kv);
            }
            $elDocs = (array) ($data['docs'] ?? []);
            if ($elDocs !== []) {
                $doc->table(
                    [['label' => 'Documento / link', 'width' => 0.4], ['label' => 'Tipo', 'width' => 0.25], ['label' => 'Referência', 'width' => 0.35]],
                    array_map(fn (array $r) => [
                        (string) ($r['title'] ?? ''),
                        self::REF_KIND_LABELS[$r['kind'] ?? ''] ?? (string) ($r['kind'] ?? ''),
                        (string) ($r['ref'] ?? ''),
                    ], $elDocs),
                );
            }
            if ($kv === [] && $elDocs === []) {
                $doc->paragraph('Sem documentação adicional registrada.', 'muted');
            }
        }

        if ($shown === 0) {
            $doc->paragraph('O diagrama ainda não tem elementos documentados.', 'muted');
        }
    }

    /** @return array<string,array{0:float,1:float}> elementId => [x, y] */
    private function positions(DOMDocument $doc): array
    {
        $out = [];
        foreach ($doc->getElementsByTagNameNS('http://www.omg.org/spec/BPMN/20100524/DI', 'BPMNShape') as $shape) {
            /** @var DOMElement $shape */
            $elId = $shape->getAttribute('bpmnElement');
            $bounds = $shape->getElementsByTagNameNS('http://www.omg.org/spec/DD/20100524/DC', 'Bounds')->item(0);
            if ($elId !== '' && $bounds instanceof DOMElement) {
                $out[$elId] = [(float) $bounds->getAttribute('x'), (float) $bounds->getAttribute('y')];
            }
        }

        return $out;
    }
}
