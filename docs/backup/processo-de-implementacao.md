# Backup e recuperação: processo de implementação

Como o módulo de backup foi construído, testado e corrigido, e o que observar antes de mexer nele. Implementado em 06/11/2026.

- Decisões e consequências: [ADR-0021](../adr/0021-backup-e-recuperacao.md).
- Operação no servidor: [runbook, seção Backup e recuperação](../runbook.md#backup-e-recuperação).
- Uso pela tela: [guia de backup e recuperação](../integracoes/guia-backup-e-recuperacao.md), também na base de conhecimento do sistema.
- Servidor perdido: [LEIA-ME-RECUPERACAO.md](../../deploy/docker/LEIA-ME-RECUPERACAO.md), com cópia na pasta de backups do Azure.

## O pedido

Em Configurações, um backup gerenciado: backup completo do banco, agendamentos diários, semanais ou mensais, iniciar e restaurar pela própria tela, backup da aplicação inteira (todos os containers), preparo para recuperação de desastre e envio para uma pasta do Azure Blob Storage configurado em **Armazenamento de anexos**.

Decisões tomadas com o solicitante antes de codificar:

| Tema | Decisão |
|---|---|
| Alvo | Compose em servidor Linux, uma stack por organização (ADR-0019). |
| Destino no Azure | Uma pasta no **mesmo contêiner** dos anexos, relativa ao prefixo dele. O risco de quem tem a chave da conta apagar os dois foi aceito, com soft delete como proteção. |
| Acesso ao Docker | Por um filtro próprio (`docker-gate`), nunca pelo socket direto. |
| Chave de recuperação | `age`, guardada fora do servidor e exigida a cada restauração. |
| O que a tela restaura | Bancos e arquivos. Imagens e configuração voltam só pelo `dr-restore.sh`. |

"Todos os containers" virou imagens, dados e configuração: container não guarda estado.

## Como foi conduzido

1. **Leitura do código e proposta.** Antes do plano, o código mostrou o que um `pg_restore` simples quebraria: `START` só reconcilia com `attempts > 1` e duplicaria processos; engine mais antigo que a aplicação faz o reconciliador cancelar tarefas; jobs de integração reaparecem depois de já terem escrito no AX; e o estado da restauração não pode morar no banco que está sendo trocado.
2. **Plano técnico.** As escolhas acima, com as telas propostas, foram fechadas com o solicitante. O registro final é a ADR-0021.
3. **Implementação em camadas:** API e agente, filtro do Docker, telas, roteiro de recuperação, documentação.
4. **Testes em camadas:** testes de unidade e de funcionalidade com ferramentas falsas, Azurite real, filtro contra o Docker real, ensaio ponta a ponta numa stack descartável e, por fim, recuperação num Docker vazio de Linux.
5. **Revisão e ensaios.** Cada falha encontrada virou uma correção, coberta por teste ou por uma verificação no ensaio. A lista está em [Problemas encontrados](#problemas-encontrados-e-correções).
6. **Documentação:** ADR, runbook, guia da tela, LEIA-ME da recuperação, matriz de testes e este documento.

## Arquitetura

| Peça | Papel |
|---|---|
| Tela `Configurações → Backup e recuperação` | Backups, agendamentos, destino, chave de recuperação, restauração, revisão do modo seguro e log. |
| API (`BackupController`) | Valida e grava pedidos de tipo fixo em `backup_job`. Não executa nada pesado. |
| `backup-agent` | Mesma aplicação, outro estágio da imagem, com `pg_dump`/`pg_restore` 17, `zstd` e `age`. Executa um pedido por vez. Só ele tem a senha de superusuário do banco e lê o `.env`. |
| `docker-gate` | nginx na frente do socket do Docker. Libera parar e iniciar `queue-worker`, `scheduler` e `flowable-rest` da própria stack, consultar containers dela e exportar imagens por ID. O resto é 403. |
| `runtime.json` (volume `backupstate`) | Modo do sistema (`normal`, `pause`, `maintenance`, `safe`), etapa em andamento e diário da restauração. Escrito só pelo agente. |
| `manifest.json` | Fonte da verdade de cada backup, gravado por último. `backup_catalog` é só cache. |
| Disco (`BPM_BACKUP_PATH`) e Azure | Mesmo layout nos dois: `<org>/AAAA/MM/<id>/` e `<org>/images/`. |
| `dr-restore.sh` | Recupera um servidor novo só com Docker, a chave da conta do Azure e a chave de recuperação. |

Os pedidos não usam a fila do Laravel porque ela desserializa PHP: quem escrevesse no banco executaria código no serviço com mais acesso.

### Pedidos do agente (`backup_job.kind`)

`backup`, `restore`, `restore_test`, `delete`, `copy_azure`, `catalog_sync`, `undo_restore` e `release`. O agendador cria os pedidos vencidos a cada minuto (`bpm:backup-tick`).

### Rotas

Todas exigem `settings.manage`, exceto `GET /api/v1/maintenance`, pública e sem banco.

| Rota | Uso |
|---|---|
| `GET /admin/backups`, `/status`, `/jobs`, `/jobs/{id}` | Catálogo, situação do agente e histórico de pedidos. |
| `POST /admin/backups` | Pede um backup (nível, Azure, teste de carga). |
| `POST /admin/backups/{id}/restore`, `/restore-test`, `/copy-to-azure`; `DELETE /admin/backups/{id}` | Ações sobre um backup. |
| `POST /admin/backups/catalog/sync` | Refaz o catálogo a partir do disco e do Azure. |
| `POST /admin/backups/recovery-key`, `/recovery-key/confirm` | Gera a chave (mostrada uma vez) e confirma que foi guardada. |
| `GET /admin/backups/safe-mode`; `POST .../release`, `.../undo` | Revisão do modo seguro. |
| `POST /admin/settings/backups/test` | Testa o destino no Azure em blocos, listagem, faixas e exclusão. |

### Comandos

`bpm:backup-agent` (o serviço), `bpm:backup-tick` (agendamentos), `bpm:backup-import` (recuperação em servidor novo) e `bpm:backup-recover` (retomar uma restauração interrompida).

### Auditoria

`backup.requested`, `backup.completed`, `backup.failed`, `backup.deleted`, `backup.key_generated`, `backup.restore_requested`, `backup.restored`, `backup.restore_failed`, `backup.restore_undone`, `backup.restore_tested` e `backup.safe_mode_released`. Chaves e segredos nunca entram no evento.

## Fluxos

### Backup

Etapas que a tela mostra: preparação, banco, verificação (opcional), criptografia, arquivos, configuração, imagens, Azure e retenção.

1. Pausa curta do outbox e do reconciliador até os dois snapshots abrirem: `bpm_app` antes de `flowable`. Se ainda houver diferença, o engine é o mais novo e a reconciliação conserta nesse sentido.
2. Cada parte é comprimida com `zstd` e criptografada com `age` para a chave pública.
3. No nível **Dados** entram os arquivos da plataforma. No nível **Aplicação inteira** entram também `.env`, chave do cofre e `deploy/docker` (criptografados) e as imagens, uma vez por digest em `<org>/images/`.
4. O manifesto é gravado por último, com o SHA-256 de cada parte. O envio ao Azure usa blocos; falha no envio mantém o backup no servidor, e "Enviar ao Azure" tenta de novo.
5. A retenção apaga o que passou do limite de cada agendamento, nunca o mais recente nem a única cópia. Imagem só sai quando nenhum manifesto a cita, contando os do disco e os do Azure.

### Restauração pela tela

1. O administrador confirma digitando a organização, justifica e informa a chave de recuperação. A chave chega ao agente cifrada para uma chave efêmera dele (`sodium_crypto_box_seal`), vira arquivo em `tmpfs` e some.
2. O agente confere manifesto, versão, organização e SHA-256 de cada parte, faz uma cópia de segurança do estado atual (sem disparar retenção) e carrega os bancos ao lado, em `*_restore`, com o sistema no ar. Falha aqui não toca nos dados em uso.
3. Só a troca exige manutenção: o agente para fila, agendador e Flowable pelo `docker-gate` e renomeia os quatro bancos numa transação. Os antigos ficam como `*_pre_<sufixo>`.
4. Depois da troca: migrations; comandos não confirmados voltam a `RECONCILIATION_REQUIRED` com `attempts = 1`; `jobs` e cache esvaziados; sessões revogadas; auditoria posterior ao backup arquivada com SHA-256 em `audit-archive/restores/`.
5. O sistema volta em **modo seguro**: só `settings.manage` entra, e e-mails, integrações e comandos do engine ficam retidos.

Se o agente cair no meio, ele retoma pelo diário ao reiniciar: antes da troca, limpa; depois dela, volta aos bancos antigos. O que existe no banco decide quando o diário não registrou a fase.

### Revisão: desfazer ou liberar

- **Desfazer:** a mesma troca ao contrário. Se falhar no meio, o agente termina o que dá: antes da troca reversa, volta ao modo seguro com os dados restaurados; depois dela, conclui o desfazer. O sistema não fica preso em manutenção.
- **Liberar:** o administrador escolhe enviar ou descartar os e-mails pendentes, confere as integrações listadas e libera. Os bancos antigos são apagados, e não há mais como desfazer.

### Recuperação em servidor novo

`dr-restore.sh` baixa o backup de **Aplicação inteira** mais recente (ou o indicado), confere o SHA-256 de cada arquivo, abre a configuração, carrega as imagens, sobe banco e armazenamento, importa os dados com `bpm:backup-import` e sobe o resto. A aplicação termina em modo seguro, sem a opção de desfazer: os bancos anteriores são os vazios da instalação nova.

## Mapa de arquivos

| Camada | Arquivos |
|---|---|
| Domínio | `apps/api/app/Backup/`: `BackupAgent`, `BackupRunner`, `RestoreRunner`, `BackupCatalog`, `BackupStorage`, `BackupTools`, `DockerGate`, `RuntimeState`, `RecoveryKey`, `BackupScheduler`, `BackupSchedule`, `PlatformFiles`, `TarStream`, `BackupPaths`, `BackupDestinationProbe`, `BackupFailure` |
| API | `Http/Controllers/Api/V1/Admin/BackupController.php`, `MaintenanceController.php`, `Http/Middleware/HoldDuringRestore.php` e `SafeModeGate.php`, `Models/BackupJob.php` e `BackupCatalogEntry.php`, `Settings/Types/BackupSettings.php`, migration `2026_11_06_000100_create_backup_tables.php`, rotas em `routes/api.php` e `routes/console.php`, `openapi.yaml` |
| Integração com o resto | `EngineCommandProcessor` e `ExternalJobWorker` (pausa e modo seguro), `NotificationSender` (e-mails retidos), `FlowableRestClient` (versão e jobs externos), `AzureBlobClient` (blocos, faixas e listagem), `SessionController` (`safeMode` em `/me`), `Masker` (chaves `age` fora dos logs) |
| Tela | `apps/web/src/views/settings/BackupSettings.vue` e `BackupReview.vue`, `views/MaintenanceView.vue`, `components/settings/backup/` (diálogos), `composables/backup.ts`, interceptador de 503 em `api/http.ts`, faixa do modo seguro em `layouts/AppShell.vue` |
| Deploy | `apps/api/Dockerfile` (estágio `backup-agent`), `deploy/docker/docker-compose.yml` (`backup-agent`, `docker-gate`), `nginx/docker-gate.conf.template`, `dr-restore.sh`, `LEIA-ME-RECUPERACAO.md` |
| Testes | `apps/api/tests/Feature/BackupTest.php`, `tests/Support/FakeBackupTools.php`, `tests/Integration/AzuriteBlobTest.php`, specs das telas, `deploy/docker/tests/docker-gate-test.sh`, `backup-e2e.mjs` e `dr-linux-test.mjs` |

## Problemas encontrados e correções

Cada linha virou uma correção com teste ou verificação no ensaio.

| O que aconteceu | Por quê | O que mudou | Onde apareceu |
|---|---|---|---|
| `docker-gate` reiniciando sem parar | A expressão `{64}` sem aspas quebra a sintaxe do nginx | Expressão entre aspas no modelo | Ensaio |
| 429 em restaurações seguidas | `throttle` conta por usuário, somando as rotas | Limite próprio nas ações de backup; o ensaio respeita `Retry-After` | Ensaio |
| 409 `backup_busy` depois de desfazer | O banco antigo volta com o pedido de restauração ainda "em execução" | Desfazer encerra esses pedidos | Ensaio |
| `COMPOSE_FILE` com `:` quebrava no Windows | O separador padrão no Windows é `;` | `-f` explícitos e `COMPOSE_PATH_SEPARATOR=:` | Ensaio |
| Desfazer depois de uma recuperação trocaria para bancos vazios | Na instalação nova, os bancos "anteriores" são os vazios | `canUndo=false` na importação; botão escondido e 409 `undo_unavailable` | Revisão |
| A retenção podia apagar o backup sendo restaurado | A cópia de segurança disparava a retenção | Essa cópia não aplica retenção | Revisão |
| Restauração retomada com os dados errados | O agente podia cair entre a troca e o registro da fase | A retomada confere os nomes dos bancos | Revisão |
| Voltar aos bancos antigos falhava na segunda tentativa | A troca reversa supunha que os antigos ainda existiam | Só troca se o banco antigo existir | Revisão |
| Desfazer que falha deixava o sistema em manutenção | Sem tratamento de erro | Volta ao modo seguro e registra a falha | Revisão |
| Imagem reaproveitada com SHA-256 errado | O resumo vinha do manifesto mais antigo | Vale o manifesto mais novo | Revisão |
| No histórico restaurado, o próprio backup aparecia "em execução" | O banco foi copiado durante o pedido | O pedido de origem passa a constar como concluído | Revisão |
| `docker stop` levava 2 min e matava o agente | A imagem do php-fpm define `STOPSIGNAL SIGQUIT` | `STOPSIGNAL SIGTERM` no estágio do agente; o agente também trata `SIGQUIT` | Ensaio |
| O ensaio trocava as imagens da stack de desenvolvimento | Ele construía com as tags `bpm-tmsa/*:dev` | Tags próprias `bpm-drtest/*:e2e` | Ensaio |
| `-v` com caminho relativo falhava | O Docker exige caminho absoluto | O roteiro converte os caminhos | Revisão |
| No Docker com overlay2, a recuperação não achava as imagens | O ID muda no `docker load` conforme o armazenamento (overlay2 ou containerd) | Vale o ID informado pelo `docker load` | Teste em Linux |
| No Linux, a API não abria o cofre depois da recuperação | Chave em modo 600, de outro dono, e a API roda como `www-data` | Chave em 644 dentro de uma pasta 700. Mesma causa corrigida no `generate.sh` pelo PR 716 | Teste em Linux |
| O operador não conseguia apagar `dr-work` | O contêiner auxiliar criava tudo como root | O roteiro devolve a posse a quem o executa | Teste em Linux |
| A tela seguia consultando a API depois de sair dela | O intervalo era criado depois do carregamento | Intervalo criado antes do `await` | Tela |
| Botões grandes demais na tela de backups | Classe local `.small` alterava os botões `tm-btn small` | Regra restrita aos indicadores | Tela |
| Backup completo mostrava 360 KB | As imagens ficam fora da pasta do backup | A tela mostra o tamanho das imagens à parte | Tela |
| O administrador ficava parado na página de revisão | A página de manutenção só voltava ao início no modo normal | Quem tem `settings.manage` vai direto à revisão | Tela |
| A limpeza podia apagar imagens de backups válidos | Ela confiava só no catálogo, que fica para trás depois de uma restauração | Contam também os manifestos do disco e do Azure | Revisão |
| A stack nova do ensaio ficaria sem tabelas | `RUN_MIGRATIONS` passou a ser `false` por padrão (PR 715) | O ensaio liga as migrations na stack nova. A recuperação não depende disso: o banco restaurado já está na versão das imagens do backup | Integração com `hmg` |

## Validação

| Teste | O que cobre | Como rodar |
|---|---|---|
| `BackupTest` | Agendamento, criptografia, retenção, catálogo, recusas, troca, retomada, modo seguro, desfazer, liberação e importação, com ferramentas falsas | `php artisan test --filter=BackupTest` |
| `AzuriteBlobTest` | Blocos, faixas, listagem e o adaptador do Laravel contra o Azurite | `AZURITE_IT_ENDPOINT=... php artisan test --testsuite=Integration` |
| Specs das telas | Confirmação, chave, avisos, consulta periódica, manutenção | `npm test` em `apps/web` |
| `docker-gate-test.sh` | A lista do filtro contra o Docker real, inclusive outra organização | `deploy/docker/tests/docker-gate-test.sh` |
| `backup-e2e.mjs` | Stack descartável `bpm-drtest` com PostgreSQL, Flowable e Azurite reais: backup, recusas, teste de restauração, restauração, modo seguro, desfazer, liberação e recuperação do zero | `node deploy/docker/tests/backup-e2e.mjs` |
| `dr-linux-test.mjs` | Recuperação num Docker vazio de Linux (`docker:dind` 28 com overlay2 e 29 com containerd), com operador sem root; depois, backup e restauração pelo `docker-gate` no socket do Linux | `node deploy/docker/tests/dr-linux-test.mjs <pasta> 28` |

Os testes das correções feitas na revisão foram conferidos removendo cada correção: o teste falha sem ela. Nenhum teste usa Azure real, homologação ou produção. O ensaio e o teste em Linux apagam volumes e restauram bancos: só rodam no projeto descartável `bpm-drtest`.

## Antes de mexer no módulo

- Mudou o `docker-gate.conf.template`: rode `docker-gate-test.sh`. Liberar rota nova é decisão de segurança e passa pela ADR.
- Mudou `dr-restore.sh` ou o empacotamento: rode `backup-e2e.mjs --keep` e, com a pasta dele, `dr-linux-test.mjs`. O Docker Desktop no Windows não aplica dono nem modo de arquivo e reaproveita as imagens locais, e o teste em Linux pega o que ele esconde.
- Mudou a troca, a retomada ou o modo seguro: rode `BackupTest` completo e confira que o diário continua decidindo pelo estado real dos bancos.
- Chave de recuperação, chave do cofre e chave da conta nunca entram em log, auditoria ou resposta. `Masker` remove chaves `age`.

## Limites e pendências

- O ensaio usa Azurite. O envio e a recuperação com a conta real do Azure não foram executados.
- O teste em Linux usa Docker dentro de Docker. Ainda falta repetir a recuperação num servidor Linux vazio de verdade.
- Pendências de operação em [pendências de validação, item 22a](../pendencias-validacao.md): custódia da chave de recuperação, soft delete na conta do Azure, disco de `BPM_BACKUP_PATH` e política de retenção.
- O pior caso é perder o que foi registrado desde o último backup: 24 horas no agendamento diário.
