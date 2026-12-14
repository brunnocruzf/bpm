# ADR-0042 — Multiempresa: Row-Level Security do PostgreSQL

- **Status:** proposto (2026-12-13). Continua sem substituir a ADR-0019.
- **Relaciona:** ADR-0035 (escopos), ADR-0040/0041 (FKs compostas e `tenant_id` sem DEFAULT), `docs/multi-tenancy/ROADMAP_MULTI_TENANT.md` (seção 6)

## Decisão
1. **Política por tabela:** as 75 tabelas de tenant ganham `ENABLE ROW LEVEL SECURITY` e a política `tenant_isolation` (`USING` e `WITH CHECK`): só enxerga e grava linhas com `tenant_id = current_setting('app.tenant_id')`, ou tudo quando `app.rls_bypass = 'on'`. Sem `app.tenant_id` a consulta não devolve nada (falha fechada). Segunda camada: o escopo do Eloquent e o `TenantDB` continuam; o RLS pega o SQL que esquecer o filtro.
2. **A migração é inerte:** não liga `FORCE`. O dono da tabela (hoje o papel `bpm_app`, que não é superusuário nem tem `BYPASSRLS`) ignora a política até o `FORCE` ser ligado de propósito: `php artisan bpm:tenancy rls-enforce --apply`, junto da multiempresa em `shared+rls`. `rls-release --apply` desfaz; `rls-status` mostra o papel, as políticas e a guarda G6.
3. **Contexto da sessão:** `TenantContext` (`bind`, `swap`, `clear`) executa `set_config('app.tenant_id', …, false)` na conexão, só com a chave ligada em `shared+rls` no PostgreSQL. Ao fim da requisição ou do job o valor é zerado. **Desvio do roadmap:** não usa `SET LOCAL` por transação, porque uma transação por requisição seguraria bloqueios durante as chamadas ao Flowable e ao Graph. Mitigação verificada em teste: um `SET` dentro de transação que dá `ROLLBACK` é desfeito pelo PostgreSQL e, sem contexto, as consultas ficam vazias (erra para o lado seguro); trocar de tenant na mesma conexão não deixa nada do anterior; o PHP-FPM não reaproveita conexões entre requisições, e o worker zera o contexto a cada job.
4. **Operações entre tenants** são explícitas: `TenantRls::withoutRls('<motivo obrigatório>', fn)` liga `app.rls_bypass` só durante o callback. Usos revisados: estimativa de espaço do backup (instância inteira) e a reconciliação do cadastro. A **retenção de auditoria passou a rodar por tenant** (já é configuração por tenant) e deixou de ser da instância.
5. **Guarda G6 real:** com `shared+rls`, o boot é recusado se alguma tabela de tenant não tem a política, se o papel é superusuário ou `BYPASSRLS`, ou se é dono de tabela sem `FORCE`.

## Verificação
No PostgreSQL 17, com um papel comum igual ao do servidor (dono das tabelas, sem `BYPASSRLS`): antes do `FORCE` a política é ignorada (G6 NÃO); depois, um `DB::table` cru sem filtro devolve só o tenant do contexto, sem contexto devolve 0, e gravar em outro tenant é recusado pelo banco (`row-level security`). 9 testes em PostgreSQL (`TenantRlsTest`) cobrem política em todas as tabelas, falha fechada, leitura, escrita, `UPDATE`/`DELETE` entre tenants, contexto acompanhando o `TenantContext`, transação abortada e bypass restaurado.

## Limites e próximos passos
- Um papel de runtime **separado do dono** (sem poder alterar as tabelas), com o dono só nas migrações, é o desenho final recomendado e exige mudança de credenciais na infraestrutura; com `FORCE` o dono já é filtrado, o que cobre o essencial.
- Migrações futuras que mexam em dados de tenant precisam do bypass (`app.rls_bypass`) ou de contexto.
- O RLS continua dependendo de a aplicação informar o tenant correto: ele não substitui a autorização.
