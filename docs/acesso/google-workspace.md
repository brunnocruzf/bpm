# Login com Google Workspace

Guia para ligar o login do Google Workspace. Decisão e motivos: ADR-0033 e ADR-0039. Cada organização tem **um** provedor
corporativo por vez (Entra **ou** Google), escolhido **na tela** em **Configurações → Autenticação — login da
aplicação**; conta local e SuperAdmin continuam disponíveis em paralelo.

## 0. Pela tela (recomendado)

1. **Configurações → Autenticação — login da aplicação.** A página não vem com provedor escolhido: marque **Google
   Workspace**.
2. Informe o **ID do cliente** e os **domínios do Workspace** (veja o passo 1 abaixo para criar o cliente) e salve.
   A tela mostra a origem exata a autorizar no Google Cloud.
3. **Validar descoberta** (o servidor fala com o Google) e **Teste de login**: entre com uma conta do domínio pelo botão
   do Google que aparece na própria tela. Só então **Ativar configuração**.
4. Clique em **Usar Google Workspace**. O Google vira o provedor da organização na hora, sem editar `.env` nem
   reiniciar. Se você está logado pelo Entra, o BPM cadastra seu e-mail como conta Google com os mesmos papéis para você
   não perder o acesso (se seu e-mail não for de um domínio permitido, a troca é recusada: faça com conta local ou
   SuperAdmin).
5. **Voltar ao Entra:** na mesma página escolha Microsoft Entra ID (precisa estar validado e ativado) e **Usar**. Para
   editar a configuração do Google em uso, escolha antes outro provedor.

Quem decide é o servidor: a tela só guarda parâmetros públicos, e a escolha só é aceita para um provedor pronto.
Os passos 2 e 3 abaixo (`.env`, cadastro por comando) continuam valendo como **padrão do ambiente** enquanto nada foi
escolhido na tela.

## 1. Google Cloud (uma vez)

1. Em **APIs e serviços → Credenciais**, crie um **ID do cliente OAuth** do tipo **Aplicativo da Web**.
2. Em **Origens JavaScript autorizadas**, informe o endereço público do BPM (ex.: `https://bpm.empresa.com.br`).
   Não é preciso URI de redirecionamento: o botão usa o fluxo de ID token, sem redirecionar.
3. Em **Tela de permissão OAuth**, escolha **Interno** (só contas do seu Workspace) e deixe só os escopos `openid`,
   `email` e `profile`.
4. Copie o **ID do cliente** (`…apps.googleusercontent.com`). Ele é público; **não existe client secret** neste fluxo.

## 2. Ambiente (`.env`): só o padrão

Opcional. Valem apenas enquanto a organização não escolheu nada na tela; a escolha da tela vence o ambiente.

```dotenv
BPM_IDENTITY_PROVIDER=google
BPM_GOOGLE_CLIENT_ID=123456-abc.apps.googleusercontent.com
BPM_GOOGLE_ALLOWED_DOMAINS=empresa.com.br          # vírgula para vários domínios; obrigatório
BPM_GOOGLE_AUTO_PROVISION=false                     # padrão: só entra quem o administrador cadastrou
```

Opcionais: `BPM_GOOGLE_SESSION_MINUTES` (480), `BPM_GOOGLE_IDLE_MINUTES` (30), `BPM_GOOGLE_MAX_ATTEMPTS` (10 por IP em
15 min), `BPM_GOOGLE_JWKS_CACHE_SECONDS` (3600).

Depois: `docker compose up -d api queue-worker scheduler` e `docker compose restart api-web reverse-proxy`.
A API **não inicia** com `BPM_IDENTITY_PROVIDER=google` e client ID sem `BPM_GOOGLE_ALLOWED_DOMAINS`.

## 3. Cadastrar quem pode entrar

O Google não entrega papéis nem grupos. Quem não tem conta é recusado com a mensagem *"ainda não foi cadastrada"*.
Há dois caminhos: **importar do Google** (seção 7, recomendado) ou cadastrar à mão, como abaixo.

```bash
docker compose exec api php artisan bpm:google-user ana@empresa.com.br --name="Ana Souza"
```

A conta nasce com os papéis padrão (Iniciador e Executor de etapa). Raias, papéis administrativos e demais acessos são
concedidos pelas telas de administração, como para qualquer usuário. No primeiro acesso o BPM vincula a conta ao `sub` do
Google; dali em diante a chave é o `sub`, não o e-mail (trocar o e-mail no Google não cria outra conta).

Com `BPM_GOOGLE_AUTO_PROVISION=true`, quem entra com uma conta do domínio permitido ganha a conta na hora, **só com os
papéis padrão**. Use apenas se a organização aceita que qualquer pessoa do domínio acesse o BPM.

## 4. O que o login recusa

| Situação | Resposta | `reason` / `code` |
|---|---|---|
| Conta de outro domínio ou sem Workspace (`@gmail.com`) | 401 | `domain_not_allowed` / `not_workspace_account` |
| ID token de outro app, expirado ou com assinatura inválida | 401 | `audience_mismatch` / `token_expired` / `signature_invalid` |
| E-mail não verificado no Google | 401 | `email_not_verified` |
| Pessoa sem conta no BPM | 403 | `google_account_not_provisioned` |
| E-mail já usado por conta de outra origem (local, Entra) | 403 | `google_email_in_use` (nunca há fusão por e-mail) |
| Conta desativada | 403 | `account_inactive` |
| Muitas tentativas do mesmo IP | 429 | `login_throttled` |

Recusas ficam em **Auditoria → Identidade e acesso** (`auth.login_failed`, com `method=google` e o motivo; sem o token).

## 5. Provedor inativo

Com o Google em uso: o access token do Entra é recusado, `/public/auth-config` não traz parâmetros do MSAL, a importação
do Entra (`/admin/entra/*` e o agendador) não roda e responde 404. **As telas de Configurações dos dois provedores
continuam abertas**: é nelas que se prepara o provedor novo e se volta ao anterior (ADR-0039). Para voltar ao Entra,
escolha-o na tela (ou, sem escolha gravada, `BPM_IDENTITY_PROVIDER=entra`). **Trocar de provedor numa base já em uso**
exige reconciliação revisada por um administrador; não há casamento automático por e-mail.

## 6. Segurança, em resumo

- O ID token é enviado **uma vez** a `POST /api/v1/auth/google/login` e descartado; a sessão é o cookie HttpOnly
  `bpm_local_session` (prefixo `bpmg_…`, só o hash no banco) com CSRF (`bpm_local_csrf`/`X-BPM-CSRF`).
- A validação acontece no servidor (JWKS do Google, `iss`, `aud`, `exp`, `hd`, `email_verified`); o SPA não decide nada.
- Sessão expira em `BPM_GOOGLE_SESSION_MINUTES` ou após `BPM_GOOGLE_IDLE_MINUTES` sem uso; no máximo 3 sessões por pessoa.
- O CSP do nginx libera do Google só `accounts.google.com/gsi/…`.

## 7. Importar usuários e grupos (Admin SDK)

Opcional, e recomendado: em vez de cadastrar pessoa por pessoa, o BPM lê o diretório do Google. Decisão: ADR-0040. Tela:
**Configurações → Autenticação — usuários e grupos** (marque Google Workspace).

**No Google Cloud e no Admin Console (uma vez):**
1. No projeto do login, ative a **Admin SDK API** (APIs e serviços → Biblioteca).
2. Crie uma **conta de serviço** (IAM e administrador → Contas de serviço) e gere uma **chave JSON** (aba Chaves →
   Adicionar chave → JSON). Guarde o arquivo: o BPM o recebe uma vez e **nunca** o mostra de novo.
3. No **Admin Console** (admin.google.com): Segurança → Controles de API → **Delegação em todo o domínio** → Adicionar novo.
   Informe o **ID do cliente** da conta de serviço (a tela do BPM o mostra depois de salvar a chave) e os **três escopos
   somente leitura**, que a tela também lista:
   `https://www.googleapis.com/auth/admin.directory.user.readonly`,
   `https://www.googleapis.com/auth/admin.directory.group.readonly` e
   `https://www.googleapis.com/auth/admin.directory.group.member.readonly`.
4. Escolha o **administrador a impersonar**: super administrador (ou administrador com leitura de usuários e grupos), ativo.

**No BPM:**
1. Informe o administrador, envie a chave JSON, escolha **quem importar** (grupos informados por e-mail, ou todo o domínio,
   com confirmação), a periodicidade e salve.
2. **Testar conexão e permissões**: confirma a delegação e faz uma leitura por escopo. Os erros vêm com o que fazer
   (`delegation_missing`, `admin_invalid`, `credential_invalid`, `api_disabled`...).
3. Com o Google em uso: **Executar prévia** (lê e mostra o que mudaria, sem gravar) e depois **Importar agora**.
4. Em **Mapeamentos**, ligue cada grupo importado a uma raia e/ou papéis. **Sem mapeamento o grupo não concede nada**; papel
   privilegiado exige marca e justificativa.

**Como funciona (e por que é seguro):**
- O Google **não tem delta**: cada rodada lê o domínio inteiro, só grava depois de ler tudo e grava numa transação.
- **Trava de remoção** em toda rodada: se desativaria mais de 30 % das contas importadas (ou o Google devolver um diretório
  vazio), a rodada fica **Bloqueada** e nada é desativado; o administrador é avisado.
- A chave estável é o **ID do usuário no Google**. Uma conta cadastrada à mão é ativada pelo e-mail; um e-mail que já
  pertence a conta local ou do Entra **nunca** é fundido (erro por registro).
- Suspender ou excluir no Google **desativa** o login no BPM e preserva histórico; voltar reativa.
- Departamento, gestor (campo "gerente") e matrícula (ID externo do tipo "organização") são importados.
- Para testar sem credenciais reais (fora de produção): botão **Usar diretório fictício** (domínio `mock.example`).

## 8. Ainda não existe

Foto de perfil do Google, alerta de expiração da chave da conta de serviço e a renomeação das colunas `entra_*` estão no
roadmap (ADR-0033 e ADR-0040, "Fora desta entrega").
