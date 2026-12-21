<?php

namespace App\FlowDoc;

/**
 * Confere o documento de processo (N37). Diferente do `FlowValidator` do fluxo executável, aqui nada impede de salvar:
 * a forma e a segurança do XML são barradas em `FlowDocXml::load`; este validador só separa o que **bloqueia fechar uma
 * revisão** (D5: objetivo, escopo, dono e descrição e responsável das atividades) do que é apenas **aviso**.
 * Um mesmo achado aparece em uma lista só.
 */
final class FlowDocValidator
{
    private const DECISION_GATEWAYS = ['exclusiveGateway', 'inclusiveGateway', 'complexGateway', 'eventBasedGateway'];

    private const NEEDS_NAME = ['activity', 'gateway'];

    /**
     * @param  array<string,array<string,mixed>>  $index  `FlowDocXml::elements`
     * @param  list<array<string,string>>  $edges  `FlowDocXml::edges`
     * @param  array<string,mixed>  $profile  documentação do fluxo
     * @param  array<string,array<string,mixed>>  $docs  documentação por elemento (`data`)
     * @param  list<array<string,mixed>>  $orphans  documentação sem elemento: elementId, name, type
     * @return array{blockers: list<array<string,mixed>>, warnings: list<array<string,mixed>>}
     */
    public function validate(array $index, array $edges, array $profile, ?string $ownerId, array $docs, array $orphans): array
    {
        $blockers = [];
        $warnings = [];
        foreach ([['objective', 'objective_missing', 'Objetivo do processo obrigatório'], ['scope', 'scope_missing', 'Escopo obrigatório']] as [$field, $code, $message]) {
            if (trim((string) ($profile[$field] ?? '')) === '') {
                $blockers[] = self::finding($code, $message, null, $field);
            }
        }
        if ($ownerId === null) {
            $blockers[] = self::finding('owner_missing', 'Dono do processo obrigatório', null, 'owner');
        }
        $in = [];
        $out = [];
        foreach ($edges as $e) {
            $out[$e['source']][] = $e;
            $in[$e['target']][] = $e;
        }
        foreach ($index as $id => $el) {
            $data = $docs[$id] ?? [];
            if ($el['kind'] === 'activity') {
                if (trim((string) ($el['description'] !== '' ? $el['description'] : ($data['description'] ?? ''))) === '') {
                    $blockers[] = self::finding('activity_description_missing', 'Descrição obrigatória', $el, 'description');
                }
                $own = trim((string) ($data['responsible'] ?? ''));
                if ($own === '' && trim((string) ($el['laneName'] ?? '')) === '') {
                    $blockers[] = self::finding('activity_responsible_missing', 'Responsável obrigatório', $el, 'responsible');
                }
            }
            if (in_array($el['kind'], self::NEEDS_NAME, true) || in_array($el['type'], ['startEvent', 'endEvent'], true)) {
                if ($el['name'] === '') {
                    $warnings[] = self::finding('element_unnamed', 'Elemento sem nome', $el, 'name');
                }
            }
            $isNode = in_array($el['kind'], ['activity', 'event', 'gateway'], true);
            if ($isNode && $el['type'] !== 'boundaryEvent' && empty($in[$id]) && empty($out[$id]) && ! self::isNested($el, $index)) {
                $warnings[] = self::finding('node_unlinked', 'Elemento sem ligação', $el, null);
            }
            if (in_array($el['type'], self::DECISION_GATEWAYS, true) && count($out[$id] ?? []) >= 2) {
                if (in_array($el['type'], ['exclusiveGateway', 'inclusiveGateway', 'complexGateway'], true) && trim((string) ($data['criterion'] ?? '')) === '') {
                    $warnings[] = self::finding('gateway_criterion_missing', 'Critério da decisão não informado', $el, 'criterion');
                }
                foreach ($out[$id] as $edge) {
                    if ($edge['name'] === '') {
                        $flow = $index[$edge['id']] ?? ['id' => $edge['id'], 'type' => $edge['type'], 'name' => ''];
                        $warnings[] = self::finding('gateway_exit_unlabeled', 'Saída da decisão sem rótulo', $flow, 'name', self::pointName($edge['source'], $index).' → '.self::pointName($edge['target'], $index));
                    }
                }
            }
        }
        foreach ($orphans as $o) {
            $warnings[] = self::finding('doc_orphan', 'Documentação sem elemento', ['id' => $o['elementId'], 'name' => $o['name'] ?? '', 'type' => $o['type'] ?? ''], null);
        }

        return ['blockers' => $blockers, 'warnings' => $warnings];
    }

    /** Filho de subprocesso fica sem ligação própria sem ser um defeito: só o nível de cima é conferido por ligação. */
    private static function isNested(array $el, array $index): bool
    {
        return $el['parent'] !== null && ($index[$el['parent']]['type'] ?? null) === 'adHocSubProcess';
    }

    /** Nome de uma ponta da ligação: o nome do elemento ou, sem nome, o rótulo do tipo. */
    private static function pointName(string $id, array $index): string
    {
        $el = $index[$id] ?? null;

        return ($el['name'] ?? '') !== '' ? $el['name'] : FlowDocLabels::type($el['type'] ?? null);
    }

    /**
     * `elementTypeLabel` serve ao elemento sem nome ("Elemento sem nome · Evento de fim"); `$name` substitui o nome quando
     * o achado aponta para uma ligação sem nome ("Origem → Destino").
     *
     * @param  array<string,mixed>|null  $el
     * @return array<string,mixed>
     */
    private static function finding(string $code, string $message, ?array $el, ?string $field, ?string $name = null): array
    {
        $type = (string) ($el['type'] ?? '');

        return ['code' => $code, 'message' => $message, 'elementId' => $el['id'] ?? null,
            'elementName' => $name ?? (($el['name'] ?? '') !== '' ? $el['name'] : null),
            'elementType' => $el['type'] ?? null, 'elementTypeLabel' => $type !== '' ? FlowDocLabels::type($type) : null, 'field' => $field];
    }
}
