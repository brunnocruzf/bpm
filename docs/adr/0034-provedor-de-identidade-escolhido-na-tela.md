# ADR-0034 — Provedor de identidade escolhido em Configurações → Autenticação

- **Status:** aceito. **Atualiza a ADR-0033**: o provedor deixa de ser decisão só do `.env` e passa a ser escolha da
  organização, feita na tela. O `.env` vira o padrão enquanto nada foi escolhido.
- **Relaciona:** ADR-0004, ADR-0013 (login Entra: validar antes de ativar), ADR-0015, ADR-0019, ADR-0033, ADR-0032
  (multiempresa: as configurações são por organização)
- **Guia operacional:** `docs/acesso/google-workspace.md`

## Contexto

A ADR-0033 fixou um provedor corporativo por instância, escolhido por `BPM_IDENTITY_PROVIDER` no `.env`. Com a
multiempresa, cada organização precisa escolher o próprio provedor sem editar arquivo de servidor nem reiniciar a
plataforma, e as telas "Entra ID — login" e "Entra ID — usuários e grupos" já nasciam com o nome de um provedor.

## Decisão

1. **A escolha vira configuração versionada e auditada** (`identity.provider`: `entra` | `google` | `none`), gravada
   por organização como as demais (cache por tenant, revisão e auditoria). Sem escolha gravada vale
   `BPM_IDENTITY_PROVIDER` (padrão `entra`): nada muda ao subir esta versão. A escolha da tela vence o ambiente.
2. **Um só provedor por vez continua valendo.** O estado "dois ligados" não é representável; Entra ou Google, e `none`
   deixa só conta local e SuperAdmin.
3. **Só se escolhe o que está pronto.** `PUT /admin/settings/identity/provider` recusa (409 `provider_not_ready`) um
   provedor que não está validado e ativado (ou configurado no ambiente). O Google segue o rito do Entra (ADR-0013):
   descoberta OIDC real + teste de login real com o botão do Google, nesta versão da configuração, e só então ativar
   (`google.auth`: client ID, domínios do Workspace, criar conta no primeiro acesso).
4. **Ninguém se tranca para fora sem saber.** Quem troca de provedor estando logado pelo provedor que sai:
   - para o Google: o e-mail dele precisa estar nos domínios permitidos; o BPM cadastra a conta Google dele com os
     mesmos papéis e grupos (vínculo ao `sub` no primeiro login); senão a troca é recusada (`actor_would_lose_access`);
   - para Entra/nenhum: exige confirmação explícita (`lockout_confirmation_required`).
   Conta local e SuperAdmin seguem como saída de emergência.
5. **O provedor em uso não pode ter a configuração editada ou desativada** (`provider_in_use`): editar derruba a
   ativação e deixaria o login em uso sem configuração. Escolhe-se outro provedor, edita-se, valida-se e volta.
6. **As telas dos dois provedores ficam sempre abertas** (`settings.manage`): é nelas que se prepara um provedor antes
   de escolhê-lo. Isto **substitui** o item 2 da ADR-0033 (404 nas Configurações do Entra). Continua fechado no servidor,
   com 404, só o que é operação do provedor inativo: importação do Entra (`/admin/entra/*`, importação de grupo) e o
   agendador da importação.
7. **A interface não nasce com o nome de um provedor.** "Autenticação — login da aplicação" e "Autenticação — usuários e
   grupos" mostram um seletor (Entra ID, Google Workspace, nenhum); o formulário do provedor aparece depois da escolha.
   Os endereços `/settings/entra-login` e `/settings/entra-directory` redirecionam para `auth-login` e `auth-directory`.

## Consequências

- `AuthMethods::identityProvider()` lê a escolha gravada (cache de 30 s por tenant, invalidado ao salvar) e cai no
  ambiente se o banco estiver indisponível. A checagem de boot (Google sem domínios) olha só o ambiente.
- `google.auth` ativado vale no lugar de `BPM_GOOGLE_*`; sem ativação valem as variáveis do ambiente.
- A importação de usuários e grupos do Google é a ADR-0035: na tela de "usuários e grupos" cada provedor mostra a
  própria importação (Entra pelo Graph, Google pelo Admin SDK).

## Alternativas descartadas

- **Manter só o `.env`:** não serve a uma plataforma multiempresa; cada troca exigiria acesso ao servidor.
- **Liberar a escolha de qualquer provedor, ativado ou não:** um clique deixaria a organização sem login corporativo.
- **Esconder as telas do provedor inativo:** impede preparar o provedor novo antes da troca e voltar ao anterior.
