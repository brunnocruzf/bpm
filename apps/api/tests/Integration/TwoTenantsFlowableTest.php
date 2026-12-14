<?php

namespace Tests\Integration;

use App\Engine\FlowableRestClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Dois tenants no MESMO Flowable REST real (ADR-0037): mesma chave de fluxo e mesmo businessKey sem colisão, tarefa de um invisível ao outro,
 * deployment por nome por tenant. Executar com: FLOWABLE_IT_URL=http://127.0.0.1:8080/flowable-rest FLOWABLE_IT_USER=rest-admin FLOWABLE_IT_PASSWORD=test
 */
#[Group('flowable')]
class TwoTenantsFlowableTest extends TestCase
{
    use RefreshDatabase;

    private FlowableRestClient $a;

    private FlowableRestClient $b;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        if (! getenv('FLOWABLE_IT_URL')) {
            $this->markTestSkipped('Defina FLOWABLE_IT_URL para rodar contra um Flowable REST real.');
        }
        config([
            'bpm.engine.base_url' => rtrim((string) getenv('FLOWABLE_IT_URL'), '/'),
            'bpm.engine.username' => getenv('FLOWABLE_IT_USER') ?: 'rest-admin',
            'bpm.engine.password' => getenv('FLOWABLE_IT_PASSWORD') ?: 'test',
        ]);
        $client = app(FlowableRestClient::class);
        $this->a = $client->asTenant('00000000-0000-7000-8000-00000000000a');
        $this->b = $client->asTenant('00000000-0000-7000-8000-00000000000b');
        $this->key = 'mt_it_'.Str::lower(Str::random(6));
    }

    private function bpmn(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><definitions xmlns="http://www.omg.org/spec/BPMN/20100524/MODEL" targetNamespace="tmsa">'
            ."<process id=\"{$this->key}\" isExecutable=\"true\"><startEvent id=\"s\"/><sequenceFlow id=\"f1\" sourceRef=\"s\" targetRef=\"u\"/>"
            .'<userTask id="u" name="Analisar"/><sequenceFlow id="f2" sourceRef="u" targetRef="e"/><endEvent id="e"/></process></definitions>';
    }

    public function test_the_same_flow_key_and_business_key_in_two_tenants_never_collide(): void
    {
        $name = "{$this->key}:v1:abc123";
        $depA = $this->a->deploy($name, "{$this->key}.bpmn20.xml", $this->bpmn());
        $depB = $this->b->deploy($name, "{$this->key}.bpmn20.xml", $this->bpmn());

        $this->assertNotSame($depA['deploymentId'], $depB['deploymentId'], 'mesmo nome, deployments distintos por tenant');
        $this->assertSame($depA['deploymentId'], $this->a->findDeploymentByName($name)['deploymentId']);
        $this->assertSame($depB['deploymentId'], $this->b->findDeploymentByName($name)['deploymentId']);

        $instA = $this->a->startProcess($depA['definitionId'], '2026/0001', []);
        $instB = $this->b->startProcess($depB['definitionId'], '2026/0001', []);

        $this->assertSame($instA, $this->a->findProcessByBusinessKey('2026/0001')['id']);
        $this->assertSame($instB, $this->b->findProcessByBusinessKey('2026/0001')['id']);
        $this->assertNotSame($instA, $instB);
    }

    public function test_a_task_of_one_tenant_is_invisible_to_the_other(): void
    {
        $dep = $this->a->deploy("{$this->key}:v1:t", "{$this->key}.bpmn20.xml", $this->bpmn());
        $instance = $this->a->startProcess($dep['definitionId'], 'tarefa-1', []);
        $tasks = $this->a->activeTasks($instance);

        $this->assertCount(1, $tasks);
        $taskId = (string) $tasks[0]['id'];
        $this->assertSame($taskId, $this->a->getTask($taskId)['id']);
        $this->assertNull($this->b->getTask($taskId), 'o tenant B não enxerga a tarefa do tenant A');
        $this->assertSame([], $this->b->activeTasks($instance), 'o filtro por tenant esconde as tarefas');
    }

    public function test_acquiring_external_jobs_with_a_tenant_is_accepted_by_the_engine(): void
    {
        $this->assertSame([], $this->a->acquireJobs('topico-inexistente-'.$this->key, 1, 'PT1M', 'worker-teste'));
        $this->assertSame([], $this->a->externalJobs('topico-inexistente-'.$this->key));
    }
}
