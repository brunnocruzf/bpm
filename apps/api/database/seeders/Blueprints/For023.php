<?php

namespace Database\Seeders\Blueprints;

use App\Flow\AssignmentRule;
use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Identity\EmployeeDirectory;
use App\Models\BpmGroup;
use App\Models\ProcessCatalog;
use App\Models\ProcessStageVersion as S;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/** FOR-023 — Banco de Horas: solicita, aprova e encaminha o lançamento para o RH registrar no Senior. */
final class For023
{
    public const KEY = 'for023_banco_horas';

    public const GROUPS = [
        'BH_SOLICITANTE' => ['Iniciador — Banco de Horas', 'FOR-023: solicita e corrige horas extras / banco de horas'],
        'BH_GESTOR' => ['Gestor — Banco de Horas', 'FOR-023: contingência quando não há gestor imediato elegível'],
        'RH' => ['RH', 'Recursos Humanos'],
    ];

    /** Cria os grupos e instala ou atualiza o fluxo de forma idempotente. */
    public static function install(): ?ProcessCatalog
    {
        foreach (self::GROUPS as $key => [$name, $description]) {
            BpmGroup::firstOrCreate(['key' => $key], ['name' => $name, 'description' => $description]);
        }

        $owner = User::where('username', 'designer')->first()
            ?? User::where('auth_source', User::SOURCE_SUPERADMIN)->first()
            ?? User::orderBy('created_at')->first();
        if (! $owner) {
            return ProcessCatalog::where('key', self::KEY)->first();
        }
        $publisher = User::where('username', 'publisher')->first() ?? $owner;

        if ($catalog = ProcessCatalog::where('key', self::KEY)->first()) {
            if (! B::differs($catalog, self::spec())) {
                return $catalog;
            }
            if ($catalog->draftVersion()) {
                Log::warning('FOR-023: há rascunho em edição; a atualização pelo blueprint não foi aplicada.');

                return $catalog;
            }
            $version = B::newVersion($catalog, self::spec(), $owner);
        } else {
            $catalog = B::create(self::spec(), $owner);
            $version = $catalog->latestVersion();
        }

        try {
            app(PublishService::class)->publish($version, $publisher);
        } catch (Throwable $e) {
            Log::warning("FOR-023 v{$version->version} criado como rascunho; publique pelo editor.", ['error' => $e->getMessage()]);
        }

        return $catalog->fresh();
    }

    public static function spec(): array
    {
        $matricula = F::lookup('matricula', 'Matrícula', EmployeeDirectory::SOURCE, ['name' => 'nome'], [
            'required' => true,
            'maxLength' => 20,
            'description' => 'Digite a matrícula do colaborador e consulte para confirmar o nome.',
        ]);
        $nome = F::text('nome', 'Nome', ['disabled' => true, 'required' => true]);
        $horas = F::datagrid('horas', 'Colaboradores e horários', [
            $matricula,
            $nome,
            F::date('dataHora', 'Data', ['required' => true]),
            F::time('inicio', 'Início', ['required' => true]),
            F::time('fim', 'Saída', ['required' => true]),
            F::checkbox('cafe', 'Café', ['tooltip' => 'Recurso aos sábados.']),
            F::checkbox('almoco', 'Almoço', ['tooltip' => 'Recurso aos sábados.']),
        ], ['required' => true, 'addAnother' => 'Adicionar colaborador', 'description' => 'Lance um colaborador por linha.']);

        $copy = fn (array $component) => F::copied($component);
        $copied = fn (array ...$components) => array_map([F::class, 'copied'], $components);
        $solicitacao = F::panel('Solicitação', [
            F::columns([
                [$copy(F::text('criadoPor', 'Criado por'))],
                [$copy(F::date('criadoEm', 'Criado em'))],
                [$copy(F::text('numeroSolicitacao', 'Nº da solicitação'))],
            ]),
        ], ['key' => 'panel_solicitacao']);

        $decisao = fn (string $key, string $label) => F::radio($key, $label, [
            'aprovado' => 'Aprovar',
            'correcao' => 'Devolver para correção',
            'reprovado' => 'Reprovar',
        ], ['required' => true]);
        $motivos = fn (string $decisionKey) => [
            F::textarea('motivoCorrecao', 'O que precisa ser corrigido', ['required' => true, 'when' => [$decisionKey => 'correcao']]),
            F::textarea('motivoReprovacao', 'Motivo da reprovação', ['required' => true, 'when' => [$decisionKey => 'reprovado']]),
        ];
        $avisoTarefa = ['enabled' => true, 'groupPolicy' => 'members', 'onReassign' => true];

        return [
            'key' => self::KEY,
            'name' => 'FOR-023 - Banco de Horas',
            'category' => 'RH',
            'prefix' => 'BCH',
            'description' => 'Solicitação de horas extras / banco de horas, com aprovação do gestor imediato e do RH e registro manual no Senior.',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'BH_SOLICITANTE'],
                [
                    'key' => 'registrar_horas', 'name' => 'Registrar Horas', 'type' => S::USER_TASK, 'lane' => 'BH_SOLICITANTE',
                    'description' => 'Informe um ou mais colaboradores, seus horários e a justificativa da solicitação.',
                    'form' => ['title' => 'Autorização para Hora Extra / Banco de Horas', 'components' => [
                        F::panel('Solicitante', [F::columns([
                            [F::auto('criadoPor', 'Criado por', 'instance.requesterName')],
                            [F::auto('criadoEm', 'Criado em', 'instance.startedAt')],
                            [F::auto('numeroSolicitacao', 'Nº da solicitação', 'instance.number')],
                        ])], ['key' => 'panel_solicitante']),
                        F::content('<div class="alert alert-info"><p><strong>Orientações</strong></p><p>1) Lance um colaborador por linha e consulte a matrícula para confirmar o nome.</p><p>2) A solicitação será enviada ao seu gestor imediato.</p><p>3) Sem decisão do gestor em 2 dias, a solicitação será reprovada automaticamente.</p></div>', 'content_orientacoes'),
                        $horas,
                        F::textarea('justificativa', 'Justificativa', ['required' => true]),
                        F::radio('tipoTrabalho', 'Tipo de trabalho', [
                            'presencial' => 'Presencial',
                            'home_office' => 'Home-office',
                        ], ['required' => true]),
                    ]],
                ],
                ['key' => 'p_gestor', 'name' => 'Aprovação do gestor com prazo', 'type' => S::PARALLEL_GATEWAY, 'lane' => 'BH_GESTOR'],
                [
                    'key' => 'aprovar_gestor', 'name' => 'Aprovar Horas — Gestor', 'type' => S::USER_TASK, 'lane' => 'BH_GESTOR',
                    'config' => ['slaDays' => 2, 'notifyAssignee' => $avisoTarefa, 'assignment' => [
                        'mode' => AssignmentRule::REQUESTER_MANAGER,
                        'fallbackGroup' => 'BH_GESTOR',
                        'excludeRequester' => true,
                    ]],
                    'description' => 'Aprove, devolva para correção ou reprove a solicitação.',
                    'form' => ['title' => 'Aprovar Horas — Gestor', 'components' => [
                        $solicitacao,
                        $copy($horas),
                        F::columns([[$copy(F::textarea('justificativa', 'Justificativa'))], [$copy(F::radio('tipoTrabalho', 'Tipo de trabalho', ['presencial' => 'Presencial', 'home_office' => 'Home-office']))]]),
                        $decisao('decisaoGestor', 'Decisão do gestor'),
                        ...$motivos('decisaoGestor'),
                        F::textarea('parecerGestor', 'Observações do gestor'),
                    ]],
                ],
                ['key' => 'g_decisao_gestor', 'name' => 'Decisão do gestor', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => 'BH_GESTOR'],
                ['key' => 't_prazo_gestor', 'name' => 'Prazo do gestor (2 dias)', 'type' => S::TIMER, 'lane' => 'BH_GESTOR', 'config' => ['mode' => 'duration', 'duration' => 'P2D']],
                ['key' => 'g_acao_gestor', 'name' => 'Ação do gestor', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => 'BH_GESTOR'],
                ['key' => 'fim_prazo_gestor', 'name' => 'Fim do prazo', 'type' => S::END, 'lane' => 'BH_GESTOR', 'config' => ['result' => 'concluido']],
                [
                    'key' => 'aprovar_rh', 'name' => 'Aprovar Horas — RH', 'type' => S::USER_TASK, 'lane' => 'RH',
                    'config' => ['slaDays' => 2, 'notifyAssignee' => $avisoTarefa],
                    'form' => ['title' => 'Aprovar Horas — RH', 'components' => [
                        $solicitacao,
                        $copy($horas),
                        F::columns([[$copy(F::textarea('justificativa', 'Justificativa'))], [$copy(F::radio('tipoTrabalho', 'Tipo de trabalho', ['presencial' => 'Presencial', 'home_office' => 'Home-office']))]]),
                        F::panel('Aprovação do gestor', $copied(
                            F::radio('decisaoGestor', 'Decisão do gestor', ['aprovado' => 'Aprovar', 'correcao' => 'Devolver para correção', 'reprovado' => 'Reprovar']),
                            F::textarea('parecerGestor', 'Observações do gestor'),
                        ), ['key' => 'panel_aprovacao_gestor']),
                        $decisao('decisaoRh', 'Decisão do RH'),
                        ...$motivos('decisaoRh'),
                        F::textarea('parecerRh', 'Observações do RH'),
                    ]],
                ],
                ['key' => 'g_decisao_rh', 'name' => 'Decisão do RH', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => 'RH'],
                [
                    'key' => 'registrar_senior', 'name' => 'Registrar no Senior', 'type' => S::USER_TASK, 'lane' => 'RH',
                    'config' => ['slaDays' => 2, 'notifyAssignee' => $avisoTarefa],
                    'description' => 'Lance no Senior as horas de todos os colaboradores ou devolva a solicitação para correção.',
                    'form' => ['title' => 'Registrar no Senior', 'components' => [
                        $solicitacao,
                        $copy($horas),
                        F::columns([[$copy(F::textarea('justificativa', 'Justificativa'))], [$copy(F::radio('tipoTrabalho', 'Tipo de trabalho', ['presencial' => 'Presencial', 'home_office' => 'Home-office']))]]),
                        F::panel('Aprovação do gestor', $copied(
                            F::radio('decisaoGestor', 'Decisão do gestor', ['aprovado' => 'Aprovar', 'correcao' => 'Devolver para correção', 'reprovado' => 'Reprovar']),
                            F::textarea('parecerGestor', 'Observações do gestor'),
                        ), ['key' => 'panel_aprovacao_gestor']),
                        F::panel('Aprovação do RH', $copied(
                            F::radio('decisaoRh', 'Decisão do RH', ['aprovado' => 'Aprovar', 'correcao' => 'Devolver para correção', 'reprovado' => 'Reprovar']),
                            F::textarea('parecerRh', 'Observações do RH'),
                        ), ['key' => 'panel_aprovacao_rh']),
                        F::radio('resultadoRegistro', 'Resultado', [
                            'registrado' => 'Lançado no Senior',
                            'correcao' => 'Devolver para correção',
                        ], ['required' => true]),
                        F::checkbox('confirmaRegistroSenior', 'Confirmo que as horas de todos os colaboradores acima foram lançadas no Senior', ['required' => true, 'when' => ['resultadoRegistro' => 'registrado']]),
                        F::auto('registradoPor', 'Registrado por', 'user.name'),
                        F::auto('registradoEm', 'Registrado em', 'now.datetime'),
                        F::textarea('motivoCorrecao', 'O que precisa ser corrigido', ['required' => true, 'when' => ['resultadoRegistro' => 'correcao']]),
                        F::textarea('observacaoRegistro', 'Observações do registro'),
                    ]],
                ],
                ['key' => 'g_registro', 'name' => 'Registrado?', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => 'RH'],
                [
                    'key' => 'corrigir_horas', 'name' => 'Corrigir Horas', 'type' => S::USER_TASK, 'lane' => 'BH_SOLICITANTE',
                    'config' => ['slaDays' => 1, 'notifyAssignee' => $avisoTarefa, 'assignment' => ['mode' => AssignmentRule::REQUESTER, 'fallbackGroup' => 'BH_SOLICITANTE']],
                    'description' => 'Corrija os dados indicados e reenvie a solicitação, ou cancele-a.',
                    'form' => ['title' => 'Corrigir Horas', 'components' => [
                        F::copied(F::textarea('motivoCorrecao', 'O que precisa ser corrigido')),
                        $solicitacao,
                        $horas,
                        F::textarea('justificativa', 'Justificativa', ['required' => true]),
                        F::radio('tipoTrabalho', 'Tipo de trabalho', ['presencial' => 'Presencial', 'home_office' => 'Home-office'], ['required' => true]),
                        F::radio('acaoCorrecao', 'O que deseja fazer?', ['reenviar' => 'Reenviar para aprovação', 'cancelar' => 'Cancelar a solicitação'], ['required' => true]),
                    ]],
                ],
                ['key' => 'g_retorno_correcao', 'name' => 'Reenviar ou cancelar?', 'type' => S::EXCLUSIVE_GATEWAY, 'lane' => 'BH_SOLICITANTE'],
                ['key' => 'fim_cancelado', 'name' => 'Cancelado', 'type' => S::END, 'lane' => 'BH_SOLICITANTE', 'config' => ['result' => 'cancelado', 'terminate' => true]],
                ['key' => 'fim_reprovado', 'name' => 'Reprovado', 'type' => S::END, 'lane' => 'BH_GESTOR', 'config' => ['result' => 'reprovado', 'terminate' => true]],
                ['key' => 'fim_concluido', 'name' => 'Fim', 'type' => S::END, 'lane' => 'RH', 'config' => ['result' => 'concluido', 'terminate' => true]],
            ],
            'transitions' => [
                ['inicio', 'registrar_horas'],
                ['registrar_horas', 'p_gestor'],
                ['p_gestor', 'aprovar_gestor'],
                ['p_gestor', 't_prazo_gestor'],
                ['aprovar_gestor', 'g_decisao_gestor'],
                ['g_decisao_gestor', 'aprovar_rh', ['when' => B::when(['decisaoGestor' => 'aprovado']), 'label' => 'Aprovado']],
                ['g_decisao_gestor', 'corrigir_horas', ['when' => B::when(['decisaoGestor' => 'correcao']), 'label' => 'Correção']],
                ['g_decisao_gestor', 'fim_reprovado', ['default' => true, 'label' => 'Reprovado']],
                ['t_prazo_gestor', 'g_acao_gestor'],
                ['g_acao_gestor', 'fim_prazo_gestor', ['when' => ['match' => 'all', 'rules' => [['field' => 'decisaoGestor', 'operator' => 'not_empty', 'value' => null]]], 'label' => 'Gestor agiu']],
                ['g_acao_gestor', 'fim_reprovado', ['default' => true, 'label' => 'Reprovação automática']],
                ['aprovar_rh', 'g_decisao_rh'],
                ['g_decisao_rh', 'registrar_senior', ['when' => B::when(['decisaoRh' => 'aprovado']), 'label' => 'Aprovado']],
                ['g_decisao_rh', 'corrigir_horas', ['when' => B::when(['decisaoRh' => 'correcao']), 'label' => 'Correção']],
                ['g_decisao_rh', 'fim_reprovado', ['default' => true, 'label' => 'Reprovado']],
                ['registrar_senior', 'g_registro'],
                ['g_registro', 'fim_concluido', ['when' => B::when(['resultadoRegistro' => 'registrado']), 'label' => 'Registrado']],
                ['g_registro', 'corrigir_horas', ['when' => B::when(['resultadoRegistro' => 'correcao']), 'label' => 'Correção']],
                ['g_registro', 'fim_reprovado', ['default' => true, 'label' => 'Sem resultado']],
                ['corrigir_horas', 'g_retorno_correcao'],
                ['g_retorno_correcao', 'fim_cancelado', ['when' => B::when(['acaoCorrecao' => 'cancelar']), 'label' => 'Cancelar']],
                ['g_retorno_correcao', 'aprovar_gestor', ['default' => true, 'label' => 'Reenviar ao gestor']],
            ],
        ];
    }
}
