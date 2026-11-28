-- ============================================================
-- SOMASE — modalidades dentro da mesma conta
-- Migration 0008
--
-- Uma conta bancária real (Nubank, Itaú, Banco do Brasil...) costuma ter
-- várias modalidades: corrente, poupança, investimento. Em vez de exigir
-- três cadastros soltos, a conta principal passa a agrupar as modalidades:
--
--   NUBANK                (parent_id NULL)  -> conta principal
--     ↳ NUBANK POUPANÇA   (parent_id = id da NUBANK)
--     ↳ NUBANK INVESTIMENTOS
--
-- A coluna é auto-referente e aceita apenas um nível: o pai precisa ter
-- parent_id NULL (validado na aplicação). Excluir a conta principal
-- desvincula as modalidades (ON DELETE SET NULL); a aplicação, por
-- segurança, bloqueia a exclusão enquanto houver modalidades.
--
-- 100% idempotente: coluna, índice e chave estrangeira protegidos por
-- information_schema + PREPARE/EXECUTE. Pode ser importada duas vezes.
--
-- Equivalente PostgreSQL: database/postgresql/0008_account_groups.pg.sql
-- ============================================================

-- 1. Coluna de vínculo
SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'accounts' AND COLUMN_NAME = 'parent_id');
SET @sql := IF(@has = 0,
    'ALTER TABLE `accounts` ADD COLUMN `parent_id` INT UNSIGNED NULL AFTER `user_id`',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. Índice para listar as modalidades de uma conta
SET @has := (SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'accounts' AND INDEX_NAME = 'idx_accounts_parent');
SET @sql := IF(@has = 0,
    'ALTER TABLE `accounts` ADD INDEX `idx_accounts_parent` (`parent_id`)',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. Chave estrangeira auto-referente
SET @has := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'accounts'
               AND CONSTRAINT_NAME = 'fk_accounts_parent' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @sql := IF(@has = 0,
    'ALTER TABLE `accounts` ADD CONSTRAINT `fk_accounts_parent` FOREIGN KEY (`parent_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Fim da migration 0008. Nenhum dado existente é alterado: as contas
-- atuais continuam como contas principais (parent_id NULL).
-- ============================================================
