# SuperAdmin — acesso de emergência

Procedimento completo do acesso **SuperAdmin**: o que é, quando usar, como habilitar, como definir a senha, como entrar
e sair, como operar a conta e como revisar o que foi feito. Decisões: ADR-0015 (métodos de login) e ADR-0022 (endereço
próprio). Visão geral de todos os acessos: [README.md](README.md).

> **Nenhuma senha, token ou segredo deve ser escrito em documento, `.env`, chamado, e-mail, chat, print ou linha de
> comando.** A senha do SuperAdmin é definida somente pelo comando `bpm:superadmin` e fica guardada apenas como hash
> (Argon2id). Se uma senha foi exposta, troque-a (seção 5).

## 1. O que é

O SuperAdmin é uma conta **local** (usuário e senha), fora do Microsoft Entra ID, para **restabelecer o acesso** quando o
login corporativo não funciona: configurar o login Entra numa instância nova, corrigir uma configuração errada do Entra ou
recuperar o acesso administrativo.

| Item | Valor |
|---|---|
| Endereço | `<endereço do BPM>/superadmin` (ex.: `http://localhost:8080/superadmin`) |
| Aparece na tela de login? | **Não.** `/login` mostra só *Entrar com Microsoft* e *Entrar com usuário local*. O SuperAdmin é acessado digitando o endereço. |
| Endereço antigo | `/login/superadmin` leva a `/superadmin` |
| Usuário | `superadmin` (outro nome com `--username`) |
| Estado padrão | **Desabilitado** (`BPM_SUPERADMIN_LOGIN_ENABLED=false`) |
| Papéis | `Bpm.Admin`, `Bpm.Designer`, `Bpm.Publisher`, `Bpm.ProcessAdmin`, `Bpm.Reporter`, `Bpm.Auditor` — **sem** `Bpm.SensitiveDataReader` |
| Grupos/raias | Nenhum (não recebe tarefas) |
| Sessão | No máximo 4 h; 30 min sem uso encerram; até 3 sessões simultâneas |
| Na tela | Faixa amarela fixa: *"Sessão SuperAdmin (acesso de emergência)… Expira às HH:MM ou após inatividade."* |

Esconder o endereço não protege a conta (as rotas do SPA podem ser lidas no JavaScript). A proteção está no método
desligado por padrão, na lista de IPs verificada a cada requisição, no limite de tentativas, no bloqueio e na auditoria.

### Quando usar

| Use | Não use |
|---|---|
| Instância nova, com o Entra ID ainda não configurado | Para o trabalho administrativo do dia a dia (use uma conta Entra com `Bpm.Admin`) |
| Login Microsoft fora do ar ou mal configurado (tenant, client ID, audience, redirect URI) | Quando o problema é de uma pessoa só (resolva a conta dela) |
| Nenhum administrador consegue entrar e o acesso precisa ser restaurado | Para ver dados sensíveis (o SuperAdmin não tem `Bpm.SensitiveDataReader`) |
| Criar o primeiro administrador de uma organização nova | Como conta compartilhada de equipe |

## 2. Quem participa

| Papel | Responsabilidade |
|---|---|
| Solicitante | Abre o chamado ou incidente explicando por que o acesso corporativo não resolve |
| Aprovador (gestor de TI ou segurança) | Autoriza o uso, a janela de tempo e a rede de origem |
| Operador de plataforma | Tem acesso ao servidor (Docker): habilita o método, define a senha e desabilita ao final |
| Usuário do SuperAdmin | Entra, faz só o que foi autorizado e sai |
| Revisor | Confere na Auditoria o que foi feito, com a própria conta (não com o SuperAdmin) |

Em equipes pequenas a mesma pessoa pode acumular papéis, mas a aprovação e a revisão devem ficar registradas no chamado.
A senha fica no **cofre de senhas da organização**, com acesso restrito ao operador e ao usuário autorizado.

## 3. Configuração

As variáveis ficam no arquivo de ambiente da instância: `deploy/docker/.env` (TMSA), `deploy/docker/.env.ims` (IMS) ou,
em produção, o secret manager. Valem para a API, o worker e o agendador.

| Variável | Padrão | Efeito |
|---|---|---|
| `BPM_SUPERADMIN_LOGIN_ENABLED` | `false` | Liga o método. Desligar também invalida as sessões abertas (toda requisição confere). |
| `BPM_SUPERADMIN_ALLOWED_IPS` | vazio | IPs ou faixas CIDR permitidos, separados por vírgula. **Obrigatório em produção**: a API não inicia sem a lista. Vazio = qualquer IP (só fora de produção). |

Ajustes finos usam os padrões de `apps/api/config/bpm.php` (`auth.superadmin`): sessão de 240 min
(`BPM_SUPERADMIN_SESSION_MINUTES`), inatividade de 30 min (`BPM_SUPERADMIN_IDLE_MINUTES`), 5 tentativas por usuário e IP
em 15 min (`BPM_SUPERADMIN_MAX_ATTEMPTS`), bloqueio após 10 falhas (`BPM_SUPERADMIN_LOCKOUT_THRESHOLD`) por 30 min
(`BPM_SUPERADMIN_LOCKOUT_MINUTES`). No Docker, só as duas variáveis da tabela chegam aos containers: para mudar um ajuste
fino é preciso repassá-lo no bloco `x-api-env` do `docker-compose.yml`.

### Como o IP é verificado

A API compara o IP do cliente com a lista **em toda requisição** (no login e em cada uso do token). O IP é o informado pelo
proxy de borda do Compose (`reverse-proxy`) no `X-Forwarded-For`; com o BPM publicado diretamente, é o IP da estação de
quem acessa.

Se houver **outro proxy na frente** (ingress, balanceador, proxy corporativo com HTTPS), o IP que chega à API passa a ser
o desse proxy, e liberar esse IP libera todos que passam por ele. Nesse caso:

1. configure o proxy da frente para **substituir** (não acrescentar) o `X-Forwarded-For` pelo IP real do cliente; e
2. restrinja também na borda os endereços do SuperAdmin (seção 11).

## 4. Habilitar o método

1. Confirme a autorização (seção 9).
2. No servidor, edite o arquivo de ambiente da instância:

   ```env
   BPM_SUPERADMIN_LOGIN_ENABLED=true
   # obrigatório em produção e recomendado sempre: somente a estação ou a rede da TI
   BPM_SUPERADMIN_ALLOWED_IPS=10.20.0.0/16,192.168.10.15
   ```

3. Recrie os serviços que leem o ambiente (não é preciso reconstruir imagens):

   ```bash
   cd deploy/docker

   # TMSA (.env)
   docker compose up -d api queue-worker scheduler
   docker compose restart api-web reverse-proxy

   # outra organização, ex.: IMS (.env.ims)
   ./orgs.sh up ims
   docker compose -p bpm-ims --env-file .env.ims restart api-web reverse-proxy
   ```

4. Confira **a partir da estação autorizada**:

   ```bash
   curl -s http://<servidor>:<porta>/api/v1/public/auth-config
   # esperado: "superadmin": true   (de uma rede fora da lista: false)
   ```

## 5. Criar a conta ou trocar a senha

A senha **nunca** é definida pela tela, pela API, pelo `.env` nem como argumento de comando. O comando roda dentro do
container da API da instância. Use **uma** destas formas:

| Forma | Comando (TMSA, em `deploy/docker`) | Quando usar |
|---|---|---|
| Interativa (recomendada) | `docker compose exec api php artisan bpm:superadmin set-password` | Digite a senha duas vezes; ela não aparece na tela |
| Gerada | `docker compose exec api php artisan bpm:superadmin set-password --generate` | Gera uma senha forte e a mostra **uma única vez**: guarde-a no cofre de senhas |
| Arquivo de secret | `docker compose exec api php artisan bpm:superadmin set-password --password-file=/run/secrets/<arquivo>` | Automação, com o secret montado no container |
| Entrada padrão | `docker compose exec -T api php artisan bpm:superadmin set-password --stdin < <arquivo>` | Automação a partir de um arquivo local protegido |

Em outra organização, troque `docker compose exec` por `./orgs.sh exec <org>`, por exemplo
`./orgs.sh exec ims api php artisan bpm:superadmin set-password`. Rodar `docker compose exec` sem `-p`/`--env-file` age
sobre a TMSA.

Opções:

- `--username=<usuário>`: padrão `superadmin`. De 3 a 41 caracteres (letras minúsculas, números, `.`, `-`, `_`). Não pode
  coincidir com uma conta de outra origem (por exemplo, um perfil fictício como `admin`).
- `--name="<nome exibido>"`: padrão *SuperAdmin — acesso de emergência*.

**Política de senha:** no mínimo 14 caracteres; pelo menos 3 tipos entre minúsculas, maiúsculas, números e símbolos; sem
conter o nome de usuário; pelo menos 6 caracteres diferentes; no máximo 128 caracteres. O comando mostra o motivo quando
recusa.

Ao definir uma senha, a conta é criada (se não existir) ou reativada, o bloqueio é zerado e **todas as sessões abertas são
revogadas**. A Auditoria recebe `auth.superadmin_password_set` (sem a senha). Se o método estiver desligado, o comando
avisa.

Ao usar `--stdin` com arquivo, crie o arquivo com permissão restrita (`chmod 600`) e apague-o logo depois
(`shred -u <arquivo>` no Linux).

**Nunca faça:**

- `echo "<senha>" | ... --stdin`: a senha fica no histórico do shell e na lista de processos;
- senha no `.env`, em README, chamado, e-mail, chat ou print;
- reaproveitar a senha de outra instância (TMSA, IMS, demonstração) ou de outra conta.

## 6. Entrar

1. Abra `<endereço do BPM>/superadmin`, por exemplo `http://localhost:8080/superadmin`.
2. Informe **Usuário** (`superadmin`, salvo se criado com outro `--username`) e **Senha** e clique em **Entrar**.
3. A faixa amarela *Sessão SuperAdmin (acesso de emergência)* aparece no topo, com o horário de expiração.

Ao sair ou quando a sessão expira, o BPM volta para `/superadmin`.

| Mensagem na tela | Significado | O que fazer |
|---|---|---|
| "O acesso SuperAdmin está desabilitado neste ambiente ou não é permitido a partir desta rede." | Método desligado ou IP fora da lista | Seções 3 e 4 |
| "Acesso SuperAdmin indisponível neste ambiente ou a partir desta rede." | A API recusou o login pelo mesmo motivo (404) | Seções 3 e 4 |
| "Usuário ou senha inválidos, ou acesso temporariamente bloqueado." | Resposta genérica: senha errada, usuário inexistente, conta bloqueada ou desativada | `bpm:superadmin status` (seção 10) |
| "Muitas tentativas de acesso. Aguarde alguns minutos e tente novamente." | Limite de tentativas (HTTP 429) | Aguardar a janela de 15 min |

## 7. Durante a sessão

O SuperAdmin tem os menus de administração: **Configurações** (organização e identidade visual, Entra ID — login da
aplicação, Entra ID — usuários e grupos, e-mail, auditoria e retenção, relatórios, armazenamento de anexos, backups),
**Usuários e grupos**, integrações, fluxos, publicação e **Auditoria**. Não lê campos marcados como sensíveis e não recebe tarefas. Tudo o que fizer fica na
Auditoria com o ator *SuperAdmin — acesso de emergência*.

Tarefas típicas:

- **Configurar o login Microsoft:** Configurações → Entra ID — login da aplicação → preencher tenant, client ID,
  Redirect URIs, audience e scope → **Validar descoberta** → **Testar login** → **Ativar**. Antes de sair, confirme numa
  janela anônima que *Entrar com Microsoft* funciona com uma conta corporativa.
- **Restaurar a administração:** mapear o grupo do Entra para `Bpm.Admin` (Configurações → Entra ID — usuários e grupos)
  ou criar uma conta local para o administrador (menu **Usuários e grupos**).

Faça só o que foi autorizado no chamado.

## 8. Sair e encerrar

- Avatar (canto superior direito) → **Sair**: a sessão é revogada no servidor e o BPM volta para `/superadmin`.
- Para derrubar todas as sessões de fora: `docker compose exec api php artisan bpm:superadmin revoke-sessions`.
- Fechar a aba também descarta o token (ele fica só no `sessionStorage` daquela aba), mas a sessão continua válida no
  servidor até expirar: prefira **Sair**.

## 9. Procedimento de emergência (passo a passo)

**Antes**

1. Abrir chamado/incidente com o motivo e o que precisa ser feito.
2. Obter a aprovação (quem, quando, de qual rede, por quanto tempo).
3. Habilitar o método com `BPM_SUPERADMIN_ALLOWED_IPS` restrito à estação ou rede da TI e recriar os serviços (seção 4).
4. Conferir `GET /api/v1/public/auth-config` a partir da estação autorizada (`"superadmin": true`).
5. Obter a senha no cofre ou definir uma nova (`set-password` interativo ou `--generate`, seção 5).

**Durante**

6. Entrar em `<endereço>/superadmin` e fazer só o que foi aprovado (seção 7).
7. Validar a correção com uma conta corporativa (ex.: entrar com Microsoft numa janela anônima).
8. Clicar em **Sair**.

**Depois**

9. Trocar a senha (`set-password --generate`, guardando a nova no cofre) **ou** desativar a conta (`disable`).
10. Voltar `BPM_SUPERADMIN_LOGIN_ENABLED=false` e recriar os serviços (seção 4, passo 3).
11. Conferir que o método está desligado: `"superadmin": false` em `/api/v1/public/auth-config` e
    `docker compose exec api php artisan bpm:superadmin status`.
12. Revisar na Auditoria tudo o que foi feito durante a janela (seção 12) e anexar o resumo ao chamado.
13. Encerrar o chamado registrando horário de início e fim, quem usou e o que mudou.

**Primeira configuração de uma instância nova** (sem Entra ainda): os passos são os mesmos; ao final, com o login
Microsoft ativado e um administrador corporativo funcionando, desative o método.

## 10. Operar a conta

Comandos (TMSA, em `deploy/docker`; outra organização: `./orgs.sh exec <org> api php artisan bpm:superadmin <ação>`):

| Comando | O que faz | Auditoria |
|---|---|---|
| `docker compose exec api php artisan bpm:superadmin status` | Mostra se o método está habilitado, os IPs permitidos, se a conta existe e está ativa, quando a senha foi definida, bloqueio, falhas consecutivas, último acesso e sessões ativas | — |
| `docker compose exec api php artisan bpm:superadmin unlock` | Zera falhas e desbloqueia após tentativas erradas | `auth.superadmin_unlocked` |
| `docker compose exec api php artisan bpm:superadmin revoke-sessions` | Derruba todas as sessões abertas | `auth.sessions_revoked` |
| `docker compose exec api php artisan bpm:superadmin disable` | Desativa a conta e derruba as sessões; para reativar, defina uma nova senha | `auth.superadmin_disabled` |
| `docker compose exec api php artisan bpm:superadmin set-password` | Cria a conta ou troca a senha (seção 5) | `auth.superadmin_password_set` |

Todas aceitam `--username=<usuário>`. Nos eventos gerados pelo comando, o ator é *console (bpm:superadmin)*.

## 11. Restrição na borda (produção)

Além da lista de IPs da API, restrinja os endereços do SuperAdmin no proxy da frente (ingress ou proxy corporativo). O
essencial é a rota de login da API; `/superadmin` é uma rota do SPA, e bloqueá-la só impede abrir a página. Exemplo em
Nginx (ajuste a rede e o destino ao seu proxy):

```nginx
# antes do BPM; a API continua conferindo BPM_SUPERADMIN_ALLOWED_IPS
location ^~ /api/v1/auth/superadmin/ {
  allow 10.20.0.0/16;
  deny all;
  proxy_pass http://bpm_backend;
}
location = /superadmin {
  allow 10.20.0.0/16;
  deny all;
  proxy_pass http://bpm_backend;
}
```

## 12. Auditoria: o que revisar

Em **Auditoria**, filtre a categoria **Identidade e acesso** e o período da janela de uso. Para ver as alterações feitas
na sessão, filtre também pelo ator *SuperAdmin — acesso de emergência* em todas as categorias (por exemplo,
**Configurações**). A revisão deve ser feita por outra pessoa, com a própria conta e o papel `Bpm.Auditor`.

| Evento | Rótulo na tela | Quando ocorre |
|---|---|---|
| `auth.login` (`method=superadmin`) | Acesso à aplicação | Login aceito (com o ID da sessão) |
| `auth.login_failed` | Tentativa de acesso recusada | Senha errada, usuário inexistente, conta bloqueada ou inativa, excesso de tentativas (`reason`) |
| `auth.superadmin_locked` | SuperAdmin bloqueado por tentativas | Falhas consecutivas atingiram o limite |
| `auth.logout` | Saída da aplicação | Clique em **Sair** |
| `auth.superadmin_password_set` | Senha do SuperAdmin definida | `set-password` (indica se a conta foi criada e se a senha foi gerada) |
| `auth.superadmin_unlocked` | SuperAdmin desbloqueado | `unlock` |
| `auth.superadmin_disabled` | SuperAdmin desativado | `disable` |
| `auth.sessions_revoked` | Sessões revogadas | `revoke-sessions` |

Tentativas recusadas aparecem com o ator *tentativa de login (não autenticado)*, nunca como o titular da conta. O usuário
digitado só é registrado quando corresponde ao SuperAdmin; caso contrário fica apenas uma referência por hash (evita gravar
uma senha digitada por engano no campo de usuário). Senha e token nunca são gravados.

## 13. Acesso pela API

Para scripts de suporte, envie a senha num arquivo JSON (nunca na linha de comando) e apague-o ao final:

```bash
# login.json = {"username":"superadmin","password":"…"}   (chmod 600)
curl -s -H "Content-Type: application/json" --data @login.json http://localhost:8080/api/v1/auth/superadmin/login
# → {"token":"bpmsa_…","expiresAt":"…","idleMinutes":30,"user":{…}}
curl -s -H "Authorization: Bearer bpmsa_…" http://localhost:8080/api/v1/me          # "auth": {"method": "superadmin", …}
curl -s -X POST -H "Authorization: Bearer bpmsa_…" http://localhost:8080/api/v1/auth/logout   # 204: sessão revogada
```

O token só vale a partir de um IP permitido e enquanto o método estiver habilitado.

## 14. Proteções

| Proteção | Comportamento |
|---|---|
| Desligado por padrão | `BPM_SUPERADMIN_LOGIN_ENABLED=false`; desligar invalida as sessões abertas |
| Lista de IPs | Conferida no login e em toda requisição; obrigatória em produção (a API não inicia sem ela) |
| Resposta genérica | Usuário inexistente, senha errada, conta bloqueada ou inativa recebem a mesma mensagem; usuário inexistente é verificado contra um hash fictício (mesmo tempo de resposta) |
| Limite de tentativas | 5 por usuário e IP e 20 por IP em 15 min (HTTP 429), além de 20 por minuto na rota |
| Bloqueio | 10 falhas consecutivas bloqueiam a conta por 30 min e derrubam as sessões |
| Senha | Hash Argon2id (bcrypt como alternativa); nunca gravada em log ou auditoria; definida só pelo comando |
| Sessão | Token opaco aleatório (`bpmsa_…`), só o SHA-256 fica no banco; 4 h no máximo, 30 min de inatividade, 3 sessões no máximo; revogada ao sair, ao trocar a senha, ao desativar e ao bloquear |
| No navegador | Token só no `sessionStorage` da aba; a senha não fica na tela nem é armazenada |
| Papéis fixos | Sem `Bpm.SensitiveDataReader`; sem grupos/raias |
| Fora da tela de login | Sem link em `/login` (ADR-0022) |

## 15. Problemas comuns

| Sintoma | Causa provável | O que fazer |
|---|---|---|
| `/superadmin` diz que o acesso está desabilitado | Variável não aplicada (containers não recriados), método desligado ou IP fora da lista | Conferir o `.env`, recriar os serviços (seção 4) e consultar `/api/v1/public/auth-config` da estação |
| Libera de qualquer rede, ou todos parecem ter o mesmo IP | Há um proxy na frente acrescentando o `X-Forwarded-For` | Seção 3 (proxy da frente substitui o cabeçalho) e seção 11 |
| A API não sobe em produção: "BPM_SUPERADMIN_LOGIN_ENABLED em produção exige BPM_SUPERADMIN_ALLOWED_IPS." | Lista de IPs vazia com `APP_ENV=production` | Preencher a lista ou desligar o método |
| "Sem terminal interativo: use --stdin, --password-file ou --generate." | Comando rodou sem TTY (`exec -T`, automação) | Usar uma dessas opções |
| "O usuário … já existe e não é um SuperAdmin" | Nome usado por outra conta (ex.: perfil fictício) | Outro `--username` |
| "Senha recusada pela política" | A senha não atende à seção 5 | Escolher outra ou usar `--generate` |
| Senha certa, mas o login é recusado | Conta bloqueada (10 falhas) ou desativada (`disable`) | `status`; depois `unlock` ou `set-password` |
| A sessão cai antes do esperado | Inatividade de 30 min, limite de 4 h, nova senha, quarta sessão aberta, método desligado ou acesso a partir de um IP fora da lista | Entrar de novo |
| Esqueci a senha | Não há recuperação por e-mail | Definir outra com `set-password` |
| O comando alterou a instância errada | `docker compose` sem `-p`/`--env-file` usa o `.env` (TMSA) | Usar `./orgs.sh exec <org> …` |

## 16. Referência técnica

- Endpoints: `POST /api/v1/auth/superadmin/login`, `POST /api/v1/auth/logout`, `GET /api/v1/me` (`auth.method`,
  `auth.expiresAt`), `GET /api/v1/public/auth-config` (`methods.superadmin`). Contrato: `apps/api/openapi.yaml`.
- Dados: `users` (`auth_source = superadmin`), `local_credentials` (hash, falhas, bloqueio, último acesso),
  `auth_sessions` (hash do token, expiração, revogação e motivo).
- Código: `apps/api/app/Auth/AuthMethods.php`, `SuperAdminAuth.php`, `PasswordPolicy.php`,
  `app/Console/Commands/SuperAdminCommand.php`; SPA `apps/web/src/views/LoginView.vue` (modo `superadmin`),
  `src/router.ts` (`/superadmin`), `src/layouts/AppShell.vue` (faixa da sessão).
- Testes: `apps/api/tests/Feature/LoginMethodsTest.php`, `apps/web/src/views/LoginView.spec.ts`,
  `apps/web/src/auth/auth.spec.ts`.
