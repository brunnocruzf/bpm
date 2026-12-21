# Matriz requisito → teste

Legenda: ✅ coberto por teste automatizado · 🟡 coberto parcialmente/manual · ⏳ pendente (depende de decisão/contrato).

| Requisito (seção da especificação) | Evidência | Status |
|---|---|---|
| §4.3 Novo fluxo cria fluxo + versão draft + Etapa 1 + formulário + Início→Etapa 1→Fim em uma transação | `FlowAuthoringTest::test_new_flow_creates_draft_first_human_stage_linked_form_and_initial_path_atomically`, `::test_flow_creation_rolls_back_completely_on_failure` | ✅ |
| §4.3 Adicionar etapa humana cria form; gateway/timer/integração não cria form órfão; manter ≥1 tarefa humana | `FlowAuthoringTest::test_adding_stages_links_forms_only_to_human_tasks` | ✅ |
| §4.2/§10 Builder sem JavaScript livre; HTML/URLs perigosos; fontes externas; keys válidas | `FormioSchemaSanitizerTest` (11 testes) | ✅ |
| §4.2 Condições em lista branca (sem JUEL/SpEL livre) e escape de literais | `ConditionCompilerTest` (9 casos) + validado no Flowable real | ✅ |
| §4.3 item 6 Validação: form válido, responsável, rotas, campos referenciados, caminho até o fim | `FlowAuthoringTest::test_validation_reports_actionable_problems_and_blocks_publication`, `::test_gateway_conditions_must_reference_existing_fields` | ✅ |
| §4.4 Publicação congela versão; artefatos imutáveis; nova versão por clone | `FlowAuthoringTest::test_form_is_sanitized_and_published_versions_are_immutable` | ✅ |
| §4.4 Gateway exclusivo com condição na única saída bloqueia a publicação; saída única sem condição continua publicável | `FlowAuthoringTest::test_publish_blocks_a_single_gateway_exit_with_condition` | ✅ |
| §4.4 Editor distingue falha de implantação e mostra motivo seguro | `FlowAuthoringTest::test_version_endpoints_report_only_the_latest_deploy_and_a_safe_error`, `apps/web/src/views/FlowEditorView.spec.ts` | ✅ |
| §4.2 Import/export BPMN com recusa de elementos não suportados; preserva forms | `FlowAuthoringTest::test_bpmn_export_and_import_round_trip_preserves_forms_and_rejects_unsupported_elements` | ✅ |
| §3.3 Outbox/idempotência/reconciliação sem duplicar instância | `RuntimeTest::test_lost_start_response_is_reconciled_without_duplicating_the_instance` | ✅ |
| §3.3 Resposta perdida na conclusão reconciliada pelo histórico | `RuntimeTest::test_lost_complete_response_is_reconciled_from_history` | ✅ |
| §9 Idempotency-Key obrigatória e replay | `RuntimeTest::test_start_requires_idempotency_key_and_replays_same_response` | ✅ |
| §5 Número IRR sequencial/ano sem MAX+1 | `RuntimeTest::test_instance_numbers_are_sequential_per_year`, `SubmissionProcessorTest::test_sequence_is_allocated_once_and_kept_on_revision` | ✅ |
| §13 Concorrência: dois usuários na mesma tarefa → conflito controlado | `RuntimeTest::test_concurrent_claim_and_double_completion_are_rejected_with_conflict` | ✅ |
| §13 Usuário sem grupo não lista/abre/completa instância alheia por troca de ID | `RuntimeTest::test_users_outside_the_group_cannot_view_or_complete_tasks_by_id` | ✅ |
| §8.3 Validação servidor-side; condicionais obrigatórios; campos automáticos readOnly | `SubmissionProcessorTest` (7 testes) | ✅ |
| §7.3 Lookup AX: não encontrado/indisponível sem perder dados; snapshot da origem | `SubmissionProcessorTest::test_lookup_*` | ✅ |
| §8.3/§10 Anexos: extensão/MIME/permissão; URL assinada; anexo de outro usuário recusado | `RuntimeTest::test_attachments_validate_type_and_require_authorization_to_download` | ✅ |
| §6.1 JWT Entra: assinatura, audience, tenant, issuer, scope, expiração, alg confusion; oid+tid | `EntraAuthTest` (3 testes) | ✅ |
| §9 RFC 7807 + correlation ID; 401 sem redirecionamento | `RuntimeTest::test_problem_details_and_correlation_id_on_errors`, `::test_unauthenticated_api_requests_get_401_even_without_json_accept_header` | ✅ |
| §13 PO 159: abertura, 06 Sim→07/08→09→11, 24/26/27/28 com Comitê e revisão do RACF (histórico imutável), 29 paralelismo, 30 com múltiplas ações, validação negativa e reenvio, 30.1 bloqueio até concluir ações + evidência, 30.2 eficaz, 33 devolução, 45/46 sem NF espelho, integração AX (service task), 40, 41 FOB com timer, 44, sincronização e fim | `Po159EndToEndTest` contra Flowable 7.2 real (94 asserções) | ✅ |
| §13 Demais ramos 33–47 (garantia TMSA tipo 01/03/09, garantia fornecedor → 39, NF espelho Sim → 47, CIF) | Roteamento coberto pelo validador e pelo BPMN; cenário E2E dedicado pendente | 🟡 |
| §13 30.3 loop com limite (6 ciclos) e timer P30D | Modelado; teste com duração reduzida pendente | 🟡 |
| §13 Virada de ano, anexo infectado (ClamAV real), logs sem PII | Sequência por ano implementada; demais em homologação | ⏳ |
| §13 Backup e restauração | `BackupTest` · `deploy/docker/tests/backup-e2e.mjs` (ver a seção Backup e recuperação) | ✅ |
| §7 Contratos AX reais (AIF/WCF ou façade REST) | Transportes não configurados de propósito | ⏳ |
| §6.2 Autenticação do fornecedor externo | Decisão pendente | ⏳ |

## Customizações fase 2 (`.github/copilot/references/BPMN_TMSA_customs_1.md`)

| Requisito | Evidência | Status |
|---|---|---|
| §2 Menu Configurações só para autorizados; Gates por permissão (configuração, processos, auditoria leitura/exportação, relatórios) | `AuthorizationAndAuditTest::test_settings_require_settings_manage_permission_on_the_server`, `::test_audit_read_and_export_have_separate_permissions_and_no_write_routes` | ✅ |
| §3.1 Login: só parâmetros públicos, URIs seguras, tenant multi-tenant recusado | `EntraLoginSettingsTest::test_only_non_secret_parameters_with_safe_values_are_accepted` | ✅ |
| §3.1 Ativação somente após descoberta OIDC + teste de token (audience/expiração), config efetiva usada pelo resource server; alteração exige nova validação | `EntraLoginSettingsTest::test_activation_requires_real_discovery_and_token_test`, `::test_discovery_reports_unknown_tenant` | ✅ |
| §11 Token Entra: issuer/audience/tenant/expirado/claim inválida | `EntraAuthTest` + `EntraLoginSettingsTest` | ✅ |
| §3.2 Carga inicial paginada (nextLink), deltaLink só ao fim, escopo por grupos, guests/desabilitados excluídos, cursor não serializado | `DirectorySyncTest::test_initial_paginated_load_imports_scope_and_saves_delta_link_only_at_the_end` | ✅ |
| §3.2 Delta: tombstones (@removed) desativam sem apagar, membership removida, sem duplicatas (tenant+oid) | `DirectorySyncTest::test_delta_round_uses_delta_link_disables_removed_users_and_removes_memberships_without_deleting` | ✅ |
| §3.2 429/Retry-After · consentimento ausente · credencial inválida · cursor expirado (410) · falha no meio + retomada idempotente | `DirectorySyncTest::test_throttling_respects_retry_after`, `::test_missing_consent_and_invalid_credential_fail_without_advancing_cursor`, `::test_expired_delta_token_triggers_controlled_full_reload`, `::test_failure_mid_round_keeps_checkpoint_and_resume_is_idempotent` | ✅ |
| §3.2 Falha parcial não desativa em massa (trava); prévia sem persistência; repetição idempotente | `DirectorySyncTest::test_mass_disable_is_blocked_by_safety_threshold`, `::test_preview_computes_plan_without_persisting_anything`, `::test_requests_are_idempotent_while_a_run_is_active` | ✅ |
| §3.2 Grupo sem mapeamento não concede papel; privilegiado exige confirmação | `DirectorySyncTest::test_role_mapping_is_explicit_and_privileged_roles_need_confirmation` | ✅ |
| §3.2 Graph só no backend (links fora do Graph recusados; SPA sem Graph/token endpoint; CSP) | `DirectorySyncTest::test_graph_client_only_follows_links_inside_microsoft_graph`, `apps/web/src/security/boundaries.spec.ts` | ✅ |
| §3.2 Teste de conexão lê permissões reais do token; mock local | `DirectorySyncTest::test_connection_test_checks_real_token_permissions`, `::test_mock_directory_transport_works_for_local_demo` | ✅ |
| §4 Validação por provedor; Mailpit recusado em produção; anti-SSRF (metadata, privada, porta, sem TLS) | `EmailSettingsTest::test_validation_depends_on_provider_type`, `::test_mailpit_is_refused_in_production`, `::test_host_policy_blocks_ssrf_targets_and_plaintext` | ✅ |
| §4 Segredo criptografado, mascarado, ausente de resposta/log/auditoria/revisões | `EmailSettingsTest::test_secret_is_encrypted_masked_and_never_returned_or_logged`, `SupportUnitsTest::test_secret_store_encrypts_rotates_and_reads_mounted_files_only_inside_dir` | ✅ |
| §4 TLS failure com código sanitizado; teste de envio pela fila; retry/backoff; dead-letter; reprocessamento; idempotência; correlation ID | `EmailSettingsTest::test_connection_test_reports_tls_failure_with_sanitized_code`, `::test_test_email_goes_through_outbox_and_confirms_result`, `::test_transient_failures_retry_with_backoff_then_dead_letter_and_manual_retry`, `::test_permanent_failure_goes_straight_to_dead_letter` | ✅ |
| §4/§11 Mailpit em dev sem envio externo | Validado no Compose (Configurações → E-mail → Enviar teste; mensagem no Mailpit com Message-ID determinístico) | 🟡 manual |
| §7 Notifica só a etapa ativada pelo engine (gateway), nunca antes da confirmação, sem duplicar; toggle desligado não envia; falha de e-mail não afeta a tarefa; sem destinatário não vaza | `StageNotificationTest` (6 testes) | ✅ |
| §7 Template fechado (placeholders, sem código), prévia para designer, destinatários/teste só admin | `StageNotificationTest::test_template_rejects_unknown_placeholders_and_code`, `SupportUnitsTest::test_notification_template_is_closed_and_escaped` | ✅ |
| §5 Upload seguro (SVG/poliglota/tamanho/dimensão), recodificação, público só após aplicar; contraste WCAG; reset; diff auditado | `BrandingTest` (3 testes), `apps/web/src/composables/contrast.spec.ts` | ✅ |
| §6 Append-only (model + trigger), redação de segredos/tokens/PEM/deltatoken, catálogo tipado, diff e causalidade, retenção com arquivo | `AuthorizationAndAuditTest` (7 testes) + verificação no PostgreSQL do Compose | ✅ |
| §8 Relatório de uma etapa, várias e completo; snapshot; sensível mascarado; schema histórico | `ReportsTest::test_single_stage_multiple_stages_and_full_report`, `::test_snapshot_of_submission_and_markers_for_empty_hidden_and_sensitive_fields`, `::test_historical_schema_is_used_even_after_form_changes` | ✅ |
| §8 PDF (preview/impressão), CSV/XLSX, fuso de negócio, idempotência, artefato expirado, link não autorizado, download auditado | `ReportsTest::test_pdf_generation_preview_print_and_audited_download`, `::test_operational_reports_in_pdf_csv_xlsx_respect_permission_and_timezone`, `::test_expired_artifact_is_gone`, `::test_idempotent_request_and_validation`, `::test_csv_neutralizes_formula_injection` | ✅ |
| §8.1 Contrato Carbone (payload/headers), template inválido (macro, vínculo externo, hash), timeout; token de serviço por arquivo ou ambiente | `ReportsTest::test_carbone_contract_template_validation_and_timeout` | ✅ |
| §8.1 Carbone selecionável sem trava de licença; estado reflete o serviço da plataforma | `ReportsTest::test_carbone_can_be_selected_without_license_ceremony_and_the_status_reflects_the_platform` | ✅ |
| §8.1 Teste integrado com o container do Carbone | Verificação manual (perfil `carbone`, "Testar serviço Carbone") | 🟡 manual |
| §11 E2E no navegador (configurações, marca, e-mail, diretório mock, notificação no editor, relatório PDF, auditoria) | Executado com Playwright (MCP) contra o Compose; não há suíte Playwright automatizada no repositório | 🟡 manual |

## Tela de login — Entra ID, usuário local, visitante e SuperAdmin (ADR-0015/0022; guia `docs/acesso/README.md`)

| Requisito | Evidência | Status |
|---|---|---|
| `/login` mostra só Microsoft e usuário local, mesmo com visitante, demonstração externa e SuperAdmin habilitados | `apps/web/src/views/LoginView.spec.ts` | ✅ |
| Visitante em `/demo`: perfis fictícios na instância de demonstração; numa base oficial abre a demonstração separada (só http/https); sem configuração, explica | `LoginView.spec.ts`, `apps/web/src/auth/auth.spec.ts` | ✅ |
| SuperAdmin em `/superadmin` com formulário só quando habilitado para a rede; endereços antigos redirecionam | `LoginView.spec.ts`, `apps/web/src/router.ts` | ✅ |
| Cada método volta à própria tela ao sair ou expirar; só a instância `demo` abre em `/demo` | `auth.spec.ts`, `LoginMethodsTest::test_only_the_dedicated_demo_instance_opens_on_the_visitor_page` | ✅ |
| Base que aponta para a demonstração (`BPM_DEMO_URL`) recusa o visitante mesmo com `BPM_AUTH_DRIVER=dev` (valor inválido também) | `LoginMethodsTest::test_instance_pointing_to_the_demo_never_accepts_visitors` | ✅ |
| Instância `demo` recebe perfis, raias, PO 159 e fluxos fictícios, com auditoria própria; outra organização começa vazia | `DemoEnvironmentTest` | ✅ |
| Demonstração sem agente de backup nem `docker-gate`; `reset` só para a demonstração | `docker compose config` com `.env.demo.example` (`replicas: 0`); `orgs.sh reset` recusa outra instância | 🟡 manual |
| Métodos simultâneos refletidos em `/public/auth-config`; `demoUrl` só http(s); visitante 404 quando desabilitado | `LoginMethodsTest::test_public_config_reflects_enabled_methods`, `apps/web/src/auth/auth.spec.ts` | ✅ |
| SuperAdmin: senha só por comando (hash), sessão opaca (só hash), `/me` com método, logout revoga, auditoria sem senha/token | `LoginMethodsTest::test_superadmin_login_session_and_logout_are_audited_without_secrets` | ✅ |
| Resposta genérica, bloqueio por falhas consecutivas, desbloqueio; tentativa atribuída a ator não autenticado | `LoginMethodsTest::test_wrong_password_is_generic_and_locks_the_account` | ✅ |
| Limite de tentativas (429) e usuário digitado não armazenado | `LoginMethodsTest::test_typed_unknown_username_is_never_stored_and_attempts_are_rate_limited` | ✅ |
| Método desabilitado invalida sessões; lista de IPs; expiração por inatividade e absoluta; troca de senha revoga; limite de sessões | `LoginMethodsTest::test_disabled_method_ip_allowlist_and_session_expiry`, `::test_new_password_revokes_sessions_and_session_limit_applies` | ✅ |
| Token de visitante nunca alcança SuperAdmin/Entra; perfis listados só fictícios | `LoginMethodsTest::test_demo_tokens_never_reach_superadmin_or_entra_accounts` | ✅ |
| Política de senha; conta de demonstração não é convertida; desativar | `LoginMethodsTest::test_command_validates_password_policy_and_username_collisions` | ✅ |
| Produção recusa visitante e SuperAdmin sem lista de IPs | `LoginMethodsTest::test_production_refuses_demo_and_requires_ip_allowlist_for_superadmin` | ✅ |
| Links institucionais só https/mailto | `LoginMethodsTest::test_login_page_links_accept_only_https_or_mailto` | ✅ |
| Fontes/imagens locais (sem Google Fonts/CDN), senha nunca em storage | `apps/web/src/security/boundaries.spec.ts` | ✅ |
| Layout do protótipo (desktop 1440×900 e mobile 390×844), visitante → app, SuperAdmin (erro genérico, entrada, faixa de sessão, sair) | Playwright (MCP) contra o Compose | 🟡 manual |
| Botão Microsoft com tenant real | Não exercitado (sem autorização para autenticar no tenant); MSAL inicializa com a configuração ativada | ⏳ |

## Logs das integrações (e-mail e Entra ID)

| Requisito | Evidência | Status |
|---|---|---|
| Histórico de testes (não só o último), etapas com duração, cada tentativa de entrega com código/explicação, filtros, busca, sem senha/corpo | `IntegrationLogTest::test_email_log_keeps_every_test_and_each_delivery_attempt_with_explanations` | ✅ |
| Paginação exata entre fontes (sem perder/repetir) | `IntegrationLogTest::test_email_log_paginates_across_sources_without_losing_or_repeating_entries` | ✅ |
| Importação com log por etapa; falha com código + explicação; token Entra recusado auditado (deduplicado, sem token); filtro login × importação; somente settings.manage; segredos ausentes | `IntegrationLogTest::test_entra_log_shows_sync_steps_rejected_tokens_and_respects_permissions` | ✅ |
| Componente de log (lista, expandir explicação/tentativas, filtros) | `apps/web/src/components/settings/IntegrationLog.spec.ts` | ✅ |
| Telas E-mail, Entra login e Entra importação exibindo o log com dados do ambiente | Playwright (MCP) contra o Compose, somente leitura | 🟡 manual |

## Catálogo de integrações REST / API do AX (ADR-0016)

| Requisito | Evidência | Status |
|---|---|---|
| Importação do OpenAPI: prévia (novo/alterado/inalterado), alertas (resposta não documentada, senha na query), seleção, endpoints desabilitados, corpo e resposta documentada importados | `IntegrationCatalogTest::test_openapi_preview_apply_and_contract_drift` | ✅ |
| Reimportação preserva nome/constantes; `bpm:openapi-check` só marca contrato alterado | idem | ✅ |
| Credencial nunca como constante; parâmetro de caminho obrigatório; saída inferida de exemplo sem guardar valores; sensível exige confirmação para publicar | `IntegrationCatalogTest::test_endpoint_wizard_rules_and_response_inference_never_store_real_values` | ✅ |
| Consulta `api:<id>` e vínculo da consulta fixa (`supplier`) chamando a API com token de login em cache; log mascarado; vínculo com endpoint desligado falha (sem MOCK silencioso) | `IntegrationCatalogTest::test_published_lookup_and_bound_operation_call_the_api_with_cached_login_token` | ✅ |
| Escrita exige aprovação; idempotente (não repete POST); timeout após envio = incerto → reconciliação; teste de escrita só com confirmação e nunca em produção | `IntegrationCatalogTest::test_writes_need_approval_are_idempotent_and_uncertain_results_require_reconciliation` | ✅ |
| Anti-SSRF (IP interno não declarado, metadata, credencial na URL), redirecionamento não seguido, permissões | `IntegrationCatalogTest::test_target_policy_permissions_and_redirects` | ✅ |
| Métodos de autenticação (Bearer com/sem prefixo, chave em cabeçalho com prefixo, Basic, OAuth2 client credentials) e teste de conexão com verificação real (não verificado sem caminho; 401 → credencial recusada); nenhum segredo devolvido | `IntegrationCatalogTest::test_authentication_methods_send_the_right_header_and_the_connection_test_verifies_for_real` | ✅ |
| Excluir fluxo nunca publicado (confirmação, cascata, auditoria) e descartar rascunho de fluxo publicado; publicado nunca é excluído | `FlowAuthoringTest::test_draft_flow_can_be_deleted_and_draft_version_discarded_but_published_versions_never` | ✅ |
| Prévia com o Swagger real da API do AX (v1 68 operações, v2 6) | Execução de leitura no container (sem gravar) | 🟡 manual |
| Chamadas reais a endpoints do AX | Não executadas (sem autorização/credencial de homologação) | ⏳ |

## Contas locais e gestão de usuários (ADR-0017)

| Requisito | Evidência | Status |
|---|---|---|
| Conta local criada pendente, ativada pelo convite de uso único, sessão por cookie HttpOnly | `LocalIdentityTest::test_admin_invitation_activation_login_cookie_and_logout` | ✅ |
| Reenviar o convite não permite ativar conta que nunca o aceitou (`activated_at`); conta que aceitou pode ser desativada e reativada | `LocalIdentityTest::test_resending_the_invitation_does_not_allow_activating_an_account_that_never_accepted_it` · `::test_an_account_that_accepted_the_invitation_can_be_disabled_and_reactivated_by_the_admin` | ✅ |
| Remover membro de grupo/raia vindo do Entra/mapeamento (bloqueio local, auditado, só `settings.manage`, Entra intacto) e restaurar | `LocalIdentityTest::test_admin_can_remove_a_member_whose_access_comes_from_entra_and_the_block_survives_logins_and_can_be_restored` | ✅ |
| Remoção de vínculo manual + diretório, manual-only sem bloqueio residual, adicionar manualmente desfaz o bloqueio | `LocalIdentityTest::test_removing_a_manual_plus_directory_member_removes_both_and_a_manual_only_member_leaves_no_block` | ✅ |
| Membro legado/demonstração removível; seed de desenvolvimento respeita o bloqueio; SuperAdmin recusado; papéis intactos | `LocalIdentityTest::test_a_legacy_demo_member_can_be_removed_and_the_dev_seed_keeps_the_block_but_the_emergency_account_cannot` | ✅ |
| Bloqueio local sobrevive a sincronização completa e delta com recálculo real, sem escrita no Entra | `DirectorySyncTest::test_a_locally_blocked_group_membership_survives_full_and_delta_syncs_and_does_not_touch_the_directory_source` | ✅ |
| Diálogo de membros: origem legível, "Remover do grupo" para qualquer origem, lista de removidos com "Restaurar", sem permissão não há ações | `apps/web/src/views/admin/AdminGroupsView.spec.ts` | ✅ |
| Tipo de usuário (fornecedor/cliente/interno) obrigatório e validado na criação | `LocalIdentityTest::test_user_category_is_required_and_validated_on_creation` | ✅ |
| Filtro por tipo, alteração só em conta local, auditoria com diff e permissão `settings.manage` | `LocalIdentityTest::test_user_category_can_be_filtered_changed_for_local_accounts_only_and_is_audited` | ✅ |
| Facetas e filtros de integração (convite pendente/expirado, bloqueio, convidado, só login); detalhe da conta local sem IP/hash e da atividade paginada; 403 sem permissão | `LocalIdentityTest::test_facets_attention_filters_and_local_integration_details_without_sensitive_data` | ✅ |
| Detalhe Entra (grupos importados, o que cada um concede, estado do sync) lido só do banco, sem chamar o Graph | `DirectorySyncTest::test_user_detail_exposes_entra_integration_groups_grants_and_sync_state_from_the_database` | ✅ |
| Aba Usuários em 3 colunas: busca com debounce no servidor, seleção grava `?user`, painel de integração, tipo de usuário obrigatório, sem permissão não chama a API | `apps/web/src/components/admin/users/UsersWorkspace.spec.ts` | ✅ |
| Layout em 3 colunas, Drawer em telas médias/pequenas e foco/Esc | Verificação manual com Playwright (MCP) contra o Compose | 🟡 manual |

## Foto do Entra ID (ADR-0013)

| Requisito | Evidência | Status |
|---|---|---|
| Miniatura quadrada em WebP, validada pelo conteúdo e gravada em disco privado | `UserPhotoTest::test_photo_is_downloaded_resized_to_a_square_webp_and_stored_privately` | ✅ |
| Etag igual não baixa de novo; etag novo troca o arquivo e apaga o antigo | `UserPhotoTest::test_same_etag_does_not_download_again_and_a_new_etag_replaces_the_file` | ✅ |
| Sem foto (404) → ausente; foto removida apaga o arquivo | `UserPhotoTest::test_user_without_photo_is_marked_absent_and_a_removed_photo_deletes_the_file` | ✅ |
| Conteúdo inválido ou grande demais é recusado sem gravar | `UserPhotoTest::test_invalid_or_oversized_content_is_rejected_without_storing` | ✅ |
| Lote para em throttling e só pega usuários Entra ativos do tenant; prévia do sync não toca em fotos | `UserPhotoTest::test_batch_stops_on_throttling_and_only_picks_active_entra_users_of_the_sync_tenant` · `::test_preview_never_touches_photos_and_users_without_recent_activity_are_skipped` | ✅ |
| Atualização no login só é enfileirada (Entra, recurso ligado, verificação vencida); nunca chama o Graph na requisição | `UserPhotoTest::test_login_refresh_is_only_queued_for_entra_users_when_enabled_and_stale` | ✅ |
| Desligar o recurso para de servir e apaga as fotos; usuário inativo não é consultado | `UserPhotoTest::test_turning_the_feature_off_stops_serving_and_purges_stored_photos` | ✅ |
| `/me/photo` só serve a própria foto, com cabeçalhos seguros e ETag; admin exige `settings.manage` | `UserPhotoTest::test_me_photo_serves_only_the_own_photo_with_safe_headers_and_conditional_requests` | ✅ |
| Atualização pelo administrador autorizada e auditada; detalhe e lista expõem o estado da foto, sem bytes na auditoria | `UserPhotoTest::test_admin_refresh_is_authorized_audited_and_the_detail_exposes_photo_state` | ✅ |
| Diretório fictício serve fotos geradas (nunca de pessoas reais) | `UserPhotoTest::test_mock_transport_serves_generated_photos_and_404_for_the_others` | ✅ |
| Avatar do topo: baixa a foto só quando a versão muda, revoga a URL e volta às iniciais | `apps/web/src/stores/session.spec.ts` | ✅ |

## Armazenamento de anexos em Azure Blob (ADR-0018)

| Requisito | Evidência | Status |
|---|---|---|
| Assinatura Shared Key conforme a especificação (exemplo documentado, `Content-Length` zero, emulador) | `SharedKeySignerTest` | ✅ |
| Validação (conta, contêiner, prefixo, chave base64), anti-SSRF e emulador/produção | `AttachmentStorageSettingsTest::test_validation_ssrf_and_production_guards` | ✅ |
| Chave somente escrita, nunca em resposta, revisão, auditoria ou log; estado por completude | `AttachmentStorageSettingsTest::test_status_follows_completeness_and_secret_is_write_only_and_never_logged` | ✅ |
| Teste real grava, lê e apaga e relata cada etapa; falhas viram códigos estáveis; limpeza após falha | `AttachmentStorageSettingsTest::test_connection_test_really_writes_reads_and_deletes_and_reports_each_step` · `::test_connection_test_failures_become_stable_codes_and_no_secret_leaks` | ✅ |
| Ativação exige teste aprovado na mesma versão; editar não troca o destino em vigor | `AttachmentStorageSettingsTest::test_activation_requires_a_passing_test_on_the_same_version_and_editing_keeps_the_active_target` | ✅ |
| Novos anexos vão ao Azure, antigos seguem legíveis, voltar ao padrão mantém os do Azure | `AttachmentStorageSettingsTest::test_new_uploads_go_to_azure_old_ones_stay_readable_and_deactivating_returns_to_the_platform_disk` | ✅ |
| Rotação mantém o destino; outro contêiner cria destino novo | `AttachmentStorageSettingsTest::test_key_rotation_keeps_the_target_and_a_different_container_creates_a_new_one` | ✅ |
| Falha de upload = 503 sem fallback; limpeza de órfãos sobrevive a destino quebrado | `AttachmentStorageSettingsTest::test_upload_failure_is_a_503_without_falling_back_and_cleanup_survives_a_broken_target` | ✅ |
| Assinatura, adaptador e prefixo contra o Azurite real | `tests/Integration/AzuriteBlobTest.php` (com `AZURITE_IT_ENDPOINT`) | ✅ |
| Tela: chave nunca preenchida, "Ativar" depende do teste da versão; SPA não fala com o Azure | `AttachmentStorageSettings.spec.ts` · `boundaries.spec.ts` | ✅ |
| Teste/ativação com conta real do Azure | Não executado (sem autorização/credencial) | ⏳ |
| Atribuição dinâmica: substituto vence o gestor; só o responsável vê, conclui e recebe e-mail | `TaskAssignmentTest::test_the_substitute_wins_over_the_manager_and_only_the_assignee_sees_the_task` | ✅ |
| Referências ficam na instância, fora do payload, do engine e do navegador | `TaskAssignmentTest::test_references_reach_the_instance_but_not_the_payload_the_engine_or_the_browser` | ✅ |
| Responsável indisponível cai no grupo de contingência, com o motivo na auditoria | `TaskAssignmentTest::test_a_person_who_became_unavailable_falls_back_to_the_stage_group` | ✅ |
| Tarefa direta não volta a grupo, mas pode ser reatribuída a usuário elegível | `TaskAssignmentTest::test_a_directly_assigned_task_cannot_be_released_but_can_be_reassigned` | ✅ |
| A regra sobrevive a salvar a etapa, criar nova versão e reimportar o BPMN; campo digitado é recusado | `TaskAssignmentTest::test_the_rule_survives_saving_a_new_version_and_the_bpmn_round_trip` · `test_the_validator_refuses_invalid_rules` | ✅ |
| FOR-784: abertura recusada sem aprovador elegível; solicitante não pula o gestor; gestor real vai ao RH; correção volta ao solicitante | `For784FlowTest` | ✅ |
| Fim com terminate mantém o resultado de negócio; só cancelamento real ou fim "cancelado" cancelam | `For784FlowTest::test_the_end_keeps_the_business_result_and_only_a_real_cancellation_cancels` · `For784EndToEndTest` (com `FLOWABLE_IT_URL`) | ✅ |
| Tela: modos de "Quem executa?", devolver ao grupo e reatribuir | `StageSettings.spec.ts` · `TaskView.spec.ts` · `ReassignDialog.spec.ts` | ✅ |

## Backup e recuperação (ADR-0021)

| Requisito | Evidência | Situação |
|---|---|---|
| Chave de recuperação: mostrada uma vez, só a pública fica guardada, não entra por PUT, sem rastro em auditoria | `BackupTest::test_the_recovery_key_is_returned_once_and_only_its_public_part_is_stored` · `test_the_public_key_cannot_be_set_through_the_settings_endpoint` | ✅ |
| Agendamentos diário, semanal e mensal no fuso configurado, uma execução por horário, alerta de atraso | `BackupTest::test_slots_follow_the_configured_timezone_and_clamp_to_the_month` · `test_the_tick_creates_each_slot_once_and_waits_for_the_recovery_key` · `test_an_overdue_schedule_alerts_the_admins_once_a_day` | ✅ |
| Partes criptografadas, manifesto por último, bpm_app antes de flowable, falha não deixa backup pela metade | `BackupTest::test_a_backup_encrypts_every_part_and_writes_the_manifest_last` · `test_a_failed_dump_leaves_no_backup_and_releases_the_pause` | ✅ |
| Azure: blocos, faixas e listagem; falha mantém o backup no servidor; catálogo refeito do Azure | `BackupTest::test_azure_upload_failure_keeps_the_backup_on_the_server_and_can_be_retried` · `test_the_catalog_is_rebuilt_from_azure_when_the_database_forgot_it` · `AzuriteBlobTest` (com `AZURITE_IT_ENDPOINT`) | ✅ |
| Retenção: limite por agendamento, nunca o mais recente nem a única cópia; imagem uma vez por digest | `BackupTest::test_retention_keeps_the_limit_and_never_the_only_copy_or_the_latest` · `test_full_scope_saves_config_and_images_once_per_digest` | ✅ |
| Restauração recusada sem confirmação, com chave errada, com parte corrompida, manifesto trocado, versão mais nova ou outra organização | `BackupTest::test_restore_is_refused_without_confirmation_or_with_the_wrong_key` · `test_a_corrupted_part_is_refused_before_anything_changes` · `test_a_changed_manifest_is_refused` · `test_a_backup_from_a_newer_version_or_another_organization_is_refused` | ✅ |
| Falha na carga não toca nos dados em uso; falha depois da troca volta aos bancos antigos; queda do agente retoma pelo diário | `BackupTest::test_a_load_failure_keeps_the_data_in_use_and_never_enters_maintenance` · `test_a_failure_after_the_swap_rolls_back_and_restarts_everything` · `test_recover_after_a_crash_past_the_swap_goes_back_to_the_old_databases` | ✅ |
| Comandos pendentes reconciliam antes de reenviar; auditoria posterior arquivada; desfazer e liberar | `BackupTest::test_restore_swaps_both_databases_and_lands_in_safe_mode` · `test_undo_returns_to_the_previous_databases` · `test_release_decides_the_pending_emails_and_drops_the_old_databases` | ✅ |
| Manutenção sem banco; modo seguro só para administradores; integrações e e-mails pausados | `BackupTest::test_maintenance_answers_without_the_database_and_blocks_everything_else` · `test_safe_mode_lets_only_settings_managers_in` · `test_the_pause_holds_engine_traffic_and_safe_mode_holds_external_effects` | ✅ |
| Filtro do Docker: libera só a lista e nega o resto, inclusive outra organização | `deploy/docker/tests/docker-gate-test.sh` | ✅ |
| Retomada e desfazer: troca fora do diário, volta repetida, desfazer que falha, cópia de segurança sem retenção, pedido de origem concluído | `BackupTest::test_recover_detects_a_swap_that_the_journal_did_not_record` · `test_the_rollback_can_run_again_after_the_old_databases_are_back` · `test_a_failed_undo_goes_back_to_safe_mode_instead_of_staying_in_maintenance` · `test_the_safety_copy_never_prunes_the_backup_being_restored` · `test_the_restored_history_shows_the_job_that_made_the_backup_as_succeeded` | ✅ |
| Limpeza de imagens conta os manifestos do disco e do Azure, não só o catálogo | `BackupTest::test_image_cleanup_keeps_what_a_manifest_only_in_azure_still_cites` · `test_image_cleanup_keeps_what_a_manifest_only_on_disk_still_cites` | ✅ |
| Ponta a ponta com PostgreSQL, Flowable e Azurite reais, com ensaio de desastre do zero | `deploy/docker/tests/backup-e2e.mjs` | ✅ |
| Recuperação num Docker vazio de Linux (overlay2 e containerd), operador sem root, cofre legível pela API, backup e restauração pelo `docker-gate` | `deploy/docker/tests/dr-linux-test.mjs` | ✅ |
| Telas: confirmação da restauração, chave, avisos, consulta periódica, manutenção | `RestoreDialog.spec.ts` · `RecoveryKeyDialog.spec.ts` · `BackupSettings.spec.ts` · `MaintenanceView.spec.ts` | ✅ |
| Backup e restauração com conta real do Azure | Não executado (sem autorização) | ⏳ |

## Agente de BPMN (N16) — fechamento das fases 0 a 2

Registro de 2026-12-11. O commit `5cd4754` versiona a API B01–B17. Os testes e casos abaixo são referências rastreáveis no candidato. A verificação da execução e do resultado por versão cabe ao ticket `06-qa`. O escopo é regido pela [ADR-0030](../adr/0030-agente-bpmn-ia.md) e pela decisão de fase 3 registrada no [contexto de Produto](../../BPM_PROJECT_CONTEXT.md#15-histórico-deste-documento).

| Requisitos da API | Evidência versionada em `apps/api/tests` |
|---|---|
| B01–B03: medição, avaliação offline e provedor reserva | `Feature/AiAgentMetricsTest.php`, `Feature/AiEvalTest.php`, `Feature/AiFallbackTest.php` |
| B04–B09: etapas, atribuição por campo/regra, campos, remoção, fluxo novo, validação e dados pessoais | `Feature/AiStageOpsTest.php`, `Feature/AiAssigneeTest.php`, `Feature/AiFieldsTest.php`, `Feature/AiRemovalTest.php`, `Feature/AiNewFlowTest.php`, `Feature/AiPersonalDataTest.php`, `Feature/AiAgentTest.php` |
| B10–B13: ferramentas e contexto, autocorreção, memória/foco/modo explicar e custo do contexto | `Feature/AiToolsTest.php`, `Feature/AiSelfCorrectionTest.php`, `Feature/AiAgentTest.php`, `Feature/AiContextCostTest.php`. B12: casos 101–105 em `Fixtures/ai-eval/`. |
| B14–B17: configurações de etapa, decisões e visibilidade, layout/pacote/consulta e modo de aplicação | `Feature/AiStageSettingsTest.php`, `Feature/AiDecisionVisibilityTest.php`, `Feature/AiFormLayoutTest.php`, `Feature/AiAgentTest.php`. B14: casos 111–124 em `Fixtures/ai-eval/`. |

Aceite do SPA conforme o registro de Design de 2026-12-11 em `roadmap-ia/tickets-fechamento/05-evidencia` e `09-f06`. As capturas combinam interface local e respostas simuladas declaradas. A conferência integrada depende da identificação do commit do SPA e da versão efetivamente testada (tickets `04-front`, `06-qa` e `10-aceite`).

| Frente | Situação documentada |
|---|---|
| F01 e F03–F05 | Aceite visual registrado para o escopo revisado. F01 usa o provedor Simulado. Em F03, falha pós-criação simulada e confirmação ao vivo do B08 pendente. F04 e F05 têm estados simulados identificados no ticket. A recaptura do menu do avatar de F05 foi aprovada. |
| F02 | Aceite parcial. Faltam evidências de B05 por regra de decisão e B07 remoção de campo. A conferência ao vivo dos textos do servidor segue pendente. |
| F06 | Protótipo aprovado. Faltam capturas do SPA com B14–B16 e seleção em 390, 820 e 1440 px. Capturas simuladas podem avançar com respostas fiéis ao provedor Simulado e ao OpenAPI. Evidência ao vivo dos quatro cenários B14 (subprocesso, e-mail de etapa, devolução e aprovação múltipla) depende de autorização específica de consumo. |
| F07 | Boards 16–19b aprovados. Preferência pessoal e medição/preços com evidência real. Aplicação/desfazer e variantes de métricas incluem simulações declaradas. |

## N31 — áreas do catálogo (2026-12-09)

| Requisito | Testes | Estado |
|---|---|---|
| Excluir com destino, renomear, autorização, auditoria e rollback; preservar versões e solicitações | `CatalogAreasTest` | Implementado; execução registrada na entrega |
| Snapshot desatualizado recusa alteração; lista antiga não pode deixar fluxos órfãos; editor não revive área | `CatalogAreasTest` | Implementado; execução registrada na entrega |
| Normalizar legados em Outros sem mover exemplo do tour; contagens por estado | `CatalogAreasTest` | Implementado; execução registrada na entrega |
| Pacote com área desconhecida usa Outros | `ProcessPackageTest` | Implementado; execução registrada na entrega |

Comandos: `php artisan test` (API) · `FLOWABLE_IT_URL=... php artisan test --testsuite=Integration` · `npm test` (web) · `node deploy/docker/tests/backup-e2e.mjs` · `node deploy/docker/tests/dr-linux-test.mjs <pasta> 28` · `deploy/docker/tests/docker-gate-test.sh`.

## N07 — API pública e webhooks (2026-12-16)

| Requisito | Evidência automatizada |
|---|---|
| N07-A — contas de serviço, escopos, validade, IP, limite, auditoria e revogação | PHPUnit Feature `PublicApiTest` (autenticação, autorização, revogação, limite por conta) |
| N07-B — abertura, consulta, anexos e conclusão de tarefas de sistema | PHPUnit Feature `PublicApiTest` (formulário obrigatório, idempotência, linha do tempo, anexo e rejeição de etapa humana) |
| N07-C — assinaturas, eventos, segurança da entrega e reenvio | PHPUnit Feature `PublicApiTest` (eventos confirmados com FakeFlowable, filtragem, HMAC, DNS simulado, backoff e dead-letter) |
| N07-D — contrato público | PHPUnit Feature `PublicApiTest` (JSON público corresponde aos paths documentados no OpenAPI) |
| N07-E — configuração e editor | Vitest `PublicApiSettings.spec.ts`, `StageSettings.spec.ts` e `formio.spec.ts` (chave única, revogação, reenvio, tarefa de sistema e bloqueio de campo sensível) |
| N07-F — Swagger UI | Conferência manual em `/swagger.html` conforme `docs/integracoes/api-publica-e-webhooks.md`, com contrato público, credencial fictícia e resposta interceptada em teste |

## N37 — fluxos de documentação, Back-end 1 (2026-12-18)

Escopo desta fatia: tipo de catálogo, `/doc-flows`, XML e documentação, validação, edição exclusiva, histórico e isolamento do engine. Revisões, aprovação, acesso por documento e exportações ficam no Back-end 2.

| Requisito | Evidência automatizada | Estado |
|---|---|---|
| Documento nasce só com rascunho v1, sem etapa, formulário, instância, tarefa ou comando no engine; tipo imutável e catálogos separados | `FlowDocTest::test_create_document_has_only_a_draft_and_never_creates_runtime_entities`, `::test_document_and_executable_catalogs_do_not_leak_into_each_other`, `::test_execution_publication_test_package_and_instance_are_refused_for_documents` | ✅ |
| Autorização por papel no servidor; catálogo, edição de cartão, pin, arquivar/desarquivar e exclusão confirmada | `FlowDocTest::test_roles_are_enforced_on_catalog_draft_and_mutations`, `::test_catalog_update_archive_pin_and_delete_use_docflow_audit_and_confirmation` | ✅ |
| Edição exclusiva, concorrência por `baseDraftVersion`, sincronia XML/descrição, texto simples e referências válidas | `FlowDocTest::test_save_requires_edit_and_current_base_version_then_synchronizes_descriptions`, `::test_plain_text_limits_and_invalid_references_are_rejected` | ✅ |
| XML seguro; colaboração, vários pools e todos os tipos documentáveis aceitos | `FlowDocTest::test_unsafe_or_malformed_xml_is_rejected_without_changing_the_draft`, `::test_xml_accepts_multiple_pools_and_every_documentable_bpmn_type` | ✅ |
| Bloqueios e avisos sem duplicidade, responsável herdado e órfãs com descarte explícito | `FlowDocTest::test_validation_separates_blockers_and_warnings_and_inherits_lane_responsible`, `::test_removed_element_becomes_orphan_and_only_explicit_discard_removes_it` | ✅ |
| Desfazer, refazer, voltar a um ponto e fusão de salvamentos por entidade | `FlowDocTest::test_history_undo_redo_and_restore_cover_profile_elements_and_removed_descriptions`, `::test_consecutive_saves_of_the_same_document_part_merge_for_ten_minutes` | ✅ |
| Áreas contam documentos separadamente e os movem na mesma transação; rollback não apaga documentos | `FlowDocTest::test_catalog_areas_count_and_move_documents_with_the_same_transaction`, `::test_rollback_never_deletes_documents_or_turns_them_into_executable_flows` | ✅ |
| Contrato OpenAPI completo | `apps/api/openapi.yaml` validado com Symfony YAML; 19 caminhos e 15 schemas do módulo | ✅ |
| Backup e restauração | Dump completo do `bpm_app`; agente de Backup confirmou que as duas tabelas entram automaticamente | ✅ |
| Revisões, aprovação, comparação, controle de acesso e exportações | Back-end 2 | ⏳ |
