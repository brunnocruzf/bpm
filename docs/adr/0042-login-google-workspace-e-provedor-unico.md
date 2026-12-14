# ADR-0042 — Login com Google Workspace e provedor de identidade corporativa único por instância

- **Status:** aceito (primeira entrega: provedor único + login). Importação de usuários e grupos do Google e tela de
  configuração do login ficam para as próximas ondas (ver "Fora desta entrega").
- **Relaciona:** ADR-0004 (identidade Entra), ADR-0013 (login × sincronização), ADR-0015 (métodos de login),
  ADR-0017 (contas locais), ADR-0019 (uma instância por organização)
- **Guia operacional:** `docs/acesso/google-workspace.md`

## Contexto

A base só falava Entra ID. O Entra entrega ao SPA um **access token** cuja audiência é a própria API; a API o valida por
JWKS a cada requisição, sem sessão, e o token ainda traz `roles` e `groups`. O Google Workspace é diferente em três pontos
que mudam o desenho:

1. **Não há padrão *resource server*.** O Google emite um **ID token** (`aud` = client ID do app), não um token cuja
   audiência seja a API do BPM. Logo o ID token só pode provar quem é a pessoa, uma vez; o resto precisa de uma sessão
   emitida pelo próprio BPM.
2. **O token não traz papéis nem grupos.** Todo o acesso vem da conta no BPM (papéis padrão, atribuições manuais e, no
   futuro, o diretório importado).
3. **Não há delta** na Directory API; a importação futura será por enumeração completa.

## Decisão

1. **Um provedor corporativo por instância, escolhido no ambiente:** `BPM_IDENTITY_PROVIDER=entra|google|none`
   (padrão `entra`, então TMSA e IMS não mudam ao subir). É um seletor, não dois interruptores: o estado "os dois ligados"
   não é representável. Valor desconhecido falha fechado (`none`). `AuthMethods::identityProvider()` é a única fonte.
   Conta local e SuperAdmin independem do provedor e continuam existindo em paralelo (ADR-0015): "um provedor" não é "um
   método de login".
2. **O provedor inativo some no servidor, não só na tela.** Com `google` (ou `none`), o access token do Entra é recusado
   (`provider_inactive`), `/public/auth-config` devolve `entra: null` e `methods.entra: false`, e as rotas de Configurações
   do Entra (`/admin/settings/entra/*`, `/admin/settings/logs/entra`, `/admin/entra/*` e a importação de grupo do Entra)
   respondem **404** (`RequireIdentityProvider`). O SPA só esconde os itens de menu.
3. **Login Google = troca única do ID token por sessão opaca do BPM** (`POST /auth/google/login`), no molde da conta local:
   token com prefixo `bpmg_`, só o hash no banco (`auth_sessions.method = google`), cookie HttpOnly + CSRF, no máximo 3
   sessões por pessoa, expiração absoluta e por ociosidade, limite de tentativas por IP. O ID token **não é guardado e
   não vale como bearer**. No `TokenUserResolver` é um ramo novo por prefixo, não um segundo validador de JWT.
4. **Validação do ID token** (`GoogleIdTokenValidator`): assinatura pelo JWKS do Google (cache; relê uma vez por minuto
   se a chave rotacionou), `iss`, `aud` = client ID, expiração, `email_verified`, e **domínio do Workspace**: o claim `hd`
   precisa estar em `BPM_GOOGLE_ALLOWED_DOMAINS` e o e-mail precisa terminar nele. Ausência de `hd` (conta pessoal,
   `@gmail.com`) é recusada. Motivos de recusa estáveis (`reason`) vão para a auditoria.
5. **Chave estável = `sub`, nunca o e-mail.** Novas colunas neutras `users.idp_subject` e `users.idp_tenant` (domínio do
   Workspace), com índice único. O e-mail só serve para **ativar** uma conta cadastrada pelo administrador que ainda não
   tem `sub` — e só se for de origem `google`. Um e-mail que já pertence a uma conta de outra origem **nunca** é fundido
   (`google_email_in_use`): é o vetor clássico de tomada de conta entre provedores.
6. **Pessoa autenticada e não cadastrada é recusada** (`google_account_not_provisioned`), sem criar registro. Sem
   grupos no token, criar na hora produziria alguém autenticado e sem nada. O cadastro é feito pelo administrador
   (`php artisan bpm:google-user <email>`). `BPM_GOOGLE_AUTO_PROVISION=true` é uma escolha explícita da organização
   (cria a conta só com os papéis padrão; nunca concede papel administrativo).
7. **Falha no boot:** `BPM_IDENTITY_PROVIDER=google` com client ID e **sem** `BPM_GOOGLE_ALLOWED_DOMAINS` impede a API de
   subir (sem a lista, qualquer conta Google entraria).

## Consequências

- O SPA desenha **um** botão corporativo conforme `provider` (Microsoft ou Google). O CSP do nginx libera do Google
  apenas as URLs do Google Identity Services (`accounts.google.com/gsi/…`).
- A coluna `entra_oid/entra_tid` e os campos públicos `entraOid/entraTid` **não mudam**. Unificar a chave num único par
  neutro (renomear) é uma migração à parte, mais invasiva (mexe em contrato público): fica para quando houver o
  diretório Google. Até lá `idp_*` é usado só pelo Google e uma instância nunca tem os dois provedores.
- A contagem de métodos do `auth.method` em `/me` ganha o valor `google`.

## Fora desta entrega (próximas ondas)

- Importação de usuários e grupos do Google (conta de serviço com delegação, Admin SDK Directory API, rodada por
  enumeração completa com trava de percentual de remoção) e mapeamento grupo → raia/papéis.
- Tela **Configurações → Google Workspace** com validação real antes de ativar (hoje a configuração é por ambiente).
- Foto de perfil, gestor e matrícula; alertas de credencial; renomear a chave estável.
- Trocar de provedor numa base já em uso: não casar identidades por e-mail; reimportar com reconciliação revisada por um
  administrador.

## Alternativas descartadas

- **Dois provedores simultâneos:** colisão de identidade, auditoria com duas respostas e dois diretórios disputando os
  mesmos grupos.
- **`BPM_ENTRA_ENABLED` + `BPM_GOOGLE_ENABLED`:** dois booleanos tornam o estado inválido representável.
- **Estender `BPM_AUTH_DRIVER` para `dev|entra|google`:** o `driver` significa "o visitante vale?"; misturar visitante com
  provedor corporativo é a confusão que o `TargetPolicy` já precisou explicar numa mensagem.
- **Aceitar o ID token como bearer por requisição:** o Google não emite token com a API como audiência e o ID token dura
  cerca de uma hora sem renovação silenciosa comparável.
