# ADR-0028 — Notificações em tempo real (WebSocket com Reverb)

- **Status:** proposto (2026-11-13); implementado, ainda não publicado nem testado de ponta a ponta no navegador
- **Relaciona:** ADR-0027 (central de notificações), ADR-0019 (uma instância por organização), ADR-0021 (backup e recuperação)

## Contexto

O sino (ADR-0027) só se atualizava pela consulta do contador a cada 30 s e pela lista ao abrir o painel. Quem estava com o
sistema aberto só percebia uma tarefa nova clicando no sino ou esperando a consulta.

## Decisão

1. **O WebSocket só avisa; o conteúdo vem da API.** O evento `notification.created` leva apenas o `id` da notificação. Ao
   recebê-lo, o navegador chama `GET me/notifications?perPage=8`, que continua conferindo o acesso à solicitação
   (`Access::canViewInstance`). Se a pessoa não pode ver a notificação, ela não aparece na lista e não vira aviso. A
   notificação nunca é mecanismo de autorização, nem no canal em tempo real.
2. **Laravel Reverb**, em um serviço próprio do Compose (`reverb`, mesma imagem da API). Fala o protocolo Pusher; o
   navegador usa o `pusher-js` direto (sem Laravel Echo). Um Reverb por organização (ADR-0019), sem Redis e sem escala
   horizontal.
3. **Canal privado `users.{id}`.** A assinatura sai de `POST /api/v1/broadcasting/auth`, que passa pelo mesmo login da API
   (Bearer, CSRF do login local, `SafeModeGate`). `routes/channels.php` só deixa cada pessoa assinar o próprio canal. O
   Reverb recusa eventos enviados por clientes (`accept_client_events_from`).
4. **Sem segredo novo por organização.** Chave, segredo e id do Reverb são derivados do `APP_KEY` por HMAC
   (`App\Realtime\Credentials`); `REVERB_APP_KEY/SECRET/ID` têm preferência se definidos. O navegador recebe a chave pública
   e o prefixo no campo `realtime` de `GET /api/v1/me`, então a imagem do SPA continua única para todas as organizações. `realtime`
   é `null` com o recurso desligado.
5. **Publicar nunca atrapalha o sino.** `UserNotification` dispara `UserNotificationCreated` (`$dispatchesEvents`), que vale
   para qualquer ponto que crie o sino. O evento é `ShouldBroadcast` + `ShouldDispatchAfterCommit` na fila `notifications`:
   só sai depois do commit e uma falha no Reverb vai para a fila de falhas, sem desfazer nem atrasar a notificação. Sem
   `BPM_REALTIME_ENABLED` nada é enfileirado.
6. **Borda.** O nginx de borda encaminha apenas `/ws/app/*` ao Reverb (o prefixo `/ws` sai antes), com `Upgrade` e leitura de
   1 h; a API de publicação do Reverb (`/apps/*`) fica na rede interna. O serviço `reverb` não tem porta publicada, banco
   nem cofre de segredos (`CACHE_STORE=array`), então sobrevive à troca dos bancos numa restauração. O Vite encaminha `/ws`
   com `ws: true` para o mesmo proxy.
7. **Na tela.** Notificação nova vira um aviso (toast) com título e número da solicitação; clicar abre o destino e marca como
   lida. Mais de três de uma vez viram um aviso só com a quantidade. O contador e a lista do sino atualizam sozinhos.
8. **A consulta periódica continua.** Sem WebSocket (recurso desligado, navegador ou proxy que não repassa `Upgrade`) a tela
   consulta o contador a cada 30 s e avisa quando ele sobe. Com o WebSocket conectado a consulta espaça para 2 min, como rede de
   segurança. Ao reconectar depois de uma queda, a lista é conferida e, se o contador subiu, vem um aviso com a quantidade.

## Desligar

`BPM_REALTIME_ENABLED=false` no `.env` da organização (e recriar `api`, `queue-worker` e `reverb`). Nada é publicado, `GET /api/v1/me`
devolve `realtime: null` e a tela volta à consulta de 30 s.

## Riscos e limites

- **Proxy corporativo na frente (hmg, IMS).** O ingress precisa repassar `Upgrade`/`Connection` e não cortar conexões longas.
  Sem isso o WebSocket não conecta e a tela segue na consulta periódica (sem erro visível).
- **CSP.** `connect-src 'self'` cobre o WebSocket de mesma origem nos navegadores atuais (CSP 3); a CSP do `web/nginx.conf`
  não mudou.
- **Capacidade.** Um processo Reverb sem `ext-uv`/`ext-ev` atende bem algumas centenas de conexões simultâneas; passar de
  milhares pede essas extensões (e Redis para mais de uma instância).
- **Origem.** `BPM_REALTIME_ALLOWED_ORIGINS` (hosts, separados por vírgula) restringe quem abre o WebSocket; vazio aceita
  qualquer origem, porque o canal é privado e sem a assinatura da API (que exige o login) ninguém assina nada.

## Fora do escopo

Presença (quem está online), mensagens entre pessoas e eventos de outros recursos (tarefas, solicitações). O canal
`users.{id}` e `USER_EVENTS` (`apps/web/src/realtime/userChannel.ts`) são o ponto de extensão.
