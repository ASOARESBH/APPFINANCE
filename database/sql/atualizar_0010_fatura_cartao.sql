-- ============================================================
-- SOMASE — atualização 0010 (pagamento de fatura do cartão)
--
-- PARA QUE SERVE
--   1. Cria as tabelas do pagamento de fatura (total, parcial ou por
--      compra) com rateio entre uma ou várias contas de origem.
--   2. Cria o índice que acelera o cálculo da fatura em aberto.
--   3. Corrige as compras de cartão que foram importadas como "Paga":
--      elas voltam para "Pendente" (sem data de pagamento), porque só são
--      liquidadas quando a fatura é paga de verdade.
--
-- COMO USAR
--   1. phpMyAdmin > escolha o banco do sistema > aba "SQL".
--   2. Cole TODO este arquivo e clique em Executar.
--   3. Recarregue o sistema (a versão do banco passa a ser 0010).
--
-- SEGURANÇA
--   Só cria o que falta e só mexe nas compras de cartão que estão como
--   "Paga" sem nenhum pagamento de fatura registrado. Pode ser executado
--   quantas vezes quiser: na segunda vez não faz nada.
--
-- Alternativa sem phpMyAdmin: abra /_atualizar.php e clique em
-- "Aplicar migrations pendentes" (o sistema também aplica sozinho).
-- ============================================================

-- ------------------------------------------------------------
-- 1. Pagamentos de fatura (um registro por pagamento)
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
    CONSTRAINT `fk_card_payments_card` FOREIGN KEY (`card_account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- 2. Quanto cada pagamento abateu de cada compra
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
-- 3. De qual conta saiu cada parte do dinheiro
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `card_invoice_payment_sources` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `payment_id`     INT UNSIGNED NOT NULL,
    `account_id`     INT UNSIGNED NOT NULL,
    `amount`         DECIMAL(15,2) NOT NULL,
    `transaction_id` BIGINT UNSIGNED NULL,
    `transfer_id`    VARCHAR(64) NULL,
    PRIMARY KEY (`id`),
    KEY `idx_card_payment_sources_payment` (`payment_id`),
    KEY `idx_card_payment_sources_account` (`account_id`),
    CONSTRAINT `fk_card_payment_sources_payment` FOREIGN KEY (`payment_id`) REFERENCES `card_invoice_payments` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_card_payment_sources_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- 4. Índice da fatura em aberto (cartão + tipo + status)
-- ------------------------------------------------------------
SET @has := (SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'transactions'
               AND INDEX_NAME = 'idx_transactions_card_invoice');
SET @sql := IF(@has = 0,
    'ALTER TABLE `transactions` ADD INDEX `idx_transactions_card_invoice` (`account_id`, `type`, `status`)',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------
-- 5. Correção: compras de cartão importadas como "Paga" voltam a
--    "Pendente". Só entram as que não têm nenhum abatimento de fatura,
--    ou seja, as que foram marcadas como pagas sem pagamento real.
-- ------------------------------------------------------------
UPDATE `transactions` t
    JOIN `accounts` a ON a.id = t.account_id
    SET t.status = 'pending',
        t.payment_date = NULL
WHERE t.type = 'expense'
  AND t.status = 'paid'
  AND a.account_type = 'credit_card'
  AND NOT EXISTS (SELECT 1 FROM `card_invoice_payment_items` i WHERE i.transaction_id = t.id);

-- ------------------------------------------------------------
-- 6. Conferência: deve devolver 3 (tabelas) e 1 (índice)
-- ------------------------------------------------------------
SELECT (SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME IN ('card_invoice_payments','card_invoice_payment_items','card_invoice_payment_sources')) AS `tabelas_0010`,
       (SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'transactions'
          AND INDEX_NAME = 'idx_transactions_card_invoice') AS `indice_fatura`,
       (SELECT COUNT(*) FROM `transactions` t JOIN `accounts` a ON a.id = t.account_id
        WHERE t.type = 'expense' AND t.status = 'pending' AND a.account_type = 'credit_card') AS `compras_pendentes`;
