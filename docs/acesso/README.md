# Formas de acesso ao BPM

Como cada pessoa entra no BPM, em qual endereço e com qual configuração. Decisões: ADR-0015 (métodos de login),
ADR-0017 (contas locais) e ADR-0022 (demonstração isolada e endereços próprios).

| Forma | Endereço | Para quem | Aparece na tela de login? | Guia |
|---|---|---|---|---|
| **Microsoft Entra ID** | `/login` → **Entrar com Microsoft** | Colaboradores com conta corporativa | Sim | ADR-0004/0013 e runbook |
| **Google Workspace** (alternativa ao Entra: uma instância tem um provedor só, `BPM_IDENTITY_PROVIDER`) | `/login` → **Entrar com Google** | Colaboradores com conta do Workspace já cadastrada | Sim (no lugar do botão Microsoft) | [google-workspace.md](google-workspace.md) e ADR-0042 |
| **Usuário local** | `/login` → **Entrar com usuário local** (`/login/local`) | Contas criadas por um administrador (sem conta Microsoft) | Sim | ADR-0017 |
| **Visitante** (demonstração) | `/demo` | Apresentações, treinamento e testes, só com dados fictícios | **Não** | [ambiente-demonstracao.md](ambiente-demonstracao.md) |
| **SuperAdmin** (emergência) | `/superadmin` | TI, quando o login corporativo não funciona | **Não** | [superadmin.md](superadmin.md) |

Os endereços antigos continuam funcionando: `/login/visitante` leva a `/demo` e `/login/superadmin` leva a `/superadmin`.

## Regras gerais

- **Quem decide é o servidor.** A API informa em `GET /api/v1/public/auth-config` quais métodos funcionam para aquela
  requisição (o SuperAdmin depende do IP de quem acessa). A tela só reflete; quem aceita ou recusa cada token é a API.
- **A tela de login nunca mostra visitante nem SuperAdmin**, mesmo quando estão habilitados. Esses acessos são feitos
  digitando o endereço.
- **Um provedor corporativo por instância** (ADR-0042): `BPM_IDENTITY_PROVIDER=entra|google|none` (padrão `entra`). Entra e
  Google nunca ficam ligados juntos; o provedor inativo é fechado no servidor (token recusado, rotas de Configurações
  em 404). Conta local e SuperAdmin independem dele.
- **Cada método só autentica contas da sua origem** (`users.auth_source = entra | google | local | demo | superadmin`). Falha no
  Entra não cai para conta local, e não há associação automática por e-mail.
- **Cada método volta à própria tela.** Ao sair ou quando a sessão expira, o SuperAdmin volta a `/superadmin`, o
  visitante a `/demo` e os demais a `/login`. Na instância de demonstração, quem chega sem sessão vai para `/demo`.
- **Tudo é auditado.** Entradas, saídas, tentativas recusadas, bloqueios e trocas de senha ficam em **Auditoria →
  Identidade e acesso**.
- **A demonstração é outra instância.** Ela não compartilha banco, anexos, cofre, e-mails, sessões nem auditoria com as
  bases oficiais. Numa base oficial, `/demo` só abre o endereço da demonstração.

## Configuração por instância

| Instância | `BPM_AUTH_DRIVER` | `BPM_DEMO_LOGIN_ENABLED` | `BPM_DEMO_URL` | `BPM_SUPERADMIN_LOGIN_ENABLED` | `BPM_ORGANIZATION_KEY` |
|---|---|---|---|---|---|
| Desenvolvimento local (uma stack só) | `dev` | `false` | vazio | `true` | `tmsa` |
| Base oficial (homologação/produção) | `entra` | `false` | endereço da demonstração (`…/demo`) | `false`; `true` só durante a emergência, com lista de IPs | `tmsa`, `ims`… |
| Demonstração | `entra` | `true` | vazio | `false` | `demo` |

- No desenvolvimento local a própria stack faz o papel de demonstração: `/demo` lista os perfis fictícios.
- Definir `BPM_DEMO_URL` desliga o visitante na instância, mesmo com `BPM_AUTH_DRIVER=dev`.
- Com `APP_ENV=production` a API não inicia com o visitante habilitado, nem com o SuperAdmin habilitado sem
  `BPM_SUPERADMIN_ALLOWED_IPS`.

Modelos: `deploy/docker/.env.example` (TMSA), `.env.ims.example` (IMS) e `.env.demo.example` (demonstração).

## Como conferir uma instância

```bash
curl -s http://localhost:8080/api/v1/public/auth-config
```

| Campo | Significado |
|---|---|
| `methods.entra` | Login Microsoft configurado (na tela ou pelo ambiente) |
| `methods.local` | Contas locais aceitas |
| `methods.demo` | Visitante habilitado **nesta** instância |
| `methods.demoUrl` | Endereço da demonstração separada (o `/demo` daqui leva até ela) |
| `methods.superadmin` | SuperAdmin habilitado **e** permitido para o IP de quem fez a requisição |
| `demoInstance` | Esta instância é a demonstração (organização `demo`) |

## Acesso programático (API)

Base: `<endereço>/api/v1` · contrato: `GET /api/v1/openapi.yaml`.

| Método | Como autenticar | Observações |
|---|---|---|
| Entra ID | `Authorization: Bearer <access token do scope access_as_user>` | Único método para integrações em produção |
| Conta local | Cookie `bpm_local_session` (HttpOnly) + cabeçalho `X-BPM-CSRF` nas alterações | Obtido em `POST /auth/local/login` |
| Visitante | `Authorization: Bearer dev:<usuário>` (ex.: `dev:admin`) | Só na instância de demonstração e no desenvolvimento local |
| SuperAdmin | `Authorization: Bearer bpmsa_…` | Obtido em `POST /auth/superadmin/login`; ver [superadmin.md](superadmin.md#13-acesso-pela-api) |

Nos testes PHPUnit, use o helper `$this->as('<usuário>')` (token de visitante), em `apps/api/tests/TestCase.php`.

## Onde está no código

- API: `apps/api/app/Auth/AuthMethods.php` (métodos e travas), `TokenUserResolver.php` (token → usuário),
  `SuperAdminAuth.php`, `LocalUserAuth.php`, `PasswordPolicy.php`, `app/Console/Commands/SuperAdminCommand.php`,
  `PublicController::authConfig`. Testes: `tests/Feature/LoginMethodsTest.php`, `tests/Feature/DemoEnvironmentTest.php`.
- SPA: `apps/web/src/views/LoginView.vue` (telas `/login`, `/demo`, `/superadmin` e conta local), `src/auth/index.ts`
  (sessão por método e tela de entrada), `src/router.ts`. Testes: `src/views/LoginView.spec.ts`, `src/auth/auth.spec.ts`.
- Compose: `deploy/docker/.env.demo.example`, `deploy/docker/orgs.sh` (`up demo`, `reset demo`).
