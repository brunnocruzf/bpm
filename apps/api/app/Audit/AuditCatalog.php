<?php

namespace App\Audit;

/**
 * Catálogo de eventos de auditoria: nome estável → categoria e rótulo. Todo evento gravado
 * precisa estar aqui (teste de arquitetura garante); a tela de auditoria usa o catálogo nos filtros.
 */
final class AuditCatalog
{
    public const CATEGORIES = [
        'definition' => 'Definição de processos',
        'runtime' => 'Execução de processos',
        'engine' => 'Engine BPMN',
        'integration' => 'Integrações',
        'attachment' => 'Anexos',
        'notification' => 'Notificações',
        'identity' => 'Identidade e acesso',
        'settings' => 'Configurações',
        'report' => 'Relatórios',
        'backup' => 'Backup e recuperação',
        'audit' => 'Auditoria',
        'docs' => 'Base de conhecimento',
    ];

    /** @var array<string, array{0:string,1:string}> */
    public const EVENTS = [
        'catalog.area_deleted' => ['settings', 'Área do catálogo excluída'],
        'catalog.area_renamed' => ['settings', 'Área do catálogo renomeada'],
        // Definição
        'flow.created' => ['definition', 'Fluxo criado'],
        'flow.archived' => ['definition', 'Fluxo arquivado'],
        'flow.unarchived' => ['definition', 'Fluxo desarquivado'],
        'flow.updated' => ['definition', 'Dados do fluxo alterados'],
        'flow.deleted' => ['definition', 'Fluxo em rascunho excluído'],
        'scenario.saved' => ['definition', 'Cenário de teste guardado'],
        'scenario.deleted' => ['definition', 'Cenário de teste excluído'],
        'scenario.run' => ['definition', 'Cenários de teste reexecutados'],
        'flow.package_exported' => ['definition', 'Pacote do fluxo exportado'],
        'flow.package_imported' => ['definition', 'Pacote de fluxo importado como rascunho'],
        'start_draft.saved' => ['runtime', 'Rascunho de abertura salvo'],
        'calendar.updated' => ['settings', 'Calendário útil alterado'],
        'version.draft_discarded' => ['definition', 'Rascunho descartado'],
        'stage.added' => ['definition', 'Etapa adicionada'],
        'stage.updated' => ['definition', 'Etapa alterada'],
        'stage.deleted' => ['definition', 'Etapa removida'],
        'stage.transitions_updated' => ['definition', 'Rotas da etapa alteradas'],
        'approval.voted' => ['runtime', 'Voto registrado na aprovação múltipla'],
        'approval.decided' => ['runtime', 'Aprovação múltipla decidida'],
        'approval.vote_cancelled' => ['runtime', 'Tarefa de aprovador cancelada (decisão já tomada)'],
        'call_flow.started' => ['runtime', 'Fluxo chamado: solicitação filha aberta'],
        'call_flow.finished' => ['runtime', 'Fluxo chamado: solicitação filha concluída'],
        'call_flow.child_cancelled' => ['runtime', 'Fluxo chamado: solicitação filha cancelada'],
        'migration.requested' => ['definition', 'Migração das solicitações em andamento pedida'],
        'migration.finished' => ['definition', 'Migração das solicitações em andamento concluída'],
        'migration.item_failed' => ['runtime', 'Falha ao migrar uma solicitação'],
        'migration.undone' => ['definition', 'Migração das solicitações desfeita'],
        'migration.retried' => ['definition', 'Migração tentada de novo'],
        'instance.migrated' => ['runtime', 'Solicitação passou para outra versão do fluxo'],
        'instance.migration_undone' => ['runtime', 'Solicitação voltou para a versão anterior do fluxo'],
        'decision_table.created' => ['definition', 'Regra de decisão criada'],
        'decision_table.draft_saved' => ['definition', 'Rascunho da regra de decisão salvo'],
        'decision_table.draft_discarded' => ['definition', 'Rascunho da regra de decisão descartado'],
        'decision_table.published' => ['definition', 'Regra de decisão publicada'],
        'decision_table.deleted' => ['definition', 'Regra de decisão apagada'],
        'form.saved' => ['definition', 'Formulário salvo'],
        'version.draft_created' => ['definition', 'Rascunho criado'],
        'version.bpmn_imported' => ['definition', 'BPMN importado'],
        'draft.edit_acquired' => ['definition', 'Edição do rascunho assumida'],
        'draft.edit_released' => ['definition', 'Edição do rascunho liberada'],
        'draft.edit_taken_over' => ['definition', 'Edição do rascunho assumida de outra pessoa'],
        'draft.edit_expired' => ['definition', 'Edição do rascunho expirada por inatividade'],
        'tenant.created' => ['settings', 'Tenant cadastrado'],
        'tenant.domain_added' => ['settings', 'Domínio de tenant cadastrado'],
        'tour.example_created' => ['definition', 'Exemplo do tour criado'],
        'tour.example_removed' => ['definition', 'Exemplo do tour removido'],
        'ai.requested' => ['definition', 'Pedido ao agente de BPMN'],
        'ai.proposed' => ['definition', 'Agente de BPMN gerou uma proposta'],
        'ai.applied' => ['definition', 'Proposta do agente de BPMN aplicada'],
        'ai.discarded' => ['definition', 'Proposta do agente de BPMN descartada'],
        'ai.fallback_used' => ['definition', 'O agente usou o provedor reserva'],
        'ai.self_corrected' => ['definition', 'O agente corrigiu a própria resposta'],
        'draft.change_undone' => ['definition', 'Alteração do rascunho desfeita'],
        'draft.restored_to_point' => ['definition', 'Rascunho voltado a um ponto do histórico'],
        'draft.test.started' => ['definition', 'Teste de rascunho iniciado'],
        'draft.test.completed' => ['definition', 'Teste de rascunho concluído'],
        'draft.test.stopped' => ['definition', 'Teste de rascunho encerrado'],
        'draft.test.deleted' => ['definition', 'Teste de rascunho apagado'],
        'version.published' => ['definition', 'Versão publicada'],
        // Engine
        'engine.deployed' => ['engine', 'Deploy confirmado pelo engine'],
        'engine.instance_started' => ['engine', 'Instância iniciada no engine'],
        'engine.task_completed' => ['engine', 'Conclusão confirmada pelo engine'],
        'engine.command_failed' => ['engine', 'Comando do engine falhou'],
        'engine.command_retry' => ['engine', 'Comando do engine reprocessado'],
        'engine.task_moved' => ['engine', 'Devolução confirmada pelo engine'],
        // Execução
        'instance.created' => ['runtime', 'Solicitação aberta'],
        'instance.ended' => ['runtime', 'Solicitação encerrada'],
        'instance.cancel_requested' => ['runtime', 'Cancelamento pedido'],
        'instance.cancelled' => ['runtime', 'Solicitação cancelada'],
        'instance.branch_taken' => ['runtime', 'Decisão: caminho escolhido'],
        'decision_table.evaluated' => ['runtime', 'Regra de decisão aplicada'],
        'instance.commented' => ['runtime', 'Comentário adicionado'],
        'instance.comment_hidden' => ['runtime', 'Comentário ocultado'],
        'task.created' => ['runtime', 'Tarefa criada (entrada na etapa)'],
        'task.auto_assigned' => ['runtime', 'Tarefa atribuída pela regra da etapa'],
        'task.assignment_fallback' => ['runtime', 'Tarefa enviada ao grupo de contingência'],
        'task.requester_blocked' => ['runtime', 'Solicitante barrado na etapa (segregação de funções)'],
        'task.requester_only_member' => ['runtime', 'Tarefa enviada ao grupo de contingência (solicitante era o único membro)'],
        'task.claimed' => ['runtime', 'Tarefa assumida'],
        'task.released' => ['runtime', 'Tarefa liberada'],
        'task.reassigned' => ['runtime', 'Tarefa reatribuída'],
        'task.batch' => ['runtime', 'Ação em lote nas tarefas'],
        'task.completed' => ['runtime', 'Formulário submetido'],
        'task.reminder_sent' => ['runtime', 'Lembrete de prazo enviado'],
        'task.overdue_notified' => ['runtime', 'Aviso de vencimento enviado'],
        'task.escalated' => ['runtime', 'Tarefa escalonada'],
        'task.cancelled' => ['runtime', 'Tarefa cancelada'],
        'task.returned' => ['runtime', 'Solicitação devolvida a uma etapa anterior'],
        'task.reopened' => ['runtime', 'Etapa reaberta pela devolução'],
        'supplier_action.completed' => ['runtime', 'Ação do plano concluída'],
        // Anexos
        'attachment.uploaded' => ['attachment', 'Anexo enviado'],
        'attachment.rejected_infected' => ['attachment', 'Anexo recusado pelo antivírus'],
        'attachment.download_url' => ['attachment', 'Link de download de anexo gerado'],
        // Integrações
        'integration.completed' => ['integration', 'Integração concluída'],
        'integration.failed' => ['integration', 'Integração falhou'],
        'integration.connection_saved' => ['integration', 'Conexão de integração salva'],
        'integration.connection_tested' => ['integration', 'Conexão de integração testada'],
        'integration.secret_updated' => ['integration', 'Credencial de integração substituída'],
        'integration.openapi_imported' => ['integration', 'Endpoints importados do OpenAPI/Swagger'],
        'integration.endpoint_contract_updated' => ['integration', 'Contrato do endpoint atualizado pela importação'],
        'integration.endpoint_saved' => ['integration', 'Endpoint de integração salvo'],
        'integration.endpoint_deleted' => ['integration', 'Endpoint de integração removido'],
        'integration.endpoint_tested' => ['integration', 'Endpoint de integração testado'],
        'integration.binding_saved' => ['integration', 'Vínculo de operação com endpoint salvo'],
        'integration.binding_created' => ['integration', 'Mapeamento personalizado criado'],
        'integration.binding_deleted' => ['integration', 'Mapeamento personalizado excluído'],
        'integration.execution_reconciled' => ['integration', 'Escrita com resultado incerto reconciliada'],
        // Notificações
        'notification.queued' => ['notification', 'Notificação enfileirada'],
        'notification.sent' => ['notification', 'Notificação enviada'],
        'notification.retry_scheduled' => ['notification', 'Notificação reagendada'],
        'notification.failed' => ['notification', 'Notificação falhou (dead-letter)'],
        'notification.skipped' => ['notification', 'Notificação descartada (sem destinatário)'],
        'notification.manual_retry' => ['notification', 'Notificação reprocessada manualmente'],
        'notification.test_sent' => ['notification', 'E-mail de teste enviado'],
        'notification.teams_sent' => ['notification', 'Notificação enviada ao Teams'],
        'notification.teams_failed' => ['notification', 'Envio ao Teams falhou'],
        'notification.teams_test' => ['notification', 'Mensagem de teste enviada ao Teams'],
        // Identidade
        'auth.login' => ['identity', 'Acesso à aplicação'],
        'auth.login_blocked' => ['identity', 'Acesso bloqueado'],
        'auth.login_failed' => ['identity', 'Tentativa de acesso recusada'],
        'auth.token_rejected' => ['identity', 'Access token Entra recusado pela API'],
        'auth.logout' => ['identity', 'Saída da aplicação'],
        'auth.superadmin_locked' => ['identity', 'SuperAdmin bloqueado por tentativas'],
        'auth.superadmin_password_set' => ['identity', 'Senha do SuperAdmin definida'],
        'auth.superadmin_unlocked' => ['identity', 'SuperAdmin desbloqueado'],
        'auth.superadmin_disabled' => ['identity', 'SuperAdmin desativado'],
        'auth.sessions_revoked' => ['identity', 'Sessões revogadas'],
        'auth.roles_changed' => ['identity', 'Papéis/grupos do usuário alterados'],
        'group.updated' => ['identity', 'Grupo/raia alterado'],
        'group.created' => ['identity', 'Grupo/raia criado'],
        'group.deleted' => ['identity', 'Grupo/raia excluído'],
        'group.archived' => ['identity', 'Grupo/raia arquivado'],
        'group.restored' => ['identity', 'Grupo/raia restaurado'],
        'directory.sync_requested' => ['identity', 'Sincronização do diretório solicitada'],
        'directory.sync_completed' => ['identity', 'Sincronização do diretório concluída'],
        'directory.sync_failed' => ['identity', 'Sincronização do diretório falhou'],
        'directory.sync_blocked' => ['identity', 'Sincronização bloqueada pela trava de segurança'],
        'directory.photo_refresh_requested' => ['identity', 'Atualização de foto do diretório solicitada'],
        'directory.user_created' => ['identity', 'Usuário importado do diretório'],
        'identity.local_user_created' => ['identity', 'Conta local provisionada'],
        'identity.user_category_changed' => ['identity', 'Tipo de usuário alterado'],
        'identity.local_user_activated' => ['identity', 'Conta local ativada'],
        'identity.google_user_created' => ['identity', 'Conta Google Workspace cadastrada'],
        'identity.local_user_disabled' => ['identity', 'Conta local desativada'],
        'identity.local_invitation_issued' => ['identity', 'Convite de conta local emitido'],
        'identity.local_password_reset_requested' => ['identity', 'Recuperação de senha local solicitada'],
        'identity.local_password_reset' => ['identity', 'Senha de conta local redefinida'],
        'identity.local_group_member_added' => ['identity', 'Membro adicionado manualmente ao grupo'],
        'identity.local_group_member_removed' => ['identity', 'Vínculo manual de grupo removido'],
        'identity.entra_import_member_removed' => ['identity', 'Vínculo importado do Entra removido'],
        'identity.group_members_imported' => ['identity', 'Membros importados do grupo do Entra'],
        'identity.group_member_excluded' => ['identity', 'Vínculo de grupo bloqueado localmente'],
        'identity.group_member_restored' => ['identity', 'Vínculo de grupo restaurado'],
        'identity.manual_role_assigned' => ['identity', 'Papel atribuído manualmente'],
        'identity.manual_role_removed' => ['identity', 'Atribuição manual de papel removida'],
        'directory.user_disabled' => ['identity', 'Usuário desativado pelo diretório'],
        'directory.user_roles_changed' => ['identity', 'Papéis do usuário alterados pelo diretório'],
        'directory.mapping_created' => ['identity', 'Mapeamento de grupo criado'],
        'directory.mapping_updated' => ['identity', 'Mapeamento de grupo alterado'],
        'directory.mapping_deleted' => ['identity', 'Mapeamento de grupo removido'],
        // Configurações
        'settings.updated' => ['settings', 'Configuração alterada'],
        'settings.validated' => ['settings', 'Configuração validada/testada'],
        'settings.activated' => ['settings', 'Configuração ativada'],
        'settings.disabled' => ['settings', 'Configuração desabilitada'],
        'settings.secret_updated' => ['settings', 'Segredo de integração substituído'],
        'docs.page_published' => ['docs', 'Página da Base de conhecimento publicada'],
        'docs.page_restored' => ['docs', 'Página da Base de conhecimento restaurada'],
        'docs.page_created' => ['docs', 'Página da Base de conhecimento criada'],
        'docs.page_deleted' => ['docs', 'Página da Base de conhecimento apagada'],
        'docs.page_moved' => ['docs', 'Página da Base de conhecimento movida ou renomeada'],
        'docs.collection_changed' => ['docs', 'Documentação da Base de conhecimento alterada'],
        'docs.asset_uploaded' => ['docs', 'Imagem da Base de conhecimento enviada'],
        'docs.shortcuts_changed' => ['docs', 'Atalhos da Base de conhecimento alterados'],
        'branding.asset_uploaded' => ['settings', 'Imagem de marca enviada'],
        'branding.updated' => ['settings', 'Identidade visual aplicada'],
        'branding.reset' => ['settings', 'Identidade visual restaurada ao padrão'],
        // Relatórios
        'backup.requested' => ['backup', 'Backup solicitado'],
        'backup.completed' => ['backup', 'Backup concluído'],
        'backup.failed' => ['backup', 'Operação de backup falhou'],
        'backup.deleted' => ['backup', 'Backup apagado'],
        'backup.key_generated' => ['backup', 'Chave de recuperação confirmada'],
        'backup.restore_requested' => ['backup', 'Restauração solicitada'],
        'backup.restored' => ['backup', 'Backup restaurado'],
        'backup.restore_failed' => ['backup', 'Restauração falhou'],
        'backup.restore_undone' => ['backup', 'Restauração desfeita'],
        'backup.restore_tested' => ['backup', 'Teste de restauração concluído'],
        'backup.safe_mode_released' => ['backup', 'Sistema liberado após restauração'],
        'report.requested' => ['report', 'Relatório solicitado'],
        'report.generated' => ['report', 'Relatório gerado'],
        'report.failed' => ['report', 'Geração de relatório falhou'],
        'report.downloaded' => ['report', 'Relatório baixado/visualizado'],
        'report.printed' => ['report', 'Relatório enviado para impressão'],
        'report.expired' => ['report', 'Arquivo de relatório expirado'],
        'report_schedule.created' => ['report', 'Agendamento de relatório criado'],
        'report_schedule.updated' => ['report', 'Agendamento de relatório alterado'],
        'report_schedule.paused' => ['report', 'Agendamento de relatório pausado'],
        'report_schedule.resumed' => ['report', 'Agendamento de relatório retomado'],
        'report_schedule.run' => ['report', 'Relatório agendado enviado'],
        'report_template.created' => ['report', 'Modelo de relatório criado'],
        'report_template.activated' => ['report', 'Modelo de relatório ativado'],
        // Auditoria
        'audit.exported' => ['audit', 'Trilha de auditoria exportada'],
        'audit.retention_purged' => ['audit', 'Expurgo de retenção executado'],
    ];

    public static function category(string $action): string
    {
        return self::EVENTS[$action][0] ?? 'runtime';
    }

    public static function label(string $action): string
    {
        return self::EVENTS[$action][1] ?? $action;
    }

    public static function known(string $action): bool
    {
        return isset(self::EVENTS[$action]);
    }

    /** @return list<array{key:string,label:string,category:string}> */
    public static function describe(): array
    {
        $out = [];
        foreach (self::EVENTS as $key => [$category, $label]) {
            $out[] = ['key' => $key, 'label' => $label, 'category' => $category];
        }

        return $out;
    }
}
