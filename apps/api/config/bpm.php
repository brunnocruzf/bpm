<?php

/*
|--------------------------------------------------------------------------
| BPM TMSA — configuração do produto
|--------------------------------------------------------------------------
| Nenhum segredo real deve ser versionado aqui. Valores sensíveis vêm do
| ambiente (secret manager / Docker secrets em homologação e produção).
*/

return [

    /*
    | Autenticação da API (métodos simultâneos; ver ADR-0015/0022 e App\Auth\AuthMethods).
    | - Entra ID: access token JWT validado por JWKS (sempre que houver configuração Entra).
    | - Visitante (demonstração, em /demo): "Bearer dev:<username>" só para usuários fictícios. PROIBIDO em
    |   produção e desligado quando BPM_DEMO_URL está definido. BPM_AUTH_DRIVER=dev (legado) ou
    |   BPM_DEMO_LOGIN_ENABLED=true habilitam.
    | - SuperAdmin (em /superadmin): usuário e senha locais (acesso de emergência), desabilitado por padrão.
    */
    'auth' => [
        'driver' => env('BPM_AUTH_DRIVER', 'entra'),

        // Provedor de identidade corporativa DESTA instância (ADR-0042): entra | google | none. Um só por instância;
        // valor desconhecido falha fechado (nenhum provedor corporativo). Conta local e SuperAdmin independem dele.
        'identity_provider' => env('BPM_IDENTITY_PROVIDER', 'entra'),

        // Login Google Workspace: ID token (Google Identity Services) trocado por uma sessão opaca do BPM.
        'google' => [
            'client_id' => env('BPM_GOOGLE_CLIENT_ID'),
            // Domínios do Workspace aceitos (claim hd do ID token), separados por vírgula. Obrigatório com o provedor ligado.
            'allowed_domains' => array_values(array_filter(array_map(fn ($d) => mb_strtolower(trim($d)), explode(',', (string) env('BPM_GOOGLE_ALLOWED_DOMAINS', ''))))),
            // Pessoa autenticada que ainda não foi cadastrada: false (padrão) recusa; true cria a conta com os papéis padrão.
            'auto_provision' => (bool) env('BPM_GOOGLE_AUTO_PROVISION', false),
            'jwks_url' => env('BPM_GOOGLE_JWKS_URL', 'https://www.googleapis.com/oauth2/v3/certs'),
            'jwks_cache_seconds' => (int) env('BPM_GOOGLE_JWKS_CACHE_SECONDS', 3600),
            'leeway_seconds' => 60,
            'session_minutes' => (int) env('BPM_GOOGLE_SESSION_MINUTES', 480),
            'idle_minutes' => (int) env('BPM_GOOGLE_IDLE_MINUTES', 30),
            'max_sessions' => 3,
            'max_attempts' => (int) env('BPM_GOOGLE_MAX_ATTEMPTS', 10),
            'attempt_window_seconds' => 900,
        ],

        'demo' => [
            'enabled' => (bool) env('BPM_DEMO_LOGIN_ENABLED', false),
            // Endereço da instância de demonstração SEPARADA (dados fictícios; ADR-0022). Numa base com dados reais,
            // /demo redireciona para lá e o visitante deixa de valer nesta instância.
            'url' => env('BPM_DEMO_URL'),
        ],

        // Acesso de emergência (break-glass). Senha definida apenas por `php artisan bpm:superadmin`.
        'superadmin' => [
            'enabled' => (bool) env('BPM_SUPERADMIN_LOGIN_ENABLED', false),
            // IPs/CIDRs permitidos (IP visto pelo Laravel via proxies confiáveis). Obrigatório em produção.
            'allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('BPM_SUPERADMIN_ALLOWED_IPS', ''))))),
            'session_minutes' => (int) env('BPM_SUPERADMIN_SESSION_MINUTES', 240),
            'idle_minutes' => (int) env('BPM_SUPERADMIN_IDLE_MINUTES', 30),
            'max_sessions' => 3,
            // limite de tentativas por usuário+IP (janela em minutos) e bloqueio da conta por falhas consecutivas
            'max_attempts' => (int) env('BPM_SUPERADMIN_MAX_ATTEMPTS', 5),
            'attempt_window_minutes' => 15,
            'lockout_threshold' => (int) env('BPM_SUPERADMIN_LOCKOUT_THRESHOLD', 10),
            'lockout_minutes' => (int) env('BPM_SUPERADMIN_LOCKOUT_MINUTES', 30),
            'password_min_length' => 14,
            // papéis do SuperAdmin (dados sensíveis exigem concessão explícita: não incluído)
            'roles' => ['Bpm.Admin', 'Bpm.Designer', 'Bpm.Publisher', 'Bpm.ProcessAdmin', 'Bpm.Reporter', 'Bpm.Auditor'],
        ],

        'local' => [
            'session_minutes' => (int) env('BPM_LOCAL_SESSION_MINUTES', 240),
            'idle_minutes' => (int) env('BPM_LOCAL_IDLE_MINUTES', 30),
            'max_sessions' => 3,
            'max_attempts' => (int) env('BPM_LOCAL_MAX_ATTEMPTS', 5),
            'attempt_window_seconds' => 900,
            'lockout_threshold' => (int) env('BPM_LOCAL_LOCKOUT_THRESHOLD', 10),
            'lockout_minutes' => (int) env('BPM_LOCAL_LOCKOUT_MINUTES', 30),
        ],

        'entra' => [
            'tenant_id' => env('BPM_ENTRA_TENANT_ID'),
            // Lista separada por vírgula de tenants aceitos (default: tenant_id).
            'allowed_tenants' => array_filter(explode(',', (string) env('BPM_ENTRA_ALLOWED_TENANTS', (string) env('BPM_ENTRA_TENANT_ID')))),
            // Audience esperada: client id da API ou "api://<client-id>".
            'audiences' => array_filter(explode(',', (string) env('BPM_ENTRA_AUDIENCE', ''))),
            'jwks_url' => env('BPM_ENTRA_JWKS_URL'), // default derivado do tenant
            'jwks_cache_seconds' => (int) env('BPM_ENTRA_JWKS_CACHE_SECONDS', 3600),
            'leeway_seconds' => 60,
            'area_claim' => env('BPM_ENTRA_AREA_CLAIM', 'department'),
            'required_scope' => env('BPM_ENTRA_REQUIRED_SCOPE', 'access_as_user'),
        ],
    ],

    'roles' => [
        'admin' => 'Bpm.Admin',
        'designer' => 'Bpm.Designer',
        'publisher' => 'Bpm.Publisher',
        'initiator' => 'Bpm.Initiator',
        'task_worker' => 'Bpm.TaskWorker',
        'auditor' => 'Bpm.Auditor',
        'process_admin' => 'Bpm.ProcessAdmin',
        'reporter' => 'Bpm.Reporter',
        'sensitive_reader' => 'Bpm.SensitiveDataReader',
    ],

    // Papéis atribuídos (como manuais, removíveis pelo admin) a toda conta local criada ou conta Entra importada.
    'default_roles' => ['Bpm.Initiator', 'Bpm.TaskWorker'],

    // Papéis considerados privilegiados: mapeamento a partir de grupo Entra exige confirmação explícita.
    'privileged_roles' => ['Bpm.Admin', 'Bpm.Auditor', 'Bpm.Publisher', 'Bpm.ProcessAdmin', 'Bpm.SensitiveDataReader'],

    /*
    | Permissões (Gates) → papéis. Autorização é sempre no servidor (App\Authorization\Permissions).
    */
    'permissions' => [
        'settings.manage' => ['admin'],            // configuração global (marca, Entra, e-mail, retenção)
        'processes.manage' => ['admin', 'process_admin'], // operação de processos: reatribuir, reprocessar, notificações
        'audit.read' => ['auditor', 'admin'],
        'audit.export' => ['auditor'],             // exportação separada da leitura (segregação de funções)
        'docs.manage' => ['admin'],                // Base de conhecimento (/docs): só Bpm.Admin; process_admin NÃO edita
        'reports.instance' => ['initiator', 'task_worker', 'auditor', 'admin', 'reporter', 'process_admin'],
        'reports.operational' => ['reporter', 'auditor', 'admin', 'process_admin'],
        'reports.templates' => ['admin'],
        'data.sensitive' => ['sensitive_reader'],  // campos marcados como sensíveis em relatórios/respostas
    ],

    'organization' => [
        'key' => env('BPM_ORGANIZATION_KEY', 'tmsa'),
        'name' => env('BPM_ORGANIZATION_NAME', 'Btech'),
    ],

    // Multiempresa (roadmap docs/multi-tenancy/ROADMAP_MULTI_TENANT.md). Valores crus: o parse estrito e as guardas de boot
    // ficam em App\Tenancy. Desligada por padrão; ligar é recusado enquanto a fundação de dados (Fase 2) não existir.
    // Ingress automático dos endereços de tenant (vhost do Apache + certificado), feito pelo agente do host (deploy/host/ingress)
    'ingress' => [
        'auto' => filter_var(env('BPM_INGRESS_AUTO', false), FILTER_VALIDATE_BOOLEAN),
        'dir' => env('BPM_INGRESS_DIR', '/var/ingress'),
        'check_address' => env('BPM_INGRESS_CHECK_ADDRESS'),
    ],

    'tenancy' => [
        'enabled' => env('BPM_MULTI_TENANT_ENABLED', 'false'),
        'strategy' => env('BPM_TENANCY_STRATEGY', 'shared'),
        'resolution_mode' => env('BPM_TENANT_RESOLUTION_MODE', 'host'),
        'base_domain' => env('BPM_TENANT_BASE_DOMAIN', ''),
        'legacy_key' => env('BPM_TENANT_LEGACY_KEY', ''),
        'trusted_proxies' => env('BPM_TRUSTED_PROXIES', '*'),
    ],

    // Acesso de suporte (break-glass, ADR-0050): duração máxima e se o operador pode aprovar o próprio pedido (só demonstração)
    'support_access' => [
        'max_minutes' => (int) env('BPM_SUPPORT_MAX_MINUTES', 480),
        'self_approval' => filter_var(env('BPM_SUPPORT_SELF_APPROVAL', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Cotas por tenant (só valem com a multiempresa ligada; 0 = sem teto). A API também limita por usuário, como sempre.
    'quotas' => [
        'api_user_per_minute' => (int) env('BPM_QUOTA_API_USER_PER_MINUTE', 240),
        'api_tenant_per_minute' => (int) env('BPM_QUOTA_API_TENANT_PER_MINUTE', 2400),
        'reports' => (int) env('BPM_QUOTA_REPORTS_PER_HOUR', 120),
        'uploads' => (int) env('BPM_QUOTA_UPLOADS_PER_HOUR', 600),
    ],

    'comments' => [
        'days' => (int) env('BPM_INSTANCE_COMMENT_DAYS', 30),
    ],

    /*
    | Versão da release (Versionamento Semântico 2.0.0; ADR-0023). O build da imagem grava a tag vX.Y.Z publicada
    | (ARG APP_VERSION); fora de um build de release vale "dev". Sai em /api/v1/health e no info.version do
    | openapi.yaml servido.
    */
    'version' => env('BPM_APP_VERSION', 'dev'),

    /*
    | Cofre de segredos da aplicação. Chave dedicada (32 bytes base64), separada da APP_KEY.
    | Em Compose/produção use BPM_SECRETS_KEY_FILE (Docker secret / secret manager montado).
    | Referências aceitas no domínio: db:<uuid> (criptografado) | file:<nome> (em secrets_dir).
    */
    'secrets' => [
        // A chave em arquivo é lida em tempo de execução (não entra no cache de configuração).
        'key' => env('BPM_SECRETS_KEY'),
        'key_file' => env('BPM_SECRETS_KEY_FILE'),
        'previous_keys' => array_filter(explode(',', (string) env('BPM_SECRETS_PREVIOUS_KEYS', ''))),
        'files_dir' => env('BPM_SECRETS_DIR', '/run/secrets'),
    ],

    'audit' => [
        'capture_ip' => (bool) env('BPM_AUDIT_CAPTURE_IP', true),
        'capture_user_agent' => (bool) env('BPM_AUDIT_CAPTURE_USER_AGENT', false),
        'export_max_rows' => (int) env('BPM_AUDIT_EXPORT_MAX_ROWS', 50000),
        'archive_disk' => env('BPM_AUDIT_ARCHIVE_DISK', env('BPM_ATTACHMENTS_DISK', 'attachments_local')),
    ],

    /*
    | E-mail: provedor configurado em Configurações → E-mail (tabela app_setting). Mailpit é aceito
    | apenas fora de produção. Destinos SMTP passam pela política de host (anti-SSRF).
    */
    'mail' => [
        'mailpit_host' => env('BPM_MAILPIT_HOST', env('MAIL_HOST', 'mailpit')),
        'mailpit_port' => (int) env('BPM_MAILPIT_PORT', 1025),
        'allowed_smtp_ports' => [25, 465, 587, 2525],
        // Relay privado interno: exceção deliberada da plataforma (não editável pela UI).
        'private_relay_hosts' => array_filter(explode(',', (string) env('BPM_MAIL_PRIVATE_RELAY_HOSTS', ''))),
        'max_attempts' => (int) env('BPM_MAIL_MAX_ATTEMPTS', 6),
        'timeout' => (int) env('BPM_MAIL_TIMEOUT', 15),
    ],

    'directory' => [
        'graph_base_url' => 'https://graph.microsoft.com/v1.0',
        'authority_hosts' => ['login.microsoftonline.com', 'login.microsoftonline.us', 'login.partner.microsoftonline.cn'],
        'max_retry_wait_seconds' => (int) env('BPM_GRAPH_MAX_RETRY_WAIT', 120),
        'max_attempts' => (int) env('BPM_GRAPH_MAX_ATTEMPTS', 5),
        'timeout' => (int) env('BPM_GRAPH_TIMEOUT', 30),
        // Trava de segurança: sincronização completa que desativaria/removeria acima deste percentual é bloqueada.
        'max_removal_ratio' => (float) env('BPM_DIRECTORY_MAX_REMOVAL_RATIO', 0.3),
        // Foto do perfil (miniatura quadrada em WebP). Disco: o mesmo dos demais binários, salvo override.
        'photos' => [
            'disk' => env('BPM_USER_PHOTOS_DISK'),
            'size' => 128,
            'max_bytes' => (int) env('BPM_USER_PHOTO_MAX_BYTES', 4 * 1024 * 1024),
            'max_dimension' => 4096,
            'login_check_hours' => 1,
            'max_age_hours' => 24,
            'active_within_days' => 30,
            'batch' => 200,
        ],
    ],

    // Destino dos anexos em Azure Blob Storage (configurado em Configurações → Armazenamento de anexos)
    'storage' => [
        'azure' => ['api_version' => '2023-11-03', 'timeout' => (int) env('BPM_STORAGE_TIMEOUT', 30), 'connect_timeout' => 5],
        // somente desenvolvimento/teste (Azurite); proibido em produção. Formato: http://host:10000/{conta}
        'emulator' => ['endpoint' => env('BPM_AZURITE_BLOB_ENDPOINT')],
    ],

    // Backup e recuperação (ADR-0021). O estado fica fora do banco, num volume que o agente escreve e os demais leem.
    'backup' => [
        'state_dir' => env('BPM_BACKUP_STATE_DIR', storage_path('app/backup-state')),
        'dir' => env('BPM_BACKUP_DIR', storage_path('app/backups')),
        // chave de recuperação em uso durante uma restauração: memória (tmpfs) no agente
        'key_dir' => env('BPM_BACKUP_KEY_DIR', sys_get_temp_dir()),
        'stack' => env('BPM_BACKUP_STACK', 'bpm-tmsa'),
        'docker_url' => env('BPM_BACKUP_DOCKER_URL', 'http://docker-gate:2375'),
        'env_file' => env('BPM_BACKUP_ENV_FILE', '/host/env'),
        'deploy_dir' => env('BPM_BACKUP_DEPLOY_DIR', '/host/deploy'),
        // PostgreSQL 17: mesma versão principal do servidor. A imagem traz o cliente mais novo em PATH (só para o pg_isready).
        'pg_bin' => env('BPM_BACKUP_PG_BIN', '/usr/libexec/postgresql17'),
        'engine_database' => env('BPM_BACKUP_ENGINE_DATABASE', 'flowable'),
        'azure_block_bytes' => 8 * 1024 * 1024,
        'heartbeat_stale_seconds' => 60,
        'pre_restore_days' => 30,
        'restore_test_warning_days' => 90,
        'full_backup_warning_days' => 40,
        // serviços parados durante a troca dos bancos; a API segue respondendo 503 com o progresso
        'stop_services' => ['queue-worker', 'scheduler', 'flowable-rest'],
        // serviços cujas imagens entram no nível Aplicação inteira (os ausentes da stack são ignorados)
        'image_services' => ['postgres', 'flowable-rest', 'storage', 'api', 'api-web', 'queue-worker', 'scheduler', 'web', 'reverse-proxy', 'backup-agent', 'docker-gate', 'carbone', 'mailpit', 'azurite'],
    ],

    'reports' => [
        'disk' => env('BPM_REPORTS_DISK', env('BPM_ATTACHMENTS_DISK', 'attachments_local')),
        'max_rows' => (int) env('BPM_REPORTS_MAX_ROWS', 20000),
        'max_bytes' => (int) env('BPM_REPORTS_MAX_BYTES', 25 * 1024 * 1024),
        'scheduled_artifact_hours' => 7 * 24,
        'timeout' => (int) env('BPM_REPORTS_TIMEOUT', 120),
        'carbone' => [
            // Desabilitado até aprovação jurídica/segurança da licença (ADR-0011).
            'enabled' => (bool) env('BPM_CARBONE_ENABLED', false),
            'base_url' => rtrim((string) env('BPM_CARBONE_URL', 'http://carbone:4000'), '/'),
            'token_file' => env('BPM_CARBONE_TOKEN_FILE'),
            // alternativa de desenvolvimento ao arquivo montado (em produção use token_file/Docker secret)
            'token' => env('BPM_CARBONE_TOKEN'),
            'timeout' => (int) env('BPM_CARBONE_TIMEOUT', 60),
        ],
    ],

    /*
    | Engine BPMN — Flowable REST em rede interna. Somente Laravel/worker acessam.
    */
    'engine' => [
        'base_url' => rtrim((string) env('FLOWABLE_REST_URL', 'http://flowable-rest:8080/flowable-rest'), '/'),
        'username' => env('FLOWABLE_REST_USER'),
        'password' => env('FLOWABLE_REST_PASSWORD'),
        'connect_timeout' => (float) env('FLOWABLE_CONNECT_TIMEOUT', 3),
        'timeout' => (float) env('FLOWABLE_TIMEOUT', 15),
        'external_worker_topic' => 'tmsa-integration',
        'external_worker_lock' => 'PT5M',
        'outbox_max_attempts' => (int) env('BPM_OUTBOX_MAX_ATTEMPTS', 10),
    ],

    'publish' => [
        // Política corporativa opcional: publicador deve ser diferente do autor do rascunho.
        'require_distinct_publisher' => (bool) env('BPM_REQUIRE_DISTINCT_PUBLISHER', false),
    ],

    'tour' => [
        // Tour guiado (ADR-0031): contas criadas a partir desta data (YYYY-MM-DD) recebem o diálogo de primeiro acesso; as anteriores, a faixa dispensável.
        'new_user_from' => env('BPM_TOUR_NEW_USER_FROM', '2026-11-30'),
        // dias sem uso até a limpeza diária apagar o exemplo do tour (como o teste de rascunho)
        'example_retention_days' => max(1, (int) env('BPM_TOUR_EXAMPLE_RETENTION_DAYS', 14)),
    ],
    'ai' => [
        // Agente de BPMN (ADR-0030): provedores reais (Anthropic, compatível com OpenAI) ficam bloqueados até a aprovação de
        // DPO e Segurança (pendências 17 e 28). Com false só o provedor de teste (mock) faz chamadas, e nenhuma é externa.
        'real_providers' => (bool) env('BPM_AI_REAL_PROVIDERS', false),
        // Tempo máximo (segundos) que o provedor tem para responder a um pedido, entre 60 s e 55 min. É o único ajuste: o timeout do job, o
        // retry_after da conexão database_ai (config/queue.php) e o prazo para dar um pedido preso como falho derivam dele. O teste de conexão
        // continua em 15 s.
        'request_timeout_seconds' => min(3300, max(60, (int) env('BPM_AI_REQUEST_TIMEOUT', 1800))),
        // Conexão de fila do agente (worker próprio, para um pedido lento não parar as outras filas); vazio = conexão padrão.
        'queue_connection' => env('BPM_AI_QUEUE_CONNECTION') ?: null,
        // Teto de tokens da resposta do agente ao montar um fluxo novo (um fluxo inteiro é longo); o editor comum fica em 4.000.
        // Pedido com dados pessoais (CPF, CNPJ, e-mail, telefone) pede confirmação; com true o pedido é recusado, sem tela de configuração (B09).
        'block_personal_data' => (bool) env('BPM_AI_BLOCK_PERSONAL_DATA', false),
        // Ferramentas de leitura do agente (B10): auto usa quando o provedor suporta; off desliga sem deploy de código.
        'tool_mode' => in_array(env('BPM_AI_TOOL_MODE', 'auto'), ['auto', 'off'], true) ? env('BPM_AI_TOOL_MODE', 'auto') : 'auto',
        // Orçamento do contexto enviado ao provedor, em tokens estimados (B13). Padrão conservador, sem medição de p95 ainda (rever
        // com a métrica de tamanho do contexto); acima dele o rascunho vai compactado.
        'context_budget_tokens' => max(2000, (int) env('BPM_AI_CONTEXT_BUDGET_TOKENS', 30000)),
        // Cache de prompt (só o driver Anthropic): marca o prompt estático como ponto de cache.
        'prompt_cache' => filter_var(env('BPM_AI_PROMPT_CACHE', true), FILTER_VALIDATE_BOOLEAN),
        // Autocorreção (B11): uma nova tentativa quando o validador recusa a resposta ou a proposta deixaria erro novo no fluxo.
        'self_correction' => filter_var(env('BPM_AI_SELF_CORRECTION', true), FILTER_VALIDATE_BOOLEAN),
        'thread_max_tokens' => (int) env('BPM_AI_THREAD_MAX_TOKENS', 4000),
        'new_flow_max_output_tokens' => max(1000, (int) env('BPM_AI_NEW_FLOW_MAX_OUTPUT_TOKENS', 8000)),
    ],
    'drafts' => [
        // Edição exclusiva do rascunho (ADR-0024): minutos sem atividade (renew) até a edição voltar a ficar livre.
        'edit_idle_minutes' => max(1, (int) env('BPM_DRAFT_EDIT_IDLE_MINUTES', 15)),
        // salvamentos seguidos do mesmo formulário pela mesma pessoa viram uma entrada do histórico (0 = não funde)
        'form_merge_minutes' => max(0, (int) env('BPM_DRAFT_FORM_MERGE_MINUTES', 10)),
        // Testar rascunho: dias até o teste expirar e testes em andamento por pessoa e fluxo
        'test_retention_days' => max(1, (int) env('BPM_DRAFT_TEST_RETENTION_DAYS', 14)),
        'test_max_running' => max(1, (int) env('BPM_DRAFT_TEST_MAX_RUNNING', 3)),
        // cenários de teste (M04): limite por fluxo, passos de uma reexecução e tempo máximo de cada uma
        'scenario_max' => max(1, (int) env('BPM_DRAFT_SCENARIO_MAX', 30)),
        'scenario_max_ticks' => 900,
        'scenario_timeout_minutes' => 10,
    ],

    'sequences' => [
        'digits' => 6,
        // Apresentação do ano: 'yy' (ex.: /26) ou 'yyyy'. Máscara final pendente de aprovação.
        'year_format' => env('BPM_SEQUENCE_YEAR_FORMAT', 'yy'),
        'timezone' => env('BPM_BUSINESS_TIMEZONE', 'America/Sao_Paulo'),
    ],

    'attachments' => [
        'scan_policy' => env('BPM_ATTACHMENT_SCAN_POLICY', 'optional'),
        'disk' => env('BPM_ATTACHMENTS_DISK', 'attachments_local'),
        'max_kb' => (int) env('BPM_ATTACHMENTS_MAX_KB', 20480),
        'allowed_extensions' => ['pdf', 'png', 'jpg', 'jpeg', 'xlsx', 'xls', 'docx', 'doc', 'csv', 'txt', 'xml', 'zip'],
        'allowed_mimes' => [
            'application/pdf', 'image/png', 'image/jpeg', 'text/plain', 'text/csv', 'application/xml', 'text/xml',
            'application/zip', 'application/x-zip-compressed',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/msword',
            'application/octet-stream',
        ],
        'signed_url_minutes' => 5,
        // Arquivos enviados antes de existir instância (formulário de abertura) expiram se não forem vinculados.
        'orphan_ttl_hours' => 24,
        'clamav' => [
            'host' => env('BPM_CLAMAV_HOST'),
            'port' => (int) env('BPM_CLAMAV_PORT', 3310),
        ],
    ],

    /*
    | Catálogo de integrações REST (Administração → Integrações e entregas; ADR-0016): conexões,
    | endpoints importados do OpenAPI/Swagger ou cadastrados à mão, vínculos com as operações do BPM.
    | Chamadas SOMENTE pelo servidor. O host das URLs de cada conexão é declarado pela própria conexão
    | (inclusive rede interna e produção; nunca loopback/metadata nem a rede da stack; desligado onde o
    | visitante entra). allowed_hosts (não editável pela tela) fica para http, IP, nome sem domínio,
    | .internal/.local, instâncias com visitante e destinos fora das conexões (ex.: Azure Blob).
    */
    'integrations' => [
        'allowed_hosts' => array_values(array_filter(array_map(fn ($h) => strtolower(trim($h)), explode(',', (string) env('BPM_INTEGRATION_ALLOWED_HOSTS', ''))))),
        'max_response_bytes' => (int) env('BPM_INTEGRATION_MAX_RESPONSE_BYTES', 2 * 1024 * 1024),
        'max_openapi_bytes' => (int) env('BPM_INTEGRATION_MAX_OPENAPI_BYTES', 5 * 1024 * 1024),
        'default_timeout' => (int) env('BPM_INTEGRATION_TIMEOUT', 15),
        'token_ttl_minutes' => 50,
    ],

    /*
    | Integrações AX 2012 R3. Transporte por operação: MOCK | REST_FACADE | AIF_WCF | SQL_READONLY_VIEW.
    | Escritas (diário, OCDev, bloqueio) nunca usam SQL. Começar por MOCK até receber contratos.
    */
    'ax' => [
        'transports' => [
            'tpr.lookup' => env('BPM_AX_TPR_TRANSPORT', 'MOCK'),
            'item.lookup' => env('BPM_AX_ITEM_TRANSPORT', 'MOCK'),
            'purchaseOrder.lookup' => env('BPM_AX_PO_TRANSPORT', 'MOCK'),
            'supplier.lookup' => env('BPM_AX_SUPPLIER_TRANSPORT', 'MOCK'),
            'transferAndBlock' => env('BPM_AX_TRANSFER_TRANSPORT', 'MOCK'),
        ],
        'rest_facade' => [
            'base_url' => env('BPM_AX_REST_URL'),
            'timeout' => (float) env('BPM_AX_REST_TIMEOUT', 10),
        ],
    ],

    /*
    | Pacotes de processo (.bpmpkg, N06): tamanho do arquivo, quantidade de arquivos e tamanho já descompactado
    | (proteção contra ZIP malicioso). A importação nunca publica.
    */
    'notifications' => [
        // central de notificações (sino, N08): dias até a notificação ser apagada
        'center_days' => max(1, (int) env('BPM_NOTIFICATION_CENTER_DAYS', 90)),
    ],
    'teams' => [
        // tipo de atividade declarado no manifesto do aplicativo do Teams da organização (parâmetros: titulo e detalhe)
        'activity_type' => env('BPM_TEAMS_ACTIVITY_TYPE', 'bpmNotification'),
    ],
    /*
    | Tempo real (ADR-0028): o servidor WebSocket (Reverb) só avisa "chegou notificação"; o conteúdo continua vindo da API.
    | Desligado, nada é publicado e a tela volta à consulta periódica do sino. As credenciais do Reverb são derivadas do
    | APP_KEY (App\Realtime\Credentials), então não há segredo novo para cadastrar por organização.
    */
    'realtime' => [
        'enabled' => filter_var(env('BPM_REALTIME_ENABLED', false), FILTER_VALIDATE_BOOL),
        // prefixo público do WebSocket no proxy de borda (o nginx remove o prefixo antes de falar com o Reverb)
        'path' => '/'.trim((string) env('BPM_REALTIME_PATH', 'ws'), '/'),
        // hosts autorizados a abrir o WebSocket (cabeçalho Origin), separados por vírgula; vazio = qualquer um.
        // O canal é privado: sem a assinatura da API (que exige o login) ninguém assina nada.
        'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('BPM_REALTIME_ALLOWED_ORIGINS', ''))))) ?: ['*'],
    ],
    'packages' => [
        'max_bytes' => (int) env('BPM_PACKAGE_MAX_BYTES', 20 * 1024 * 1024),
        'max_files' => 400,
        'max_uncompressed_bytes' => (int) env('BPM_PACKAGE_MAX_UNCOMPRESSED_BYTES', 100 * 1024 * 1024),
    ],
    'designer' => [
        'max_components' => 300,
        'max_depth' => 6,
        'max_schema_bytes' => 512 * 1024,
        'max_condition_rules' => 10,
    ],

    'notifications' => [
        'from' => env('MAIL_FROM_ADDRESS', 'bpm@btech.local'),
    ],

    'branding' => [
        'defaults' => [
            'appName' => env('APP_NAME', 'BPM Btech'),
            'orgName' => env('BPM_ORGANIZATION_NAME', 'Btech'),
            'tagline' => 'Gestão de processos',
            'colors' => ['primary' => '#086b77', 'secondary' => '#075762', 'accent' => '#2b6cb0'],
        ],
        'limits' => [
            'logo_main' => ['max_kb' => 512, 'min_w' => 64, 'max_w' => 2048, 'min_h' => 16, 'max_h' => 1024],
            'logo_compact' => ['max_kb' => 256, 'min_w' => 32, 'max_w' => 1024, 'min_h' => 32, 'max_h' => 1024, 'square' => true],
            // .ico com vários tamanhos em BMP pode passar de 256 KB; o arquivo servido é regravado (PNG) e fica pequeno
            'favicon' => ['max_kb' => 512, 'min_w' => 16, 'max_w' => 512, 'min_h' => 16, 'max_h' => 512, 'square' => true],
        ],
    ],
];
