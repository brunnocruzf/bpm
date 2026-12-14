# Runbook — ativação da multiempresa (MT-16)

> Ligar `BPM_MULTI_TENANT_ENABLED=true` é um **processo formal**, não uma feature flag. Estado inicial e de rollback: **desligada**
> (cada instância atende só a sua organização, ADR-0019). Este runbook vale para homologação primeiro; produção só depois do piloto
> ([PILOTO_E_PRODUCAO.md](PILOTO_E_PRODUCAO.md)).

## 1. Pré-requisitos (o boot recusa a ativação sem eles)

| Guarda | O que confere | Como ver |
| --- | --- | --- |
| G4 | **Toda** tabela de negócio com `tenant_id` NOT NULL e **sem DEFAULT** (leitura real do catálogo do banco, `DataFoundation`) | `php artisan bpm:tenancy status` · console → "Pré-requisitos" |
| G5 | `BPM_TENANT_BASE_DOMAIN` definido | idem |
| G6 | Estratégia `shared+rls`: RLS **forçado** e papel do banco **sem** BYPASSRLS nem superusuário | `bpm:tenancy rls-status` |
| G7 | `BPM_TRUSTED_PROXIES` com a faixa do ingress (nunca `*`) | `bpm:tenancy status` |
| G8 | `SESSION_DOMAIN` vazio (o cookie fica no host de cada tenant) | `bpm:tenancy status` |
| G2/G3 | Desligada com mais de 1 tenant ativo, ou legado não cadastrado, também é recusada | `bpm:tenancy status` |

Além do boot: `php artisan bpm:tenancy verify-fks` deve dar **0** divergências e `bpm:tenancy reconcile` **0** problemas.

## 2. Passo a passo (homologação)

1. **Janela** fora do horário comercial; avisar os usuários. Pausar fila e agendador (`docker compose stop queue scheduler`).
2. **Backup verificado** do banco e dos blobs (processo da ADR-0021). Anotar o identificador do backup.
3. **Papel de runtime do banco** (sem BYPASSRLS): `deploy/docker/rls/create-runtime-role.sql`; apontar a aplicação para ele
   (`BPM_DB_RUNTIME_USERNAME`/`BPM_DB_RUNTIME_PASSWORD` no `.env` do compose); as migrations seguem com o papel dono (`migrate.sh`).
4. `php artisan bpm:tenancy rls-enforce --apply` (FORCE ROW LEVEL SECURITY) e conferir `rls-status` → "RLS vale para este papel: SIM".
5. Configurar o `.env`:
   `BPM_TENANCY_STRATEGY=shared+rls`, `BPM_TENANT_BASE_DOMAIN=<dominio-base>`, `BPM_TRUSTED_PROXIES=<faixa do ingress>`,
   `BPM_TENANT_LEGACY_KEY=<slug do tenant original>`.
6. **Ingress**: curinga `*.<base>` com certificado; `deploy/docker/nginx/gen-edge.sh` gera o edge por host (`BPM_EDGE_CONF`).
7. **SPA**: gerar a imagem nova do front e implantar (o canal em tempo real vem de `/me` → `realtime.channel`; marca e Entra por host).
8. Cadastrar o **segundo tenant** pelo console (`/admin/tenants`): endereço, provedor Entra do cliente, primeiro administrador,
   política de integrações. Ativar endereço e tenant.
9. Ligar: `BPM_MULTI_TENANT_ENABLED=true` e recriar `api`, `queue`, `scheduler`. Se o boot recusar, a mensagem diz qual guarda falhou
   (nada é ligado pela metade). Religar fila e agendador.
10. `curl https://<host>/api/v1/ready` → `tenancy.mode = "enabled"`, `dataFoundation = true`, `rlsActive = true`, `divergence = false`
    (o health **não** lista nomes de tenants nem domínios).

## 3. Smoke test com dois tenants

Em cada tenant, no host dele: login, iniciar um fluxo, concluir uma tarefa, anexar e baixar um arquivo, gerar um relatório,
receber uma notificação em tempo real. Depois, **isolamento**: com o usuário do tenant B, abrir por ID um registro do tenant A
(deve responder como inexistente); trocar o `Host` e o `X-Forwarded-Host` (deve falhar fechado). Rodar a suíte de isolamento
(`vendor/bin/phpunit --filter 'Tenant|RouteIsolation|NegativeIsolation'`) apontada para o PostgreSQL.

## 4. Rollback (`true → false` NÃO é simétrico)

Com dados de mais de um tenant, voltar a chave para `false` entregaria **todos** os dados ao tenant legado: o boot **recusa** (G2).
O rollback correto é de **rede**: o DNS dos clientes volta para as **stacks da ADR-0019**, que seguem vivas durante toda a fase de piloto.

1. Apontar o DNS (ou o ingress) do cliente de volta à stack dele. Confirmar com `curl -I`.
2. Se o problema é só configuração, suspender o tenant pelo console (login bloqueado, instâncias congeladas) em vez de desligar a chave.
3. Só desligar a chave depois que sobrar **um** tenant ativo (o legado) — e registrar o motivo e o horário.
4. Medir e registrar o tempo do rollback (alvo a definir na homologação: D8/D12).
