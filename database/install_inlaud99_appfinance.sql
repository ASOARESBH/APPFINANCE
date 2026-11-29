-- ============================================================
-- APPFINANCE — Script ÚNICO de instalação para phpMyAdmin
-- Banco:   inlaud99_appfinance
-- Usuário: inlaud99_admin (precisa de TODOS os privilégios)
-- Compatível: MySQL 5.7.8+ / 8.0+ / MariaDB 10.2.7+
--
-- Consolida, nesta ordem:
--   migrations/0001_core_schema.sql
--   migrations/0002_cnpj_lookup.sql
--   migrations/0003_finance_schema.sql
--   seeds/0001_admin_seed.sql
--   seeds/0002_finance_seed.sql
--
-- Idempotente: pode ser reimportado sem duplicar dados nem
-- redefinir a senha do admin.
--
-- Login inicial: admin@example.com / Admin@123
-- TROQUE A SENHA E O E-MAIL APÓS O PRIMEIRO ACESSO.
-- ============================================================

USE `inlaud99_appfinance`;

SET NAMES utf8mb4;
SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';
SET time_zone = '-03:00';
SET FOREIGN_KEY_CHECKS = 0;

-- ############################################################
-- ## migrations/0001_core_schema.sql
-- ############################################################

-- ============================================================
-- BASEAPP — Schema base do framework
-- MariaDB 10.6+ / MySQL 8.0+
-- Somente estrutura: autenticacao, RBAC, multi-tenant (opcional)
-- e auditoria. Nenhuma tabela de negocio.
-- ============================================================

-- ============================================================
-- RBAC
-- ============================================================

CREATE TABLE IF NOT EXISTS `roles` (
    `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `slug`       VARCHAR(50)  NOT NULL UNIQUE COMMENT 'Ex: superadmin, admin, user',
    `name`       VARCHAR(100) NOT NULL,
    `is_system`  TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Impede exclusao pela aplicacao',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `permissions` (
    `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `slug`       VARCHAR(100) NOT NULL UNIQUE COMMENT 'Ex: manage_users, view_dashboard',
    `name`       VARCHAR(150) NOT NULL,
    `group_name` VARCHAR(50)  NULL COMMENT 'Agrupamento livre para telas de administracao',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `role_permissions` (
    `role_id`       INT UNSIGNED NOT NULL,
    `permission_id` INT UNSIGNED NOT NULL,
    PRIMARY KEY (`role_id`, `permission_id`),
    CONSTRAINT `fk_rp_role`       FOREIGN KEY (`role_id`)       REFERENCES `roles`(`id`)       ON DELETE CASCADE,
    CONSTRAINT `fk_rp_permission` FOREIGN KEY (`permission_id`) REFERENCES `permissions`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- USUARIOS
-- ============================================================

CREATE TABLE IF NOT EXISTS `users` (
    `id`             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name`           VARCHAR(255) NOT NULL,
    `email`          VARCHAR(255) NOT NULL UNIQUE,
    `password`       VARCHAR(255) NOT NULL,
    `role_id`        INT UNSIGNED NOT NULL,
    `status`         ENUM('active','inactive') NOT NULL DEFAULT 'active',
    `last_login_at`  DATETIME NULL,
    `created_at`     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_email` (`email`),
    CONSTRAINT `fk_users_role` FOREIGN KEY (`role_id`) REFERENCES `roles`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- MULTI-TENANT (opcional — apague estas 2 tabelas + o
-- TenantMiddleware/TenantContext/Tenant model se nao precisar)
-- ============================================================

CREATE TABLE IF NOT EXISTS `tenants` (
    `id`             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name`           VARCHAR(255) NOT NULL,
    `slug`           VARCHAR(100) NOT NULL UNIQUE,
    `status`         ENUM('active','inactive') NOT NULL DEFAULT 'active',
    `settings_json`  JSON NULL COMMENT 'Configuracoes livres por tenant (ex: marca, limites)',
    `created_at`     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `user_tenants` (
    `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id`    INT UNSIGNED NOT NULL,
    `tenant_id`  INT UNSIGNED NOT NULL,
    `role_id`    INT UNSIGNED NOT NULL COMMENT 'Role do usuario dentro deste tenant',
    `active`     TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_user_tenant` (`user_id`, `tenant_id`),
    INDEX `idx_user_id`   (`user_id`),
    INDEX `idx_tenant_id` (`tenant_id`),
    CONSTRAINT `fk_ut_user`   FOREIGN KEY (`user_id`)   REFERENCES `users`(`id`)   ON DELETE CASCADE,
    CONSTRAINT `fk_ut_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ut_role`   FOREIGN KEY (`role_id`)   REFERENCES `roles`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- AUDITORIA
-- ============================================================

CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id`         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `tenant_id`  INT UNSIGNED NULL,
    `user_id`    INT UNSIGNED NULL,
    `action`     VARCHAR(100) NOT NULL,
    `entity`     VARCHAR(100) NULL,
    `entity_id`  INT UNSIGNED NULL,
    `details`    JSON NULL,
    `ip`         VARCHAR(45) NULL,
    `user_agent` VARCHAR(255) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_tenant` (`tenant_id`),
    INDEX `idx_user`   (`user_id`),
    INDEX `idx_action` (`action`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ############################################################
-- ## migrations/0002_cnpj_lookup.sql
-- ############################################################

-- ============================================================
-- CNPJ Lookup — Tabelas de cache e rate-limit
-- Depende de: 0001_core_schema.sql (audit_logs)
-- ============================================================

-- ============================================================
-- CACHE DE CONSULTAS CNPJ
-- Evita repetir chamadas externas para o mesmo CNPJ.
-- TTL padrão: 24h (controlado em .env via CNPJ_CACHE_TTL_HOURS).
-- ============================================================
CREATE TABLE IF NOT EXISTS `cnpj_cache` (
    `id`           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `cnpj`         CHAR(14)     NOT NULL COMMENT 'Somente digitos, 14 chars',
    `provider`     VARCHAR(50)  NOT NULL COMMENT 'brasilapi | receitaws | cnpja',
    `payload`      JSON         NOT NULL COMMENT 'Resposta normalizada do provedor',
    `raw_response` JSON         NULL     COMMENT 'Payload bruto original (debug/auditoria)',
    `http_status`  SMALLINT     NOT NULL DEFAULT 200,
    `expires_at`   DATETIME     NOT NULL,
    `created_at`   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_cnpj` (`cnpj`),
    INDEX `idx_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COMMENT='Cache de respostas de consulta de CNPJ com TTL configuravel';

-- ============================================================
-- RATE-LIMIT CENTRALIZADO POR IP
-- Janela deslizante de 1 minuto (configuravel via .env).
-- ============================================================
CREATE TABLE IF NOT EXISTS `cnpj_rate_limit` (
    `id`           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `ip`           VARCHAR(45)  NOT NULL,
    `window_start` DATETIME     NOT NULL COMMENT 'Inicio da janela de 1 minuto',
    `hit_count`    SMALLINT     NOT NULL DEFAULT 1,
    `created_at`   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_ip_window` (`ip`, `window_start`),
    INDEX `idx_ip` (`ip`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COMMENT='Rate-limit por IP para o endpoint /api/cnpj — janela deslizante de 1 minuto';

-- ============================================================
-- PERMISSAO RBAC (opcional — remova se o endpoint for publico)
-- ============================================================
INSERT IGNORE INTO `permissions` (`slug`, `name`, `group_name`)
VALUES ('consultar_cnpj', 'Consultar CNPJ', 'Integrações');

-- ############################################################
-- ## migrations/0003_finance_schema.sql
-- ############################################################

-- ============================================================
-- APPFINANCE — Domínio financeiro
-- MySQL 8.0+ / MariaDB 10.6+
-- Sem dados de produção. Migration idempotente.
-- ============================================================

CREATE TABLE IF NOT EXISTS `accounts` (
    `id`              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id`         INT UNSIGNED NOT NULL,
    `name`            VARCHAR(120) NOT NULL,
    `bank_name`       VARCHAR(120) NULL,
    `account_type`    ENUM('checking','savings','investment','cash','other') NOT NULL DEFAULT 'checking',
    `agency`          VARCHAR(40) NULL,
    `account_number`  VARCHAR(80) NULL,
    `initial_balance` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `current_balance` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `initial_date`    DATE NOT NULL,
    `status`          ENUM('active','inactive') NOT NULL DEFAULT 'active',
    `notes`           TEXT NULL,
    `created_at`      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_accounts_user` (`user_id`),
    INDEX `idx_accounts_status` (`status`),
    CONSTRAINT `fk_accounts_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `categories` (
    `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id`    INT UNSIGNED NULL,
    `name`       VARCHAR(120) NOT NULL,
    `type`       ENUM('income','expense') NOT NULL,
    `icon`       VARCHAR(40) NOT NULL DEFAULT 'tag',
    `color`      VARCHAR(20) NOT NULL DEFAULT '#2563eb',
    `parent_id`  INT UNSIGNED NULL,
    `status`     ENUM('active','inactive') NOT NULL DEFAULT 'active',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_categories_user_type` (`user_id`,`type`,`status`),
    INDEX `idx_categories_parent` (`parent_id`),
    CONSTRAINT `fk_categories_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_categories_parent` FOREIGN KEY (`parent_id`) REFERENCES `categories`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cost_centers` (
    `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id`     INT UNSIGNED NULL,
    `name`        VARCHAR(120) NOT NULL,
    `code`        VARCHAR(40) NULL,
    `description` VARCHAR(255) NULL,
    `status`      ENUM('active','inactive') NOT NULL DEFAULT 'active',
    `created_at`  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_cost_centers_user` (`user_id`,`status`),
    CONSTRAINT `fk_cost_centers_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `recurring_transactions` (
    `id`           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id`      INT UNSIGNED NOT NULL,
    `account_id`   INT UNSIGNED NOT NULL,
    `category_id`  INT UNSIGNED NULL,
    `cost_center_id` INT UNSIGNED NULL,
    `type`         ENUM('income','expense') NOT NULL,
    `description`  VARCHAR(180) NOT NULL,
    `amount`       DECIMAL(15,2) NOT NULL,
    `frequency`    ENUM('daily','weekly','biweekly','monthly','bimonthly','quarterly','semiannual','annual') NOT NULL,
    `start_date`   DATE NOT NULL,
    `end_date`     DATE NULL,
    `next_date`    DATE NOT NULL,
    `status`       ENUM('active','inactive') NOT NULL DEFAULT 'active',
    `payment_method` VARCHAR(40) NULL,
    `notes`        TEXT NULL,
    `created_at`   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_recurring_user_next` (`user_id`,`next_date`,`status`),
    CONSTRAINT `fk_recurring_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_recurring_account` FOREIGN KEY (`account_id`) REFERENCES `accounts`(`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_recurring_category` FOREIGN KEY (`category_id`) REFERENCES `categories`(`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_recurring_cost_center` FOREIGN KEY (`cost_center_id`) REFERENCES `cost_centers`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `transactions` (
    `id`              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id`         INT UNSIGNED NOT NULL,
    `account_id`      INT UNSIGNED NOT NULL,
    `category_id`     INT UNSIGNED NULL,
    `cost_center_id`  INT UNSIGNED NULL,
    `type`            ENUM('income','expense','transfer') NOT NULL,
    `description`     VARCHAR(180) NOT NULL,
    `amount`          DECIMAL(15,2) NOT NULL,
    `transaction_date` DATE NOT NULL,
    `due_date`        DATE NULL,
    `payment_date`    DATE NULL,
    `status`          ENUM('pending','paid','overdue','cancelled','expected','received','late') NOT NULL DEFAULT 'pending',
    `payment_method`  VARCHAR(40) NULL,
    `notes`           TEXT NULL,
    `recurrence_id`   INT UNSIGNED NULL,
    `recurrence_key`  VARCHAR(80) NULL,
    `transfer_id`     CHAR(36) NULL,
    `created_at`      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_transactions_user_date` (`user_id`,`transaction_date`),
    INDEX `idx_transactions_user_due` (`user_id`,`due_date`,`status`),
    INDEX `idx_transactions_account` (`account_id`,`status`),
    INDEX `idx_transactions_category` (`category_id`,`type`),
    INDEX `idx_transactions_cost_center` (`cost_center_id`),
    INDEX `idx_transactions_recurrence` (`recurrence_id`,`transaction_date`),
    UNIQUE KEY `uq_transaction_recurrence_date` (`recurrence_id`,`transaction_date`),
    INDEX `idx_transactions_transfer` (`transfer_id`),
    CONSTRAINT `fk_transactions_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_transactions_account` FOREIGN KEY (`account_id`) REFERENCES `accounts`(`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_transactions_category` FOREIGN KEY (`category_id`) REFERENCES `categories`(`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_transactions_cost_center` FOREIGN KEY (`cost_center_id`) REFERENCES `cost_centers`(`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_transactions_recurrence` FOREIGN KEY (`recurrence_id`) REFERENCES `recurring_transactions`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `investments` (
    `id`               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id`          INT UNSIGNED NOT NULL,
    `account_id`       INT UNSIGNED NOT NULL,
    `institution`      VARCHAR(120) NOT NULL,
    `investment_type`  VARCHAR(80) NOT NULL,
    `name`             VARCHAR(150) NOT NULL,
    `amount_invested`  DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `application_date` DATE NOT NULL,
    `interest_rate`    DECIMAL(12,6) NULL,
    `rate_type`        VARCHAR(40) NULL,
    `benchmark`        VARCHAR(80) NULL,
    `liquidity`        VARCHAR(80) NULL,
    `maturity_date`    DATE NULL,
    `status`           ENUM('active','inactive','matured') NOT NULL DEFAULT 'active',
    `notes`            TEXT NULL,
    `created_at`       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_investments_user` (`user_id`,`status`),
    INDEX `idx_investments_account` (`account_id`),
    CONSTRAINT `fk_investments_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_investments_account` FOREIGN KEY (`account_id`) REFERENCES `accounts`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `investment_movements` (
    `id`             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `investment_id`  INT UNSIGNED NOT NULL,
    `type`           ENUM('application','redemption','income','adjustment') NOT NULL,
    `amount`         DECIMAL(15,2) NOT NULL,
    `movement_date`  DATE NOT NULL,
    `rate`           DECIMAL(12,6) NULL,
    `notes`          VARCHAR(255) NULL,
    `created_at`     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_investment_movements` (`investment_id`,`movement_date`),
    CONSTRAINT `fk_investment_movements_investment` FOREIGN KEY (`investment_id`) REFERENCES `investments`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `investment_returns` (
    `id`               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `investment_id`    INT UNSIGNED NOT NULL,
    `reference_month`  TINYINT UNSIGNED NOT NULL,
    `reference_year`   SMALLINT UNSIGNED NOT NULL,
    `initial_value`    DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `return_amount`    DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `return_percentage` DECIMAL(12,6) NOT NULL DEFAULT 0.000000,
    `final_value`      DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `created_at`       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_investment_return_period` (`investment_id`,`reference_month`,`reference_year`),
    INDEX `idx_investment_returns_period` (`reference_year`,`reference_month`),
    CONSTRAINT `fk_investment_returns_investment` FOREIGN KEY (`investment_id`) REFERENCES `investments`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `account_movements` (
    `id`             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `account_id`     INT UNSIGNED NOT NULL,
    `transaction_id` BIGINT UNSIGNED NULL,
    `transfer_id`    CHAR(36) NULL,
    `movement_type`  ENUM('transaction','transfer','investment','adjustment') NOT NULL,
    `amount`         DECIMAL(15,2) NOT NULL COMMENT 'Valor assinado: entrada positiva, saída negativa',
    `balance_after`  DECIMAL(15,2) NULL,
    `movement_date`  DATE NOT NULL,
    `created_at`     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_account_movements_account_date` (`account_id`,`movement_date`),
    INDEX `idx_account_movements_transaction` (`transaction_id`),
    INDEX `idx_account_movements_transfer` (`transfer_id`),
    CONSTRAINT `fk_account_movements_account` FOREIGN KEY (`account_id`) REFERENCES `accounts`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_account_movements_transaction` FOREIGN KEY (`transaction_id`) REFERENCES `transactions`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ############################################################
-- ## seeds/0001_admin_seed.sql
-- ############################################################

-- ============================================================
-- BASEAPP — Dados iniciais (roles, permissions e superadmin)
-- Nenhuma permissao de negocio: apenas o minimo para o painel
-- de usuarios de exemplo funcionar. Adicione as permissoes do
-- seu projeto aqui (ou via uma tela de administracao).
-- ============================================================

-- Roles
INSERT IGNORE INTO `roles` (`slug`, `name`, `is_system`) VALUES
('superadmin', 'Super Administrador', 1),
('admin',      'Administrador',       0),
('user',       'Usuario',             0);

-- Permissions
INSERT IGNORE INTO `permissions` (`slug`, `name`, `group_name`) VALUES
('view_dashboard', 'Ver dashboard',        'geral'),
('manage_users',   'Gerenciar usuarios',   'administracao'),
('manage_roles',   'Gerenciar roles',      'administracao');

-- Mapeamento role -> permissions (superadmin nao precisa: tem acesso total via wildcard no Auth/Permission)
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r, `permissions` p
WHERE r.slug = 'admin' AND p.slug IN ('view_dashboard', 'manage_users', 'manage_roles');

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r, `permissions` p
WHERE r.slug = 'user' AND p.slug IN ('view_dashboard');

-- Usuario super administrador inicial
-- E-mail: admin@example.com | Senha: Admin@123
-- IMPORTANTE: troque essa senha assim que fizer o primeiro login.
-- (Ajuste: NAO sobrescreve a senha se o admin ja existir.)
INSERT INTO `users` (`name`, `email`, `password`, `role_id`, `status`, `created_at`, `updated_at`)
SELECT 'Administrador', 'admin@example.com',
       '$2y$10$vWAdPPDyhPW0u/UeSpdf1eLsXidEiwemycK/I9x7I1DcVjCLSTJii',
       r.id, 'active', NOW(), NOW()
FROM `roles` r
WHERE r.slug = 'superadmin'
  AND NOT EXISTS (SELECT 1 FROM `users` u WHERE u.email = 'admin@example.com');

-- ############################################################
-- ## seeds/0002_finance_seed.sql
-- ############################################################

-- ============================================================
-- APPFINANCE — Dados auxiliares padrão
-- Somente categorias e centros de custo genéricos; sem dados reais.
-- ============================================================

INSERT INTO categories (user_id, name, type, icon, color, status)
SELECT NULL, 'Alimentação', 'expense', 'utensils', '#ef4444', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE user_id IS NULL AND name = 'Alimentação' AND type = 'expense');
INSERT INTO categories (user_id, name, type, icon, color, status)
SELECT NULL, 'Supermercado', 'expense', 'shopping-cart', '#f97316', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE user_id IS NULL AND name = 'Supermercado' AND type = 'expense');
INSERT INTO categories (user_id, name, type, icon, color, status)
SELECT NULL, 'Moradia', 'expense', 'home', '#eab308', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE user_id IS NULL AND name = 'Moradia' AND type = 'expense');
INSERT INTO categories (user_id, name, type, icon, color, status)
SELECT NULL, 'Transporte', 'expense', 'car', '#d97706', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE user_id IS NULL AND name = 'Transporte' AND type = 'expense');
INSERT INTO categories (user_id, name, type, icon, color, status)
SELECT NULL, 'Saúde', 'expense', 'heart', '#ec4899', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE user_id IS NULL AND name = 'Saúde' AND type = 'expense');
INSERT INTO categories (user_id, name, type, icon, color, status)
SELECT NULL, 'Educação', 'expense', 'book', '#8b5cf6', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE user_id IS NULL AND name = 'Educação' AND type = 'expense');
INSERT INTO categories (user_id, name, type, icon, color, status)
SELECT NULL, 'Assinaturas', 'expense', 'repeat', '#06b6d4', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE user_id IS NULL AND name = 'Assinaturas' AND type = 'expense');
INSERT INTO categories (user_id, name, type, icon, color, status)
SELECT NULL, 'Lazer', 'expense', 'smile', '#14b8a6', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE user_id IS NULL AND name = 'Lazer' AND type = 'expense');
INSERT INTO categories (user_id, name, type, icon, color, status)
SELECT NULL, 'Impostos', 'expense', 'receipt', '#64748b', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE user_id IS NULL AND name = 'Impostos' AND type = 'expense');
INSERT INTO categories (user_id, name, type, icon, color, status)
SELECT NULL, 'Outros', 'expense', 'tag', '#64748b', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE user_id IS NULL AND name = 'Outros' AND type = 'expense');
INSERT INTO categories (user_id, name, type, icon, color, status)
SELECT NULL, 'Salário', 'income', 'briefcase', '#16a34a', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE user_id IS NULL AND name = 'Salário' AND type = 'income');
INSERT INTO categories (user_id, name, type, icon, color, status)
SELECT NULL, 'Vendas', 'income', 'shopping-bag', '#22c55e', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE user_id IS NULL AND name = 'Vendas' AND type = 'income');
INSERT INTO categories (user_id, name, type, icon, color, status)
SELECT NULL, 'Serviços', 'income', 'briefcase', '#84cc16', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE user_id IS NULL AND name = 'Serviços' AND type = 'income');
INSERT INTO categories (user_id, name, type, icon, color, status)
SELECT NULL, 'Comissões', 'income', 'percent', '#10b981', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE user_id IS NULL AND name = 'Comissões' AND type = 'income');
INSERT INTO categories (user_id, name, type, icon, color, status)
SELECT NULL, 'Rendimentos', 'income', 'trending-up', '#0ea5e9', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE user_id IS NULL AND name = 'Rendimentos' AND type = 'income');
INSERT INTO categories (user_id, name, type, icon, color, status)
SELECT NULL, 'Reembolso', 'income', 'rotate-ccw', '#6366f1', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE user_id IS NULL AND name = 'Reembolso' AND type = 'income');
INSERT INTO categories (user_id, name, type, icon, color, status)
SELECT NULL, 'Outros', 'income', 'tag', '#64748b', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE user_id IS NULL AND name = 'Outros' AND type = 'income');

INSERT INTO cost_centers (user_id, name, code, description, status)
SELECT NULL, 'Pessoal', 'PES', 'Despesas e receitas pessoais', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM cost_centers WHERE user_id IS NULL AND name = 'Pessoal');
INSERT INTO cost_centers (user_id, name, code, description, status)
SELECT NULL, 'Casa', 'CAS', 'Moradia e manutenção', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM cost_centers WHERE user_id IS NULL AND name = 'Casa');
INSERT INTO cost_centers (user_id, name, code, description, status)
SELECT NULL, 'Empresa', 'EMP', 'Operação do negócio', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM cost_centers WHERE user_id IS NULL AND name = 'Empresa');
INSERT INTO cost_centers (user_id, name, code, description, status)
SELECT NULL, 'Carro', 'CAR', 'Veículo e transporte', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM cost_centers WHERE user_id IS NULL AND name = 'Carro');
INSERT INTO cost_centers (user_id, name, code, description, status)
SELECT NULL, 'Operacional', 'OPE', 'Custos operacionais gerais', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM cost_centers WHERE user_id IS NULL AND name = 'Operacional');

SET FOREIGN_KEY_CHECKS = 1;

-- Fim. Tabelas esperadas: 18
