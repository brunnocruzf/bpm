# ADR-0022 — Ambiente de demonstração isolado e endereços próprios de acesso

- **Status:** aceito
- **Relaciona:** ADR-0015 (métodos de login), ADR-0017 (contas locais), ADR-0019 (uma instância por organização),
  ADR-0021 (backup e recuperação)
- **Guias:** `docs/acesso/README.md`, `docs/acesso/ambiente-demonstracao.md`, `docs/acesso/superadmin.md`

## Contexto

A tela `/login` oferecia quatro entradas: Microsoft, **Acessar como visitante**, **Acesso SuperAdmin** e usuário local.
O visitante (perfis fictícios, sem senha) era habilitado na **mesma instância** que guarda os dados reais
(`BPM_AUTH_DRIVER=dev`, padrão dos modelos de `.env`). Em homologação isso permitia que qualquer pessoa com acesso ao
endereço entrasse como *Ana Administradora* (`Bpm.Admin`) e visse ou alterasse solicitações, usuários e configurações
reais. O pedido foi:

1. deixar na tela de login somente **Entrar com Microsoft** e **Entrar com usuário local**;
2. criar um ambiente de demonstração que não compartilhe dados com a base acessada, num endereço próprio como `/demo`;
3. dar ao SuperAdmin um endereço próprio e documentar o processo por completo.

## Decisão

1. **Tela de login.** `/login` mostra apenas o login Microsoft (Entra ID) e o link para a conta local. O visitante e o
   SuperAdmin nunca têm link nessa tela, mesmo quando habilitados. A mensagem de "login Microsoft indisponível" deixa de
   sugerir o SuperAdmin.
2. **Endereços próprios.** Visitante em `/demo` e SuperAdmin em `/superadmin`. Os endereços antigos `/login/visitante` e
   `/login/superadmin` redirecionam para eles. Quem está sem sessão volta à tela do próprio método (SuperAdmin a
   `/superadmin`, visitante a `/demo`, demais a `/login`), inclusive ao sair e quando a sessão expira (401).
3. **A demonstração é outra instância** (mesmo modelo da ADR-0019): projeto Compose `bpm-demo`, `.env.demo` a partir de
   `deploy/docker/.env.demo.example`, com banco, engine, anexos, cofre, `APP_KEY` e volumes próprios. Usa a chave de
   organização reservada **`demo`**, que recebe do seed o mesmo conteúdo fictício da TMSA (perfis, raias, PO 159, fluxos
   de demonstração e FOR-784) e separa auditoria (`organization_key`) e caminhos de backup (`<org>/…`) das organizações
   reais. Na instância `demo` (`demoInstance` em `/public/auth-config`), quem está sem sessão entra por `/demo`.
   Configuração da demonstração: visitante ligado, SuperAdmin e Entra desligados, Mailpit, AX em MOCK, sem hosts liberados
   para integrações e **sem agente de backup** (`BPM_BACKUP_AGENT_REPLICAS=0` remove `backup-agent` e `docker-gate`, já que
   qualquer visitante é administrador). `./orgs.sh reset demo` recria a demonstração do zero e recusa qualquer outra
   instância.
4. **A base oficial aponta para a demonstração.** `BPM_DEMO_URL` (somente http/https) faz o `/demo` da base oficial abrir a
   instância de demonstração. Definir `BPM_DEMO_URL` **desliga o visitante na própria instância**, mesmo com o driver
   legado `dev` esquecido no `.env` (um valor inválido também desliga: falha fechada). Produção continua recusando iniciar
   com o visitante habilitado (ADR-0015).
5. **Outra origem, não um caminho do mesmo endereço.** O `/demo` da base oficial *redireciona* para a demonstração, que
   roda em outra porta ou outro nome de host. Servir a demonstração dentro de `/demo` do mesmo endereço colocaria as duas
   instâncias na mesma origem do navegador: cookies (sessão local em `/api/v1`, cookie CSRF em `/`) e `sessionStorage`
   (tokens do SuperAdmin e do MSAL) seriam compartilhados, e uma página da demonstração — onde qualquer visitante é
   administrador e cria formulários — poderia fazer chamadas autenticadas à base oficial. Exigiria ainda base path no SPA,
   prefixo nas URLs assinadas e nos cookies e roteamento entre stacks no proxy de borda.
6. **SuperAdmin** mantém os controles da ADR-0015 (desabilitado por padrão, lista de IPs obrigatória em produção, senha
   só pelo comando `bpm:superadmin`, sessões opacas curtas, auditoria). O procedimento operacional completo passa a ser
   versionado em `docs/acesso/superadmin.md` (antes ficava só no material local não versionado).

## Consequências

- Esconder o endereço não é controle de segurança (as rotas estão no JavaScript do SPA): a proteção do SuperAdmin continua
  sendo método desligado por padrão, lista de IPs verificada a cada requisição, limite de tentativas, bloqueio e auditoria.
- A demonstração precisa de porta ou nome de host próprios (em produção, DNS e certificado) e de cerca de 4 GB de RAM.
  Recomenda-se uma VM separada da base oficial e bloqueio de saída para a internet, porque fora de produção as
  integrações REST ainda aceitam destinos HTTPS públicos e anexos ocupam o disco do servidor.
- As bases oficiais precisam ser reconfiguradas (`BPM_AUTH_DRIVER=entra`, `BPM_DEMO_URL`); o código sozinho não desliga o
  visitante de uma instância configurada com `dev` e sem `BPM_DEMO_URL`. Perfis fictícios já criados pelo seed numa base
  oficial continuam cadastrados, mas deixam de entrar.
- Conteúdo semeado por organização (seed e migrações que listam `tmsa`/`ims`) deve incluir `demo` para a demonstração
  acompanhar a TMSA.
- A mesma imagem do SPA (`WEB_BUILD_MODE=docker-dev`) serve à base oficial e à demonstração: o visitante só funciona onde
  a API o habilita.
