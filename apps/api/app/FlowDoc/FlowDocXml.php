<?php

namespace App\FlowDoc;

use App\Support\ApiProblem;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * XML do documento de processo (N37): entrada não confiável. Aqui ficam a leitura segura, o índice dos elementos
 * documentáveis e a troca da descrição (`bpmn:documentation`) sem mexer no resto do desenho.
 * Não usa o `BpmnImporter`: documento aceita colaboração, vários pools, raias e todos os tipos do bpmn-js.
 */
final class FlowDocXml
{
    public const BPMN = 'http://www.omg.org/spec/BPMN/20100524/MODEL';

    public const MAX_BYTES = 2 * 1024 * 1024;

    /** Namespaces permitidos fora de `extensionElements`. */
    private const CORE_NAMESPACES = [self::BPMN, 'http://www.omg.org/spec/BPMN/20100524/DI', 'http://www.omg.org/spec/DD/20100524/DC', 'http://www.omg.org/spec/DD/20100524/DI'];

    /** Tipo BPMN → grupo de campos que a tela mostra. */
    public const KINDS = [
        'task' => 'activity', 'userTask' => 'activity', 'serviceTask' => 'activity', 'sendTask' => 'activity', 'receiveTask' => 'activity',
        'manualTask' => 'activity', 'businessRuleTask' => 'activity', 'scriptTask' => 'activity', 'callActivity' => 'activity',
        'subProcess' => 'activity', 'adHocSubProcess' => 'activity', 'transaction' => 'activity',
        'startEvent' => 'event', 'endEvent' => 'event', 'intermediateCatchEvent' => 'event', 'intermediateThrowEvent' => 'event', 'boundaryEvent' => 'event', 'implicitThrowEvent' => 'event',
        'exclusiveGateway' => 'gateway', 'parallelGateway' => 'gateway', 'inclusiveGateway' => 'gateway', 'complexGateway' => 'gateway', 'eventBasedGateway' => 'gateway',
        'sequenceFlow' => 'flow', 'messageFlow' => 'flow', 'association' => 'flow',
        'dataObject' => 'data', 'dataObjectReference' => 'data', 'dataStore' => 'data', 'dataStoreReference' => 'data', 'dataInput' => 'data', 'dataOutput' => 'data',
        'participant' => 'pool', 'lane' => 'lane', 'group' => 'group', 'textAnnotation' => 'annot',
    ];

    /** Mínimo válido: um processo vazio e um diagrama sem formas (o bpmn-js abre como tela em branco). */
    public static function blank(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<bpmn:definitions xmlns:bpmn="http://www.omg.org/spec/BPMN/20100524/MODEL" xmlns:bpmndi="http://www.omg.org/spec/BPMN/20100524/DI" xmlns:dc="http://www.omg.org/spec/DD/20100524/DC" id="Definitions_1" targetNamespace="http://bpmn.io/schema/bpmn">
  <bpmn:process id="Process_1" isExecutable="false" />
  <bpmndi:BPMNDiagram id="BPMNDiagram_1">
    <bpmndi:BPMNPlane id="BPMNPlane_1" bpmnElement="Process_1" />
  </bpmndi:BPMNDiagram>
</bpmn:definitions>
XML;
    }

    /**
     * Lê o XML recusando o que é inseguro ou malformado (422 `invalid_bpmn` com `findings`).
     */
    public static function load(string $xml): DOMDocument
    {
        $findings = [];
        if (strlen($xml) > self::MAX_BYTES) {
            self::fail([['code' => 'xml_too_large', 'message' => 'O diagrama passa de 2 MB e não pode ser salvo. Divida o processo em mais de um documento.']]);
        }
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            self::fail([['code' => 'xml_doctype', 'message' => 'O diagrama não pode ter DOCTYPE nem entidades.']]);
        }
        $previous = libxml_use_internal_errors(true);
        $doc = new DOMDocument;
        $ok = $doc->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $ok || $doc->documentElement === null) {
            self::fail([['code' => 'xml_malformed', 'message' => 'O diagrama não é um XML válido e não pôde ser lido. Recarregue a página e tente de novo.']]);
        }
        $root = $doc->documentElement;
        if ($root->localName !== 'definitions' || $root->namespaceURI !== self::BPMN) {
            self::fail([['code' => 'xml_not_bpmn', 'message' => 'O arquivo não é um diagrama BPMN 2.0.']]);
        }
        $xp = self::xpath($doc);
        if ($xp->query('//*[local-name()="executionListener" or local-name()="taskListener" or local-name()="eventListener" or local-name()="field"] | //b:script')->length > 0) {
            $findings[] = ['code' => 'xml_executable', 'message' => 'Listeners, scripts e campos injetados não são permitidos.'];
        }
        $seen = [];
        foreach ($xp->query('//*[@id]') ?: [] as $node) {
            /** @var DOMElement $node */
            $id = $node->getAttribute('id');
            if (isset($seen[$id])) {
                $findings[] = ['code' => 'xml_duplicate_id', 'message' => "O identificador \"$id\" aparece mais de uma vez no diagrama.", 'elementId' => $id];
            }
            $seen[$id] = true;
        }
        foreach ($xp->query('//*[not(ancestor::b:extensionElements)]') ?: [] as $node) {
            /** @var DOMElement $node */
            if ($node->namespaceURI !== null && ! in_array($node->namespaceURI, self::CORE_NAMESPACES, true) && ! self::insideExtension($node)) {
                $findings[] = ['code' => 'xml_namespace', 'message' => 'O diagrama usa um elemento que o BPMN 2.0 não define: '.$node->nodeName.'.'];
                break;
            }
        }
        if ($findings) {
            self::fail(array_slice($findings, 0, 20));
        }

        return $doc;
    }

    /** @param list<array<string,mixed>> $findings */
    private static function fail(array $findings): never
    {
        throw new ApiProblem(422, 'Diagrama recusado', $findings[0]['message'], 'invalid_bpmn', [], ['findings' => $findings]);
    }

    private static function insideExtension(DOMNode $node): bool
    {
        for ($p = $node->parentNode; $p instanceof DOMElement; $p = $p->parentNode) {
            if ($p->localName === 'extensionElements' && $p->namespaceURI === self::BPMN) {
                return true;
            }
        }

        return false;
    }

    public static function xpath(DOMDocument $doc): DOMXPath
    {
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('b', self::BPMN);

        return $xp;
    }

    /**
     * Elementos documentáveis do desenho, por id: tipo BPMN, grupo de campos, nome, raia e a descrição que o XML guarda.
     *
     * @return array<string,array{id:string,type:string,kind:string,name:string,lane:?string,laneName:?string,description:string,parent:?string}>
     */
    public static function elements(DOMDocument $doc): array
    {
        $xp = self::xpath($doc);
        $laneOf = [];
        $laneNames = [];
        foreach ($xp->query('//b:lane') ?: [] as $lane) {
            /** @var DOMElement $lane */
            $laneNames[$lane->getAttribute('id')] = $lane->getAttribute('name');
            foreach ($xp->query('b:flowNodeRef', $lane) ?: [] as $ref) {
                $laneOf[trim((string) $ref->textContent)] = $lane->getAttribute('id'); // a última (mais interna) vale
            }
        }
        $out = [];
        foreach ($xp->query('//*[@id]') ?: [] as $node) {
            /** @var DOMElement $node */
            if ($node->namespaceURI !== self::BPMN || ! isset(self::KINDS[$node->localName])) {
                continue;
            }
            $id = $node->getAttribute('id');
            $lane = $laneOf[$id] ?? null;
            $out[$id] = [
                'id' => $id, 'type' => $node->localName, 'kind' => self::KINDS[$node->localName],
                'name' => trim(preg_replace('/\s+/', ' ', $node->localName === 'textAnnotation' ? self::annotationText($node) : $node->getAttribute('name')) ?? ''),
                'lane' => $lane, 'laneName' => $lane !== null ? ($laneNames[$lane] ?? null) : null,
                'description' => $node->localName === 'textAnnotation' ? '' : self::documentationOf($node),
                'parent' => $node->parentNode instanceof DOMElement && $node->parentNode->getAttribute('id') !== '' ? $node->parentNode->getAttribute('id') : null,
            ];
        }

        return $out;
    }

    /**
     * Ligações do desenho (de sequência e de mensagem) com origem e destino.
     *
     * @return list<array{id:string,type:string,source:string,target:string,name:string}>
     */
    public static function edges(DOMDocument $doc): array
    {
        $out = [];
        foreach (self::xpath($doc)->query('//b:sequenceFlow | //b:messageFlow') ?: [] as $node) {
            /** @var DOMElement $node */
            $out[] = ['id' => $node->getAttribute('id'), 'type' => $node->localName, 'source' => $node->getAttribute('sourceRef'),
                'target' => $node->getAttribute('targetRef'), 'name' => trim($node->getAttribute('name'))];
        }

        return $out;
    }

    private static function annotationText(DOMElement $node): string
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'text' && $child->namespaceURI === self::BPMN) {
                return (string) $child->textContent;
            }
        }

        return '';
    }

    private static function documentationOf(DOMElement $node): string
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'documentation' && $child->namespaceURI === self::BPMN) {
                return trim((string) $child->textContent);
            }
        }

        return '';
    }

    /** O mesmo desenho sem as descrições espelhadas na documentação: é o que o histórico chama de "diagrama". */
    public static function strip(string $xml): string
    {
        $doc = self::load($xml);
        self::apply($doc, array_fill_keys(array_keys(self::elements($doc)), ''));

        return self::dump($doc, $xml);
    }

    /**
     * Grava a descrição de cada id (texto vazio apaga `bpmn:documentation`). Devolve o XML novo; o resto do desenho fica como está.
     *
     * @param  array<string,string>  $descriptions
     */
    public static function withDescriptions(string $xml, array $descriptions): string
    {
        $doc = self::load($xml);
        self::apply($doc, $descriptions);

        return self::dump($doc, $xml);
    }

    /**
     * @param  array<string,string>  $descriptions
     */
    private static function apply(DOMDocument $doc, array $descriptions): void
    {
        $xp = self::xpath($doc);
        $prefix = $doc->documentElement?->lookupPrefix(self::BPMN);
        foreach ($descriptions as $id => $text) {
            $node = $xp->query('//*[@id='.self::literal((string) $id).']')->item(0);
            if (! $node instanceof DOMElement || $node->namespaceURI !== self::BPMN || ! isset(self::KINDS[$node->localName]) || $node->localName === 'textAnnotation') {
                continue;
            }
            $existing = null;
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === 'documentation' && $child->namespaceURI === self::BPMN) {
                    $existing = $child;
                    break;
                }
            }
            $text = trim($text);
            if ($text === '') {
                if ($existing) {
                    $node->removeChild($existing);
                }

                continue;
            }
            if ($existing === null) {
                $existing = $doc->createElementNS(self::BPMN, ($prefix ? $prefix.':' : '').'documentation');
                $node->insertBefore($existing, $node->firstChild); // documentation vem primeiro entre os filhos
            }
            $existing->textContent = '';
            $existing->appendChild($doc->createTextNode($text));
        }
    }

    private static function literal(string $value): string
    {
        if (! str_contains($value, "'")) {
            return "'$value'";
        }

        return 'concat(\''.implode("', \"'\", '", explode("'", $value)).'\')';
    }

    private static function dump(DOMDocument $doc, string $original): string
    {
        $declared = str_starts_with(ltrim($original), '<?xml');
        $doc->formatOutput = false;
        $xml = $declared ? $doc->saveXML() : $doc->saveXML($doc->documentElement);

        return (string) $xml;
    }
}
