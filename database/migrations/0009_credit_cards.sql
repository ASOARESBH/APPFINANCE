-- ============================================================
-- SOMASE — cartão de crédito e aprendizado da importação
-- Migration 0009
--
-- 1) Cartão de crédito como modalidade de conta:
--    o cartão passa a ser um account_type próprio e ganha os campos que
--    importam no dia a dia:
--      credit_limit      -> limite total do cartão
--      credit_available  -> limite disponível (informado ou igual ao limite)
--      card_last4        -> final do número do cartão (4 dígitos)
--      card_brand        -> bandeira (Visa, Mastercard, Elo...)
--      invoice_due_day   -> dia de vencimento da fatura (1 a 31)
--    Um usuário pode ter vários cartões, cada um como modalidade (parent_id)
--    ou como conta independente.
--
-- 2) import_rules: memória da importação em lote.
--    Cada linha importada com categoria/centro de custo vira uma regra
--    (descrição normalizada -> categoria + centro). Na próxima importação a
--    prévia já sugere o que foi usado antes, inclusive para extratos de
--    cartão cuja descrição muda de formato ("Uber - NuPay").
--
-- 100% idempotente: colunas, tabela e índices protegidos por
-- information_schema + PREPARE/EXECUTE. Pode ser importada duas vezes.
--
-- Equivalente PostgreSQL: database/postgresql/0009_credit_cards.pg.sql
-- ============================================================

-- ------------------------------------------------------------
-- 1. account_type passa a aceitar 'credit_card'
-- ------------------------------------------------------------
SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'accounts'
               AND COLUMN_NAME = 'account_type' AND COLUMN_TYPE LIKE '%credit_card%');
SET @sql := IF(@has = 0,
    "ALTER TABLE `accounts` MODIFY COLUMN `account_type`
        ENUM('checking','savings','investment','cash','other','credit_card')
        NOT NULL DEFAULT 'checking'",
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------
-- 2. Campos do cartão
-- ------------------------------------------------------------
SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'accounts' AND COLUMN_NAME = 'credit_limit');
SET @sql := IF(@has = 0,
    'ALTER TABLE `accounts` ADD COLUMN `credit_limit` DECIMAL(15,2) NULL AFTER `account_number`',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'accounts' AND COLUMN_NAME = 'credit_available');
SET @sql := IF(@has = 0,
    'ALTER TABLE `accounts` ADD COLUMN `credit_available` DECIMAL(15,2) NULL AFTER `credit_limit`',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'accounts' AND COLUMN_NAME = 'card_last4');
SET @sql := IF(@has = 0,
    'ALTER TABLE `accounts` ADD COLUMN `card_last4` CHAR(4) NULL AFTER `credit_available`',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'accounts' AND COLUMN_NAME = 'card_brand');
SET @sql := IF(@has = 0,
    'ALTER TABLE `accounts` ADD COLUMN `card_brand` VARCHAR(30) NULL AFTER `card_last4`',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'accounts' AND COLUMN_NAME = 'invoice_due_day');
SET @sql := IF(@has = 0,
    'ALTER TABLE `accounts` ADD COLUMN `invoice_due_day` TINYINT UNSIGNED NULL AFTER `card_brand`',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------
-- 3. Memória da importação: descrição -> categoria + centro de custo
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `import_rules` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`        INT UNSIGNED NOT NULL,
    `account_id`     INT UNSIGNED NULL,
    `type`           ENUM('expense','income') NOT NULL DEFAULT 'expense',
    `pattern`        VARCHAR(160) NOT NULL,
    `category_id`    INT UNSIGNED NULL,
    `cost_center_id` INT UNSIGNED NULL,
    `hits`           INT UNSIGNED NOT NULL DEFAULT 1,
    `last_used_at`   DATETIME NULL,
    `created_at`     TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_import_rules_pattern` (`user_id`, `type`, `pattern`),
    KEY `idx_import_rules_user` (`user_id`),
    CONSTRAINT `fk_import_rules_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_import_rules_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_import_rules_cost_center` FOREIGN KEY (`cost_center_id`) REFERENCES `cost_centers` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================
-- Fim da migration 0009. Nenhum dado existente é alterado: as contas
-- atuais mantêm o tipo e os novos campos ficam NULL até serem informados.
-- ============================================================
