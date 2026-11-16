# BPM TMSA — contexto de QA e qualidade de software

Referência viva para tarefas de QA, testes, correção de bugs e mudanças em verificações. **Não substitui** as fontes: confira-as antes de agir. Produto, regras e requisitos de negócio estão em `BPM_PROJECT_CONTEXT.md`; regras técnicas em `.github/agents/BPM.agent.md`; rastreio requisito → teste em `docs/po159/matriz-requisitos-testes.md`. Este documento não duplica esses três: aponta para eles e cobre o que nenhum deles cobre (mapa e execução dos testes, lacunas, riscos de qualidade).

Legenda: **[C]** Confirmado (visto em arquivo ou executado) · **[I]** Inferido · **[V]** A validar com a equipe.

## 1. Metadados e escopo

| Item | Valor |
|---|---|
| Projeto | BPM TMSA — monorepo `apps/api` (Laravel), `apps/web` (Vue SPA), `apps/flowable`, `deploy/docker` |
| Data da análise | 2026-11-15, branch `hmg`, HEAD `f06552e` |
| Examinado | `AGENTS.md` (raiz e `apps/api`), `.github/agents/BPM.agent.md`, `phpunit.xml`, `composer.json`, `phpstan.neon`, `package.json`, `vite.config.ts`, `.oxlintrc.json`, `apps/api/tests/**`, specs de `apps/web/src`, `deploy/docker/tests/`, `docs/po159/matriz-requisitos-testes.md`, `docs/runbook.md`, lista de ADRs, `git log` |
| Não examinado | conteúdo de cada teste um a um; `apps/flowable`; `.github/copilot/references/` (fora do Git); ambientes de homologação |
| Manutenção | atualizar só com mudança duradoura e evidenciada (ferramenta, comando, estratégia, critério), com data e fonte na seção 15 |

## 2. Produto sob a ótica de qualidade

Plataforma de processos (BPMN no Flowable REST, privado) com formulários Form.io só no cliente, API Laravel como única API pública e SPA Vue. Fluxos de maior impacto, segundo as fontes [C]: publicação de definições (`FlowAuthoringTest`), execução de tarefas/instâncias (`RuntimeTest`), validação de submissões (`SubmissionProcessor`), consistência com o engine via outbox/reconciliação (ADR-0005), autenticação Entra/local/SuperAdmin (ADR-0015/0017/0022), backup e recuperação (ADR-0021). Processos de negócio (PO 159, FOR-784, FOR-023): ver `BPM_PROJECT_CONTEXT.md` §5.

Riscos de falha com base documental [C]: divergência API ↔ Flowable (comandos `RECONCILIATION_REQUIRED`/`FAILED`, skill `bpm-runtime-debugging`); schema Form.io inseguro (sanitizador obrigatório, ADR-0003); autorização no servidor como única fonte de verdade (`BPM.agent.md`, Regras não negociáveis); restauração que apaga dados (`deploy/docker/tests/backup-e2e.mjs`). Criticidade relativa entre eles: **não identificada nas fontes** [V].

## 3. Arquitetura e componentes testáveis

| Componente | Onde | Como é testado |
|---|---|---|
| API Laravel (PHP ^8.3, Laravel ^13.17) | `apps/api/app`, contrato em `apps/api/openapi.yaml` | PHPUnit [C] |
| Compiladores/sanitizadores (condição, fórmula, Form.io, submissão) | `apps/api/app` | Testes unitários [C] |
| Engine Flowable REST | `apps/flowable`, cliente na API | `FakeFlowable` nos Feature; Flowable real e dedicado na suíte Integration [C] |
| SPA Vue 3 + PrimeVue + bpmn-js + Form.io | `apps/web/src` | Vitest + jsdom + Vue Test Utils [C] |
| Stack Docker (proxy, filas, scheduler, backup, docker-gate) | `deploy/docker` | scripts em `deploy/docker/tests/` [C] |
| Integrações externas (Entra/Graph, SMTP, AX, Azure Blob, Carbone, Teams) | — | Fakes (`tests/Support/Fake*.php`), `Http::fake`, mocks; reais **não** exercitados [C] |

## 4. Stack e ferramentas de QA

**Configuradas e usadas** [C]:

| Ferramenta | Configuração | Comando |
|---|---|---|
| PHPUnit (suítes Unit, Feature, Integration) | `apps/api/phpunit.xml` | `php artisan test` |
| Larastan nível 5, sem baseline, em `app` e `routes` | `apps/api/phpstan.neon` | `composer analyse` |
| Laravel Pint (modo verificação) | `composer.json` → `lint` | `composer lint` |
| Mockery, Faker | `require-dev` | — |
| Vitest 5 + jsdom + @vue/test-utils, timeout 30 s | `apps/web/vite.config.ts` | `npm test` |
| vue-tsc (checagem de tipos, inclui specs) | `package.json` | `npm run typecheck` / `npm run build` |

**Presentes, mas sem script nem uso documentado** [C/I]: `oxlint` (`.oxlintrc.json`, só categoria `correctness`), `oxfmt` (`.oxfmtrc.json`), `eslint` (dependência, sem arquivo de configuração encontrado). Não há `npm run lint` no SPA.

**Usada só manualmente** [C]: Playwright via MCP para conferência E2E no navegador (citado na matriz, linhas de "Playwright (MCP)"; capturas em `.playwright-mcp/`). Não há `playwright.config` nem suíte E2E versionada.

**Não identificadas** nas fontes: medição de cobertura, testes de mutação, acessibilidade automatizada (axe/pa11y/Lighthouse), carga/desempenho (k6/JMeter), SAST/varredura de dependências automatizada.

## 5. Mapa dos testes existentes

| Nível | Local | Quantidade (2026-11-15) | Dependências | Observações |
|---|---|---|---|---|
| Unitário API | `apps/api/tests/Unit` | 7 arquivos | nenhuma | Condição, célula de decisão, regras de formulário, sanitizador, fórmula, assinatura, submissão [C] |
| Feature API (HTTP/serviço) | `apps/api/tests/Feature` | 53 arquivos | SQLite em memória, fakes | `RefreshDatabase` em 61 arquivos; `Http::fake` em 11 [C] |
| Integração API | `apps/api/tests/Integration` | 8 arquivos | Flowable REST real **dedicado** (`FLOWABLE_IT_URL/USER/PASSWORD`); `AzuriteBlobTest` usa Azurite | Pulados sem a variável (`markTestSkipped`) [C] |
| Componente/unidade SPA | `apps/web/src/**/*.spec.ts` | 77 arquivos | jsdom | Concentração em `components/forms`, `views`, `runtime`, `editor`, `diagram` [C] |
| Infra/operação | `deploy/docker/tests/` | 3 scripts | Docker, stacks descartáveis | `backup-e2e.mjs` (stack `bpm-drtest`, restaura e apaga volumes), `dr-linux-test.mjs`, `docker-gate-test.sh` [C] |
| E2E navegador | — | nenhum versionado | stack local | Manual via Playwright MCP [C] |

Dublês de teste: `apps/api/tests/Support/` (`FakeFlowable`, `FakeGraph`, `FakeMail`, `FakeAzureBlob`, `FakeDns`, `FakeBackupTools`); fixtures em `tests/Fixtures/` (chave privada de teste do Entra, OpenAPI de amostra do AX) [C]. Mock do AX: valores iniciados por `NAOEXISTE` = não encontrado, `INDISPONIVEL` = AX fora do ar (`BPM.agent.md`) [C]. Suítes de referência para novos testes: lista em `BPM.agent.md`, "Como trabalhar" [C].

## 6. Execução local e CI

**Não há pipeline de CI no repositório** [C]: `.github/` contém só `agents/` e `copilot/`; nenhum `workflows/`, GitLab CI, Jenkins ou Azure Pipelines; nenhum hook Git ativo em `.git/hooks`. A verificação depende do agente/dev rodar os comandos. Se existe CI fora do repositório: **[V]**.

Comandos canônicos (`.github/agents/BPM.agent.md`, "Verificação antes de concluir") [C]:

```bash
# apps/api
php artisan test                 # Unit + Feature (+ Integration, que pula sem FLOWABLE_IT_URL)
composer analyse
composer lint
FLOWABLE_IT_URL=... php artisan test --testsuite=Integration   # só contra Flowable dedicado
# apps/web
npm test
npm run build                    # vue-tsc + vite
```

Pré-requisitos: PHP 8.3+ e Composer locais (na máquina analisada, PHP 8.4 via Herd), Node/npm. Os testes da API não precisam de banco nem Docker (`phpunit.xml` força SQLite `:memory:`, fila/broadcast nulos, mail `array`, auth `dev`) [C]. Receita do Flowable descartável para a suíte Integration: memória do agente "flowable-it-dedicado" (porta 18090) [I — registrada fora do repositório].

**Execução nesta análise (2026-11-15, máquina local Windows):**

| Comando | Resultado | Duração |
|---|---|---|
| `php artisan test --testsuite=Unit,Feature` em `apps/api` | 519 testes, 5295 asserções, **todos passaram** | ~331 s |
| `npx vitest run` em `apps/web` | 579 testes em 77 arquivos, **todos passaram** | ~73 s |
| Integration, `composer analyse`, `composer lint`, `npm run build`, scripts de `deploy/docker/tests` | **não executados** (fora do escopo seguro/tempo desta análise) | — |

## 7. Dados, fixtures e ambientes

- Testes da API: banco efêmero em memória, recriado por `RefreshDatabase`; chaves de teste fixas em `phpunit.xml`, sem valor fora da suíte [C].
- Seeds de negócio: `apps/api/database/seeders/Blueprints/`. Mudar a saída do `FormioSchemaSanitizer` publica nova versão do FOR-784 onde roda `db:seed` (inclusive a demo) [I — memória do agente "sanitizador-hash-for784"].
- Stack local: `deploy/docker` (`docker compose`), perfis `dev`/`carbone`/`test` via `.env` não versionado; Mailpit nos perfis `dev` e `test` [C]. **Nunca** `docker compose down -v` (apaga banco e storage) [C].
- A stack local pode estar configurada com SMTP/Entra reais: confira o provedor antes de clicar em "testar", "enviar" ou "sincronizar" [I — memória "no-live-integration-clicks"; regra de base em `BPM.agent.md`, "Integrações reais"].
- Ambientes compartilhados: homologação 10.50.20.98 (TMSA e IMS) e demo isolada (ADR-0022). Não usar para testes destrutivos [C/ADR].
- Dados pessoais: diretório de produção não deve ser importado; classificação de campos sensíveis e LGPD estão pendentes (`docs/pendencias-validacao.md`) [C].

## 8. Critérios e convenções de qualidade

| Convenção | Fonte | Status |
|---|---|---|
| Testes escritos junto com o código; PHPUnit + `Http::fake`; Vitest + Vue Test Utils | `BPM.agent.md`, "Como trabalhar" | Aprovado [C] |
| Mudança que cobre requisito atualiza a matriz requisito → teste | idem | Aprovado [C] |
| Verificação antes de concluir e reporte de cada comando e resultado; nunca simular sucesso | `BPM.agent.md` | Aprovado [C] |
| Larastan nível 5 **sem baseline** | `BPM.agent.md`, `phpstan.neon` | Configurado [C] |
| Integrações reais só com autorização; usar mocks/Mailpit/Azurite | `BPM.agent.md`, Regras não negociáveis | Aprovado [C] |
| Commits `feat:`/`fix:`/`test:` em português; SemVer pela API pública (ADR-0023) | `BPM.agent.md`, Git | Aprovado [C] |
| Nomes de teste `test_<comportamento_em_snake_case>` (PHP) | prática observada na matriz | Observado [I] |
| Definição de pronto formal, critérios de revisão de PR, metas de cobertura | — | **Não identificado** [V] |

## 9. Cobertura e lacunas

Não há medição quantitativa de cobertura de código [C]. A cobertura de requisitos está na matriz: **126 ✅, 10 🟡 (parcial/manual), 7 ⏳ (pendente)** na contagem de 2026-11-15 [C]. A matriz foi alterada pela última vez em 2026-11-10 (`87e6aeb`); as ondas 3 a 5 vieram depois (`05c6abe`, `1a1dadc`) e **não foi verificado** se seus requisitos estão rastreados [V].

Lacunas (ausência de evidência, não defeitos):

1. Sem CI: nenhuma verificação roda automaticamente em push/merge [C].
2. Sem E2E versionado no navegador; jornadas críticas conferidas só manualmente [C].
3. Suíte Integration depende de Flowable dedicado e é pulada por padrão; frequência real de execução não identificada [C/V].
4. Lint do SPA (oxlint/eslint) sem script nem uso documentado [C].
5. Itens ⏳ da matriz: contratos AX reais, autenticação de fornecedor externo, virada de ano/ClamAV real/logs sem PII, botão Microsoft com tenant real, Azure real (anexos e backup) [C].
6. Acessibilidade, desempenho e segurança sem testes automatizados dedicados (ver §11) [C].

## 10. Defeitos, riscos e histórico

Sem rastreador de defeitos no repositório [C]. O histórico Git tem 16 de 102 commits com prefixo `fix` (2026-11-15) [C] — não indica taxa de defeitos.

Problemas documentados:

| Problema | Fonte | Estado |
|---|---|---|
| Testes do SPA estouravam 5 s só por lentidão do jsdom → limite de 30 s | commit `e1d25d1`, `vite.config.ts` | Mitigado [C] |
| WebSocket (Reverb) retorna 500 em TMSA e IMS porque o ingress remove o `Upgrade` | memória "websocket-notificacoes-reverb" | Aberto [I] |
| Falha de Pint por fim de linha CRLF na cópia local, sem mudança real | memória "pint-crlf-local" | Armadilha conhecida [I] |
| Navegador embutido do Traycer travou em cliques; usar Playwright MCP para E2E | memória "e2e-navegador-playwright" | Prática [I] |
| 502/404 após recriar o container `api` sem reiniciar `api-web`/`reverse-proxy` | `BPM.agent.md`, Stack local | Prática [C] |

## 11. Acessibilidade, segurança, desempenho e confiabilidade

- **Acessibilidade**: só verificações manuais pontuais (foco/Esc, layouts 390–1440 px via Playwright MCP, matriz linhas 84 e 128). Requisito formal (ex.: WCAG) **não identificado** [V].
- **Segurança**: controles testados — sanitizador de schema, lista branca de condições, autorização no servidor (`AuthorizationAndAuditTest`), segredos cifrados, bloqueio do SuperAdmin, filtro `docker-gate` (`docker-gate-test.sh`) [C]. Varredura de dependências/SAST/pentest **não identificados** [V].
- **Desempenho**: nenhum requisito nem teste de carga identificado; SLAs pendentes (`docs/pendencias-validacao.md`) [C].
- **Confiabilidade**: outbox e reconciliação (ADR-0005), backup/restauração com E2E descartável (`backup-e2e.mjs`, `dr-linux-test.mjs`, ADR-0021) [C].

## 12. Recomendações priorizadas (propostas, não decisões)

| # | Proposta | Por quê | Esforço | Depende de |
|---|---|---|---|---|
| 1 | Pipeline de CI mínimo rodando `php artisan test`, `composer analyse`, `composer lint`, `npm test`, `npm run build` | Hoje nada roda automaticamente | Médio | Escolha da plataforma (GitHub/Azure DevOps?) [V] |
| 2 | Atualizar a matriz requisito → teste com as ondas 3–5 | Rastreabilidade parou em 2026-11-10 | Baixo–médio | Lista de requisitos das ondas (`artifacts/roadmap-produto`) |
| 3 | Definir se `oxlint` (ou `eslint`) entra na verificação e criar `npm run lint` | Ferramentas instaladas sem uso | Baixo | Decisão da equipe |
| 4 | Poucos E2E versionados (Playwright) para jornadas críticas: login → iniciar instância → concluir tarefa → publicar definição | Hoje só manuais | Médio–alto | Stack de teste estável e dados seed |
| 5 | Rotina documentada para a suíte Integration (quando roda, onde fica o Flowable dedicado) | Pulada por padrão | Baixo | Item 1 |
| 6 | Acelerar Vitest (`pool: 'vmThreads'` ou `isolate: false`, sugerido pelo próprio Vitest: jsdom foi 62% do tempo) | 73 s de suíte | Baixo | Conferir isolamento entre specs |

## 13. Fontes consultadas

| Fonte | Tipo | Sustenta |
|---|---|---|
| `AGENTS.md`, `apps/api/AGENTS.md` | Instrução | Escopo de instruções, comandos da API |
| `.github/agents/BPM.agent.md` | Instrução técnica | Comandos de verificação, regras, convenções, suítes de referência |
| `apps/api/phpunit.xml`, `composer.json`, `phpstan.neon` | Config | Suítes, ambiente de teste, análise e lint |
| `apps/web/package.json`, `vite.config.ts`, `.oxlintrc.json` | Config | Vitest, tipos, lint não integrado |
| `apps/api/tests/**`, `apps/web/src/**/*.spec.ts` | Código | Mapa e contagens |
| `deploy/docker/tests/*`, `deploy/docker/docker-compose.yml` | Script/config | Testes de infra, perfis, Mailpit |
| `docs/po159/matriz-requisitos-testes.md` | Doc | Cobertura de requisitos e lacunas ⏳ |
| `docs/runbook.md`, `docs/pendencias-validacao.md`, `docs/adr/` | Doc | Operação, pendências, decisões |
| `git log` | Histórico | Datas, commits de teste/fix |
| Execução local de PHPUnit e Vitest (2026-11-15) | Execução | Resultados da §6 |

## 14. Perguntas abertas e confiança

| Pergunta | Impacto se ficar sem resposta |
|---|---|
| Existe CI fora do repositório (servidor de homologação, Azure DevOps)? | Recomendação 1 pode ser redundante |
| Com que frequência a suíte Integration roda, e quem a roda antes de publicar? | Regressões API ↔ Flowable podem passar |
| Há definição de pronto, meta de cobertura ou critério de aceite de QA formal? | Agentes não sabem quando parar de testar |
| Requisitos de acessibilidade (WCAG?) e de desempenho/SLA? | Sem critério para testar |
| Quem é responsável por QA/aprovação de release? | Não identificado |

**Confiança**: alta para ferramentas, comandos e mapa de testes (vistos e executados); média para cobertura de requisitos (matriz pode estar desatualizada); baixa para processos fora do repositório.

## 15. Histórico deste documento

- 2026-11-15 — criação, a partir da inspeção do repositório e da execução de PHPUnit (Unit+Feature) e Vitest.
