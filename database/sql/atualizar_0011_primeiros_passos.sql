-- ------------------------------------------------------------
-- SOMASE · atualização 0011 — primeiros passos e manual
-- Rodada de 28/11/2026 (4ª do dia)
--
-- O que faz:
--   1. Acrescenta users.onboarding_dismissed_at, que guarda quando o
--      usuário escondeu o card "Primeiros passos" do painel.
--   2. Deixa o manual do sistema disponível em /manual (não precisa de
--      banco: o conteúdo vem de docs/MANUAL.md).
--
-- Pode rodar quantas vezes quiser: só altera se a coluna não existir.
-- ------------------------------------------------------------
SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
               AND COLUMN_NAME = 'onboarding_dismissed_at');
SET @sql := IF(@has = 0,
    'ALTER TABLE `users` ADD COLUMN `onboarding_dismissed_at` DATETIME NULL DEFAULT NULL AFTER `last_login_at`',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
-- ------------------------------------------------------------
-- Conferência: deve devolver 1
-- ------------------------------------------------------------
SELECT (SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
          AND COLUMN_NAME = 'onboarding_dismissed_at') AS `coluna_0011`;
