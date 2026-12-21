<?php

namespace Tests\Feature;

use App\Flow\BpmnGenerator;
use App\Flow\BpmnImporter;
use App\Flow\FlowBlueprint as B;
use App\Flow\FlowGraph;
use App\FlowDoc\FlowDocXml;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion;
use App\Support\ApiProblem;
use Database\Seeders\Blueprints\Po159;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Auditoria técnica interna BPMN 2.0.2 (docs/compliance/BPMN_2.0.2_AUDIT_REPORT.md). Não é certificação OMG.
 *
 * - Testes `test_aud_*`: verificam o comportamento esperado pela especificação no subset do produto.
 * - Testes `test_gap_*`: CARACTERIZAM uma lacuna observada (passam enquanto a lacuna existir). Ao corrigir a
 *   lacuna (docs/compliance/BPMN_2.0.2_GAP_PLAN.md), inverta a asserção e mova o teste para `test_aud_*`.
 *
 * Execução: `php artisan test --filter=Bpmn202ConformanceTest` em apps/api (SQLite em memória, sem engine).
 */
class Bpmn202ConformanceTest extends TestCase
{
    use RefreshDatabase;

    /** Subset executável do produto (ADR-0009). */
    private const FLOW_NODES = ['startEvent', 'userTask', 'serviceTask', 'exclusiveGateway', 'parallelGateway', 'intermediateCatchEvent', 'endEvent'];

    private function po159(): ProcessDefinitionVersion
    {
        $this->seedIdentity();

        return B::create(Po159::spec(), $this->dev('designer'))->latestVersion();
    }

    private function generate(ProcessDefinitionVersion $version): string
    {
        return app(BpmnGenerator::class)->generate(FlowGraph::load($version->fresh()));
    }

    private function xpath(string $xml): DOMXPath
    {
        $doc = new DOMDocument;
        $this->assertTrue($doc->loadXML($xml, LIBXML_NONET), 'XML bem formado');
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('b', BpmnGenerator::NS_BPMN);
        $xp->registerNamespace('bpmndi', BpmnGenerator::NS_BPMNDI);
        $xp->registerNamespace('dc', BpmnGenerator::NS_DC);
        $xp->registerNamespace('di', BpmnGenerator::NS_DI);
        $xp->registerNamespace('tmsa', BpmnGenerator::NS_TMSA);
        $xp->registerNamespace('flowable', BpmnGenerator::NS_FLOWABLE);

        return $xp;
    }

    /** @return array<string,DOMElement> */
    private function flowNodes(DOMXPath $xp): array
    {
        $out = [];
        foreach ($xp->query('/b:definitions/b:process/*') as $el) {
            if ($el instanceof DOMElement && in_array($el->localName, self::FLOW_NODES, true)) {
                $out[$el->getAttribute('id')] = $el;
            }
        }

        return $out;
    }

    /** Assinatura semântica (sem DI): nós, raias, fluxos, condições, padrão e extensões Btech. */
    private function signature(string $xml): array
    {
        $xp = $this->xpath($xml);
        $nodes = [];
        foreach ($this->flowNodes($xp) as $id => $el) {
            $ext = $xp->query('b:extensionElements', $el)->item(0);
            $nodes[$id] = [
                $el->localName, $el->getAttribute('name'), $el->getAttribute('default'),
                $el->getAttributeNS(BpmnGenerator::NS_FLOWABLE, 'candidateGroups'), $el->getAttributeNS(BpmnGenerator::NS_FLOWABLE, 'formKey'),
                $el->getAttributeNS(BpmnGenerator::NS_FLOWABLE, 'dueDate'),
                $ext ? $ext->C14N() : null,
                $xp->query('b:timerEventDefinition', $el)->item(0)?->C14N(),
                $xp->query('b:terminateEventDefinition', $el)->length,
                $xp->query('b:multiInstanceLoopCharacteristics', $el)->item(0)?->C14N(),
            ];
        }
        ksort($nodes);
        $lanes = [];
        foreach ($xp->query('//b:lane') as $lane) {
            $refs = array_map(fn ($r) => trim($r->textContent), iterator_to_array($xp->query('b:flowNodeRef', $lane)));
            sort($refs);
            $lanes[$lane->getAttribute('name')] = $refs;
        }
        ksort($lanes);
        $flows = [];
        foreach ($xp->query('//b:sequenceFlow') as $f) {
            /** @var DOMElement $f */
            $flows[$f->getAttribute('id')] = [
                $f->getAttribute('sourceRef'), $f->getAttribute('targetRef'), $f->getAttribute('name'),
                trim((string) $xp->query('b:conditionExpression', $f)->item(0)?->textContent),
                trim((string) $xp->query('b:extensionElements/tmsa:condition', $f)->item(0)?->textContent),
            ];
        }
        ksort($flows);

        return compact('nodes', 'lanes', 'flows');
    }

    private function importFails(ProcessDefinitionVersion $version, string $xml): ApiProblem
    {
        try {
            app(BpmnImporter::class)->import($version->fresh(), $xml, $this->dev('designer'));
        } catch (ApiProblem $e) {
            return $e;
        }
        $this->fail('O importador deveria recusar o BPMN.');
    }

    // ---------------------------------------------------------------- AUD: estrutura e serialização (seção 8, 12, 15)

    public function test_aud01_generated_xml_is_well_formed_and_uses_the_bpmn_2_namespaces(): void
    {
        $xp = $this->xpath($this->generate($this->po159()));
        $root = $xp->document->documentElement;

        $this->assertSame('definitions', $root->localName);
        $this->assertSame('http://www.omg.org/spec/BPMN/20100524/MODEL', $root->namespaceURI);
        $this->assertNotSame('', $root->getAttribute('targetNamespace'), 'targetNamespace é obrigatório em Definitions');
        $this->assertSame(1, $xp->query('/b:definitions/b:process[@isExecutable="true"]')->length);
        $this->assertSame(1, $xp->query('/b:definitions/b:collaboration/b:participant')->length);
        $this->assertSame(1, $xp->query('/b:definitions/bpmndi:BPMNDiagram/bpmndi:BPMNPlane')->length);
        // PO 159 exercita os 7 tipos do subset
        $types = array_unique(array_map(fn ($el) => $el->localName, $this->flowNodes($xp)));
        sort($types);
        $expected = self::FLOW_NODES;
        sort($expected);
        $this->assertSame($expected, $types);
    }

    public function test_aud02_ids_are_unique_xml_ids_and_every_reference_resolves(): void
    {
        $xp = $this->xpath($this->generate($this->po159()));
        $ids = [];
        foreach ($xp->query('//*[@id]') as $el) {
            $id = $el->getAttribute('id');
            $this->assertMatchesRegularExpression('/^[A-Za-z_][A-Za-z0-9_.\-]*$/', $id, "xsd:ID (NCName): $id");
            $this->assertArrayNotHasKey($id, $ids, "id duplicado: $id");
            $ids[$id] = $el;
        }
        $nodes = $this->flowNodes($xp);
        foreach ($xp->query('//b:sequenceFlow') as $f) {
            $this->assertArrayHasKey($f->getAttribute('sourceRef'), $nodes, 'sourceRef aponta para FlowNode do mesmo processo');
            $this->assertArrayHasKey($f->getAttribute('targetRef'), $nodes, 'targetRef aponta para FlowNode do mesmo processo');
        }
        foreach ($xp->query('//b:exclusiveGateway[@default]') as $g) {
            $default = $ids[$g->getAttribute('default')] ?? null;
            $this->assertNotNull($default, 'default resolve');
            $this->assertSame($g->getAttribute('id'), $default->getAttribute('sourceRef'), 'default é um fluxo de saída do próprio gateway');
        }
        foreach ($xp->query('//b:flowNodeRef') as $ref) {
            $this->assertArrayHasKey(trim($ref->textContent), $nodes);
        }
        $this->assertArrayHasKey($xp->query('//b:participant')->item(0)->getAttribute('processRef'), $ids);
        foreach ($xp->query('//bpmndi:BPMNShape | //bpmndi:BPMNEdge | //bpmndi:BPMNPlane') as $di) {
            $this->assertArrayHasKey($di->getAttribute('bpmnElement'), $ids, 'bpmnElement do DI resolve');
        }
    }

    public function test_aud03_every_flow_node_and_sequence_flow_has_diagram_interchange(): void
    {
        $xp = $this->xpath($this->generate($this->po159()));
        foreach (array_keys($this->flowNodes($xp)) as $id) {
            $shapes = $xp->query("//bpmndi:BPMNShape[@bpmnElement='$id']");
            $this->assertSame(1, $shapes->length, "um BPMNShape para $id");
            $bounds = $xp->query('dc:Bounds', $shapes->item(0))->item(0);
            $this->assertGreaterThan(0, (float) $bounds->getAttribute('width'));
            $this->assertGreaterThan(0, (float) $bounds->getAttribute('height'));
        }
        foreach ($xp->query('//b:sequenceFlow') as $f) {
            $edges = $xp->query("//bpmndi:BPMNEdge[@bpmnElement='{$f->getAttribute('id')}']");
            $this->assertSame(1, $edges->length, 'um BPMNEdge por sequenceFlow');
            $this->assertGreaterThanOrEqual(2, $xp->query('di:waypoint', $edges->item(0))->length, 'BPMNEdge com 2+ waypoints');
        }
        foreach ($xp->query('//b:participant | //b:lane') as $el) {
            $this->assertSame(1, $xp->query("//bpmndi:BPMNShape[@bpmnElement='{$el->getAttribute('id')}'][@isHorizontal='true']")->length);
        }
    }

    public function test_aud04_sequence_flow_rules_for_events_and_gateways(): void
    {
        $xp = $this->xpath($this->generate($this->po159()));
        $this->assertSame(0, $xp->query('//b:sequenceFlow[@targetRef=//b:startEvent/@id]')->length, 'Início não recebe sequence flow');
        $this->assertSame(0, $xp->query('//b:sequenceFlow[@sourceRef=//b:endEvent/@id]')->length, 'Fim não emite sequence flow');
        foreach ($xp->query('//b:startEvent') as $s) {
            $this->assertGreaterThan(0, $xp->query("//b:sequenceFlow[@sourceRef='{$s->getAttribute('id')}']")->length);
        }
        foreach ($xp->query('//b:exclusiveGateway') as $g) {
            $id = $g->getAttribute('id');
            $out = $xp->query("//b:sequenceFlow[@sourceRef='$id']");
            if ($out->length < 2) {
                continue;
            }
            foreach ($out as $f) {
                $hasCondition = $xp->query('b:conditionExpression', $f)->length > 0;
                $isDefault = $g->getAttribute('default') === $f->getAttribute('id');
                $this->assertNotSame($hasCondition, $isDefault, "$id: fluxo padrão sem condição; demais com condição");
            }
        }
        foreach ($xp->query('//b:parallelGateway') as $g) {
            $this->assertSame(0, $xp->query("//b:sequenceFlow[@sourceRef='{$g->getAttribute('id')}']/b:conditionExpression")->length, 'saída de gateway paralelo sem condição');
        }
    }

    public function test_aud05_child_elements_follow_the_schema_sequence(): void
    {
        $xp = $this->xpath($this->generate($this->po159()));
        foreach ($xp->query('//b:*') as $el) {
            $children = array_values(array_filter(iterator_to_array($el->childNodes), fn ($c) => $c instanceof DOMElement && $c->namespaceURI === BpmnGenerator::NS_BPMN));
            $rank = fn (DOMElement $c) => match ($c->localName) {
                'documentation' => 0, 'extensionElements' => 1,
                'standardLoopCharacteristics', 'multiInstanceLoopCharacteristics' => 3, default => 2,
            };
            $ranks = array_map($rank, $children);
            $sorted = $ranks;
            sort($sorted);
            $this->assertSame($sorted, $ranks, "ordem dos filhos de {$el->localName} {$el->getAttribute('id')} (tBaseElement → corpo → loopCharacteristics)");
        }
    }

    // ---------------------------------------------------------------- AUD: import/export e round-trip

    public function test_aud06_generate_import_generate_round_trip_preserves_semantics(): void
    {
        $version = $this->po159();
        $before = $this->generate($version);
        app(BpmnImporter::class)->import($version->fresh(), $before, $this->dev('designer'));
        $after = $this->generate($version);

        // o texto do e-mail é caracterizado à parte (GAP-07)
        $mail = fn (string $xml) => (string) preg_replace('/<tmsa:(mailSubject|mailBody)>.*?<\/tmsa:\1>/s', '', $xml);
        $this->assertEquals($this->signature($mail($before)), $this->signature($mail($after)));
    }

    /** GAP-07: o round-trip não é idempotente no XML: modelo de e-mail vazio (padrão) volta materializado com o texto padrão. */
    public function test_gap07_round_trip_materializes_the_default_mail_template(): void
    {
        $version = $this->po159();
        $before = $this->generate($version);
        $this->assertStringContainsString('<tmsa:mailSubject></tmsa:mailSubject>', $before);

        app(BpmnImporter::class)->import($version->fresh(), $before, $this->dev('designer'));
        $after = $this->generate($version);

        $this->assertStringNotContainsString('<tmsa:mailSubject></tmsa:mailSubject>', $after);
        $this->assertNotSame($before, $after);
    }

    public function test_aud07_importer_rejects_unsupported_constructs_with_an_explanation(): void
    {
        $version = $this->po159();
        $xml = $this->generate($version);
        $inject = fn (string $fragment) => str_replace('</process>', $fragment.'</process>', $xml);
        $cases = [
            'boundaryEvent' => $inject('<boundaryEvent id="b1" attachedToRef="a01_abertura"><timerEventDefinition><timeDuration>P1D</timeDuration></timerEventDefinition></boundaryEvent>'),
            'subProcess' => $inject('<subProcess id="sp1" name="Sub"/>'),
            'callActivity' => $inject('<callActivity id="ca1" calledElement="outro"/>'),
            'inclusiveGateway' => $inject('<inclusiveGateway id="ig1"/>'),
            'eventBasedGateway' => $inject('<eventBasedGateway id="eg1"/>'),
            'intermediateThrowEvent' => $inject('<intermediateThrowEvent id="it1"/>'),
            'scriptTask' => $inject('<scriptTask id="st1" scriptFormat="groovy"><script>1</script></scriptTask>'),
            'messageStart' => (string) preg_replace('/<startEvent([^>]*)\/>/', '<startEvent$1><messageEventDefinition/></startEvent>', $xml, 1),
            'timeCycle' => str_replace('<timeDuration>P30D</timeDuration>', '<timeCycle>R3/P1D</timeCycle>', $xml),
            'freeCondition' => (string) preg_replace('/<tmsa:condition>.*?<\/tmsa:condition>/s', '', $xml, 1),
            'twoProcesses' => str_replace('</definitions>', '<process id="outro" isExecutable="false"/></definitions>', $xml),
            'doctype' => '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>',
        ];
        foreach ($cases as $case => $candidate) {
            $this->assertNotSame($xml, $candidate, "caso $case alterou o XML");
            $problem = $this->importFails($version, $candidate);
            $this->assertSame(422, $problem->status, $case);
            $this->assertNotEmpty($problem->errors, "$case: recusa com explicação");
        }
    }

    // ---------------------------------------------------------------- GAP: caracterização de lacunas

    /** GAP-01 (BPMN 2.0.2 §8.3.x Definitions/FormalExpression): linguagem de expressão não declarada; padrão normativo é XPath. */
    public function test_gap01_condition_expressions_use_juel_without_declaring_the_expression_language(): void
    {
        $xp = $this->xpath($this->generate($this->po159()));
        $this->assertFalse($xp->document->documentElement->hasAttribute('expressionLanguage'));
        $expressions = $xp->query('//b:conditionExpression | //b:timeDate | //b:loopCardinality | //b:completionCondition');
        $this->assertGreaterThan(0, $expressions->length);
        foreach ($expressions as $e) {
            $this->assertFalse($e->hasAttribute('language'), 'sem @language');
            $this->assertStringStartsWith('${', trim($e->textContent), 'conteúdo é JUEL (Flowable), não XPath');
        }
    }

    /** GAP-02: semântica de execução depende de extensões Flowable/Btech (não portável a outro engine). */
    public function test_gap02_execution_semantics_depend_on_vendor_extensions(): void
    {
        $xp = $this->xpath($this->generate($this->po159()));
        $this->assertSame(0, $xp->query('//b:potentialOwner | //b:performer | //b:humanPerformer')->length, 'atribuição não usa resourceRole BPMN');
        $this->assertGreaterThan(0, $xp->query('//b:userTask[@flowable:candidateGroups]')->length);
        $this->assertSame(0, $xp->query('//b:serviceTask[@operationRef] | //b:itemDefinition | //b:interface | //b:message')->length, 'sem Interface/Operation/ItemDefinition');
        $this->assertSame($xp->query('//b:serviceTask')->length, $xp->query('//b:serviceTask[@flowable:type="external-worker"]')->length);
        $this->assertSame(0, $xp->query('//b:ioSpecification | //b:dataObject | //b:property')->length, 'dados do processo vivem fora do modelo BPMN');
    }

    /** GAP-03: o importador descarta em silêncio construções BPMN válidas que não reconhece (sem erro nem aviso). */
    public function test_gap03_importer_silently_drops_standard_constructs(): void
    {
        $version = $this->po159();
        $xml = $this->generate($version);
        $candidate = (string) preg_replace('/(<userTask id="a01_abertura".*?)(<\/userTask>)/s', '$1<standardLoopCharacteristics/>$2', $xml, 1);
        $candidate = str_replace('<collaboration ', '<message id="Msg_1" name="Aviso"/><collaboration ', $candidate);
        $candidate = (string) preg_replace('/(<participant [^>]*\/>)/', '$1<participant id="P_ext" name="Externo"/><messageFlow id="MF_1" sourceRef="P_ext" targetRef="a01_abertura"/>', $candidate, 1);
        $this->assertStringContainsString('standardLoopCharacteristics', $candidate);

        app(BpmnImporter::class)->import($version->fresh(), $candidate, $this->dev('designer')); // aceito, sem aviso
        $after = $this->generate($version);

        $this->assertStringNotContainsString('standardLoopCharacteristics', $after);
        $this->assertStringNotContainsString('Msg_1', $after);
        $this->assertStringNotContainsString('MF_1', $after);
        $this->assertStringNotContainsString('P_ext', $after);
    }

    /** GAP-04: "Aplicar edições ao rascunho" substitui o config da etapa pelo que o XML carrega; o que não é serializado se perde. */
    public function test_gap04_round_trip_loses_stage_configuration_not_serialized_in_bpmn(): void
    {
        $version = $this->po159();
        $stage = ProcessStageVersion::where('definition_version_id', $version->id)->where('stage_key', 'a05_analise_previa')->sole();
        $stage->update(['config' => ['slaValue' => 4, 'slaUnit' => 'hours', 'allowReturn' => true]]);
        $before = $this->generate($version);
        $this->assertStringContainsString('flowable:dueDate="PT4H"', $before);

        app(BpmnImporter::class)->import($version->fresh(), $before, $this->dev('designer'));
        $after = $this->generate($version);

        $this->assertStringNotContainsString('PT4H', $after, 'prazo em horas perdido no round-trip');
        $config = $stage->fresh()->config ?? [];
        $this->assertArrayNotHasKey('slaUnit', $config);
        $this->assertArrayNotHasKey('allowReturn', $config);
    }

    /** GAP-05 (decisão ADR-0009): o layout importado (DI) não é preservado; o gerador recalcula as posições. */
    public function test_gap05_imported_diagram_interchange_is_regenerated(): void
    {
        $version = $this->po159();
        $xml = $this->generate($version);
        $moved = (string) preg_replace('/(<bpmndi:BPMNShape id="a01_abertura_di"[^>]*>\s*<dc:Bounds )x="[0-9.\-]+"/', '$1x="7777"', $xml, 1);
        $this->assertStringContainsString('x="7777"', $moved);

        app(BpmnImporter::class)->import($version->fresh(), $moved, $this->dev('designer'));

        $this->assertStringNotContainsString('x="7777"', $this->generate($version));
    }

    // ---------------------------------------------------------------- Documentação (ADR-0035): modelador descritivo

    private const DOC = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<bpmn:definitions xmlns:bpmn="http://www.omg.org/spec/BPMN/20100524/MODEL" xmlns:bpmndi="http://www.omg.org/spec/BPMN/20100524/DI" xmlns:dc="http://www.omg.org/spec/DD/20100524/DC" xmlns:di="http://www.omg.org/spec/DD/20100524/DI" xmlns:x="urn:vendor:x" id="D1" targetNamespace="urn:t"><bpmn:collaboration id="C1"><bpmn:participant id="P1" name="Cliente" processRef="Pr1"/><bpmn:participant id="P2" name="Fornecedor"/><bpmn:messageFlow id="M1" sourceRef="T1" targetRef="P2"/></bpmn:collaboration><bpmn:process id="Pr1" isExecutable="false"><bpmn:extensionElements><x:meta k="v"/></bpmn:extensionElements><bpmn:startEvent id="S1"/><bpmn:sendTask id="T1" name="Enviar"/><bpmn:endEvent id="E1"><bpmn:messageEventDefinition/></bpmn:endEvent><bpmn:sequenceFlow id="F1" sourceRef="S1" targetRef="T1"/><bpmn:sequenceFlow id="F2" sourceRef="T1" targetRef="E1"/></bpmn:process><bpmndi:BPMNDiagram id="BD1"><bpmndi:BPMNPlane id="BP1" bpmnElement="C1"><bpmndi:BPMNShape id="P1_di" bpmnElement="P1" isHorizontal="true"><dc:Bounds x="10" y="10" width="600" height="200"/></bpmndi:BPMNShape><bpmndi:BPMNShape id="T1_di" bpmnElement="T1"><dc:Bounds x="123" y="45" width="100" height="80"/></bpmndi:BPMNShape><bpmndi:BPMNEdge id="F1_di" bpmnElement="F1"><di:waypoint x="1" y="2"/><di:waypoint x="3" y="4"/></bpmndi:BPMNEdge></bpmndi:BPMNPlane></bpmndi:BPMNDiagram></bpmn:definitions>
XML;

    public function test_aud08_documentation_xml_round_trip_preserves_collaboration_extensions_and_layout(): void
    {
        $original = new DOMDocument;
        $original->loadXML(self::DOC);
        $saved = new DOMDocument;
        $saved->loadXML(FlowDocXml::withDescriptions(self::DOC, []));

        $this->assertSame($original->C14N(), $saved->C14N(), 'sem alteração semântica, de extensão ou de DI');

        $described = FlowDocXml::withDescriptions(self::DOC, ['T1' => 'Envia o pedido']);
        $xp = FlowDocXml::xpath(FlowDocXml::load($described));
        $first = $xp->query('//b:sendTask[@id="T1"]/*[1]')->item(0);
        $this->assertSame('documentation', $first->localName, 'documentation entra como primeiro filho (tBaseElement)');
        $this->assertStringContainsString('<dc:Bounds x="123" y="45" width="100" height="80"/>', $described);
    }

    public function test_aud09_documentation_xml_refuses_dtd_entities_scripts_and_duplicate_ids(): void
    {
        foreach ([
            '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>',
            str_replace('<bpmn:sendTask id="T1" name="Enviar"/>', '<bpmn:scriptTask id="T1"><bpmn:script>1</bpmn:script></bpmn:scriptTask>', self::DOC),
            str_replace('<bpmn:endEvent id="E1">', '<bpmn:endEvent id="T1">', self::DOC),
        ] as $xml) {
            try {
                FlowDocXml::load($xml);
                $this->fail('deveria recusar');
            } catch (ApiProblem $e) {
                $this->assertSame(422, $e->status);
            }
        }
    }

    /** GAP-06: o XML de documentação não é validado contra o schema nem quanto a referências e regras de conexão. */
    public function test_gap06_documentation_xml_accepts_schema_and_reference_violations(): void
    {
        $unknown = str_replace('<bpmn:startEvent id="S1"/>', '<bpmn:startEvent id="S1"/><bpmn:fooTask id="X1"/>', self::DOC);
        $dangling = str_replace('targetRef="E1"', 'targetRef="NAO_EXISTE"', self::DOC);
        $intoStart = str_replace('sourceRef="T1" targetRef="E1"', 'sourceRef="T1" targetRef="S1"', self::DOC);

        foreach (['elemento inexistente no metamodelo' => $unknown, 'referência pendente' => $dangling, 'fluxo chegando ao Início' => $intoStart] as $case => $xml) {
            $this->assertInstanceOf(DOMDocument::class, FlowDocXml::load($xml), $case);
        }
    }
}
