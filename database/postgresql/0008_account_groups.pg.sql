-- ============================================================
-- SOMASE — versao PostgreSQL de 0008_account_groups.sql
-- GERADO AUTOMATICAMENTE por tools/build_postgres_sql.py
-- Nao edite este arquivo a mao: altere database/migrations e rode
--   python3 tools/build_postgres_sql.py
-- origem: database/migrations/0008_account_groups.sql
-- sha256: edeb7e195f3a975c
-- ============================================================
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SET client_min_messages = warning;

-- funcao usada pelos gatilhos de updated_at (equivale ao ON UPDATE do MySQL)
CREATE OR REPLACE FUNCTION somase_set_updated_at() RETURNS trigger AS $$
BEGIN
    NEW.updated_at := CURRENT_TIMESTAMP;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

ALTER TABLE "accounts" ADD COLUMN IF NOT EXISTS "parent_id" integer NULL;

CREATE INDEX IF NOT EXISTS "idx_accounts_parent" ON "accounts" ("parent_id");

ALTER TABLE "accounts" DROP CONSTRAINT IF EXISTS "fk_accounts_parent";

ALTER TABLE "accounts" ADD CONSTRAINT "fk_accounts_parent" FOREIGN KEY ("parent_id") REFERENCES "accounts" ("id") ON DELETE SET NULL;
