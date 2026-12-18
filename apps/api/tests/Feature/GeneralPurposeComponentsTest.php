<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint;
use App\Forms\FormioSchemaSanitizer;
use App\Forms\SubmissionContext;
use App\Forms\SubmissionProcessor;
use App\Integrations\IntegrationUnavailable;
use App\Integrations\LookupRunner;
use App\Models\BpmGroup;
use App\Models\IntegrationBinding;
use App\Models\IntegrationConnection;
use App\Models\IntegrationEndpoint;
use App\Models\ProcessCatalog;
use App\Models\ProcessStageVersion;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\SensitiveData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** M06: componentes de uso geral (CPF, CNPJ, telefone, número, CEP, pessoa ou grupo, ciência e totais). */
class GeneralPurposeComponentsTest extends TestCase
{
    use RefreshDatabase;

    /** @param list<array<string,mixed>> $components @param array<string,mixed> $input @param array<string,mixed> $context */
    private function process(array $components, array $input, array $context = [], ?User $user = null)
    {
        $user ??= User::factory()->create(['name' => 'Gabriel']);

        return app(SubmissionProcessor::class)->process(['components' => $components], $input, new SubmissionContext($user, null, $context));
    }

    /** @return array<string,list<string>> */
    private function errorsOf(array $components, array $input): array
    {
        try {
            $this->process($components, $input);
        } catch (ApiProblem $e) {
            return $e->errors;
        }
        $this->fail('Era esperado erro de validação.');
    }

    private function field(string $type, string $key, array $extra = []): array
    {
        return ['type' => $type, 'key' => $key, 'label' => ucfirst($key), 'input' => true] + $extra;
    }

    public function test_cpf_cnpj_and_phone_are_validated_and_stored_with_mask(): void
    {
        $form = [$this->field('cpf', 'cpf'), $this->field('cnpj', 'cnpj'), $this->field('phoneNumber', 'fone')];

        $ok = $this->process($form, ['cpf' => '52998224725', 'cnpj' => '11222333000181', 'fone' => '11999998888']);
        $this->assertSame(['cpf' => '529.982.247-25', 'cnpj' => '11.222.333/0001-81', 'fone' => '(11) 99999-8888'], $ok->data);

        $errors = $this->errorsOf($form, ['cpf' => '529.982.247-24', 'cnpj' => '11.222.333/0001-80', 'fone' => '99999-8888']);
        $this->assertSame(['O CPF informado não é válido. Confira os números.'], $errors['cpf']);
        $this->assertSame(['O CNPJ informado não é válido. Confira os números.'], $errors['cnpj']);
        $this->assertSame(['Informe o telefone com DDD, por exemplo (11) 99999-9999.'], $errors['fone']);
    }

    public function test_empty_required_and_optional_documents(): void
    {
        $required = [$this->field('cpf', 'cpf', ['validate' => ['required' => true]])];
        $this->assertSame(['Preencha "Cpf".'], $this->errorsOf($required, [])['cpf']);

        $optional = $this->process([$this->field('cpf', 'cpf'), $this->field('cep', 'cep')], ['cpf' => '', 'cep' => null]);
        $this->assertSame(['cpf' => null, 'cep' => null], $optional->data);
    }

    public function test_number_and_currency_accept_pt_br_text_and_enforce_decimals_min_and_max(): void
    {
        $form = [
            $this->field('currency', 'valor', ['decimalLimit' => 2, 'validate' => ['min' => '10', 'max' => '5000']]),
            $this->field('number', 'qtd', ['decimalLimit' => 0, 'validate' => ['min' => 1]]),
        ];

        $ok = $this->process($form, ['valor' => '1.234,56', 'qtd' => '3']);
        $this->assertSame(['valor' => 1234.56, 'qtd' => 3], $ok->data);

        $errors = $this->errorsOf($form, ['valor' => '10,123', 'qtd' => '2,5']);
        $this->assertSame(['"Valor" aceita no máximo 2 casas decimais.'], $errors['valor']);
        $this->assertSame(['"Qtd" aceita só números inteiros.'], $errors['qtd']);

        $this->assertSame(['"Valor" deve ser no mínimo R$ 10,00.'], $this->errorsOf($form, ['valor' => '9,99', 'qtd' => 1])['valor']);
        $this->assertSame(['"Valor" deve ser no máximo R$ 5.000,00.'], $this->errorsOf($form, ['valor' => '5000,01', 'qtd' => 1])['valor']);
        $this->assertSame(['"Qtd" deve ser no mínimo 1.'], $this->errorsOf($form, ['valor' => 10, 'qtd' => 0])['qtd']);
        $this->assertSame(['"Valor" deve ser numérico.'], $this->errorsOf($form, ['valor' => 'abc', 'qtd' => 1])['valor']);
    }

    public function test_cep_is_filled_by_the_server_and_never_blocks_the_submission(): void
    {
        $runner = $this->createStub(LookupRunner::class);
        $runner->method('run')->willReturnOnConsecutiveCalls(['street' => 'Avenida Paulista', 'district' => ''], null, $this->throwException(new IntegrationUnavailable('fora', 'error')));
        $this->app->instance(LookupRunner::class, $runner);
        $form = [
            $this->field('cep', 'cep', ['lookupSource' => 'api:Cep', 'fillMap' => [['from' => 'street', 'to' => 'rua'], ['from' => 'district', 'to' => 'bairro']]]),
            $this->field('textfield', 'rua'),
            $this->field('textfield', 'bairro'),
        ];

        $found = $this->process($form, ['cep' => '01310-100', 'rua' => 'Digitada', 'bairro' => 'Bela Vista']);
        $this->assertSame(['cep' => '01310-100', 'rua' => 'Avenida Paulista', 'bairro' => 'Bela Vista'], $found->data, 'o servidor sobrescreve só o que a consulta trouxe');
        $this->assertSame('ok', $found->metadata['cep']['cep']['status']);

        $missing = $this->process($form, ['cep' => '01310100', 'rua' => 'Digitada', 'bairro' => 'Centro']);
        $this->assertSame('Digitada', $missing->data['rua']);
        $this->assertSame('not_found', $missing->metadata['cep']['cep']['status']);

        $down = $this->process($form, ['cep' => '01310100', 'rua' => 'Digitada', 'bairro' => 'Centro']);
        $this->assertSame('unavailable', $down->metadata['cep']['cep']['status']);

        $this->assertArrayHasKey('cep', $this->errorsOf($form, ['cep' => '123']));
    }

    public function test_cep_accepts_custom_mapping_source_alongside_legacy_api_source(): void
    {
        $conn = IntegrationConnection::create([
            'key' => 'viacep', 'name' => 'ViaCEP', 'system' => 'ViaCEP', 'base_url' => 'https://viacep.test',
            'environment' => 'homologacao', 'enabled' => true, 'auth_type' => 'none',
        ]);
        $endpoint = IntegrationEndpoint::create([
            'connection_id' => $conn->id, 'key' => 'cep', 'name' => 'Consulta CEP', 'method' => 'GET',
            'path' => '/ws/{cep}/json', 'enabled' => true, 'source' => 'manual',
            'params' => [['name' => 'cep', 'in' => 'path', 'type' => 'string', 'required' => true, 'mode' => 'input']],
            'response_fields' => [['path' => 'logradouro', 'label' => 'Logradouro', 'type' => 'string', 'sensitive' => false]],
        ]);
        IntegrationBinding::create([
            'operation' => 'map:consultaCep', 'endpoint_id' => $endpoint->id, 'enabled' => true,
            'custom' => true, 'kind' => 'lookup', 'label' => 'Consulta CEP',
            'input_map' => ['cep' => 'input:value'], 'output_map' => ['logradouro' => 'logradouro'],
            'outputs' => [['key' => 'logradouro', 'label' => 'Logradouro']],
        ]);

        $sanitizer = app(FormioSchemaSanitizer::class);
        $form = [
            $this->field('cep', 'cep', ['lookupSource' => 'map:consultaCep', 'fillMap' => [['from' => 'logradouro', 'to' => 'rua']]]),
            $this->field('textfield', 'rua'),
        ];
        $sanitized = $sanitizer->sanitize(['components' => $form])['components'];
        $this->assertSame('map:consultaCep', $sanitized[0]['lookupSource']);

        $runner = $this->createMock(LookupRunner::class);
        $runner->expects($this->once())->method('run')->with('map:consultaCep', '01310100')->willReturn(['logradouro' => 'Avenida Paulista']);
        $this->app->instance(LookupRunner::class, $runner);

        $found = $this->process($sanitized, ['cep' => '01310-100', 'rua' => '']);
        $this->assertSame('Avenida Paulista', $found->data['rua']);
        $this->assertSame('ok', $found->metadata['cep']['cep']['status']);
    }

    public function test_person_accepts_active_users_and_existing_groups_only(): void
    {
        $this->seedIdentity();
        $active = $this->dev('cq');
        $inactive = User::factory()->create(['is_active' => false]);
        $group = (string) BpmGroup::first()->key;
        $form = [$this->field('person', 'responsavel', ['allowGroups' => true])];

        $this->assertSame($active->id, $this->process($form, ['responsavel' => strtoupper($active->id)])->data['responsavel']);
        $this->assertSame($group, $this->process($form, ['responsavel' => $group])->data['responsavel']);
        $this->assertSame('Escolha uma pessoa ou grupo ativo em "Responsavel".', $this->errorsOf($form, ['responsavel' => $inactive->id])['responsavel'][0]);
        $this->assertArrayHasKey('responsavel', $this->errorsOf($form, ['responsavel' => 'GRUPO_QUE_NAO_EXISTE']));

        $usersOnly = [$this->field('person', 'responsavel', ['allowGroups' => false])];
        $this->assertSame('Escolha uma pessoa ativa em "Responsavel".', $this->errorsOf($usersOnly, ['responsavel' => $group])['responsavel'][0]);

        $limited = [$this->field('person', 'responsavel', ['limitGroup' => $group])];
        $outsider = User::factory()->create(['groups' => []]);
        $this->assertSame("A pessoa escolhida em \"Responsavel\" não faz parte do grupo {$group}.", $this->errorsOf($limited, ['responsavel' => $outsider->id])['responsavel'][0]);
    }

    public function test_consent_is_stamped_by_the_server_and_kept_when_the_stage_comes_back(): void
    {
        $form = [$this->field('consent', 'ciencia', ['validate' => ['required' => true]])];
        $user = User::factory()->create(['name' => 'Gabriel']);

        $given = $this->process($form, ['ciencia' => ['accepted' => true, 'userName' => 'Forjado', 'at' => '2020-01-01T00:00:00Z']], [], $user)->data['ciencia'];
        $this->assertTrue($given['accepted']);
        $this->assertSame($user->id, $given['userId']);
        $this->assertSame('Gabriel', $given['userName']);
        $this->assertNotSame('2020-01-01T00:00:00Z', $given['at']);

        $other = User::factory()->create(['name' => 'Outra pessoa']);
        $kept = $this->process($form, ['ciencia' => true], ['ciencia' => $given], $other)->data['ciencia'];
        $this->assertSame($given, $kept, 'a ciência original (autor e hora) permanece');

        $this->assertSame(['Marque "Ciencia".'], $this->errorsOf($form, ['ciencia' => false])['ciencia']);
    }

    public function test_grid_totals_are_summed_by_the_server(): void
    {
        $form = [$this->field('datagrid', 'itens', ['totals' => [['column' => 'valor', 'label' => 'Total']], 'components' => [
            $this->field('textfield', 'nome'), $this->field('currency', 'valor'),
        ]])];

        $out = $this->process($form, ['itens' => [['nome' => 'a', 'valor' => '10,10'], ['nome' => 'b', 'valor' => '0,20'], ['nome' => 'c', 'valor' => null]]]);

        $this->assertSame(10.3, $out->metadata['totals']['itens']['valor']);
    }

    public function test_sanitizer_applies_defaults_and_refuses_invalid_configuration(): void
    {
        $this->seedIdentity();
        $sanitizer = app(FormioSchemaSanitizer::class);
        $clean = $sanitizer->sanitize(['components' => [
            $this->field('cpf', 'cpf'),
            $this->field('cnpj', 'cnpj'),
            $this->field('person', 'quem', ['limitGroup' => 'CQ', 'allowGroups' => true]),
            $this->field('currency', 'valor', ['decimalLimit' => '2', 'properties' => ['tmsaDisplay' => 'currency']]),
            $this->field('datagrid', 'itens', ['totals' => [['column' => 'valor'], ['column' => 'valor']], 'components' => [$this->field('currency', 'valor')]]),
        ]])['components'];

        $this->assertSame('true', $clean[0]['properties']['tmsaSensitive']);
        $this->assertTrue(SensitiveData::isSensitive($clean[0]));
        $this->assertFalse(SensitiveData::isSensitive($clean[1]));
        $this->assertFalse(SensitiveData::isSensitive($this->field('cpf', 'cpf', ['properties' => ['tmsaSensitive' => 'false']])));
        $this->assertFalse($clean[2]['allowGroups']);
        $this->assertSame(2, $clean[3]['decimalLimit']);
        $this->assertSame([['column' => 'valor', 'label' => '']], $clean[4]['totals']);

        foreach ([
            [$this->field('person', 'quem', ['limitGroup' => 'NAO_EXISTE']), 'quem'],
            [$this->field('cep', 'cep', ['lookupSource' => 'tpr']), 'cep'],
            [$this->field('number', 'n', ['properties' => ['tmsaDisplay' => 'binario']]), 'n'],
            [$this->field('datagrid', 'g', ['totals' => [['column' => 'nome']], 'components' => [$this->field('textfield', 'nome')]]), 'g'],
            [$this->field('datagrid', 'g', ['components' => [$this->field('consent', 'ciencia')]]), 'g'],
        ] as [$component, $key]) {
            try {
                $sanitizer->sanitize(['components' => [$component]]);
                $this->fail("Era esperado erro em $key.");
            } catch (ApiProblem $e) {
                $this->assertArrayHasKey($key, $e->errors);
            }
        }
    }

    public function test_cpf_marked_searchable_is_refused_while_sensitive(): void
    {
        try {
            app(FormioSchemaSanitizer::class)->sanitize(['components' => [$this->field('cpf', 'cpf', ['properties' => ['tmsaSearchable' => 'true']])]]);
            $this->fail('CPF sensível não pode ser pesquisável.');
        } catch (ApiProblem $e) {
            $this->assertContains('O campo "Cpf" é sensível e não pode ser pesquisável.', $e->errors['cpf']);
        }
    }

    public function test_people_options_follow_the_field_configuration(): void
    {
        $this->seedIdentity();
        $group = (string) BpmGroup::first()->key;
        $member = $this->dev('cq');
        $member->forceFill(['groups' => [$group]])->save();
        FlowBlueprint::create([
            'key' => 'pessoas', 'name' => 'Pessoas', 'category' => 'Teste', 'prefix' => 'PES',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => ProcessStageVersion::START, 'lane' => 'CQ'],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => ProcessStageVersion::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [
                    $this->field('person', 'qualquer'),
                    $this->field('person', 'doGrupo', ['limitGroup' => $group]),
                ]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => ProcessStageVersion::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'fim']],
        ], $this->dev('designer'));
        $ctx = '&flowKey=pessoas&version=1';

        $all = $this->as('designer')->getJson('/api/v1/form-people?field=qualquer&q=Ana'.$ctx)->assertOk();
        $this->assertContains('user', array_column($all->json('data'), 'type'));

        $limited = $this->as('designer')->getJson('/api/v1/form-people?field=doGrupo'.$ctx)->assertOk()->json('data');
        $this->assertSame(['user'], array_values(array_unique(array_column($limited, 'type'))));
        $this->assertSame([$member->id], array_column($limited, 'id'));

        $this->as('designer')->getJson("/api/v1/form-people?field=qualquer&ids={$member->id},{$group}".$ctx)->assertOk()->assertJsonCount(2, 'data');
        $this->as('designer')->getJson('/api/v1/form-people?field=inexistente'.$ctx)->assertForbidden();
        $this->as('designer')->getJson('/api/v1/form-people?field=qualquer')->assertForbidden();
        $this->assertNotNull(ProcessCatalog::where('key', 'pessoas')->first());
    }
}
