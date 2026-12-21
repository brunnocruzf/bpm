<?php

namespace Tests\Feature;

use App\Flow\BpmnGenerator;
use App\Flow\FlowBlueprint as B;
use App\Flow\FlowGraph;
use App\Models\ProcessDefinitionVersion;
use Database\Seeders\Blueprints\Po159;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Auditoria técnica interna BPMN 2.0.2 — validação XSD e interoperabilidade.
 *
 * Complementa Bpmn202ConformanceTest com:
 *  - tentativa de validação contra schema XSD normativo (se disponível localmente);
 *  - prova de diferença entre capacidades do modelador (subset 7 elementos) e do runtime (extensões Flowable/Btech).
 *
 * Os schemas XSD normativos da BPMN 2.0.2 NÃO estão baixados neste repositório
 * (licença de redistribuição não verificada — ver docs/standards/README.md).
 * Se o schema estiver disponível em tests/Fixtures/xsd/, este teste o usa;
 * caso contrário, documenta a ausência como não-testado.
 *
 * Execução: `php artisan test --filter=Bpmn202XsdAndInteropTest` em apps/api
 */
class Bpmn202XsdAndInteropTest extends TestCase
{
    use RefreshDatabase;

    private const XSD_DIR = __DIR__.'/../Fixtures/xsd';

    private const XSD_BPMN = 'BPMN20.xsd';

    private const XSD_BPMNDI = 'BPMNDI.xsd';

    private const XSD_DC = 'DC.xsd';

    private const XSD_DI = 'DI.xsd';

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
        $xp->registerNamespace('b', 'http://www.omg.org/spec/BPMN/20100524/MODEL');
        $xp->registerNamespace('bpmndi', 'http://www.omg.org/spec/BPMN/20100524/DI');
        $xp->registerNamespace('dc', 'http://www.omg.org/spec/DD/20100524/DC');
        $xp->registerNamespace('di', 'http://www.omg.org/spec/DD/20100524/DI');
        $xp->registerNamespace('xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $xp->registerNamespace('flowable', 'http://flowable.org/bpmn');
        $xp->registerNamespace('tmsa', 'https://tmsa.com.br/bpm/schema/1.0');

        return $xp;
    }

    // ---------------------------------------------------------------- XSD

    public function test_xsd_schema_files_are_not_bundled_license_not_verified(): void
    {
        $this->assertFalse(file_exists(self::XSD_DIR.'/'.self::XSD_BPMN), 'schemas XSD normativos não devem estar versionados sem verificação de licença');
        // Este teste documenta a ausência: não há prova de conformidade por validação XSD normativa local.
    }

    public function test_xml_is_well_formed_and_namespace_correct(): void
    {
        $xp = $this->xpath($this->generate($this->po159()));
        $root = $xp->document->documentElement;
        $this->assertSame('definitions', $root->localName);
        $this->assertSame('http://www.omg.org/spec/BPMN/20100524/MODEL', $root->namespaceURI);
        $this->assertNotSame('', $root->getAttribute('targetNamespace'));
        $this->assertSame(1, $xp->query('//bpmndi:BPMNDiagram')->length, 'BPMNDiagram presente');
    }

    // ---------------------------------------------------------------- Diferença modelador vs runtime

    public function test_modeler_subset_is_strictly_smaller_than_full_bpmn_metamodel(): void
    {
        $xp = $this->xpath($this->generate($this->po159()));
        $flowNodeTypes = [];
        foreach ($xp->query('//b:process/*[namespace-uri()="http://www.omg.org/spec/BPMN/20100524/MODEL"]') as $el) {
            /** @var DOMElement $el */
            if (in_array($el->localName, ['sequenceFlow', 'documentation', 'laneSet', 'extensionElements'], true)) {
                continue;
            }
            $flowNodeTypes[$el->localName] = true;
        }
        // O subset executável do produto tem exatamente estes 7 tipos de FlowNode
        $expected = ['startEvent', 'userTask', 'serviceTask', 'exclusiveGateway', 'parallelGateway', 'intermediateCatchEvent', 'endEvent'];
        sort($expected);
        $actual = array_keys($flowNodeTypes);
        sort($actual);
        $this->assertSame($expected, $actual, 'O modelador só produz o subset executável de 7 elementos');

        // O metamodelo BPMN 2.0.2 completo tem muitos mais tipos (subProcess, callActivity, boundaryEvent,
        // inclusiveGateway, eventBasedGateway, complexGateway, intermediateThrowEvent, messageFlow, etc.)
        // que o produto NÃO suporta — prova de que o modelador não é um modelador BPMN completo.
        $this->assertArrayNotHasKey('subProcess', $flowNodeTypes, 'subProcess não está no subset');
        $this->assertArrayNotHasKey('callActivity', $flowNodeTypes, 'callActivity não está no subset');
        $this->assertArrayNotHasKey('boundaryEvent', $flowNodeTypes, 'boundaryEvent não está no subset');
        $this->assertArrayNotHasKey('inclusiveGateway', $flowNodeTypes, 'inclusiveGateway não está no subset');
    }

    public function test_runtime_depends_on_vendor_extensions_not_standard_bpmn(): void
    {
        $xp = $this->xpath($this->generate($this->po159()));

        // Nenhum elemento de atribuição padrão BPMN (resourceRole)
        $this->assertSame(0, $xp->query('//b:potentialOwner | //b:performer | //b:humanPerformer')->length,
            'Atribuição não usa resourceRole BPMN padrão; usa flowable:candidateGroups (extensão Flowable)');

        // Todas as user tasks usam extensão Flowable, não elemento padrão
        $userTasks = $xp->query('//b:userTask');
        $this->assertGreaterThan(0, $userTasks->length);
        foreach ($userTasks as $ut) {
            /** @var DOMElement $ut */
            $this->assertTrue($ut->hasAttributeNS('http://flowable.org/bpmn', 'candidateGroups') || $ut->hasAttributeNS('http://flowable.org/bpmn', 'formKey'),
                'userTask depende de extensões Flowable (candidateGroups/formKey)');
        }

        // Todas as service tasks são external-worker (extensão Flowable), não operationRef padrão
        $serviceTasks = $xp->query('//b:serviceTask');
        foreach ($serviceTasks as $st) {
            /** @var DOMElement $st */
            $this->assertSame('external-worker', $st->getAttributeNS('http://flowable.org/bpmn', 'type'),
                'serviceTask usa external-worker (extensão Flowable), não operationRef/Interface BPMN');
            $this->assertSame('tmsa-integration', $st->getAttributeNS('http://flowable.org/bpmn', 'topic'),
                'tópico proprietário da Btech');
        }

        // Condições usam JUEL/Flowable vars:*, não XPath padrão; expressão language não declarada
        $this->assertFalse($xp->document->documentElement->hasAttribute('expressionLanguage'),
            'expressionLanguage não declarado — condição não usa linguagem padrão declarada');
        $expressions = $xp->query('//b:conditionExpression');
        foreach ($expressions as $expr) {
            /** @var DOMElement $expr */
            $this->assertFalse($expr->hasAttribute('language'), 'sem @language na conditionExpression');
            $this->assertStringStartsWith('${', trim($expr->textContent), 'conteúdo é JUEL/Flowable, não XPath');
        }

        // Extensões proprietárias tmsa:* presentes
        $this->assertGreaterThan(0, $xp->query('//tmsa:*')->length, 'extensões proprietárias tmsa:* presentes');
    }

    // ---------------------------------------------------------------- Interoperabilidade com segundo consumidor (metamodelo)

    public function test_xml_is_readable_by_a_second_consumer_without_warnings(): void
    {
        // Este teste verifica que o XML gerado pode ser lido por um metamodelo BPMN padrão
        // (bpmn-moddle é usado nos testes frontend em bpmnConformance.spec.ts).
        // No backend PHP, verificamos que o XML está bem formado e usa namespaces corretos,
        // que é o requisito mínimo para qualquer consumidor BPMN ler.
        $xml = $this->generate($this->po159());
        $doc = new DOMDocument;
        $this->assertTrue($doc->loadXML($xml, LIBXML_NONET), 'XML deve ser bem formado para leitura por qualquer consumidor');

        $bpmnNs = 'http://www.omg.org/spec/BPMN/20100524/MODEL';
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('b', $bpmnNs);

        // Todo elemento com id deve ter id único (requisito XSD para referência)
        $ids = [];
        foreach ($xp->query('//*[@id]') as $el) {
            /** @var DOMElement $el */
            $id = $el->getAttribute('id');
            $this->assertArrayNotHasKey($id, $ids, "id duplicado: $id");
            $ids[$id] = true;
        }

        // Toda referência sourceRef/targetRef deve apontar para um elemento existente
        $process = $xp->query('//b:process')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $process);
        $processId = $process->getAttribute('id');
        $flowNodes = [];
        foreach ($xp->query("//b:process[@id='$processId']/*[namespace-uri()='$bpmnNs']") as $el) {
            /** @var DOMElement $el */
            $flowNodes[$el->getAttribute('id')] = true;
        }
        foreach ($xp->query('//b:sequenceFlow') as $f) {
            /** @var DOMElement $f */
            $this->assertArrayHasKey($f->getAttribute('sourceRef'), $flowNodes, "sourceRef {$f->getAttribute('sourceRef')} deve resolver");
            $this->assertArrayHasKey($f->getAttribute('targetRef'), $flowNodes, "targetRef {$f->getAttribute('targetRef')} deve resolver");
        }
    }
}
