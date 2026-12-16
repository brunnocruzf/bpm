# Estudo de viabilidade e roadmap — BPM TMSA multi-tenant

- **Data:** 2026-12-12
- **Branch inspecionada:** `hmg` (HEAD `1bd2c35`)
- **Natureza:** estudo técnico. Nada foi habilitado, migrado ou alterado no produto. Nenhum tenant real foi criado.
- **Relaciona:** ADR-0019 (uma instância por organização), ADR-0022 (endereços de acesso), ADR-0004/0013/0015 (identidade),
  ADR-0006/0016 (AX e integrações), ADR-0014 (configurações e segredos), ADR-0021 (backup e recuperação)

---

## 1. Resumo executivo

### 1.1 Veredito

**Viável com condições.** Não há impedimento técnico em Laravel 13 + PostgreSQL 17.6 + Flowable 7.2.0 para operar o BPM
como produto multi-tenant com um subdomínio por cliente. O custo é alto e concentrado em superfície já construída: são
**83 tabelas, 72 models, 192 pontos de consulta `DB::` direta, 316 rotas de API em 55 controllers e ~30 chaves únicas
globais** que hoje não têm nenhuma noção de cliente. O isolamento precisa ser implantado em todos eles, não em um ponto
central.

### 1.2 Observação que antecede a recomendação

O objetivo declarado no pedido — *"vários clientes usando a mesma plataforma, cada um acessando seu endereço"* — **já está
atendido hoje**, sem multi-tenancy. A ADR-0019 decidiu *uma instância por organização* e a ADR-0022 fixou *endereços
próprios*. No repositório existem três instâncias configuradas, cada uma com banco, engine, cofre, volumes e porta
próprios:

| Instância | `BPM_ORGANIZATION_KEY` | Porta (`BPM_HTTP_PORT`) | Arquivo |
|---|---|---|---|
| TMSA | `tmsa` | 8080 | `deploy/docker/.env` |
| IMS | `ims` | 8089 | `.env.ims` |
| Demonstração | `demo` | 8088 | `.env.demo` |

Os três endereços do pedido (`bpm.tmsa.ind.br`, `imsbpm.tmsa.ind.br`, `bpm-teste.tmsa.ind.br`) são atendíveis **hoje**
apontando cada nome de host do ingress corporativo para a porta da stack correspondente — mudança de DNS e proxy, sem uma
linha de código. O isolamento resultante é **físico**, mais forte do que qualquer isolamento lógico que este roadmap possa
entregar.

Portanto, o multi-tenant **não se justifica pelo endereçamento**. Ele se justifica pelos gatilhos que a própria ADR-0019
registrou para reavaliação:

1. requisito de operar várias empresas **na mesma tela / mesma caixa de tarefas**;
2. **relatório operacional consolidado** entre clientes;
3. **mais de ~5 organizações** (hoje são 3, uma delas demonstração).

Registro a divergência de premissa e sigo com o estudo completo, **sob a premissa explícita de que pelo menos um desses
gatilhos passou a valer** (tipicamente: a TMSA quer vender o BPM como produto a terceiros, o que torna ~4 GB de RAM e um
ciclo de deploy por cliente inviável a partir de uma ou duas dezenas de clientes). Se nenhum gatilho valer, a
recomendação é **não** executar este roadmap e manter a ADR-0019, resolvendo o endereçamento no ingress.

### 1.3 Recomendação técnica

Se o multi-tenant for adiante:

- **Estratégia:** banco compartilhado, **schema compartilhado com `tenant_id`** nas tabelas de domínio, **mais
  Row-Level Security do PostgreSQL** como segunda camada, **mais** rota de escape híbrida (banco dedicado) para cliente
  que exigir isolamento físico contratual.
- **Resolução:** por **nome de host**, contra uma tabela `tenant_domain` cadastrada, com validação estrita do `Host` e
  lista de proxies confiáveis — hoje a aplicação confia em **todos** os proxies (`trustProxies(at: '*')`) e o nginx de
  borda repassa o `Host` do cliente sem validar. Isso **precisa** ser corrigido antes de qualquer resolução por host.
- **Chave de ativação:** `BPM_MULTI_TENANT_ENABLED`, lida só em `config/bpm.php`, com guarda de boot que recusa
  combinações inseguras de flag, schema e estado de migração.
- **Nenhum desses itens, isoladamente, resolve segurança.** `tenant_id`, DNS wildcard, `tenantId` do Flowable e a
  variável de ambiente são peças; o isolamento é a soma delas mais autorização, escopo de consulta, contexto em filas e
  testes negativos.

### 1.4 Dimensão do esforço

A ADR-0019 estimou a opção "multiempresa lógico" em **20 a 30 dias úteis** quando o código tinha 46 tabelas, 39 models e
79 consultas `DB::`. A superfície praticamente dobrou. Além disso, o pedido atual acrescenta escopo que a opção A da
ADR-0019 **não** incluía: resolução por subdomínio com DNS/TLS, Entra por cliente, credenciais AX por cliente, console de
provisionamento, backup/restauração por tenant, RLS e ciclo de vida de tenant.

Reestimativa qualitativa, com premissas na seção 13: **M→XL por fase, ~20 a 32 semanas de calendário** para uma equipe
pequena (1 backend sênior dedicado, 1 frontend parcial, 1 infra/DBA parcial), com Fase 2 e Fase 3 no caminho crítico.
**Não comprometa data antes de fechar as decisões da seção 12.**

---

## 2. Estado atual identificado no repositório

### 2.1 O que existe

| Camada | Situação verificada | Evidência |
|---|---|---|
| Conceito de cliente | Vem do **ambiente**, não do banco: `BPM_ORGANIZATION_KEY` / `BPM_ORGANIZATION_NAME` | `config/bpm.php:107-108`, `:395` |
| Isolamento hoje | **Físico**: stack Compose por organização (`bpm-tmsa`, `bpm-ims`, `bpm-demo`), 15 serviços cada | `deploy/docker/orgs.sh`, `docker-compose.yml` |
| Auditoria | Já carimba `organization_key` em cada evento (carimbo, não filtro) | `app/Audit/AuditService.php:57`; coluna em `2026_10_14_000200_extend_audit_event.php:21` |
| Autenticação | Guard próprio `bpm-token` → `TokenUserResolver`; 4 métodos (dev, SuperAdmin `bpmsa_`, conta local, Entra JWT/JWKS) | `app/Providers/AppServiceProvider.php:42-43`, `app/Auth/TokenUserResolver.php` |
| Autorização | 65 `Gate::authorize` + helpers `Access::canViewInstance/canStart/visibleInstances/seesAll/canWork`; **só 2 Policies** | `app/Authorization/Permissions.php`, controllers |
| SPA | **Uma única imagem serve todas as organizações**; identidade visual e configuração Entra vêm da API em tempo de execução | `apps/web/src/auth/index.ts:57-71`, `GET /api/v1/public/branding`, `/public/auth-config` |
| Filas e cache | **PostgreSQL**, não Redis (`QUEUE_CONNECTION=database`, `CACHE_STORE=database`; tabelas `jobs`, `job_batches`, `cache`, `cache_locks`) | `config/queue.php:16`, `config/cache.php:18` |
| Assíncrono | 9 Jobs, `engine_command_outbox`, `notification_outbox`, serviço `scheduler`, `ExternalJobWorker` | `app/Jobs/`, `app/Engine/` |
| Versões | PostgreSQL 17.6 (RLS pleno), Flowable 7.2.0, Laravel 13.17, PHP 8.3, Vue 3.5.42, PrimeVue 4.5.5, Carbone EE 5.15.4 | `docker-compose.yml`, `composer.json`, `package.json` |

### 2.2 Lacunas — o que **não** existe

| Item | Situação |
|---|---|
| Tabela de tenants / domínios | **Não existe.** Nenhuma tabela `tenant*` de domínio interno. |
| Coluna de tenant nas tabelas de negócio | **Não existe** em nenhuma das 83 tabelas. |
| `tenant_id` interno | O **único** `tenant_id` do banco é `directory_group.tenant_id` (64 chars) e é o **tenant externo do Entra**, junto de `users.entra_tid`. Não é fronteira de isolamento. Confundir os dois é o primeiro erro a evitar. |
| Row-Level Security | **Não existe** nenhuma `POLICY` nem `ENABLE ROW LEVEL SECURITY` no projeto. |
| Validação de `Host` | **Não existe.** `server_name _` no nginx de borda aceita qualquer Host; `proxy_set_header Host $http_host` e `X-Forwarded-Host $http_host` repassam o valor do cliente; `bootstrap/app.php` faz `trustProxies(at: '*')`. |
| `tenantId` no Flowable | **Não existe** em nenhuma chamada de `app/Engine/FlowableRestClient.php`. Deployments são identificados por **nome** (`{chave}:v{n}:{hash12}`, `app/Flow/PublishService.php:133`) e localizados por `findDeploymentByName` — dois clientes com a mesma chave de fluxo colidiriam. |
| Configuração por cliente | **Não existe.** Toda a configuração do produto é **uma linha global por chave** em `app_setting` (`key` único): `branding`, `entra.auth`, `entra.directory`, `email`, `audit.retention`, `reports`. |
| Cursor de sincronização Graph por cliente | **Não existe**: `directory_sync_cursor.resource` é único sobre `users`/`groups` — um cursor delta global. |
| Destino de armazenamento por cliente | **Não existe**: `storage_target.disk` é único — um destino por disco, global. |
| Redis | **Não existe** serviço Redis. (O pedido pressupõe Redis; aqui filas, cache e locks estão no PostgreSQL.) |
| Numeração por cliente | `sequence_counter (sequence_key, year)` é global; `process_instance.number` tem índice único parcial global. |

### 2.3 Chaves únicas globais que quebram em schema compartilhado

Cerca de **30 restrições** precisam virar `(tenant_id, …)` ou índice parcial. As críticas:

| Tabela.coluna | Hoje | Impacto |
|---|---|---|
| `process_catalog.key` | único global (id do processo BPMN, NCName) | dois clientes não podem ter `compras` |
| `process_instance.number` | índice único parcial global (`WHERE NOT is_test`) | numeração precisa ser por cliente |
| `sequence_counter (sequence_key, year)` | global | gerador da numeração |
| `app_setting.key` | único global | **toda** a configuração do produto |
| `bpm_groups.key`, `bpm_groups.entra_group_id` | únicos globais | raias e vínculo com grupo do Entra |
| `decision_table.name` | único global | tabelas de decisão |
| `integration_connection.key`, `integration_endpoint.key`, `integration_endpoint.operation` | únicos globais | catálogo de integrações (ADR-0016) |
| `storage_target.disk` | único global | destino de anexos |
| `directory_sync_cursor.resource` | único global | cursor delta do Graph |
| `attachment.object_key` (300), `branding_asset.object_key` (200) | únicos globais | chaves de blob |
| `users.username` | único global (modo dev) | conta local homônima entre clientes |
| `doc_collection.slug`, `doc_page.source` | únicos globais | base de conhecimento |
| `idempotency_record.idempotency_key`, `notification_outbox.idempotency_key`, `user_notification.dedupe_key` | únicos globais | idempotência cruzaria clientes |
| `process_instance.engine_process_instance_id`, `task_projection.engine_task_id`, `instance_link.child_instance_id` | únicos globais | aceitáveis se o engine garantir unicidade; revalidar com `tenantId` |

O time **já conhece o padrão** de índice único parcial em SQL cru (`2026_12_01_000100_scope_instance_number_unique_to_real.php`,
`2026_11_12_000400_create_draft_test_tables.php`), o que reduz o risco dessa parte.

### 2.4 Precisa de decisão (não dá para inferir do código)

- Quantos clientes, em que horizonte, e se algum exige isolamento físico contratual.
- Se um usuário pode pertencer a mais de um cliente (hoje `users` não tem o conceito).
- Se o Entra de cada cliente é o **tenant do próprio cliente** (multi-IdP) ou se todos ficam no tenant da TMSA como
  convidados. Isso muda a Fase 1 inteira.
- Quem opera DNS e certificados de `*.tmsa.ind.br`.
- Se a TMSA assume responsabilidade de operador (LGPD) sobre dados de terceiros.

---

## 3. Modelo de tenant

### 3.1 Entidades e sua relação

```
Cliente contratante  ──1:N──▶  Tenant técnico  ──1:N──▶  tenant_domain (nome de host)
   (contrato, CNPJ)              (UUID + slug)                (primário + aliases)
                                      │
                                      ├──0:N──▶  tenant_identity_provider  (tenant externo do Entra — NÃO é o tenant técnico)
                                      ├──1:N──▶  tenant_setting            (branding, e-mail, retenção, relatórios)
                                      ├──0:N──▶  tenant_integration        (AX DataAreaId, endpoints, segredos)
                                      └──1:N──▶  tenant_membership         (usuário ↔ tenant)
```

Pontos que o estudo fixa:

- **Cliente ≠ tenant técnico.** Um cliente pode, no futuro, ter mais de um tenant (produção e homologação própria). A
  modelagem não deve impedir isso.
- **Tenant técnico ≠ tenant do Entra.** O Entra é identidade **externa**. Um cliente pode ter dois tenants do Entra após
  uma fusão; e o mesmo tenant do Entra pode atender dois clientes contratantes distintos. A relação é N:N e vive em
  `tenant_identity_provider`. **Nunca** usar o `tid` do token como chave de isolamento.
- **Domínio ≠ tenant.** O domínio é *rota de entrada*, com histórico e estado próprios.

### 3.2 Identificadores canônicos

| Identificador | Uso | Regra |
|---|---|---|
| `tenant.id` (UUID v7) | **única** chave de isolamento no banco, em FKs, jobs, blobs e `tenantId` do Flowable | imutável, nunca reciclado |
| `tenant.slug` | subdomínio e leitura humana | único *case-insensitive*, mutável com registro em `tenant_domain`, nunca usado como chave de isolamento |

**Não usar como chave de isolamento:** nome de host, nome exibido, e-mail, domínio de e-mail, `tid` do Entra,
`BPM_ORGANIZATION_KEY`. O `organization_key` que a auditoria já carimba deve passar a ser *derivado* do tenant resolvido,
não da env.

### 3.3 Um tenant por usuário, ou vários

**Recomendação para a primeira versão: um usuário pertence a exatamente um tenant** (`tenant_membership` com unicidade
`(user_id)` enquanto a flag de múltiplos vínculos estiver desligada).

| Aspecto | Um tenant por usuário (recomendado) | Vários tenants por usuário |
|---|---|---|
| Segurança | Menor superfície: sem troca de contexto, sem confusão de tenant na sessão | Exige validar contexto em **todo** request, invalidar sessão na troca e proteger contra *session fixation* |
| UX | Uma URL, um login — igual ao que a ADR-0019 já entrega | Seletor de contexto, convites por tenant |
| Entra | Cada tenant com seu IdP; o usuário entra pelo IdP do seu tenant | O mesmo `oid` precisa casar com vários tenants; `unique(entra_oid, entra_tid)` deixa de bastar |
| Papéis | Papéis por usuário | Papéis **por (usuário, tenant)** — refatoração de `bpm_group_membership` e `directory_role_mapping` |
| Auditoria | Ator tem um tenant | Todo evento precisa gravar o tenant **do contexto**, não o do usuário |
| Custo | Incluído na Fase 2 | +M na Fase 2 e +S na Fase 4 |

Operadores da TMSA são o caso legítimo de acesso a vários tenants — tratado como **break-glass** (seção 10.3), não como
membership normal, aproveitando o SuperAdmin que já existe (ADR-0015/0022).

Independentemente da escolha: **o contexto ativo é resolvido e validado pelo servidor a cada request**. O cliente nunca o
informa.

---

## 4. Estratégia de tenancy: comparação e decisão

### 4.1 Comparação

| Critério | 1. Schema compartilhado + `tenant_id` | 2. Schema por tenant | 3. Banco por tenant | 4. Híbrido (1 + 3) |
|---|---|---|---|---|
| Risco de vazamento | **Alto sem defesa extra** — qualquer consulta esquecida vaza; 192 pontos `DB::` são risco permanente | Baixo | Muito baixo | Alto no pool compartilhado, muito baixo no isolado |
| Proteção contra erro de aplicação | Só com **RLS** | `search_path` errado ainda vaza | Praticamente nula a chance | RLS no compartilhado |
| Escala (nº de clientes) | Centenas | Dezenas (migrations e `pg_class` crescem) | Dezenas (conexões, backups) | Centenas + exceções |
| Custo de infraestrutura | **Menor** | Médio | Alto (hoje: ~4 GB/cliente, como na ADR-0019) | Médio |
| Deploy / migrations | 1 execução | N execuções, falha parcial possível | N execuções + roteamento | 1 + N |
| Backup/restore por cliente | **Difícil** — exige exportação lógica filtrada (a ADR-0021 hoje faz dump do banco inteiro) | `pg_dump -n` | `pg_dump` nativo, trivial | Conforme o caso |
| Exportação / saída de cliente | Difícil | Média | Trivial | Conforme o caso |
| Relatórios consolidados | **Trivial** (o gatilho da ADR-0019) | Difícil (`UNION` entre schemas) | Muito difícil (FDW/ETL) | Trivial no compartilhado |
| Administração cross-tenant | Natural | Média | Difícil | Natural |
| Performance | Boa com índices `(tenant_id, …)`; risco de *noisy neighbor* | Boa; muitas tabelas pressionam o planner | Melhor isolamento | Boa |
| Pooling / limite de conexões | 1 pool | 1 pool + `SET search_path` por checkout | N pools — **o gargalo real** | Misto |
| RLS / ORM (Eloquent) | Compatível; exige `SET LOCAL` transacional | Compatível | Desnecessário | Compatível |
| Compatibilidade com Laravel 13 | Boa (global scopes, pacotes maduros) | Média | Boa (conexões dinâmicas) | Média |
| Operação da equipe | **Mais simples** | Mais complexa | Mais complexa | Mais complexa |

### 4.2 Decisão recomendada

**Opção 4 (híbrido), começando pela opção 1 com RLS.**

Justificativa ancorada no que foi encontrado:

1. **O gatilho da mudança é consolidação.** Se o motivo de abandonar a ADR-0019 é custo por cliente e/ou relatório
   consolidado, as opções 2 e 3 não resolvem nenhum dos dois — a opção 3 é essencialmente *a ADR-0019 com mais
   complexidade de roteamento*.
2. **O `tenant_id` sozinho é perigoso neste código.** 192 chamadas `DB::` diretas, apenas 2 Policies e autorização
   procedural (`Gate::authorize` + helpers `Access::*`) significam que o escopo não tem um ponto único de aplicação.
   A ADR-0019 chamou isso de *"risco permanente de vazamento"* e está correta. É exatamente por isso que o RLS deixa de
   ser opcional: ele move a garantia do código da aplicação para o motor do banco.
3. **PostgreSQL 17.6 suporta RLS plenamente** e o time já usa SQL cru em migrations.
4. **A rota de escape precisa existir desde o modelo de dados.** Cliente regulado ou grande migra para banco dedicado sem
   reescrever a aplicação, porque o roteamento de conexão é por tenant e o `tenant_id` continua presente nas tabelas.

### 4.3 Isolamento lógico × físico — e o que o RLS não faz

- **Lógico** (opções 1 e 2): a separação depende de software correto. Um bug, um `withoutGlobalScopes`, um SQL cru ou uma
  política mal escrita expõem dados. Mitigável, nunca eliminável.
- **Físico** (opção 3 e a ADR-0019 de hoje): a separação depende de infraestrutura. Um bug de aplicação não alcança o
  banco do outro cliente. **É o que o produto já tem.** Qualquer migração para isolamento lógico é, nesse eixo, uma
  **regressão de segurança** aceita em troca de custo e consolidação — e isso precisa estar escrito na decisão de negócio.

Condições para o RLS valer de fato:

- `FORCE ROW LEVEL SECURITY` nas tabelas, e o papel da aplicação **sem** `BYPASSRLS` e **sem** ser dono das tabelas
  (dono de tabela ignora RLS por padrão).
- Contexto **transacional**: `SET LOCAL app.tenant_id = '<uuid>'` dentro da transação, definido pelo *backend confiável*
  após resolver o host. `SET` sem `LOCAL` sobrevive ao checkout da conexão no pool e vaza para o próximo request.
- Toda operação de negócio dentro de transação, inclusive leituras — ou um guard que recusa consulta sem contexto.
- Limpeza explícita ao devolver a conexão, e teste que prove que uma transação abortada (`ROLLBACK`) não deixa estado.
- Papel separado e auditado para migrations e para jobs de manutenção cross-tenant.
- **A aplicação continua precisando de autorização e escopo.** RLS impede que o cliente A *leia* linhas de B; não impede
  que um usuário de A sem permissão leia linhas de A. São camadas distintas.

---

## 5. Chave de ativação no `.env`

### 5.1 Variáveis propostas

Nomes seguindo a convenção do projeto (prefixo `BPM_`, lidas **apenas** em `config/bpm.php`):

```dotenv
# Modo de execução. Valores aceitos: true | false | 1 | 0 (estrito). Padrão: false.
BPM_MULTI_TENANT_ENABLED=false

# Estratégia de dados. shared | shared+rls | hybrid. Só lida quando o modo está ligado.
BPM_TENANCY_STRATEGY=shared+rls

# Como o tenant é resolvido. Único valor suportado na v1: host.
BPM_TENANT_RESOLUTION_MODE=host

# Sufixo dos subdomínios de tenant. Usado para validar o Host e montar URLs.
BPM_TENANT_BASE_DOMAIN=tmsa.ind.br

# Tenant que recebe o tráfego no modo legado (desligado). Obrigatório quando false.
BPM_TENANT_LEGACY_KEY=tmsa
```

**Precedência:** `BPM_MULTI_TENANT_ENABLED` governa. Com `false`, as outras quatro são ignoradas (e o boot avisa se
estiverem preenchidas, para não dar falsa sensação de configuração ativa). Com `true`, `BPM_TENANT_RESOLUTION_MODE`,
`BPM_TENANT_BASE_DOMAIN` e `BPM_TENANCY_STRATEGY` passam a ser obrigatórias e `BPM_TENANT_LEGACY_KEY` deixa de ter efeito
sobre o roteamento (segue servindo só para identificar o tenant migrado nos relatórios de reconciliação).

### 5.2 Regras obrigatórias da chave

1. **Só backend.** Lida no bootstrap, apenas em `config/bpm.php`, compatível com `config:cache`. **Nenhuma** variável
   `VITE_*` participa da decisão. O SPA descobre o tenant pela própria origem e pelo que a API responde em
   `/public/branding` e `/public/auth-config` — mecanismo que **já existe** e é o principal facilitador do projeto.
2. **Valores estritos.** Apenas `true|false|1|0`. Qualquer outro valor **falha no boot** com mensagem clara. Nada de
   `filter_var` permissivo aceitando `on`, `yes` ou `sim` como ligado. Precedente no projeto: a ADR-0022 já adota
   *falha fechada* para valor inválido de `BPM_DEMO_URL`.
3. **`false` = modo legado explícito.** Todo tráfego vai para o tenant nomeado em `BPM_TENANT_LEGACY_KEY`, que **precisa
   existir** na tabela `tenant`. **Nunca** inferir tenant de header, cookie, query string ou payload. Rotas e domínios se
   comportam como hoje: qualquer Host é aceito e serve o tenant legado.
4. **`true` = falha fechada.** Toda rota *tenant-aware* exige tenant resolvido e validado. Host desconhecido, domínio
   `pending`/`suspended` ou tenant suspenso retornam erro genérico — **nunca** caem no tenant padrão, e **nunca** revelam
   se o host existe.
5. **O caminho `true → false` não é simétrico.** Com dados de mais de um tenant no banco, voltar para `false` daria ao
   tenant legado acesso ao conjunto todo. O guard de boot **recusa iniciar** nessa combinação (ver 5.4).
6. **A chave nunca apaga nada.** Não remove coluna, não apaga tenant, não desassocia dado. Desligar o multi-tenant não é
   apagar os outros clientes nem entregá-los ao tenant legado.
7. **Alcance.** `config/bpm.php`, `deploy/docker/.env.example` e os modelos por organização, `docker-compose.yml`
   (repassando a variável a `api`, `api-web`, `queue-worker`, `scheduler` e `backup-agent`), e documentação.
8. **Ativação em produção é processo formal**, não *feature flag*: backup verificado, migration + backfill validados,
   *smoke test*, janela de manutenção e rollback ensaiado (seção 11).

### 5.3 Matriz de comportamento

| Ambiente | `false` (legado) | `true` (multi-tenant) |
|---|---|---|
| **Teste (CI)** | Padrão da suíte atual; nenhuma regressão esperada | Suíte paralela obrigatória com Tenant A e Tenant B (seção 11) |
| **Desenvolvimento** | Comportamento de hoje; `localhost:8080` | `a.bpm.localhost` / `b.bpm.localhost` em `BPM_TENANT_BASE_DOMAIN=bpm.localhost`; sem TLS |
| **Homologação** | Comportamento de hoje | Primeiro ambiente a ligar; dois tenants controlados; TLS do ingress |
| **Produção** | Estado inicial e estado de rollback | Só após a Fase 5 concluída e a Fase 6 (piloto) aprovada |
| **Workers / scheduler** | Processam tudo no tenant legado | **Recusam** job sem `tenant_id` no payload; definem o contexto a partir do payload e o limpam ao final de cada job |

### 5.4 Guardas de boot e health-check

A aplicação **não inicia** quando:

| # | Condição | Motivo |
|---|---|---|
| G1 | Valor fora de `true/false/1/0` | Interpretação ambígua de flag de segurança |
| G2 | `false` **e** `COUNT(*) FROM tenant WHERE status <> 'archived' > 1` | Tenant legado veria dados de outros clientes |
| G3 | `false` **e** `BPM_TENANT_LEGACY_KEY` ausente ou não cadastrado | Tráfego sem dono definido |
| G4 | `true` **e** migrations de tenancy pendentes, ou backfill não validado (`tenant_id IS NULL` em tabela *tenant-owned*) | Linha órfã é vazamento potencial |
| G5 | `true` **e** `BPM_TENANT_BASE_DOMAIN` vazia ou `BPM_TENANT_RESOLUTION_MODE` ≠ `host` | Resolução indefinida |
| G6 | `BPM_TENANCY_STRATEGY=shared+rls` **e** RLS não habilitado/forçado nas tabelas esperadas, ou papel da aplicação com `BYPASSRLS` | Camada contratada ausente |
| G7 | `true` **e** `trustProxies` em `*` sem lista explícita | Host-header injection |

O `/up` existente passa a reportar: modo, estratégia, nº de tenants ativos, backfill validado, RLS ativo e divergência
flag↔dados — **sem** listar nomes de tenants nem de domínios.

---

## 6. Subdomínio, domínio e TLS

### 6.1 Caminho da requisição

```
1. DNS         *.tmsa.ind.br (ou registro por cliente) → IP do ingress
2. TLS         certificado curinga termina no ingress corporativo
3. Ingress     valida SNI/Host, define X-Forwarded-*, encaminha ao reverse-proxy da stack
4. nginx       server_name com a lista de nomes atendidos (hoje: `_`)  ← CORRIGIR
5. Laravel     TrustProxies com faixa explícita (hoje: `*`)            ← CORRIGIR
6. Middleware  normaliza e valida Host → resolve tenant_domain → tenant ativo
7. Contexto    vincula tenant imutável ao request; SET LOCAL app.tenant_id na transação
8. Auth        valida membership; valida issuer/audience/tid contra o IdP DO TENANT
9. Autorização Gate/Access, já dentro do escopo
10. Consulta   Eloquent com scope + RLS no PostgreSQL
```

Os passos 4 e 5 são **pré-requisito bloqueante**: hoje o nginx de borda faz `server_name _`,
`proxy_set_header Host $http_host` e `proxy_set_header X-Forwarded-Host $http_host`, e o Laravel faz
`trustProxies(at: '*')` (`bootstrap/app.php`). Nessa combinação, um cliente que envie
`X-Forwarded-Host: outro-cliente.tmsa.ind.br` controla o valor que a aplicação leria como nome de host. **Resolver tenant
por host nessa configuração é entregar a troca de tenant ao cliente.**

### 6.2 DNS

- `*.tmsa.ind.br A <ip-do-ingress>` cobre um nível só: `a.tmsa.ind.br` sim, `x.a.tmsa.ind.br` não.
- O registro curinga **não** cria o tenant. Host não cadastrado em `tenant_domain` precisa falhar fechado — senão o
  curinga vira superfície de enumeração.
- Nomes já usados no domínio (`apidax`, `apidaxhmg`, `n8n`) precisam de registro específico, que tem precedência sobre o
  curinga. Reservar uma lista de slugs proibidos (`www`, `api`, `mail`, `admin`, `apidax`, `n8n`, `demo`, `superadmin`).
- Propagação depende do TTL; não planejar ativação de cliente com janela menor que o TTL do domínio.
- **Confirmar com a TMSA quem opera o DNS de `tmsa.ind.br`** — não foi possível verificar isso no repositório.

### 6.3 TLS

- Certificado curinga `*.tmsa.ind.br` terminando no ingress corporativo, que é onde o HTTPS já termina hoje
  (`edge.conf` linha 2). Curinga cobre um nível: `bpm.cliente.com` (fase futura) exige certificado próprio.
- Renovação automatizada; alarme de expiração. Um curinga vencido derruba **todos** os clientes de uma vez — concentração
  de risco que não existe hoje com `BPM_DEMO_URL` e portas separadas.
- Tráfego interno entre ingress e stack conforme a política do ambiente; o `/flowable-rest/` continua retornando 404 na
  borda (ADR-0001).

### 6.4 Reverse proxy

Mudanças necessárias em `deploy/docker/nginx/edge.conf`:

- `server_name` com a lista de nomes atendidos (ou um `default_server` que retorna 421/444) em vez de `_`.
- Rejeitar `Host` malformado antes do `proxy_pass`.
- **Não** repassar `X-Forwarded-Host` vindo do cliente: sobrescrever sempre com o valor validado pelo ingress.
- Em Laravel: `trustProxies(at: ['<faixa-do-ingress>'])` com os headers explicitamente listados.
- Validar o host normalizado (minúsculas, sem porta, sem ponto final, IDN em punycode) contra `tenant_domain`, rejeitando
  sufixo enganoso (`bpm.tmsa.ind.br.atacante.com`) por comparação de igualdade, **nunca** por `str_ends_with`.

### 6.5 Tabela `tenant_domain`

| Campo | Regra |
|---|---|
| `id` | UUID |
| `tenant_id` | FK |
| `hostname` | único *case-insensitive* (coluna `citext` ou índice em `lower(hostname)`), armazenado normalizado |
| `is_primary` | um por tenant; origem das URLs de e-mail e redirects |
| `status` | `pending` → `active` → `suspended` → `released` |
| `verified_at`, `verification_token` | só na fase de domínio próprio do cliente |
| `released_at` | domínio liberado não é reassociado antes de uma quarentena (sugestão: 30 dias) e nunca sem registro em auditoria |

Histórico preservado: liberar um domínio **não** apaga a linha — senão um host reassociado passa a servir conteúdo de
outro cliente para quem tiver o link ou cache antigo.

**Nunca** resolver tenant por `?tenant_id=`, campo de formulário, header livre, cookie sem assinatura ou subdomínio
parcial não validado.

### 6.6 Casos de borda

| Caso | Tratamento |
|---|---|
| `localhost` / dev | `BPM_TENANT_BASE_DOMAIN=bpm.localhost`; `a.bpm.localhost` resolve pelo `/etc/hosts` ou DNS curinga local |
| Testes | Tenant resolvido por host simulado no request; **nunca** por variável de ambiente dentro do teste |
| Health check `/up` | Rota *tenant-agnostic*; não resolve tenant e não revela domínios |
| Assets estáticos do SPA | Servidos por qualquer host atendido; o SPA é único e descobre o tenant pela origem |
| Links de e-mail | Montados a partir do **domínio primário do tenant**, não de `APP_URL` global — hoje `APP_URL` vem de `PUBLIC_URL` por instância |
| Redirect pós-login | Validado contra os domínios do tenant resolvido; nunca aceitar destino do cliente |
| URLs assinadas de download | Dependem do `Host` (comentário no `edge.conf` linha 23): a assinatura precisa incluir o tenant, senão uma URL válida em um host poderia ser reapresentada em outro |
| Cookies | Escopo no host do tenant (**sem** `SESSION_DOMAIN=.tmsa.ind.br`, que compartilharia sessão entre clientes — exatamente o risco que a ADR-0022 item 5 já documentou) |

### 6.7 Domínio próprio do cliente

`bpm.cliente.com` fica para **fase futura** (pós-Fase 7): exige *ownership challenge* por DNS, emissão e renovação de
certificado por domínio, e traz risco de *takeover* quando o cliente libera o DNS e a entrada continua ativa aqui. Requer
a quarentena de 6.5 e revalidação periódica de posse.

---

## 7. Matriz de isolamento por subsistema

Legenda de isolamento: **L** lógico (`tenant_id` + scope + RLS) · **F** físico (recurso separado) · **C** configuração por
tenant · **—** global intencional.

| # | Subsistema | Dados | Chave de tenant | Isolamento | Teste |
|---|---|---|---|---|---|
| 1 | Usuários e contas locais | `users`, `local_credentials`, `local_identity_token`, `auth_sessions` | `tenant_id` + `tenant_membership` | L | Login de A não autentica em B; `username` igual em A e B |
| 2 | Grupos e papéis | `bpm_groups`, `bpm_group_membership`, `directory_role_mapping` | `tenant_id` | L | Raia de A invisível em B; `key` igual nos dois |
| 3 | Configurações | `app_setting`, `app_setting_revision`, `setting_validation` | `tenant_id` (quebra `key` único) | L + C | A altera e-mail sem afetar B |
| 4 | Identidade visual | `branding_asset`, `/public/branding` | `tenant_id` + host | L + C | Host de A nunca serve logo de B |
| 5 | Definições de fluxo | `process_catalog`, `process_definition_version`, `process_stage_version`, `process_transition_version`, `definition_version_event` | `tenant_id` | L | Mesma chave `compras` em A e B; publicação não colide |
| 6 | Formulários | `form_schema_version`, `form_submission` | via definição/instância | L | Schema de A não abre em B |
| 7 | Instâncias e tarefas | `process_instance`, `task_projection`, `task_draft`, `task_escalation`, `instance_comment`, `instance_link`, `supplier_action`, `approval_round`, `approval_vote` | `tenant_id` | L | `GET` por ID de B retorna 404 genérico |
| 8 | Numeração | `sequence_counter`, `process_instance.number` | `tenant_id` | L | A e B emitem `2026/0001` independentes |
| 9 | Anexos | `attachment`, blobs | `tenant_id` + prefixo `tenants/<uuid>/` na chave | L + F | URL assinada de A recusada no host de B |
| 10 | Auditoria | `audit_event` | `tenant_id` (hoje só `organization_key` do env) | L | Operação em A não aparece na auditoria de B |
| 11 | Entra (login) | `app_setting:entra.auth`, `users.entra_oid/entra_tid`, JWKS | `tenant_identity_provider` | C | Token do Entra de B rejeitado no host de A |
| 12 | Microsoft Graph | `directory_group`, `directory_membership`, `directory_sync_cursor`, `directory_sync_run` | `tenant_id` (quebra `resource` único) | L + C | Cursor delta e credencial por tenant; sync de A não traz grupo de B |
| 13 | **Flowable** | deployments, definitions, instances, tasks, history, variables, external jobs | `tenantId` do engine **=** UUID do tenant | L | Ver 7.1 |
| 14 | AX 2012 R3 | `integration_connection`, `integration_endpoint`, `integration_binding`, `integration_execution` | `tenant_id` + segredo por tenant | L + C | Ver 7.2 |
| 15 | Integrações REST / webhooks | mesmas tabelas + `BPM_INTEGRATION_ALLOWED_HOSTS` | `tenant_id` | L + C | A não usa conexão de B; allowlist por tenant |
| 16 | Segredos | `secret_entry`, `/run/secrets` | `tenant_id` + chave derivada por tenant | L + F | Segredo de A ilegível no contexto de B |
| 17 | E-mail | remetente, transporte, `notification_outbox`, `user_notification` | `tenant_id` | L + C | Remetente e rodapé do tenant; dedupe não cruza |
| 18 | Tempo real (Reverb) | canais privados, `routes/channels.php` | `tenant_id` no nome do canal | L | Autorização de canal nega canal de B |
| 19 | Filas e jobs | `jobs`, `job_batches`, `failed_jobs`, 9 Jobs, `engine_command_outbox` | `tenant_id` **no payload** | L | Dois jobs de tenants diferentes no mesmo worker (ver 11.3) |
| 20 | Cache e locks | `cache`, `cache_locks`, chaves `bpm:setting:`, `bpm:user-photo:`, `bpm:entra:jwks:` | prefixo `t:<uuid>:` | L | Cache de A não responde em B |
| 21 | Sessão | `auth_sessions`, cookie `bpm_local_session` | host do tenant | L + F | Cookie de A inválido em B |
| 22 | Idempotência | `idempotency_record` | `tenant_id` (quebra único global) | L | Mesma chave em A e B não colide |
| 23 | Relatórios | `report_template`, `report_job`, `report_schedule`, `report_schedule_run`, Carbone | `tenant_id` | L | Download de relatório de B recusado; temporários isolados |
| 24 | Busca | `instance_search` | `tenant_id` | L | Busca global de A não lista nada de B |
| 25 | Base de conhecimento | `doc_collection`, `doc_page`, `doc_page_version`, `doc_asset`, `doc_shortcut` | `tenant_id` | L | Slug igual em A e B |
| 26 | Agente de IA | `ai_conversation`, `ai_consent`, `ai_preferences`, `ai_usage_daily` | `tenant_id` | L + C | Conversa de A invisível em B; cota por tenant |
| 27 | Tabelas de decisão | `decision_table`, `decision_table_version`, `decision_evaluation` | `tenant_id` (quebra `name` único) | L | Mesmo nome em A e B |
| 28 | Calendário | `business_calendar`, `business_calendar_holiday` | `tenant_id` | L | Feriado de A não afeta prazo de B |
| 29 | Armazenamento | `storage_target` (hoje `disk` único) | `tenant_id` | L + C | Destino por tenant |
| 30 | Backup | `backup_job`, `backup_catalog`, caminhos `<org>/…` | `tenant_id` | L + F | Ver seção 12 |
| 31 | Observabilidade | logs, correlação, métricas | `tenant_id` pseudonimizado | L | Cliente nunca vê log de outro |
| 32 | Tabelas globais | `jobs`, `cache`, `failed_jobs`, `job_batches`, `audit_purge_guard`, catálogos de sistema | — | — | Marcar explicitamente como globais para não serem confundidas com *tenant-owned* |
| 33 | Operadores TMSA | SuperAdmin, break-glass | sem tenant próprio | C | Acesso temporário, justificado e auditado |

### 7.1 Flowable — o que o `tenantId` do engine **não** resolve

Verificado no Flowable 7.2.0: o `tenantId` é aceito como campo do corpo ao criar deployment e aparece em deployments,
definitions, instances e tasks, com filtros de consulta correspondentes. Mas:

- É um **atributo de dado**, não uma fronteira. O engine **não** recusa uma consulta sem filtro de tenant: quem não
  filtra vê tudo. Toda query precisa ser filtrada **pelo chamador**.
- O REST do Flowable não tem autenticação por tenant: a credencial é única para a instância. Quem alcança o REST alcança
  todos os tenants. Por isso o 404 do `/flowable-rest/` na borda (ADR-0001) deixa de ser higiene e passa a ser **controle
  de isolamento primário**.
- **Nenhuma** chamada do `FlowableRestClient` hoje passa `tenantId`.
- Risco concreto já identificado: `PublishService` monta `deploymentName` como `{chave}:v{n}:{hash12}` e
  `findDeploymentByName` localiza por nome. Dois clientes com a chave `compras` na versão 1 produziriam o mesmo nome. O
  nome precisa incluir o tenant **e** a consulta precisa filtrar por `tenantId`.
- `findProcessByBusinessKey` consulta por *business key*; com numeração por tenant, duas instâncias podem compartilhar a
  mesma — exige `tenantId` no filtro.
- `acquireJobs`/`externalJobs` (tópico `tmsa-integration`) buscam por tópico, sem tenant: um worker acabaria processando
  job de qualquer cliente. Precisa de filtro e de contexto por job.
- Histórico e variáveis seguem a mesma regra: filtrar sempre, nunca confiar no filtro da interface.

**Decisão aberta (D6):** usar `tenantId` no engine compartilhado, ou um engine por tenant. Engine compartilhado é mais
barato e suficiente *se* todas as chamadas filtrarem; engine por tenant reintroduz o custo de ~4 GB que motivou a saída
da ADR-0019.

### 7.2 AX 2012 R3

- *Legal entity* / `DataAreaId` é **configuração da instância** hoje, parâmetro constante do catálogo de integrações
  (ADR-0019 item 5, ADR-0016). Passa a ser **configuração do tenant**.
- Endpoint, credencial e `DataAreaId` precisam ficar presos ao tenant resolvido. Um cliente **não** pode trocar endpoint
  ou credencial para consultar dados de outro — a validação não pode ser só da allowlist de hosts: precisa ser
  "este `integration_connection` pertence a este tenant".
- `BPM_INTEGRATION_ALLOWED_HOSTS` é hoje global; vira allowlist por tenant, mantendo o teto global como limite superior.
- **O AX nunca é exposto ao SPA** (ADR-0006) — isso continua valendo e é reforçado: com multi-tenant, um proxy aberto ao
  navegador seria rota direta de vazamento entre clientes.
- Consultas SQL somente-leitura aprovadas precisam de filtro por *legal entity* **no servidor**, não no parâmetro vindo
  do cliente.

---

## 8. Aplicação segura do contexto de tenant

### 8.1 Sequência (antes de qualquer consulta de negócio)

| Passo | Responsável | Falha |
|---|---|---|
| 1. Normalizar e validar `Host` da fonte confiável | `ResolveTenant` (middleware, logo após `AssignCorrelationId`) | 400 genérico |
| 2. Resolver `tenant_domain` → tenant `active` | `TenantResolver` | 404 genérico, sem revelar existência |
| 3. Vincular contexto **imutável** ao request | `TenantContext` (escopo de request, não singleton global) | 500 |
| 4. Validar membership; no login, validar `iss`/`aud`/`tid` contra o IdP **do tenant** | `TokenUserResolver` estendido | 403 genérico |
| 5. Aplicar escopo em consultas e políticas | global scope + `SET LOCAL app.tenant_id` | — |
| 6. Propagar o tenant **explicitamente** em jobs, eventos, outbox, Flowable, relatórios e storage | camada de serviço | job recusado sem tenant |
| 7. Limpar contexto ao final (request, job e conexão do pool) | middleware terminável + `JobProcessed` | — |

O passo 4 é hoje o ponto mais frágil: `TokenUserResolver` valida o token do Entra contra uma configuração **global**
(`app_setting:entra.auth`, JWKS em cache na chave global `bpm:entra:jwks:`). Com multi-tenant, um token legítimo do Entra
do cliente B seria aceito no host de A se o `issuer`/`audience` não forem validados contra o IdP **do tenant resolvido**.
Isso precisa de teste negativo dedicado (seção 11).

### 8.2 Global scopes × repositórios explícitos

Recomendação: **ambos**, em camadas.

- **Global scope Eloquent** nos 72 models *tenant-owned*: pega o caso comum de graça.
- **RLS** como rede: cobre os 192 pontos `DB::` diretos, que o global scope não alcança.
- **Repositórios/serviços explícitos** nos fluxos sensíveis (engine, relatórios, anexos, diretório), onde o tenant é
  parâmetro obrigatório da assinatura, não contexto implícito.

Bypasses a vigiar e como proteger:

| Bypass | Proteção |
|---|---|
| `withoutGlobalScopes()` / `withoutGlobalScope(TenantScope::class)` | RLS continua valendo; proibido por lint de CI; exige comentário justificando |
| SQL cru (`DB::select`, `DB::statement`) — **192 ocorrências** | RLS; revisão obrigatória; lint que sinaliza SQL novo sem tenant |
| *Eager loads* e relações | FK composta `(tenant_id, id)` impede relação cruzada no próprio banco |
| Jobs e scheduler | Payload sem `tenant_id` é recusado; contexto limpo entre jobs |
| Endpoints administrativos | Papel distinto; break-glass auditado; nunca o papel normal da aplicação |
| Migrations | Papel próprio, único com permissão de contornar RLS, sem acesso pela aplicação |

### 8.3 Constraints de banco

- **FK composta `(tenant_id, id)`** nas relações entre tabelas *tenant-owned*: impede que uma instância de A aponte para
  uma definição de B **mesmo que o código erre**. Exige chave única `(tenant_id, id)` na tabela referenciada. É o
  controle mais barato e mais eficaz da lista.
- **Unicidades passam a ser por tenant** (lista completa em 2.3).
- **Índices `(tenant_id, …)`** à frente dos índices de consulta existentes, para que o planner use o tenant como primeiro
  filtro.
- `NOT NULL` em `tenant_id` só **depois** do backfill validado (seção 9).

### 8.4 Resolução do tenant em código assíncrono

Proibir `Tenant::current()` implícito fora de request. Em job, listener, comando de console e worker do engine, o tenant
é **parâmetro explícito**. Um helper que devolve `null` silenciosamente fora de request é pior que exceção: produz
consulta sem escopo que, sem RLS, varre todos os clientes.

### 8.5 Tentativa do cliente de informar outro tenant

Qualquer `tenant_id` em payload, query ou header que **divirja** do contexto resolvido → **422/403 genérico + evento de
auditoria de severidade alta**. Não "corrigir silenciosamente": a tentativa é sinal.

---

## 9. Modelo de dados e migração do single-tenant

### 9.1 Schema alvo (novas entidades)

| Tabela | Conteúdo |
|---|---|
| `tenant` | `id` (UUID), `slug`, `name`, `status`, `strategy` (`shared`/`dedicated`), `connection_ref`, `created_at`, `activated_at` |
| `tenant_domain` | ver 6.5 |
| `tenant_setting` | configuração por tenant — substitui a `key` global de `app_setting` |
| `tenant_identity_provider` | `tenant_id`, `type` (`entra`/`local`), `external_tenant_id` (o `tid`), `issuer`, `audience`, `client_id`, `authority_host`, `allowed_domains`, `status` |
| `tenant_integration` | `tenant_id`, `kind` (`ax`/`rest`), endpoint, `data_area_id`, referência de segredo, allowlist |
| `tenant_membership` | `tenant_id`, `user_id`, papel no tenant, `status` |
| `tenant_support_access` | break-glass: operador, tenant, justificativa, aprovador, validade, uso efetivo |

**Configuração global do produto × por cliente:** permanecem globais as que descrevem a plataforma (limites de upload,
política de antivírus, teto de hosts de integração, retenção máxima permitida). Viram por tenant as que descrevem o
cliente (identidade visual, Entra, e-mail, retenção efetiva dentro do teto, relatórios, AX).

**Tabelas globais intencionais** (item 32 da matriz) ficam numa lista explícita em código, verificada por teste: uma
tabela nova que não esteja na lista nem tenha `tenant_id` **falha o CI**. É o controle que impede regressão silenciosa.

### 9.2 Plano de migração

| # | Passo | Validação de saída |
|---|---|---|
| 1 | Criar tenant legado (UUID novo, `slug` = `BPM_ORGANIZATION_KEY`) e seu domínio primário, **sem** alterar nada histórico | 1 linha em `tenant`, 1 em `tenant_domain` |
| 2 | Adicionar `tenant_id` **nullable** às tabelas *tenant-owned* | migration reversível; aplicação segue funcionando |
| 3 | Backfill determinístico por relação auditável (instância → definição → catálogo; anexo → instância; etc.), **não** `UPDATE SET tenant_id = default` cego | script **idempotente**, em lotes, com *checkpoint* por tabela |
| 4 | Relatório de reconciliação: contagem por tabela antes/depois, órfãos, FKs cruzadas | **zero** `tenant_id IS NULL` e **zero** relação cruzada; relatório arquivado |
| 5 | Implantar código tolerante a linha antiga e nova (lê com e sem tenant, escreve sempre com) | suíte verde nos dois modos |
| 6 | Tornar `tenant_id` obrigatório em **todos** os writes, jobs e assíncronos | teste que recusa write sem tenant |
| 7 | `NOT NULL`, FKs compostas e índices | migration aplicada sem erro em cópia de produção |
| 8 | Habilitar scopes e RLS; suíte de isolamento | seção 11 completa, verde |
| 9 | Migrar blobs para o prefixo `tenants/<uuid>/`, reindexar busca, invalidar cache, carimbar `tenantId` nos deployments do Flowable | contagem de objetos antes/depois; deployments com tenant |
| 10 | Ligar roteamento por host **primeiro em homologação**; ensaiar rollback | *smoke test* dos dois tenants; rollback ensaiado |

**Passo 9 é o mais subestimado.** Os dados existentes no Flowable não têm `tenantId`, e o engine não permite reescrever o
tenant de um deployment já feito pela API REST. As opções — redeploy das definições ativas com tenant, ou conviver com
dados "sem tenant" tratados como pertencentes ao legado — precisam de decisão (D6) e de ensaio com cópia real.

### 9.3 Importar um segundo tenant de teste

Criar vazio (como a ADR-0019 já faz para IMS: SuperAdmin cria os administradores, processos entram por importação BPMN) e
**não** copiar dados do legado. Se for preciso cenário realista, importar BPMN e **gerar** instâncias novas no tenant B —
nunca reatribuir instâncias existentes, que é a via mais provável de criar relação cruzada.

Para evitar *cross-link*: FKs compostas **antes** de criar o tenant B (passo 7 antes do 10), e um teste que tenta
explicitamente gravar uma instância de B apontando para definição de A e espera erro **do banco**.

**Sem downtime** é alcançável para os passos 1-6 (coluna nullable, código tolerante). Os passos 7, 9 e 10 pedem janela:
`NOT NULL` + FKs em tabelas grandes travam escrita, e a migração de blobs e o redeploy no Flowable não são atômicos.
Janela mais segura: fora do horário comercial, com `HoldDuringRestore`/modo seguro já existentes (ADR-0021) segurando o
tráfego.

---

## 10. Provisionamento, operação e ciclo de vida

### 10.1 Fluxo de provisionamento

1. Criar `tenant` (UUID, slug reservado contra a lista proibida de 6.2) e `tenant_domain` em `pending`.
2. DNS/certificado/rota conforme a infraestrutura; domínio passa a `active` só após responder.
3. Identidade visual, idioma, fuso e parâmetros regionais.
4. **Entra:** registrar `tenant_identity_provider` com `external_tenant_id`, `issuer`, `audience`, `client_id`,
   `authority`, redirects e escopos; obter consentimento administrativo **do cliente**. *Não criar App Registration sem
   autorização escrita.*
5. Usuários e grupos: sincronização Graph com credencial e cursor próprios; mapeamento de papéis; primeiro administrador
   do cliente (SuperAdmin, como já se faz para a IMS).
6. E-mail (remetente, transporte, rodapé) e políticas de login (ADR-0015).
7. Integrações AX/ERP: endpoint, `DataAreaId`, segredos, allowlist.
8. Templates, fluxos (importação BPMN), schemas Form.io e permissões iniciais.
9. Verificação de saúde + **verificação de isolamento** + envio de teste **somente em ambiente aprovado** (nunca
   disparando e-mail ou chamada ao AX de produção do cliente sem autorização).
10. Ativar o tenant e registrar auditoria do provisionamento completo.

### 10.2 Estados

| Estado | Login | Fluxos e tarefas | E-mail | Domínio | Retenção |
|---|---|---|---|---|---|
| `provisioning` | só operador | parado | suspenso | `pending` | n/a |
| `active` | normal | normal | normal | `active` | política do tenant |
| `suspended` | **bloqueado** (erro genérico) | instâncias **congeladas**, nada avança, timers não disparam | suspenso | `suspended` | preservada |
| `decommissioning` | só operador | parado | suspenso | `suspended` | exportação em curso |
| `archived` | nenhum | somente leitura para operador | nenhum | `released` (após quarentena) | conforme contrato |

Suspender **não apaga histórico**. Encerrar um tenant = exportar (SQL filtrado + blobs + configurações + dados
correspondentes do Flowable e do índice), validar a exportação, entregar, e **só então** arquivar conforme a política
contratual e o prazo legal de retenção. Exclusão definitiva é operação separada, com dupla aprovação.

---

## 11. Segurança, threat model e testes de isolamento

### 11.1 Controles

| Área | Controle |
|---|---|
| Criptografia | TLS no ingress; em repouso conforme o ambiente; **chave de cofre derivada por tenant** a partir de `BPM_SECRETS_KEY_FILE`, para que comprometer o contexto de A não abra os segredos de B |
| Credenciais | Entra/Graph, AX, SMTP e Carbone **separados por tenant**; nunca no SPA, HTML, log ou canal de suporte |
| Menor privilégio | Papel da aplicação **sem** `BYPASSRLS` e **não** dono das tabelas; papel separado para migrations; papel de leitura para BI |
| Break-glass | `tenant_support_access`: justificativa, MFA, aprovação quando aplicável, **expiração automática**, trilha completa e notificação ao cliente conforme contrato |
| Cookies / CORS / CSRF / CSP | Cookie no host do tenant, **sem** `SESSION_DOMAIN` de domínio pai; CORS e CSP por tenant; `VerifyLocalCookieCsrf` revalidado sob subdomínios |
| OIDC | `redirect_uri` e `post_logout_redirect_uri` no host do tenant; `issuer`/`audience` validados contra o IdP do tenant |
| Cotas | Limite de requisições, upload, relatórios e jobs **por tenant** — hoje o `throttle:api` é global e um cliente ruidoso afeta todos |
| Erros | Resposta genérica (o `ApiProblem`/RFC 7807 já existente ajuda), sem revelar existência, campos ou contagens |

### 11.2 Threat model resumido

**Ativos:** dados de processo, anexos, usuários, segredos de integração, configuração, auditoria.
**Fronteiras:** navegador → ingress → nginx → Laravel → (PostgreSQL | Flowable | storage | Graph | AX | SMTP).

| # | Cenário de fuga | Vetor concreto neste código | Mitigação |
|---|---|---|---|
| T1 | Consulta sem escopo | 192 chamadas `DB::` diretas | RLS + lint + revisão |
| T2 | ID de outro tenant | 316 rotas, muitas com `{id}` UUID | Scope + RLS + 404 genérico + FK composta |
| T3 | Host forjado | `trustProxies('*')` + `X-Forwarded-Host $http_host` | Proxies confiáveis explícitos; `server_name`; validação contra `tenant_domain` |
| T4 | Token do IdP errado | `entra.auth` global, JWKS em cache global | `issuer`/`audience`/`tid` validados contra o IdP do tenant; cache de JWKS por tenant |
| T5 | Cache cruzado | Chaves `bpm:setting:`, `bpm:user-photo:` sem tenant | Prefixo `t:<uuid>:` obrigatório |
| T6 | Vazamento por fila | 9 Jobs sem tenant no payload; worker único | Tenant obrigatório no payload; contexto limpo entre jobs; teste 11.3 |
| T7 | Flowable | Nenhuma chamada filtra por tenant; `deploymentName` colide | `tenantId` em todas as chamadas; nome com tenant; REST nunca exposto |
| T8 | Arquivo | `attachment.object_key` único global; URL assinada depende do `Host` | Prefixo por tenant; tenant na assinatura |
| T9 | Relatório | Carbone compartilhado, temporários em disco comum | Diretório e fila por tenant; limpeza garantida |
| T10 | Suporte administrativo | SuperAdmin hoje é por instância | Break-glass expirável e auditado |
| T11 | SSRF por integração | `BPM_INTEGRATION_ALLOWED_HOSTS` global | Allowlist por tenant sob teto global; `TargetPolicy`/`HostResolver` revalidados |
| T12 | Enumeração de domínios | DNS curinga aceita qualquer nome | Falha fechada idêntica para host inexistente e tenant suspenso; sem diferença de tempo de resposta |
| T13 | Sessão residual no pool | `SET` sem `LOCAL`; transação abortada | `SET LOCAL`; limpeza no checkin; teste 11.3 |

### 11.3 Plano de testes

Dois tenants (**A** e **B**) com usuários, fluxos, instâncias, anexos e configurações distintos. Critério **zero-trust**:
requisição com ID válido de outro tenant devolve resposta **genérica**, sem revelar existência, campo ou contagem — e
isso vale também para listas, totais e paginação.

Cobertura exigida:

1. CRUD, listas, filtros, paginação, busca e endpoints por ID — para **cada** uma das 316 rotas (gerado, não escrito à mão).
2. Usuários, grupos, papéis e (se houver) troca de contexto.
3. Flowable: start, tarefas, complete, histórico, variáveis, deployments e diagramas.
4. Form.io: schemas, submissões, anexos, *preview* e download.
5. Auditoria, exportação, relatórios e jobs de geração.
6. Entra/Graph: cursores, tokens, sync, grupos e eventos — incluindo **token válido de B rejeitado no host de A**.
7. AX: credenciais, *legal entity* e dados retornados.
8. Cache, sessão, jobs, *retries*, scheduler, locks e outbox.
9. Host desconhecido, host manipulado (`X-Forwarded-Host`), domínio suspenso, tenant suspenso, usuário sem membership.
10. RLS: papel sem bypass, conexão do pool reutilizada, transação abortada que poderia deixar estado de sessão.
11. **Teste do worker (obrigatório):** dois jobs consecutivos de tenants diferentes no **mesmo** processo de worker,
    provando que o contexto não vaza do primeiro para o segundo. Vale para `ProcessEngineCommand`, `SendNotification`,
    `GenerateReport`, `RunDirectorySync` e `SyncInstanceProjection`.
12. **Guarda estrutural no CI:** tabela nova sem `tenant_id` e fora da lista de globais → falha. Unicidade de coluna única
    em tabela *tenant-owned* → falha. Relação sem FK composta → falha.

As 110 suítes atuais permanecem rodando no modo legado, para provar que a flag desligada não regride nada.

---

## 12. Backup, recuperação e observabilidade

A ADR-0021 hoje faz backup **do banco inteiro** por instância, com caminhos `<org>/…` e restauração por `dr-restore.sh`,
`backup-agent`, `docker-gate` e modo seguro. Em schema compartilhado isso muda de natureza:

| Necessidade | Em schema compartilhado |
|---|---|
| Backup/restore do ambiente | Continua igual (dump completo) |
| Backup **de um tenant** | Deixa de ser `pg_dump` e vira **exportação lógica filtrada** — ordem topológica das 83 tabelas, consistência referencial, blobs, templates, configurações e dados correspondentes de Flowable e do índice de busca |
| **Restaurar um tenant sem tocar nos outros** | O problema difícil: restauração parcial dentro de banco vivo. Exige importação para schema temporário + troca controlada, ou restauração do banco inteiro em cópia e reimportação só do tenant |
| Integridade | Reconciliação de IDs e relações após restauração, no mesmo formato do relatório do passo 4 da seção 9.2 |
| RPO/RTO | **A decidir com a TMSA.** Não há número a comprometer aqui; hoje o RPO/RTO é por instância e muda quando um incidente passa a afetar todos os clientes de uma vez |

Esse é um argumento forte a favor do modelo **híbrido**: cliente com exigência contratual de restauração pontual vai para
banco dedicado, onde `pg_dump`/`pg_restore` resolvem nativamente.

Observabilidade:

- `tenant_id` (pseudonimizado) em log, métrica e trace, junto do `X-Correlation-Id` que já existe. Sem payload sensível.
- Painéis por tenant: disponibilidade, erro, fila, uso/cota e operações administrativas.
- Retenção e acesso segregados: nenhum cliente acessa observabilidade de outro. Acesso de operador é break-glass.

---

## 13. Roadmap por fases

Premissas das estimativas: 1 backend sênior dedicado, 1 frontend ~40%, 1 infra/DBA ~30%, segurança sob demanda; sem
congelar a entrega de produto em paralelo (se houver congelamento, encurta ~25%). S ≈ até 1 semana, M ≈ 2-3, L ≈ 4-6,
XL ≈ 7+. **São estimativas relativas, não compromisso de data.**

### Fase 0 — Descoberta e decisões · S-M · risco baixo
- **Objetivo:** fechar as decisões que mudam a arquitetura antes de qualquer código.
- **Atividades:** inventário (este documento), modelo de cliente, membership, SLA e nível de isolamento por contrato,
  compliance/LGPD, domínios e quem opera DNS, volume projetado, estratégia de banco, divisão de responsabilidade
  operacional.
- **Bloqueadores:** D1-D8 da seção 14.
- **Entregáveis:** ADR nova **substituindo a ADR-0019** (uma ADR é a forma correta de reverter outra neste projeto);
  decisões registradas.
- **Responsáveis:** produto, arquitetura, jurídico, infra.
- **Saída:** decisões aprovadas por escrito. **Bloqueia todas as demais fases.**

### Fase 1 — Arquitetura e prova de conceito · M · risco médio
- **Objetivo:** provar o mecanismo ponta a ponta com dois tenants, sem tocar no produto.
- **Atividades:** `tenant`/`tenant_domain`; middleware de resolução por host; **endurecimento de `trustProxies` e
  `server_name` (bloqueante)**; `TenantContext`; prova de RLS com `SET LOCAL` em pool; chamada isolada ao Flowable com
  `tenantId`; um IdP por tenant; *smoke test* de dois tenants.
- **Entregáveis:** PoC em branch, relatório de prova de RLS, decisão sobre engine compartilhado × por tenant (D6).
- **Saída:** dois tenants respondendo em hosts distintos, com isolamento demonstrado nas quatro camadas (banco, engine,
  storage, identidade).
- **Risco:** se a PoC de RLS em pool não fechar, a estratégia recomendada cai e volta-se ao híbrido com banco dedicado.

### Fase 2 — Fundação de dados · L-XL · risco **alto** · caminho crítico
- **Objetivo:** `tenant_id` em todo o domínio, com backfill validado.
- **Atividades:** entidades da seção 9.1; migração dos passos 1-7; ~30 unicidades para escopo de tenant; FKs compostas;
  índices; global scopes nos 72 models; revisão dos 192 pontos `DB::`; **reestruturação de `app_setting` para
  `tenant_setting`** (o item mais invasivo: mexe em branding, Entra, e-mail, retenção e relatórios de uma vez); chave de
  ativação e guardas de boot; guarda estrutural no CI.
- **Bloqueadores:** D2 (membership), D3 (configuração global × por tenant).
- **Responsáveis:** backend, DBA.
- **Saída:** zero `tenant_id IS NULL`, relatório de reconciliação arquivado, suíte atual verde nos dois modos.
- **Risco:** maior fase, maior chance de conflito com entregas de produto em paralelo. Mitigação: janela de baixa
  atividade de produto, ou aceitar retrabalho de merge.

### Fase 3 — Isolamento de runtime e serviços · L · risco alto · caminho crítico
- **Objetivo:** tudo que roda fora do request.
- **Atividades:** `tenantId` em **todas** as chamadas do `FlowableRestClient` e no `deploymentName`; tenant obrigatório
  no payload dos 9 Jobs, do `engine_command_outbox` e do `notification_outbox`; limpeza de contexto entre jobs; prefixo
  de cache; prefixo de blob + migração dos objetos existentes; relatórios e Carbone; AX e integrações por tenant;
  Entra/Graph com cursor e credencial por tenant; e-mail; canais do Reverb; logs com `tenant_id`.
- **Depende de:** Fase 2.
- **Saída:** teste do worker (11.3 item 11) verde; nenhuma chamada ao engine sem tenant.
- **Paralelizável:** storage, relatórios e e-mail podem andar junto de Flowable e filas, com pessoas diferentes.

### Fase 4 — Administração e provisionamento · L · risco médio
- **Objetivo:** operar tenants sem acesso ao banco.
- **Atividades:** console de tenants e domínios; identidade visual; IdP; grupos e papéis; credenciais e integrações;
  cotas; ciclo de vida (10.2); break-glass com expiração.
- **Depende de:** Fases 2 e 3. **Paralelizável** com a Fase 3 na parte de frontend.
- **Responsáveis:** frontend, backend, produto, design.

### Fase 5 — Homologação e segurança · M-L · risco médio · **bloqueia produção**
- **Atividades:** pentest focado em fronteira de tenant (externo, de preferência); threat model revisado; backup/restore
  **de um tenant** ensaiado de verdade (seção 12); teste de carga com vizinho ruidoso; ensaio completo da migração sobre
  cópia de produção; runbooks.
- **Saída:** nenhum achado alto aberto; restauração de tenant comprovada; migração ensaiada com tempo medido.

### Fase 6 — Piloto · M · risco médio
- **Atividades:** homologação com o tenant legado + um segundo tenant controlado (a IMS é o candidato natural); flag
  ligada; métricas comparadas com a instância atual; plano de rollback exercitado; suporte preparado.
- **Saída:** duas semanas sem incidente de isolamento e sem regressão de desempenho.
- **Rollback:** voltar o DNS para as stacks da ADR-0019, que **seguem existindo** durante toda a fase. Essa é a rede de
  segurança mais valiosa do plano — não desmontar as stacks antes da Fase 7 concluída.

### Fase 7 — Produção e escala · M, contínuo · risco médio
- **Atividades:** ativação gradual (um cliente por vez, nunca todos); SLO e operação; recuperação de desastre
  multi-tenant; rota de isolamento físico para cliente que exigir; estratégia de upgrade (uma migration passa a afetar
  todos de uma vez — perda real frente à ADR-0019, que permite atualizar um cliente antes do outro).

### Caminho crítico e dependências

```
Fase 0 ──▶ Fase 1 ──▶ Fase 2 ──▶ Fase 3 ──▶ Fase 5 ──▶ Fase 6 ──▶ Fase 7
                                    └──▶ Fase 4 ──┘
```

- **Caminho crítico:** 0 → 1 → 2 → 3 → 5 → 6 → 7. Fases 2 e 3 dominam o prazo.
- **Paralelizável:** Fase 4 (console) com o fim da Fase 3; dentro da Fase 3, storage/relatórios/e-mail com
  Flowable/filas; documentação e runbooks a partir da Fase 2.
- **Bloqueiam produção:** endurecimento de proxy e `server_name` (Fase 1); backfill validado (Fase 2); teste do worker
  (Fase 3); pentest de fronteira e restauração de tenant ensaiada (Fase 5); piloto sem incidente (Fase 6).

---

## 14. Viabilidade técnica e custo operacional

### 14.1 Veredito

**Viável com condições.** As condições:

1. Gatilho de negócio real (seção 1.2) — senão a ADR-0019 já atende e com isolamento melhor.
2. RLS como camada obrigatória, não opcional — com 192 pontos `DB::` e 2 Policies, o `tenant_id` sozinho é insuficiente.
3. Endurecimento de proxy e validação de `Host` **antes** de qualquer resolução por host.
4. Rota híbrida de banco dedicado prevista desde o modelo de dados.
5. Pentest externo de fronteira de tenant e restauração de tenant ensaiada antes de produção.
6. Stacks da ADR-0019 mantidas vivas como rollback até o fim da Fase 7.

### 14.2 Estratégia por release

- **Release 1:** banco e schema compartilhados, `tenant_id`, RLS, resolução por host, `BPM_MULTI_TENANT_ENABLED`.
- **Evolução:** banco dedicado por tenant para quem exigir isolamento físico, sem reescrever a aplicação — o roteamento
  de conexão é por tenant e o `tenant_id` segue nas tabelas.

### 14.3 Riscos principais

| Camada | Risco |
|---|---|
| Laravel | 192 pontos `DB::` e autorização procedural; `withoutGlobalScopes` em código futuro; contexto em 9 Jobs e no scheduler |
| PostgreSQL | RLS mal configurado (dono de tabela, `BYPASSRLS`, `SET` sem `LOCAL`); ~30 unicidades; `NOT NULL` e FKs em tabelas grandes; *noisy neighbor* |
| Flowable | `tenantId` é dado, não fronteira; REST sem auth por tenant; colisão de `deploymentName`; **dados existentes sem tenant, não reescrevíveis pela API REST**; worker de job externo por tópico |
| Integrações legadas (AX 2012 R3) | `DataAreaId` hoje é da instância; credencial e endpoint por tenant; SQL somente-leitura precisa de filtro no servidor; sistema legado sem noção de tenant |
| Identidade | `entra.auth` global e JWKS em cache global; aceitar token do IdP errado é o vetor mais silencioso |
| Operacional | Uma migration passa a afetar todos os clientes; um certificado curinga vencido derruba todos; um incidente deixa de ser de um cliente |

### 14.4 Custos operacionais adicionais

- **Infraestrutura:** cai por cliente (hoje ~4 GB de RAM e 15 contêineres por organização), sobe por banco (um
  PostgreSQL maior, com índices por tenant e mais pressão de I/O).
- **DNS/TLS:** gestão de curinga, renovação automatizada, alarme de expiração, registro por cliente.
- **Backup:** exportação lógica por tenant é desenvolvimento **e** custo recorrente de execução e validação.
- **Monitoramento:** painéis e alertas por tenant; cota e vizinho ruidoso.
- **Credenciais:** N conjuntos de Entra/Graph/AX/SMTP, com rotação.
- **Migrations:** cada release passa a ser evento multi-cliente, com janela negociada entre clientes.
- **Suporte e incidentes:** break-glass, comunicação a múltiplos clientes, e o fato de um incidente poder ser
  classificado como vazamento entre clientes — categoria que hoje não existe.

### 14.5 O que ainda precisa ser medido antes de estimar custo em dinheiro

Quantidade de tenants e horizonte; usuários concorrentes por tenant; volume de instâncias, tarefas e anexos (GB);
taxa de jobs e de chamadas ao AX; SLA por contrato; retenção por cliente; exigência contratual de isolamento; orçamento.

### 14.6 Opções de implantação e sinais de upgrade

| Opção | Quando |
|---|---|
| Stack compartilhada (recomendada para o R1) | Muitos clientes pequenos ou médios, sem exigência contratual de isolamento |
| Banco dedicado dentro da mesma stack | Cliente regulado, com exigência de restauração pontual, ou que passe a dominar o I/O |
| Cluster dedicado | Exigência de residência de dados, SLA diferenciado ou janela de manutenção própria |
| Híbrido (recomendado como arquitetura) | O caso real: maioria compartilhada, exceções isoladas |

**Sinais a medir para promover um cliente a isolado:** participação em I/O e CPU do banco; tamanho absoluto (quando o
dump do tenant passa a dominar a janela de backup); exigência contratual nova; incidente de desempenho atribuído a um
vizinho; necessidade de janela de manutenção própria.

### 14.7 O que **não** resolve o problema sozinho

DNS curinga; coluna `tenant_id`; `tenantId` do Flowable; `BPM_MULTI_TENANT_ENABLED`; RLS sem autorização na aplicação;
autorização na aplicação sem RLS. O isolamento é a **soma** — resolução validada de host, contexto transacional
confiável, escopo em consulta, RLS, autorização, contexto explícito no assíncrono e testes negativos.

---

## 15. Decisões pendentes e perguntas para a TMSA

| # | Decisão | Por que bloqueia | Fase |
|---|---|---|---|
| D1 | Qual gatilho da ADR-0019 passou a valer — mesma tela, relatório consolidado ou >5 organizações? | Se nenhum, o roadmap não deve ser executado | 0 |
| D2 | Usuário pertence a um ou a vários tenants? | Muda papéis, sessão, Entra e auditoria | 0 → 2 |
| D3 | Quais configurações são da plataforma e quais são do cliente? | Define a reestruturação de `app_setting` | 0 → 2 |
| D4 | O Entra é o tenant **do cliente** (multi-IdP) ou todos entram no tenant da TMSA? | Muda a Fase 1 inteira e o provisionamento | 0 → 1 |
| D5 | Algum cliente exige isolamento **físico** por contrato? | Define se o híbrido é obrigatório no R1 | 0 |
| D6 | Flowable: engine compartilhado com `tenantId`, ou um engine por tenant? | Custo e migração dos dados existentes sem tenant | 1 |
| D7 | Quem opera DNS e certificado de `tmsa.ind.br`, e qual o TTL? | Prazo de ativação de cliente | 0 |
| D8 | RPO/RTO por tenant e exigência de restauração pontual | Dimensiona a seção 12 | 0 → 5 |
| D9 | A TMSA assume papel de operadora (LGPD) sobre dados de terceiros? | Retenção, exclusão, exportação, residência, contrato | 0 |
| D10 | AX: cada cliente tem seu próprio AX, ou é o AX da TMSA com `DataAreaId` diferente? | Muda credencial, endpoint e superfície de risco | 0 → 3 |
| D11 | Haverá domínio próprio do cliente (`bpm.cliente.com`)? | Certificado por domínio e *ownership challenge* | pós-7 |
| D12 | Janela de manutenção aceitável, agora compartilhada entre clientes | Negociação contratual de upgrade | 7 |

---

## 16. Referências técnicas

Documentação oficial consultada ou a consultar na execução:

- **PostgreSQL 17** — Row Security Policies (`CREATE POLICY`, `FORCE ROW LEVEL SECURITY`, interação com dono de tabela e
  `BYPASSRLS`); `SET LOCAL` e escopo transacional de parâmetros; índices parciais.
  <https://www.postgresql.org/docs/17/ddl-rowsecurity.html>
- **Laravel 13** — configuração e `config:cache` (leitura de `env()` só em arquivos de config); `TrustProxies`;
  middleware e escopo de request; *global scopes* do Eloquent; filas e *job payload*.
  <https://laravel.com/docs>
- **Flowable 7.2** — REST API: `tenantId` como campo de formulário na criação de deployment e filtros de `tenantId` nas
  consultas de deployments, definitions, instances e tasks. **Verificado:** é atributo de dado, sem imposição pelo
  engine. Confirmado via documentação da própria versão. A semântica de multi-tenant com schema separado
  (`MultiSchemaMultiTenantProcessEngineConfiguration`) existe no engine Java, **não** pela API REST usada aqui — avaliar
  na D6.
  <https://www.flowable.com/open-source/docs/>
- **Microsoft Entra ID / Microsoft Graph** — validação de token (`iss`, `aud`, `tid`), JWKS e rotação de chaves;
  consentimento administrativo por tenant; aplicativo multi-tenant; *delta query* e cursores por tenant.
  <https://learn.microsoft.com/entra/identity-platform/>
- **Docker / Compose** — variáveis de ambiente por serviço, segredos, limites de recurso.
- **nginx** — `server_name`, `default_server`, repasse e validação de `Host` e `X-Forwarded-*`.

Não foi assumido nenhum comportamento de produto ou de licença que não esteja no repositório ou na documentação oficial.

---

## 17. Revisão de consistência

Verificação final pedida no escopo — nenhum requisito de tenant ficou só na interface:

| Camada | Onde o tenant entra | Seção |
|---|---|---|
| Interface (SPA) | Descobre o tenant pela própria origem; branding e Entra vêm da API em tempo de execução (já existe). **Nunca** é fonte de verdade | 2.1, 5.2 |
| Request | Middleware resolve por `Host` validado; contexto imutável | 8.1 |
| Banco | `tenant_id` + scope + RLS + FK composta `(tenant_id, id)` | 4.3, 8.3 |
| Filas e jobs | Tenant **obrigatório** no payload dos 9 Jobs, do `engine_command_outbox` e do `notification_outbox`; contexto limpo entre jobs | 7 (#19), 11.3 (#11) |
| Flowable | `tenantId` em deploy, start, consulta, histórico, variáveis e job externo; nome do deployment com tenant | 7.1 |
| Anexos | Prefixo `tenants/<uuid>/`; tenant na URL assinada | 7 (#9), 11.2 (T8) |
| Relatórios | Fila, execução, temporários e download por tenant | 7 (#23), 11.2 (T9) |
| Entra / Graph | IdP, `issuer`/`audience`, JWKS, credencial e cursor delta por tenant | 7 (#11-12), 8.1 |
| AX | Endpoint, credencial e `DataAreaId` presos ao tenant; nunca exposto ao SPA | 7.2 |
| Cache e sessão | Prefixo por tenant; cookie no host do tenant, sem domínio pai | 7 (#20-21) |
| Observabilidade | `tenant_id` pseudonimizado em log, métrica e trace | 12 |
| Suporte | Break-glass expirável e auditado, separado do usuário de cliente | 10, 11.1 |

**Nada foi habilitado, migrado ou criado.** Nenhuma flag foi ligada, nenhum tenant real existe, nenhuma migração de
dados foi executada. Este documento é a entrega.
