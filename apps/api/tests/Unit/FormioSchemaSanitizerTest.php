<?php

namespace Tests\Unit;

use App\Forms\FormioBuilder as F;
use App\Forms\FormioSchemaSanitizer;
use App\Support\ApiProblem;
use Tests\TestCase;

class FormioSchemaSanitizerTest extends TestCase
{
    private function sanitize(array $components): array
    {
        return app(FormioSchemaSanitizer::class)->sanitize(['components' => $components]);
    }

    public function test_strips_custom_javascript_and_dangerous_properties(): void
    {
        $field = F::text('nome', 'Nome') + [
            'customConditional' => 'show = true; fetch("https://evil")',
            'calculateValue' => 'value = document.cookie',
            'customDefaultValue' => 'value = 1',
            'logic' => [['name' => 'x', 'trigger' => ['type' => 'javascript', 'javascript' => 'alert(1)']]],
        ];
        $field['validate']['custom'] = 'valid = true';
        $field['validate']['json'] = ['if' => []];
        $field['label'] = '<img src=x onerror=alert(1)>Nome';

        $clean = $this->sanitize([$field])['components'][0];

        foreach (['customConditional', 'calculateValue', 'customDefaultValue', 'logic'] as $key) {
            $this->assertArrayNotHasKey($key, $clean);
        }
        $this->assertArrayNotHasKey('custom', $clean['validate']);
        $this->assertArrayNotHasKey('json', $clean['validate']);
        $this->assertSame('Nome', $clean['label']);
    }

    public function test_sanitizes_html_content_and_forces_tmsa_storage(): void
    {
        $out = $this->sanitize([
            F::content('<p onclick="x()">Olá <script>alert(1)</script><a href="javascript:alert(1)">link</a></p>'),
            array_replace(F::file('anexo', 'Anexo'), ['url' => 'https://evil.example/upload', 'storage' => 'url']),
        ])['components'];

        $this->assertStringNotContainsString('script', $out[0]['html']);
        $this->assertStringNotContainsString('onclick', $out[0]['html']);
        $this->assertStringNotContainsString('javascript:', $out[0]['html']);
        $this->assertSame('tmsa', $out[1]['storage']);
        $this->assertArrayNotHasKey('url', $out[1]);
    }

    public function test_time_field_is_a_native_html5_time_input_in_24h(): void
    {
        $out = $this->sanitize([
            F::time('entrada', 'Entrada'),
            ['type' => 'time', 'key' => 'saida', 'label' => 'Saída', 'input' => true, 'inputType' => 'text', 'format' => 'hh:mm A', 'dataFormat' => 'x', 'inputMask' => '99:99'],
        ])['components'];

        foreach ($out as $c) {
            $this->assertSame('time', $c['inputType']);
            $this->assertSame('HH:mm', $c['format']);
            $this->assertSame('HH:mm', $c['dataFormat']);
            $this->assertArrayNotHasKey('inputMask', $c);
        }
    }

    public function test_rejects_unsupported_components_external_data_sources_and_bad_keys(): void
    {
        try {
            $this->sanitize([
                ['type' => 'signature', 'key' => 'assinatura', 'label' => 'Assinatura', 'input' => true],
                array_replace(F::select('cidade', 'Cidade', ['a' => 'A']), ['dataSrc' => 'url', 'data' => ['url' => 'https://api.example/cidades']]),
                F::text('1invalida', 'Chave inválida'),
                F::text('dup', 'A'),
                F::text('dup', 'B'),
                F::text('initiator', 'Reservada'),
            ]);
            $this->fail('Deveria rejeitar');
        } catch (ApiProblem $e) {
            $errors = json_encode($e->errors, JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString('não é suportado', $errors);
            $this->assertStringContainsString('valores fixos', $errors);
            $this->assertStringContainsString('inválida', $errors);
            $this->assertStringContainsString('repetida', $errors);
            $this->assertStringContainsString('reservada', $errors);
        }
    }

    public function test_drops_buttons_and_keeps_supported_conditionals(): void
    {
        $out = $this->sanitize([
            ['type' => 'button', 'key' => 'submit', 'label' => 'Enviar', 'action' => 'submit'],
            F::yesNo('urgente', 'Urgente?'),
            F::date('prazo', 'Prazo', ['when' => ['urgente' => 'sim']]),
        ])['components'];

        $this->assertCount(2, $out);
        $this->assertSame(['show' => true, 'conjunction' => 'all', 'conditions' => [['component' => 'urgente', 'operator' => 'isEqual', 'value' => 'sim']]], $out[1]['conditional']);
    }

    public function test_validates_tmsa_auto_and_lookup_extensions(): void
    {
        $this->expectException(ApiProblem::class);
        $this->sanitize([
            F::text('x', 'X') + ['properties' => ['tmsaAuto' => 'php:system']],
            F::lookup('tpr', 'TPR', 'tpr', ['senha' => 'cliente']),
        ]);
    }

    public function test_strips_date_picker_scripts_and_keeps_only_literal_dates(): void
    {
        $date = F::date('prazo', 'Prazo') + [
            'shortcutButtons' => [['label' => 'Hoje', 'onClick' => 'date = (fetch("/api/v1/me"), new Date())']],
            'defaultDate' => "moment().add(1, 'day')",
        ];
        $date['datePicker'] += ['disableFunction' => 'fetch("/api/v1/me")', 'minDate' => 'moment()', 'maxDate' => '2026-12-31T23:59:00.000Z'];
        // widget como objeto põe o calendário (e as mesmas opções) num campo de texto
        $text = F::text('quando', 'Quando') + ['widget' => ['type' => 'calendar', 'disableFunction' => 'alert(1)', 'minDate' => 'alert(1)']];

        [$d, $t] = $this->sanitize([$date, $text])['components'];

        $this->assertArrayNotHasKey('shortcutButtons', $d);
        $this->assertArrayNotHasKey('widget', $d); // o Form.io monta o calendário a partir do datePicker
        $this->assertArrayNotHasKey('disableFunction', $d['datePicker']);
        $this->assertNull($d['datePicker']['minDate']);
        $this->assertSame('2026-12-31T23:59:00.000Z', $d['datePicker']['maxDate']);
        $this->assertFalse($d['datePicker']['disableWeekends']);
        $this->assertSame('', $d['defaultDate']);
        $this->assertArrayNotHasKey('widget', $t);
    }

    public function test_strips_free_attributes_rich_editors_and_formio_server_options(): void
    {
        $area = F::textarea('obs', 'Observações') + [
            'editor' => 'quill', 'wysiwyg' => ['theme' => 'snow'], 'as' => 'json', 'isUploadEnabled' => true,
            'uploadStorage' => 'url', 'uploadUrl' => 'https://evil.example/upload', 'uploadDir' => 'x',
            'inputFormat' => 'raw', 'attributes' => ['onfocus' => 'alert(1)'],
        ];
        $email = [
            'type' => 'email', 'key' => 'contato', 'label' => 'Contato', 'input' => true,
            'kickbox' => ['enabled' => true], 'serverOverride' => ['valor' => 1], 'errors' => ['required' => '{{ alert(1) }}'],
            'addons' => [['name' => 'passwordStrength', 'settings' => []]],
        ];
        $file = F::file('anexo', 'Anexo') + ['fileNameTemplate' => '{{ alert(1) }}', 'fileMinSize' => '{% alert(1) %}'];
        $file['fileMaxSize'] = '{{ alert(1) }}';
        $radio = F::radio('tipo', 'Tipo', ['a' => 'A']) + ['dataSrc' => 'url', 'data' => ['url' => '{{ alert(1) }}']];

        [$a, $e, $f, $r, $t, $s] = $this->sanitize([
            $area, $email, $file, $radio, F::text('nome', 'Nome') + ['inputFormat' => 'html'], F::select('uf', 'UF', ['sp' => 'SP']),
        ])['components'];

        foreach (['editor', 'wysiwyg', 'as', 'isUploadEnabled', 'uploadStorage', 'uploadUrl', 'uploadDir', 'attributes'] as $key) {
            $this->assertArrayNotHasKey($key, $a);
        }
        foreach (['kickbox', 'serverOverride', 'errors', 'addons'] as $key) {
            $this->assertArrayNotHasKey($key, $e);
        }
        // em leitura, só "plain" mostra o texto digitado como texto
        $this->assertSame('plain', $a['inputFormat']);
        $this->assertSame('plain', $t['inputFormat']);
        $this->assertArrayNotHasKey('fileNameTemplate', $f);
        $this->assertSame('20MB', $f['fileMaxSize']);
        $this->assertSame('0KB', $f['fileMinSize']);
        $this->assertSame('values', $r['dataSrc']);
        $this->assertArrayNotHasKey('data', $r);
        $this->assertSame([['label' => 'A', 'value' => 'a']], $r['values']);
        $this->assertSame('choicesjs', $s['widget']);
    }

    public function test_removes_formio_templates_from_texts_and_html_even_when_encoded(): void
    {
        $out = $this->sanitize([
            F::text('nome', 'Nome {{ data.x }}', [
                // o navegador decodifica a dica no atributo e o Form.io a interpola de novo
                'tooltip' => '&#123;&#123; fetch("/api/v1/me") }}',
                'description' => '{<b>{</b> alert(1) }} e {% alert(2) %}',
                'placeholder' => '&#123&#123 alert(3) }}',
            ]),
            F::content('<p>Olá {{ alert(1) }} {<script>x</script>{ alert(2) }}</p>'),
            ['type' => 'htmlelement', 'key' => 'aviso', 'label' => 'Aviso', 'tag' => 'p', 'content' => '&#123;&#123; alert(3) }} &lbrace;% alert(4) %}'],
            F::radio('tipo', 'Tipo', ['a' => '{{ alert(5) }}Opção A']),
        ])['components'];

        foreach ([$out[0]['label'], $out[0]['tooltip'], $out[0]['description'], $out[0]['placeholder'], $out[1]['html'], $out[2]['content'], $out[3]['values'][0]['label']] as $text) {
            $this->assertDoesNotMatchRegularExpression('/\{[{%]|&#/', $text);
        }
        $this->assertSame('Nome', $out[0]['label']);
        $this->assertSame('', $out[0]['tooltip']);
        $this->assertSame('e', $out[0]['description']);
        $this->assertSame('#123#123 alert(3) }}', $out[0]['placeholder']); // sem o "&", o navegador não decodifica: texto inerte
        $this->assertStringContainsString('<p>Ol', $out[1]['html']);
        $this->assertStringNotContainsString('alert', $out[1]['html']);
        // &#123; vira "{" no libxml e cai na limpeza; entidade só do HTML5 (&lbrace;) fica escapada como texto
        $this->assertStringNotContainsString('alert(3)', $out[2]['content']);
        $this->assertSame('Opção A', $out[3]['values'][0]['label']);
    }

    public function test_removes_multiple_values_from_simple_fields_but_keeps_select_and_file(): void
    {
        [$placa, $quantidade, $nome, $cores, $anexos] = $this->sanitize([
            F::text('placa', 'Placa', ['multiple' => true]),
            F::number('quantidade', 'Quantidade', ['multiple' => 'false']), // no navegador, "false" é verdadeiro
            F::text('nome', 'Nome', ['multiple' => false]),
            F::select('cores', 'Cores', ['a' => 'A'], ['multiple' => true]),
            F::file('anexos', 'Anexos'),
        ])['components'];

        $this->assertArrayNotHasKey('multiple', $placa);
        $this->assertArrayNotHasKey('multiple', $quantidade);
        $this->assertFalse($nome['multiple']);
        $this->assertTrue($cores['multiple']);
        $this->assertTrue($anexos['multiple']);
    }

    public function test_rejects_more_than_ten_display_conditions_instead_of_cutting_them(): void
    {
        $conditions = fn (int $n) => ['show' => true, 'conjunction' => 'any', 'conditions' => array_map(
            fn ($i) => ['component' => "campo$i", 'operator' => 'isEqual', 'value' => 'sim'], range(1, $n),
        )];

        $ok = $this->sanitize([F::text('dez', 'Dez') + ['conditional' => $conditions(10)]])['components'][0];
        $this->assertCount(10, $ok['conditional']['conditions']);
        $this->assertSame('any', $ok['conditional']['conjunction']);

        try {
            $this->sanitize([F::text('onze', 'Onze') + ['conditional' => $conditions(11)]]);
            $this->fail('Deveria rejeitar');
        } catch (ApiProblem $e) {
            $this->assertSame(['O campo "Onze" tem 11 condições; o máximo é 10. Remova 1 para salvar.'], $e->errors['onze']);
        }
    }

    public function test_error_messages_use_plain_label_or_technical_key(): void
    {
        try {
            $this->sanitize([
                ['type' => 'signature', 'key' => 'assinatura', 'label' => '<b>{{ x }}</b>', 'input' => true],
                ['type' => 'signature', 'key' => 'rubrica', 'label' => str_repeat('a', 130), 'input' => true],
            ]);
            $this->fail('Deveria rejeitar');
        } catch (ApiProblem $e) {
            $this->assertSame('Alguns campos do formulário têm configurações que o BPM não aceita. Corrija os itens apontados e salve de novo.', $e->detail);
            $this->assertStringStartsWith('Componente "assinatura" do tipo', $e->errors['assinatura'][0]);
            $this->assertStringStartsWith('Componente "'.str_repeat('a', 119).'…" do tipo', $e->errors['rubrica'][0]);
        }
    }
}
