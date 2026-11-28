-- ============================================================
-- SOMASE — atualização 0009 (cartão de crédito + memória da importação)
--
-- PARA QUE SERVE
--   Tira o erro 503 "Banco de dados precisa ser atualizado" que aparece
--   quando o sistema já está na versão nova e o banco ainda não recebeu
--   a migration 0009.
--
-- COMO USAR
--   1. phpMyAdmin > escolha o banco do sistema > aba "SQL".
--   2. Cole TODO este arquivo e clique em Executar.
--   3. Recarregue o sistema.
--
-- SEGURANÇA
--   Só cria o que falta (colunas, tabela e índices). Não apaga nada, não
--   altera dados e pode ser executado quantas vezes quiser: na segunda vez
--   simplesmente não faz nada.
--
-- Alternativa sem phpMyAdmin: abra /_atualizar.php no domínio e clique em
-- "Aplicar migrations pendentes". A partir desta versão o próprio sistema
-- também aplica sozinho ao detectar o banco atrasado.
-- ============================================================

-- ------------------------------------------------------------
-- 1. accounts.account_type passa a aceitar 'credit_card'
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
-- 2. Campos do cartão em accounts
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

-- ------------------------------------------------------------
-- 4. Conferência: deve devolver 6 (5 colunas + tabela import_rules)
-- ------------------------------------------------------------
SELECT (SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'accounts'
          AND COLUMN_NAME IN ('credit_limit','credit_available','card_last4','card_brand','invoice_due_day'))
     + (SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_rules') AS `estruturas_0009`;
