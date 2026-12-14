# ADR-0032 — Multiempresa: fundação e guardas (Fase 1 do roadmap)

- **Status:** proposto (2026-12-12). **Não substitui** a ADR-0019 enquanto as decisões D1 a D12 do roadmap não forem fechadas por escrito.
- **Relaciona:** ADR-0019 (uma instância por organização), ADR-0022 (endereços próprios), ADR-0021 (backup), `docs/multi-tenancy/ROADMAP_MULTI_TENANT.md`

## Contexto
O estudo de viabilidade conclui que o multiempresa lógico é viável com condições, que o endereçamento pedido (um endereço por cliente) já é atendido hoje pela ADR-0019 com isolamento físico, e que só se justifica por um dos gatilhos da própria ADR-0019 (mesma tela, relatório consolidado ou mais de ~5 organizações). Este ADR registra apenas o que foi implementado agora: a base inerte e as guardas, sem alterar nenhum dado nem comportamento existente.

## Decisão
1. **Chave de ativação só no backend** (`config/bpm.php`, `bpm.tenancy`): `BPM_MULTI_TENANT_ENABLED` (padrão `false`), `BPM_TENANCY_STRATEGY`, `BPM_TENANT_RESOLUTION_MODE` (só `host`), `BPM_TENANT_BASE_DOMAIN`, `BPM_TENANT_LEGACY_KEY`. Parse estrito: só `true/false/1/0`; qualquer outro valor recusa o boot.
2. **Guardas de boot** (`App\Tenancy\BootGuard`, `TenancyBoot`): G2, G3, G4, G5, G6 e G7 do roadmap. Falha fechada: **ligar a chave é recusado** enquanto a fundação de dados (G4, `tenant_id` obrigatório nas tabelas de negócio) e o RLS (G6) não existirem. Hoje, portanto, só o modo legado sobe.
3. **Cadastro** `tenant` e `tenant_domain` (migração aditiva). `tenant.id` (UUID v7) é a única chave de isolamento; `slug` é só leitura humana. Hostname e slug únicos sem diferenciar maiúsculas; um domínio primário por tenant (índice parcial); domínio liberado não é apagado.
4. **Resolução por Host** (`ResolveTenant`, `TenantResolver`, `HostNormalizer`, `TenantContext`): normaliza, compara por **igualdade** com `tenant_domain` ativo de tenant ativo e responde o mesmo 404 genérico para host inexistente, domínio pendente/suspenso e tenant suspenso. Nunca lê tenant de header, cookie, query ou payload. `/up` é agnóstico de tenant. Com a chave desligada o middleware não faz nada.
5. **Endurecimento de proxy, opcional e compatível:** `BPM_TRUSTED_PROXIES` (padrão `*`, comportamento de hoje) e `BPM_TRUSTED_HOSTS` (padrão vazio, sem restrição). Em produção, informar a faixa do ingress. Ligar a multiempresa com `*` é recusado (G7).
6. **Operação:** `php artisan bpm:tenancy status` e `bpm:tenancy bootstrap [--host=]` (cria, de forma idempotente, o tenant da organização desta instância, com auditoria `tenant.created` e `tenant.domain_added`). Nenhum deles liga a multiempresa.

## Fora do escopo (Fases 2 a 7, ainda não feitas)
`tenant_id` e FKs compostas nas 83 tabelas, escopos nos models, RLS, `tenantId` no Flowable, jobs, cache, anexos, Entra por tenant, console de administração, backup por tenant, pentest e piloto. Nada disso é necessário para o modo legado e nada disso está habilitado.

## Consequências
- Instâncias existentes não mudam de comportamento (chave desligada, `*` e allowlist vazia por padrão). A migração só cria duas tabelas novas.
- A leitura de `Host` por trás do ingress continua dependendo de `X-Forwarded-Host`/`Host` enviados pelo proxy; o nginx de borda sobrescreve `X-Forwarded-Host` com o `Host` recebido e **não** repassa o valor do cliente. O risco real é o `Host` chegar ao nginx sem validação, o que a allowlist `BPM_TRUSTED_HOSTS` e o `server_name` do ingress fecham.
- Antes de ligar em qualquer ambiente é preciso concluir a Fase 2 e trocar `DATA_FOUNDATION_READY` por uma verificação real no banco.
