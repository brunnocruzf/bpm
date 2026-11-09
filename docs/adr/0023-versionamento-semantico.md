# ADR-0023 — Versionamento semântico das releases

- **Status:** aceito
- **Relaciona:** ADR-0019 (uma instância por organização), ADR-0021 (backup e recuperação), ADR-0022 (versão base)
- **Referência:** [Versionamento Semântico 2.0.0](https://semver.org/lang/pt-BR/)

## Contexto

Até 2026-11-09, nada identificava o que estava publicado em homologação além do hash do commit. O repositório não tinha
tags, o SPA declarava `0.1.0` no `package.json` e a OpenAPI `0.2.0`, sem relação com as publicações. O pedido foi
aplicar o Versionamento Semântico 2.0.0 a cada release. As releases são as publicações que o agente de publicação faz
por SSH no servidor de homologação.

## Decisão

1. **Padrão.** Versionamento Semântico 2.0.0: `MAIOR.MENOR.CORREÇÃO`, sem zeros à esquerda, com os rótulos de
   pré-lançamento (`-rc.1`) e de metadados de build (`+ims.24f9e74`) da especificação. Versão lançada não muda:
   qualquer correção sai como versão nova.
2. **API pública (regra 1).** É o contrato HTTP descrito em `apps/api/openapi.yaml` e servido em
   `/api/v1/openapi.yaml`. É mudança incompatível:
   - remover ou renomear rota, campo ou parâmetro;
   - tornar obrigatório o que era opcional;
   - mudar o tipo, o significado, o código de status ou o erro de algo que já existe.

   Telas e fluxos entram como funcionalidade (menor) ou correção.
3. **Fase atual: 0.y.z.** Ainda não há produção (a branch `prod` só tem o README inicial), então a maior fica em zero
   (regra 4). Nessa fase:
   - funcionalidade nova sobe a menor (`0.2.0 → 0.3.0`);
   - uma release só de correções sobe a correção (`0.3.0 → 0.3.1`);
   - mudança incompatível também sobe só a menor, e as notas a anunciam.

   A **1.0.0** sai na primeira publicação em produção, por decisão explícita.
4. **Depois da 1.0.0.** Mudança incompatível sobe a maior, funcionalidade a menor e o resto a correção.
5. **De onde sai o nível.** Das mensagens dos commits desde a última versão, no padrão que o projeto já usa:
   - `feat:` é funcionalidade;
   - `tipo!:` (`feat!:`, `fix(api)!:`) ou o rodapé `BREAKING CHANGE:` marca mudança incompatível;
   - os demais (`fix`, `perf`, `refactor`, `build`, `chore`, `revert` e mensagens fora do padrão) contam como correção;
   - o prefixo `Merged PR N:` do Azure DevOps é ignorado.

   Uma publicação que não muda nada que roda (só documentação ou testes) não gera versão.
6. **Onde a versão fica.** Numa tag anotada `vX.Y.Z` num commit da `hmg`, criada pelo agente de publicação depois que a
   publicação da TMSA termina e passa na conferência.
   - A tag leva as notas da versão (mudanças incompatíveis, novidades, correções e outras mudanças), geradas das
     mensagens.
   - Tag lançada não é movida nem apagada.
   - Versão base: `v0.2.0` em `bdb23e7` (ADR-0022), o estado publicado em homologação em 2026-11-09.
7. **Outras organizações (ADR-0019).** A IMS não corta versão: publica a versão que chegou pelo PR hmg → hmg_ims. Se o
   código da instância difere do da tag (mudança de hmg ainda sem versão, ou commit só da branch dela), a versão ganha
   metadados de build, como `0.3.0+ims.<commit>`. A precedência é a mesma da 0.3.0 (regra 10).
8. **Na aplicação.** O build grava a versão nas imagens: `BPM_APP_VERSION` no compose vira o `ARG APP_VERSION`, que
   vale `dev` por padrão. Com isso:
   - `GET /api/v1/health` responde `version`;
   - o `openapi.yaml` servido traz a versão em `info.version`;
   - o menu lateral do SPA mostra "Versão X.Y.Z";
   - as imagens levam o rótulo `org.opencontainers.image.version`.

   Fora de um build de release vale `dev`, que o SPA não mostra.
9. **Pré-lançamento.** `-rc.N` só quando o usuário pedir uma publicação de teste antes da versão final; as publicações
   normais não usam.

## Consequências

- Cada publicação com mudança de código vira uma versão rastreável no Azure DevOps, com as notas na tag.
- Para o menu mostrar o número, o SPA é recompilado em toda versão nova, mesmo quando só a API mudou. A API só é
  recompilada quando o código dela muda: numa release só de front, `/api/v1/health` continua com a versão em que a API
  foi compilada pela última vez.
- Desfazer uma publicação volta também o número exibido, porque a versão está gravada nas imagens.
- Uma mudança incompatível marcada só como `feat:` sai com o número errado e só se corrige com uma versão nova (FAQ do
  SemVer). Quando o `openapi.yaml` perde uma rota sem commit marcado como incompatível, o agente avisa e pergunta antes
  de publicar.
- O `version` do `apps/web/package.json` e o `info.version` do arquivo da OpenAPI deixam de ser a fonte da versão: a
  fonte é a tag.

## Validação (2026-11-09)

- `HealthTest`: a versão aparece em `/health` e no `openapi.yaml` servido, e vale `dev` fora de um build de release.
  `release.spec.ts`: o que o menu mostra.
- Imagens construídas com `APP_VERSION=0.0.0-teste.1`: a da API leva o rótulo e a variável, a do SPA leva o rótulo e o
  número no bundle.
- Conferida em intervalos reais do repositório a lógica do agente: o nível pelas mensagens, a próxima versão, o formato
  SemVer e as notas.
