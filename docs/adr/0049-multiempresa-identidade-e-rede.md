# ADR-0049 — Multiempresa: identidade por tenant, host, sessão e integrações

- **Status:** proposto (2026-12-14). Parte da ADR-0047.

## Identidade (MT-04, D2 e D4)
1. **Um usuário pertence a um tenant** (D2). O vínculo é `users.tenant_id`, que já é parte das chaves únicas `(tenant_id, entra_oid, entra_tid)` e `(tenant_id, username)`; uma tabela `tenant_membership` separada só faria sentido com vários tenants por usuário. Operadores da TMSA entram por break-glass (MT-12), não por membership.
2. **Provedores por tenant** (D4): tabela `tenant_identity_provider` (RLS, uma por tenant e tenant do Entra; N:N permitido). A validação do token já confere `tid`, `iss` e `aud` contra a configuração `entra.auth` **do tenant do host**; agora há uma **segunda trava**: com a multiempresa ligada, o `tid` precisa estar cadastrado e ativo para esse tenant (`TenantIdentityProvider::assertAllowed`). O tenant legado segue só pela configuração do ambiente. Tenant sem provedor cadastrado não autentica ninguém.
3. **Tenant informado pelo cliente é sinal, não dado:** `RejectForeignTenantInput` recusa (403 genérico) e audita (`security.tenant_mismatch`, negado) qualquer `tenant_id`, `tenantId`, `X-Tenant-Id` ou `X-Tenant` que divirja do contexto resolvido pelo Host.
4. O console cadastra e remove provedores de um tenant (`/platform/tenants/{id}/identity-providers`), com auditoria.

## Host, sessão e rede (MT-05)
- `BPM_TRUSTED_PROXIES`, `BPM_TRUSTED_HOSTS` e o `server_name` do nginx de borda são configuração de implantação (`deploy/docker/README`), recusados no boot com a chave ligada se inseguros (G7). A allowlist de Host é aplicada por `trustHosts` em cada requisição; Host fora dela responde 400 antes de qualquer lógica.
- URLs assinadas de download incluem o tenant (`TenantSignedUrl`): a assinatura de A não vale no host de B.
- Cookie de sessão no host do tenant, sem `SESSION_DOMAIN` de domínio pai (continua a regra da ADR-0022).
- O `redirect_uri` do OIDC e os links de e-mail usam o domínio **primário** do tenant (`TenantUrls`), nunca um destino enviado pelo cliente.

## Integrações (MT-06, D10)
- A conexão do catálogo é do tenant (escopo e FK composta): a `integration_connection` de A não é alcançável por B (404 genérico).
- A allowlist de hosts passa a ser **por tenant** (`integrations.allowed_hosts`, configuração do cliente), sempre dentro do teto global `BPM_INTEGRATION_ALLOWED_HOSTS` (que continua sendo o limite superior).
- O `DataAreaId` do AX é configuração do tenant (`integrations.ax.data_area_id`) e é aplicado no servidor, nunca vindo do cliente.

## Relatórios, observabilidade e cotas (MT-07, MT-08)
- Arquivos temporários de relatório ficam em diretório por tenant, com nome aleatório, removidos ao fim (inclusive em falha).
- Log, métrica e job levam o tenant **pseudonimizado** (hash estável com o `APP_KEY`), junto do `X-Correlation-Id`.
- `throttle:api` passa a contar por tenant e usuário; cotas por tenant (`bpm.quotas`) para upload, relatórios e jobs.
