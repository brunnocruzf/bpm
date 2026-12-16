# Ambiente de demonstração (visitante)

O ambiente de demonstração é uma **instância separada** do BPM, só com usuários e dados fictícios, para apresentações,
treinamentos e testes de quem não tem conta. Ele não compartilha nada com as bases oficiais (TMSA, IMS...): banco, engine
de processos, anexos, cofre de segredos, e-mails, sessões e auditoria são próprios. Decisão: ADR-0022. Visão geral de
todos os acessos: [README.md](README.md).

## 1. Como os visitantes entram

| Endereço | O que acontece |
|---|---|
| `<demonstração>/demo` (ex.: `http://servidor:8088/demo`) | Lista os perfis fictícios; o visitante escolhe um e entra |
| `<base oficial>/demo` (ex.: `http://servidor:8080/demo`) | Abre o endereço da demonstração (configurado em `BPM_DEMO_URL` da base oficial) |
| Qualquer página da demonstração, sem sessão | Leva a `/demo` |
| `<base oficial>/login` | Não mostra a demonstração: só *Entrar com Microsoft* e *Entrar com usuário local* |

Perfis disponíveis:

| Perfil | Papéis / raia | Uso |
|---|---|---|
| Ana Administradora | Admin, Designer, Publisher, Auditor, ProcessAdmin, Reporter | Configurações, grupos, integrações |
| Gisele — Gestão de processos | ProcessAdmin, Reporter, Initiator | Reatribuição, reprocessamento, relatórios |
| Diego Designer | Designer, Initiator | Cria e edita fluxos e formulários |
| Paula Publicadora | Publisher, Designer | Valida e publica versões |
| Augusto — Auditor | Auditor | Trilha de auditoria e exportação |
| Carla — CQ Recebimento | Raia CQ | Abre "Item reprovado no recebimento" |
| Pedro (PPCPM), Clara (Comitê), Gabriel (GEF), Fernanda (Fornecedor), Sérgio (Suprimentos), Fábio (Fiscal), Quésia (Qualidade), Eduardo (Expedição), Fátima (Faturamento) | Raias do PO 159 | Executam as etapas |

Para trocar de perfil: avatar → **Sair** (volta para `/demo`) → escolher outro. O AX é simulado: valores iniciados por
`NAOEXISTE` simulam "não encontrado" e `INDISPONIVEL` simulam o AX fora do ar.

## 2. O que fica isolado

| Item | Base oficial (ex.: TMSA) | Demonstração |
|---|---|---|
| Projeto Compose | `bpm-tmsa` | `bpm-demo` |
| Bancos `bpm_app` e `flowable` | volume `bpm-tmsa_pgdata` | volume `bpm-demo_pgdata` |
| Anexos e relatórios | volume `bpm-tmsa_storagedata` | volume `bpm-demo_storagedata` |
| Cofre de segredos | `secrets/bpm_secrets_key` | `secrets/demo/bpm_secrets_key` |
| `APP_KEY` e senhas internas | próprias | próprias (diferentes) |
| Organização (auditoria e backups) | `tmsa` | `demo` |
| Endereço no navegador | ex.: porta 8080 | ex.: porta 8088 — outra origem, com cookies e sessões do navegador separados |
| Login | Entra ID e conta local (SuperAdmin só por endereço) | Somente visitante |
| E-mail | Provedor configurado | Mailpit: nada sai do servidor |
| AX | Conforme a configuração | MOCK |
| Backup | Agente de backup | Desligado (sem acesso ao Docker) |
| Agente de IA | Provedor configurado pelo administrador | **Ligado com o provedor mock** (sem rede, sem chave; ADR-0032). Precisa do worker da fila `ai` |

## 3. Implantar

### Pré-requisitos

- Docker com Compose v2, no mesmo servidor da base oficial ou (recomendado) em outra VM.
- Cerca de 4 GB de RAM livres, espaço em disco para os volumes e uma porta livre (8088 no modelo).
- As imagens são as mesmas da base oficial (`bpm-tmsa/api:dev`, `bpm-tmsa/web:dev`, `bpm-tmsa/flowable-rest:7.2.0`). No
  mesmo servidor, as imagens já construídas para a base oficial servem.

### Passo a passo

Na pasta `deploy/docker`:

1. Crie o arquivo de ambiente:

   ```bash
   cp .env.demo.example .env.demo
   ```

2. Edite o `.env.demo`:
   - gere uma `APP_KEY` nova
     (`docker run --rm php:8.4-cli-alpine php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"`);
   - troque **todas** as senhas por valores novos, diferentes dos da base oficial;
   - ajuste `PUBLIC_URL`, `BPM_HTTP_PORT` e, para acesso pela rede, `BPM_HTTP_BIND=0.0.0.0`;
   - mantenha `BPM_ORGANIZATION_KEY=demo`, `APP_ENV=local`, `BPM_DEMO_LOGIN_ENABLED=true`, `BPM_DEMO_URL=` (vazio),
     `BPM_SUPERADMIN_LOGIN_ENABLED=false` e `BPM_BACKUP_AGENT_REPLICAS=0`.
3. Gere a chave do cofre da demonstração:

   ```bash
   sh secrets/generate.sh demo
   ```

4. Suba a instância (na primeira vez a API cria os bancos e carrega perfis, raias, PO 159 e fluxos; leva alguns minutos):

   ```bash
   ./orgs.sh up demo
   ./orgs.sh ps demo
   ```

5. Confira:

   ```bash
   curl -s http://localhost:8088/api/v1/ready          # status UP, database e engine true
   curl -s http://localhost:8088/api/v1/public/auth-config
   # esperado: "demoInstance": true, "demo": true, "superadmin": false, "demoUrl": null
   ```

6. Abra `http://<servidor>:8088/demo`, entre como **Ana Administradora** e, se quiser, envie o logo e as cores em
   **Configurações → Organização e identidade visual** (a demonstração começa com a identidade visual padrão).

## 4. Ligar a base oficial à demonstração

No arquivo de ambiente da base oficial (`.env` da TMSA, `.env.ims` da IMS):

```env
BPM_AUTH_DRIVER=entra
BPM_DEMO_LOGIN_ENABLED=false
BPM_DEMO_URL=http://<servidor>:8088/demo
```

Aplique:

```bash
# TMSA
docker compose up -d api queue-worker scheduler
docker compose restart api-web reverse-proxy

# IMS
./orgs.sh up ims
docker compose -p bpm-ims --env-file .env.ims restart api-web reverse-proxy
```

Resultado na base oficial:

- `/login` mostra só *Entrar com Microsoft* e *Entrar com usuário local*;
- `/demo` abre a demonstração;
- o token de visitante (`dev:…`) é recusado e `GET /api/v1/dev/users` responde 404.

Definir `BPM_DEMO_URL` já desliga o visitante na base oficial, mesmo que `BPM_AUTH_DRIVER=dev` tenha ficado no arquivo;
mesmo assim, deixe `entra` explícito. Perfis fictícios que o seed já criou numa base oficial continuam cadastrados, mas não
entram mais.

## 5. Verificar o isolamento

- [ ] Base oficial: `GET /api/v1/public/auth-config` devolve `"demo": false`, `"demoUrl": "<endereço da demonstração>"` e
      `"demoInstance": false`.
- [ ] Base oficial: `GET /api/v1/dev/users` responde 404, e
      `curl -s -o /dev/null -w "%{http_code}" -H "Authorization: Bearer dev:admin" <base oficial>/api/v1/me` responde 401.
- [ ] Base oficial: `/login` sem visitante e sem SuperAdmin; `/demo` abre a demonstração.
- [ ] Demonstração: `"demoInstance": true`, `"demo": true`, `"superadmin": false`.
- [ ] Abra uma solicitação de teste na demonstração (PO 159, como Carla — CQ) e confirme que ela não aparece em
      **Acompanhar** da base oficial. A numeração é independente: o mesmo número pode existir nas duas, com conteúdo
      diferente.
- [ ] `docker volume ls | grep bpm-demo` mostra volumes próprios, e `./orgs.sh ps demo` não lista `backup-agent` nem
      `docker-gate`.

## 6. Operação

| Tarefa | Comando (em `deploy/docker`) |
|---|---|
| Ver os serviços | `./orgs.sh ps demo` |
| Logs | `./orgs.sh logs demo api` (ou `queue-worker`, `flowable-rest`...) |
| E-mails enviados pela demonstração | Mailpit em `http://127.0.0.1:8028`, no próprio servidor |
| Atualizar após nova versão | Reconstruir as imagens (`docker compose build api flowable-rest web`) e `./orgs.sh up demo` |
| Parar sem perder os dados | `./orgs.sh down demo` |
| **Recriar do zero** | `./orgs.sh reset demo` |

`./orgs.sh reset demo` apaga banco, anexos e volumes **somente** da demonstração e sobe de novo com o conteúdo inicial. O
comando recusa qualquer outra instância e confere `BPM_ORGANIZATION_KEY=demo` e `BPM_DEMO_LOGIN_ENABLED=true` no
`.env.demo` antes de apagar. Nunca use `docker compose down -v` à mão: sem `-p bpm-demo`, ele apaga a base oficial.

A cada subida o seed roda de novo (`RUN_MIGRATIONS=true` e `SEED_ON_START=true`): perfis fictícios desativados voltam a
ficar ativos e o conteúdo inicial que faltar é recriado.

## 7. Segurança e limites

- **Qualquer visitante entra como administrador.** Trate a demonstração como pública e descartável: não cadastre
  credenciais reais (SMTP, Entra ID, Azure, APIs) nem dados pessoais, e recrie-a periodicamente.
- **Sem backup e sem Docker:** `BPM_BACKUP_AGENT_REPLICAS=0` não sobe o agente de backup nem o `docker-gate`.
- **E-mails** ficam no Mailpit (interface publicada só em `127.0.0.1`).
- **Integrações:** AX em MOCK e nenhum host interno liberado (`BPM_INTEGRATION_ALLOWED_HOSTS` vazio; com o visitante
  ligado, a conexão não libera o próprio host na rede interna, como faz nas bases). Fora de produção, as integrações REST
  ainda aceitam destinos HTTPS públicos: se a demonstração ficar exposta, bloqueie no firewall a saída dela para a internet.
- **Disco e memória:** anexos (até 20 MB cada) e relatórios ocupam o disco do servidor. Prefira uma VM separada da base
  oficial; no mesmo servidor, acompanhe o espaço livre.
- **Produção:** publique a demonstração com HTTPS e nome próprio (ex.: `https://demo.bpm.<empresa>`) e use esse endereço
  no `BPM_DEMO_URL` da base oficial.
- A demonstração nunca roda com `APP_ENV=production`: a API recusa iniciar com o visitante habilitado. Isso é intencional.

## 8. Por que a demonstração não fica dentro de `/demo` do mesmo endereço

O `/demo` da base oficial redireciona para a demonstração, que roda em outra porta ou outro nome de host. Se as duas
ficassem no mesmo endereço, o navegador as trataria como o mesmo site: cookies da conta local, a sessão do SuperAdmin e o
cache do login Microsoft seriam compartilhados, e uma página da demonstração — onde qualquer visitante é administrador e
cria formulários — poderia fazer chamadas à base oficial com a sessão de quem a abrisse. Em outra origem, nada disso é
possível. Detalhes: ADR-0022.

## 9. Problemas comuns

| Sintoma | Causa provável | O que fazer |
|---|---|---|
| `/demo` da base oficial diz "não está disponível neste endereço" | `BPM_DEMO_URL` vazio ou inválido (só `http://` ou `https://`) | Preencher e recriar a API (seção 4) |
| `/demo` da base oficial lista perfis fictícios | Visitante ainda ligado na base oficial e `BPM_DEMO_URL` vazio | Seção 4 |
| A demonstração abre a tela de login em vez dos perfis | `BPM_ORGANIZATION_KEY` diferente de `demo` ou visitante desligado no `.env.demo` | Conferir o `.env.demo` e `./orgs.sh up demo` |
| "Não foi possível carregar os perfis de demonstração" | Seed não rodou ou visitante desligado | `./orgs.sh logs demo api`; conferir `RUN_MIGRATIONS`, `SEED_ON_START` e `BPM_DEMO_LOGIN_ENABLED` |
| A API da demonstração não sobe: "BPM_AUTH_DRIVER=dev / BPM_DEMO_LOGIN_ENABLED é proibido em produção" | `APP_ENV=production` no `.env.demo` | `APP_ENV=local` |
| Porta em uso | Outra instância na mesma porta | Mudar `BPM_HTTP_PORT` e `PUBLIC_URL` (e o `BPM_DEMO_URL` da base oficial) |
| A demonstração está sem o logo da empresa | Banco novo, identidade visual padrão | Enviar o logo como Ana Administradora (seção 3, passo 6) |
| A tela Backups da demonstração mostra o agente fora do ar | Esperado: backup desligado na demonstração | — |
