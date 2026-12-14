# RLS em produção: papel de runtime separado do dono (ADR-0045, MT-10)

Hoje a aplicação conecta como `bpm_app`, que é **dono** das tabelas; o dono ignora a política `tenant_isolation` até haver `FORCE ROW LEVEL SECURITY`. O desenho final tem dois papéis:

| Papel | Quem usa | O que pode |
| --- | --- | --- |
| `bpm_app` (dono) | só migrações (`sh migrate.sh`) | alterar esquema |
| `bpm_rt` (runtime) | API, queue-worker, scheduler, reverb | `SELECT/INSERT/UPDATE/DELETE`; sem DDL, sem `BYPASSRLS` |

## Passo a passo (homologação primeiro)
1. Criar o papel: `rls/create-runtime-role.sql` (superusuário, uma vez; a senha vai por variável do psql, nunca no arquivo).
2. No `.env` da stack: `BPM_DB_RUNTIME_USERNAME=bpm_rt` e `BPM_DB_RUNTIME_PASSWORD=<a mesma senha>`. `docker compose up -d api queue-worker scheduler reverb`.
3. Conferir: `docker compose exec api php artisan bpm:tenancy rls-status` → papel `bpm_rt`, sem superusuário/BYPASSRLS, 75+ tabelas com política. Com `bpm_rt` o `FORCE` **não é necessário** (não é dono): `rls-enforce` só importa se a aplicação voltar a usar o dono.
4. Migrações: sempre `sh migrate.sh` (usa `bpm_app`), nunca pelo runtime.
5. Rollback: remover `BPM_DB_RUNTIME_*` do `.env` e recriar os serviços; a política volta a ser ignorada (dono), nada se perde.

## Atenção
- Migração de dados de tenant (futura) precisa de contexto de tenant ou de `app.rls_bypass`.
- O `backup_admin` (pg_dump) tem credencial própria e não passa por este papel.
