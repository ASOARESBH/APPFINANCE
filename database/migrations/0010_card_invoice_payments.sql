-- ============================================================
-- SOMASE — pagamento de fatura de cartão (total ou parcial)
-- Migration 0010
--
-- 1) card_invoice_payments: cada pagamento de fatura (data, valor, cartão).
--    Um pagamento pode abater VÁRIAS compras e pode sair de VÁRIAS contas
--    (metade do Nubank, metade do C6, por exemplo) — o rateio fica em
--    card_invoice_payment_sources.
--
-- 2) card_invoice_payment_items: quanto de cada compra foi liquidado por
--    cada pagamento. É o que permite pagamento parcial: a compra continua
--    pendente até a soma dos itens fechar o valor dela.
--
-- 3) card_invoice_payment_sources: de qual conta saiu cada parte do dinheiro.
--
-- 4) Índice em transactions(account_id, status, type) para a fatura abrir
--    rápido em cartão com muitos lançamentos.
--
-- 100% idempotente: tabelas com IF NOT EXISTS, índice protegido por
-- information_schema + PREPARE/EXECUTE. Pode ser importada duas vezes.
--
-- Equivalente PostgreSQL: database/postgresql/0010_card_invoice_payments.pg.sql
-- ============================================================

-- ------------------------------------------------------------
-- 1. Pagamentos de fatura
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `card_invoice_payments` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`         INT UNSIGNED NOT NULL,
    `card_account_id` INT UNSIGNED NOT NULL,
    `paid_on`         DATE NOT NULL,
    `amount`          DECIMAL(15,2) NOT NULL,
    `note`            VARCHAR(255) NULL,
    `created_at`      TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_card_payments_user` (`user_id`),
    KEY `idx_card_payments_card` (`card_account_id`, `paid_on`),
    CONSTRAINT `fk_card_payments_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_card_payments_account` FOREIGN KEY (`card_account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- 2. Quanto de cada compra o pagamento liquidou
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `card_invoice_payment_items` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `payment_id`     INT UNSIGNED NOT NULL,
    `transaction_id` BIGINT UNSIGNED NOT NULL,
    `amount`         DECIMAL(15,2) NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_card_payment_item` (`payment_id`, `transaction_id`),
    KEY `idx_card_payment_items_tx` (`transaction_id`),
    CONSTRAINT `fk_card_payment_items_payment` FOREIGN KEY (`payment_id`) REFERENCES `card_invoice_payments` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_card_payment_items_tx` FOREIGN KEY (`transaction_id`) REFERENCES `transactions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- 3. De onde saiu o dinheiro (rateio entre contas)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `card_invoice_payment_sources` (
    `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `payment_id`       INT UNSIGNED NOT NULL,
    `account_id`       INT UNSIGNED NOT NULL,
    `amount`           DECIMAL(15,2) NOT NULL,
    `transaction_id`   BIGINT UNSIGNED NULL,
    `transfer_id`      VARCHAR(64) NULL,
    PRIMARY KEY (`id`),
    KEY `idx_card_payment_sources_payment` (`payment_id`),
    CONSTRAINT `fk_card_payment_sources_payment` FOREIGN KEY (`payment_id`) REFERENCES `card_invoice_payments` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_card_payment_sources_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- 4. Índice para consultar a fatura aberta
-- ------------------------------------------------------------
SET @has := (SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'transactions'
               AND INDEX_NAME = 'idx_transactions_card_invoice');
SET @sql := IF(@has = 0,
    'ALTER TABLE `transactions` ADD INDEX `idx_transactions_card_invoice` (`account_id`, `type`, `status`)',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Fim da migration 0010. Nenhum dado existente é alterado.
-- As compras antigas do cartão continuam como estão; a fatura em aberto
-- passa a ser calculada pelo que ainda não foi liquidado.
-- ============================================================
