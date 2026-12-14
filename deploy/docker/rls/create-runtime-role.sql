-- Papel de RUNTIME da aplicação para o RLS (ADR-0045). Rode como superusuário do PostgreSQL, uma vez por banco da aplicação:
--   docker compose exec -T postgres psql -U postgres -d bpm_app -v ON_ERROR_STOP=1 -v rt_password="'<senha forte>'" -f /dev/stdin < rls/create-runtime-role.sql
-- O dono das tabelas (bpm_app) fica SÓ para migrações; a API, os workers, o agendador e o reverb passam a usar bpm_rt, que:
--   * não é dono de tabela, não é superusuário e NÃO tem BYPASSRLS (então a política tenant_isolation vale para ele sem FORCE);
--   * só lê e grava dados (SELECT/INSERT/UPDATE/DELETE) e usa sequências; não altera esquema.
DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'bpm_rt') THEN
    CREATE ROLE bpm_rt LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE;
  END IF;
END $$;
ALTER ROLE bpm_rt PASSWORD :rt_password;
GRANT CONNECT ON DATABASE bpm_app TO bpm_rt;
GRANT USAGE ON SCHEMA public TO bpm_rt;
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO bpm_rt;
GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO bpm_rt;
-- tabelas e sequências criadas pelas migrações futuras (executadas pelo dono bpm_app) já nascem acessíveis
ALTER DEFAULT PRIVILEGES FOR ROLE bpm_app IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO bpm_rt;
ALTER DEFAULT PRIVILEGES FOR ROLE bpm_app IN SCHEMA public GRANT USAGE, SELECT, UPDATE ON SEQUENCES TO bpm_rt;
-- o audit_event é append-only por gatilho; o papel de runtime nunca precisa de TRUNCATE nem de DDL
REVOKE TRUNCATE ON ALL TABLES IN SCHEMA public FROM bpm_rt;
