<?php

namespace App\FlowDoc;

use App\Flow\History\DraftSnapshot;
use DOMDocument;
use DOMElement;

/**
 * Compara dois desenhos de documento pelo id dos elementos: adicionados, removidos, renomeados, com tipo trocado e ligações
 * novas. Mudança só de posição ou tamanho vira `layoutOnly`, sem lista (nada de poluir o histórico com cada arrasto).
 */
final class FlowDocDiff
{
    /**
     * @return array{layoutOnly:bool, moved:int, elements:list<array<string,mixed>>}
     */
    public static function xml(string $before, string $after): array
    {
        $a = FlowDocXml::load($before);
        $b = FlowDocXml::load($after);
        $ia = FlowDocXml::elements($a);
        $ib = FlowDocXml::elements($b);
        $ea = self::edgeMap($a);
        $eb = self::edgeMap($b);
        $out = [];
        foreach ($ib as $id => $el) {
            if (! isset($ia[$id])) {
                $out[] = self::row(in_array($el['type'], ['sequenceFlow', 'messageFlow'], true) ? 'linked' : 'added', $el, null, self::linkName($el, $eb, $ib));

                continue;
            }
            $old = $ia[$id];
            if ($old['type'] !== $el['type']) {
                $out[] = self::row('retyped', $el, FlowDocLabels::type($old['type']));
            } elseif ($old['name'] !== $el['name']) {
                $out[] = self::row('renamed', $el, $old['name'] !== '' ? $old['name'] : null);
            }
        }
        foreach ($ia as $id => $el) {
            if (! isset($ib[$id])) {
                $out[] = self::row(in_array($el['type'], ['sequenceFlow', 'messageFlow'], true) ? 'unlinked' : 'removed', $el, null, self::linkName($el, $ea, $ia));
            }
        }
        $moved = self::geometryChanges($a, $b);

        return ['layoutOnly' => $out === [] && $moved > 0, 'moved' => $moved, 'elements' => $out];
    }

    /**
     * Comparação completa para `GET /doc-flows/{key}/compare` (N37, Back-end 2):
     * devolve os dois XMLs, mudanças estruturais (`added|removed|renamed|retyped|linked`,
     * com ligações removidas em `removed`), mudanças de documentação (perfil e elementos)
     * e `layoutOnly` quando só posição/tamanho/traçado mudou.
     *
     * @param  array{kind:string,number:?int,xml:string,profile:array<string,mixed>,elements:array<string,array<string,mixed>>}  $from
     * @param  array{kind:string,number:?int,xml:string,profile:array<string,mixed>,elements:array<string,array<string,mixed>>}  $to
     * @return array<string,mixed>
     */
    public static function compare(array $from, array $to): array
    {
        $xmlDiff = self::xml($from['xml'], $to['xml']);
        $elements = array_map(function (array $row): array {
            if ($row['change'] === 'unlinked') {
                $row['change'] = 'removed';
            }

            return $row;
        }, $xmlDiff['elements']);

        $fromIndex = FlowDocXml::elements(FlowDocXml::load($from['xml']));
        $toIndex = FlowDocXml::elements(FlowDocXml::load($to['xml']));

        $docs = [];
        foreach (array_keys(FlowDocFields::PROFILE) as $field) {
            $beforeVal = self::normalizeValue($from['profile'][$field] ?? null);
            $afterVal = self::normalizeValue($to['profile'][$field] ?? null);
            if (self::sameValue($beforeVal, $afterVal)) {
                continue;
            }
            $docs[] = [
                'scope' => 'flow',
                'elementId' => null,
                'elementName' => null,
                'field' => $field,
                'label' => FlowDocLabels::field($field, false),
                'before' => ($field === 'nextReviewOn' ? FlowDocLabels::date($beforeVal) : FlowDocLabels::value($beforeVal)) ?? '',
                'after' => ($field === 'nextReviewOn' ? FlowDocLabels::date($afterVal) : FlowDocLabels::value($afterVal)) ?? '',
            ];
        }

        $orderedIds = array_values(array_unique([
            ...array_keys($toIndex),
            ...array_keys($fromIndex),
            ...array_keys($to['elements']),
            ...array_keys($from['elements']),
        ]));
        foreach ($orderedIds as $elId) {
            $elId = (string) $elId;
            $fromDoc = (array) ($from['elements'][$elId] ?? []);
            $toDoc = (array) ($to['elements'][$elId] ?? []);
            if ($fromDoc === [] && $toDoc === []) {
                continue;
            }
            $meta = $toIndex[$elId] ?? $fromIndex[$elId] ?? null;
            $elName = $meta !== null
                ? ($meta['name'] !== '' ? $meta['name'] : FlowDocLabels::type($meta['type']))
                : $elId;
            foreach (array_keys(FlowDocFields::ELEMENT) as $field) {
                $beforeVal = self::normalizeValue($fromDoc[$field] ?? null);
                $afterVal = self::normalizeValue($toDoc[$field] ?? null);
                if (self::sameValue($beforeVal, $afterVal)) {
                    continue;
                }
                $docs[] = [
                    'scope' => 'element',
                    'elementId' => $elId,
                    'elementName' => $elName,
                    'field' => $field,
                    'label' => FlowDocLabels::field($field, true),
                    'before' => FlowDocLabels::value($beforeVal) ?? '',
                    'after' => FlowDocLabels::value($afterVal) ?? '',
                ];
            }
        }

        $fromSide = ['kind' => $from['kind'], 'xml' => $from['xml']];
        if ($from['number'] !== null) {
            $fromSide['number'] = $from['number'];
        }
        $toSide = ['kind' => $to['kind'], 'xml' => $to['xml']];
        if ($to['number'] !== null) {
            $toSide['number'] = $to['number'];
        }

        return [
            'from' => $fromSide,
            'to' => $toSide,
            'layoutOnly' => $elements === [] && $docs === [] && $xmlDiff['moved'] > 0,
            'elements' => $elements,
            'docs' => $docs,
        ];
    }

    private static function normalizeValue(mixed $value): mixed
    {
        if ($value === null || $value === '' || $value === [] || $value === false) {
            return null;
        }

        return DraftSnapshot::canon($value);
    }

    private static function sameValue(mixed $a, mixed $b): bool
    {
        return json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            === json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string,mixed> */
    private static function row(string $change, array $el, ?string $was, ?string $name = null): array
    {
        return ['change' => $change, 'elementId' => $el['id'], 'name' => $name ?? ($el['name'] !== '' ? $el['name'] : FlowDocLabels::type($el['type'])),
            'type' => FlowDocLabels::type($el['type']), 'was' => $was];
    }

    /** @return array<string,array<string,string>> */
    private static function edgeMap(DOMDocument $doc): array
    {
        $out = [];
        foreach (FlowDocXml::edges($doc) as $e) {
            $out[$e['id']] = $e;
        }

        return $out;
    }

    /** "Origem → Destino" para ligações. */
    private static function linkName(array $el, array $edges, array $index): ?string
    {
        if (! isset($edges[$el['id']])) {
            return null;
        }
        $e = $edges[$el['id']];
        $label = fn (string $id) => ($index[$id]['name'] ?? '') !== '' ? $index[$id]['name'] : FlowDocLabels::type($index[$id]['type'] ?? null);

        return $label($e['source']).' → '.$label($e['target']);
    }

    /** Quantas formas ou ligações têm posição, tamanho ou traçado diferentes. */
    private static function geometryChanges(DOMDocument $a, DOMDocument $b): int
    {
        $ga = self::geometry($a);
        $gb = self::geometry($b);
        $n = 0;
        foreach ($gb as $id => $g) {
            if (isset($ga[$id]) && $ga[$id] !== $g) {
                $n++;
            }
        }

        return $n;
    }

    /** @return array<string,string> */
    private static function geometry(DOMDocument $doc): array
    {
        $out = [];
        foreach ($doc->getElementsByTagNameNS('http://www.omg.org/spec/BPMN/20100524/DI', '*') as $node) {
            /** @var DOMElement $node */
            if (! in_array($node->localName, ['BPMNShape', 'BPMNEdge'], true)) {
                continue;
            }
            $parts = [];
            foreach ($node->getElementsByTagNameNS('http://www.omg.org/spec/DD/20100524/DC', 'Bounds') as $bounds) {
                /** @var DOMElement $bounds */
                $parts[] = implode(',', [$bounds->getAttribute('x'), $bounds->getAttribute('y'), $bounds->getAttribute('width'), $bounds->getAttribute('height')]);
            }
            foreach ($node->getElementsByTagNameNS('http://www.omg.org/spec/DD/20100524/DI', 'waypoint') as $point) {
                /** @var DOMElement $point */
                $parts[] = $point->getAttribute('x').','.$point->getAttribute('y');
            }
            $out[$node->getAttribute('bpmnElement')] = implode('|', $parts);
        }

        return $out;
    }
}
