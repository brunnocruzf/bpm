# ADR-0044 — Importação de usuários e grupos do Google Workspace

- **Status:** aceito
- **Relaciona:** ADR-0013 (importação Entra: delta, trava, mapeamento), ADR-0042 e ADR-0043 (provedor único escolhido na tela)
- **Guia operacional:** `docs/acesso/google-workspace.md`

## Contexto

O login Google (ADR-0042) não traz papéis nem grupos: quem não tem conta no BPM é recusado. Sem importação, o administrador
cadastra pessoa por pessoa. O Google Workspace oferece o Admin SDK Directory API, mas **sem delta** (nem filtro por data de
alteração): o único incremental são canais de *push*, que exigem um endereço HTTPS público e que o BPM, na rede interna,
não tem.

## Decisão

1. **Conta de serviço com delegação em todo o domínio**, impersonando um administrador, com **três escopos somente leitura**:
   `admin.directory.user.readonly`, `admin.directory.group.readonly` e `admin.directory.group.member.readonly`. Nenhuma
   permissão de escrita existe no cliente (só `GET`, host fixo `admin.googleapis.com`/`oauth2.googleapis.com`).
2. **A chave JSON é somente escrita.** A tela envia o arquivo uma vez; só a chave privada vai para o cofre (`SecretStore`) e
   o valor guarda apenas e-mail, ID numérico, projeto e ID da chave. Nada volta pela API; a auditoria não leva a chave.
3. **Toda rodada é uma enumeração completa**, e por isso é desenhada para não causar dano:
   - lê **tudo** (grupos, membros e usuários) antes de gravar; falha de leitura = nada é gravado;
   - grava numa **única transação** (tudo ou nada); a prévia é a mesma lógica, desfeita ao final;
   - a **trava de remoção** (`BPM_DIRECTORY_MAX_REMOVAL_RATIO`, 30 %) vale em **toda** rodada, e um diretório vazio devolvido
     pelo Google **bloqueia** a rodada em vez de desativar todo mundo;
   - `directory_sync_run.cursor_advanced` passa a significar "última rodada completa sem erro" (não há cursor).
4. **Chave estável = ID do usuário no Google** (`users.idp_subject`, o mesmo `sub` do ID token), nunca o e-mail. Uma conta
   cadastrada à mão (origem Google, sem ID) é **ativada** pelo e-mail na primeira importação; um e-mail de **outra origem**
   (local, Entra) nunca é fundido: vira erro por registro.
5. **Escopo escolhido pelo administrador:** só membros de grupos informados (padrão) ou todo o domínio, este com confirmação
   explícita. Membros herdados de grupos aninhados entram (`includeDerivedMembership`).
6. **Grupo importado não concede nada sem mapeamento explícito** (negar por padrão); papel privilegiado exige marca e
   justificativa; os papéis e raias vêm só do servidor. Reaproveita `directory_group`, `directory_membership` e
   `directory_role_mapping` (os IDs do Entra são GUID e os do Google não; cada tela lista os seus). A origem externa fica em
   `directory_group.entra_tenant_id` como `google:<cliente>` (a coluna guarda "a origem externa", seja qual for; renomear
   é a migração D2 do roadmap).
7. **Nada é apagado:** exclusão ou suspensão no Google desativa o login (`directory_deleted` / `directory_disabled`) e
   preserva autoria e histórico; voltar ao Google reativa. Gestor (`relations`), departamento e matrícula
   (`externalIds` tipo `organization`) são importados.
8. **Só com o Google como provedor.** As rotas `/admin/google/*` respondem 404 e o agendador não roda enquanto o provedor
   é outro; a **configuração** (`google.directory`) fica sempre aberta para preparar e testar antes da troca.
9. **Diretório fictício** (`transport: mock`, domínio `mock.example`) para desenvolvimento e demonstração, proibido em
   produção.

## Consequências

- A importação e o login Google se completam: quem foi importado entra pelo botão do Google com o acesso dos mapeamentos.
- Domínios grandes pagam uma leitura completa por rodada; por isso a periodicidade é escolha do administrador
  (manual, 1 h, 4 h, 12 h, diária) e há alerta de importação parada (`staleAfterHours`).
- A importação de **fotos** do Google não existe (foto fica fora desta entrega).

## Fora desta entrega

Foto de perfil, alertas de expiração da chave da conta de serviço, e a renomeação das colunas `entra_*` para nomes neutros.
