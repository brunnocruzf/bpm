# ADR-0008 — Revisão de licenças de dependências

- **Status:** aceito

## Achados

- **PrimeVue 5.x** (e `@primeuix/themes` 3.x, `primeicons` 8.x) passaram a usar a **PrimeUI License** comercial: a licença gratuita vale apenas para organizações com menos de US$ 1 mi de receita, menos de 5 desenvolvedores e menos de 10 funcionários; sem chave, a interface exibe aviso "Invalid PrimeUI License". A TMSA não se enquadra.
- **Decisão:** fixar **PrimeVue 4.5.5 (MIT)**, `@primeuix/themes` 2.0.3 (MIT) e `primeicons` 7.0.0 (MIT). Atualizar para a linha 5 somente com compra de licença ou troca por alternativa (ex.: shadcn-vue, citado na especificação).
- **Form.io**: `@formio/js`, `@formio/core`, `@formio/bootstrap` — MIT. O servidor Form.io (OSL 3.0) **não** é utilizado.
- **bpmn-js**: MIT com condição adicional — a marca d'água bpmn.io deve permanecer visível nos diagramas. Mantida.
- **n8n**: não utilizado (Sustainable Use License).
- Backend PHP: Laravel e dependências diretas (`firebase/php-jwt`, `league/flysystem-aws-s3-v3`) MIT/BSD/Apache-2.0.
- Flowable Open Source: Apache-2.0. PostgreSQL: PostgreSQL License. RustFS: Apache-2.0.

## Regra

Toda atualização de dependência passa por verificação de licença (campo `license` + arquivo LICENSE), SBOM e CVEs no CI antes do merge.

## Atualização (customizações fase 2)

- **Carbone**: Community Edition sob "CCL Agreement" (não permissiva; restringe oferta como serviço) e recursos Enterprise sob licença comercial. **Uso liberado em 16/10/2026 pelo responsável do projeto, sem revisão jurídica/de segurança da licença** (risco assumido por ele; trava de aprovação removida) — ver [ADR-0011](0011-relatorios-e-carbone.md). Imagem `carbone/carbone-ee:full-5.15.4` fixada por digest apenas no perfil `carbone`.
- **PDF/CSV/XLSX nativos**: código próprio (sem novas dependências). Avaliados e não adotados: Gotenberg (MIT, imagem pesada), dompdf (LGPL-2.1, exige revisão).
- **E-mail**: Symfony Mailer (MIT, já incluso no Laravel); nenhum transport de provedor transacional instalado.
- **Extensão PHP GD** (licença BSD-like) adicionada à imagem para recodificar logos.
- Nenhuma dependência npm nova no SPA (MSAL já presente).

## Atualização (armazenamento de anexos em Azure Blob — ADR-0018)

- **Nenhuma dependência nova** (PHP ou npm): o transporte Shared Key é código próprio sobre o cliente HTTP do Laravel e o Flysystem 3 já instalado.
- Avaliados e não adotados: `microsoft/azure-storage-blob` (SDK **aposentado em 17/03/2024**; exige Guzzle `~6|^7`, incompatível com o Guzzle 8 do projeto), `league/flysystem-azure-blob-storage` (abandonado) e `azure-oss/storage-blob-flysystem` (MIT, mantido pela comunidade; traz 6 pacotes e o `azure-oss/identity`, cujo `composer.json` não declara `license`, embora o repositório tenha LICENSE MIT — reprovaria a regra desta ADR sem exceção registrada, e usa Guzzle direto, fora do `Http::fake`).
- **Azurite** (emulador do Azure Storage, licença **MIT**), imagem `mcr.microsoft.com/azure-storage/azurite:3.37.0` fixada por digest, **somente perfis dev/test** do Compose, rede interna.

## Atualização (foto do Entra ID — ADR-0013)

- Sem dependência nova: GD (JPEG/WebP) já faz parte da imagem da API; o SPA usa `fetch`/`Blob`/`URL.createObjectURL` nativos.

## Atualização (tela de login — ADR-0015)

- **`@fontsource-variable/inter` 5.3.0** e **`@fontsource-variable/manrope` 5.3.0** — fontes sob **SIL Open Font License 1.1** (arquivo LICENSE conferido nos pacotes), versões fixadas; servidas pela própria aplicação (sem Google Fonts em runtime). A OFL permite empacotar com software, proibindo apenas a venda das fontes isoladamente.
- Foto do painel: Unsplash License (uso gratuito, crédito exibido; não permite compilar/revender as fotos como coleção). Confirmar com marca/jurídico ou substituir por foto institucional (pendência 32).

## Atualização (portal de documentação de integrações)

- **`markdown-it` 15.0.3** (exato) — licença **MIT** (campo `license` e arquivo LICENSE conferidos). Dependências transitivas: `argparse` (Python-2.0/PSF), `entities` (BSD-2-Clause), `linkify-it`, `mdurl`, `punycode.js`, `uc.micro` (MIT). O renderizador roda com `html: false`: HTML bruto do Markdown é escapado, e links `javascript:` são descartados pelo próprio `markdown-it`.
- **`@types/markdown-it`** não é usado: a 15.x já traz tipos próprios, e a 14.x conflita com eles.
- **DOMPurify não adotado**: a licença é **Apache-2.0 OU MPL-2.0**, não MIT como previsto na tarefa. Com `html: false` e conteúdo estático do repositório, não há HTML bruto a sanitizar.
- **Mermaid não instalado**: os blocos dos guias são exibidos como código (limitação registrada).
- Superado em 2026-11-16: o conteúdo deixou de ser uma cópia estática no front. Os guias de `docs/` são importados para a Base de conhecimento (banco da API) por `php artisan docs:import`, a partir da cópia versionada em `apps/api/resources/docs` (gerada por `node apps/api/scripts/sync-docs.mjs`); o SPA lê tudo de `/api/v1/docs`. A cópia `apps/web/src/docs/content`, o catálogo estático e `npm run docs:sync` foram removidos; ficou só o renderizador `apps/web/src/docs/markdown.ts`.

## Atualização (Base de conhecimento: editor — 2026-11-16)

- **`@tiptap/core`, `@tiptap/pm`, `@tiptap/vue-3`, `@tiptap/starter-kit`, `@tiptap/extension-table`, `@tiptap/extension-image`, `@tiptap/extension-placeholder` e `@tiptap/markdown` 3.34.0** (exatos) — licença **MIT** (campo `license` conferido no `package.json` de cada pacote). Editor de texto rico com saída em Markdown, usado só na tela de edição da Base de conhecimento (rota `/docs/:coleção/:página/editar`, só `Bpm.Admin`), em pedaço carregado sob demanda.
- Dependências transitivas novas (53 pacotes no lockfile, todas **MIT**): as demais extensões `@tiptap/extension-*`, `prosemirror-*` (model, state, view, transform, tables, history, commands, keymap, inputrules, schema-list, changeset, dropcursor, gapcursor), `orderedmap`, `linkifyjs`, `marked` 17.0.6 (usado pelo `@tiptap/markdown`) e `@floating-ui/*`.
- Segurança: o texto continua sendo Markdown e o leitor segue com `html: false`; o servidor recusa HTML cru, `javascript:` e imagens de fora (`MarkdownGuard`). O editor só abre no modo visual textos que ele reproduz sem perda (ida e volta testada com todos os guias importados); os demais abrem só em Markdown.

## Atualização (editor de JSON do Form.io — 2026-11-10)

- **`ace-builds` 1.45.2** (exato, publicado em 21/10/2026) — licença **BSD-3-Clause** (campo `license` e arquivo LICENSE conferidos), **sem dependências**; `npm audit --omit=dev` sem vulnerabilidades. É o editor de código que o próprio Form.io 5 usa em "Editar JSON" e no HTML de conteúdo, e que ele baixava de `cdn.form.io` (bloqueado pela CSP); o diálogo "JSON do formulário" usa o mesmo. Agora vai empacotado no SPA, em pedaços carregados só quando um editor de código abre (núcleo, modos JSON e HTML e o tema xcode), sem worker (a CSP não libera `blob:`).
- Avaliados e não adotados: liberar `cdn.form.io` na CSP (script de terceiros na origem do SPA) e trocar o Ace por outro editor (o Form.io chama a API do Ace diretamente).
