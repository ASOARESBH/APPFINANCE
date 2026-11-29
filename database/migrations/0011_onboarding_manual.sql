-- ============================================================
-- SOMASE — atualização 0011 (primeiros passos e manual)
--
-- PARA QUE SERVE
--   Guarda quando o usuário fechou o aviso de primeiros passos que aparece
--   no painel logo no primeiro acesso (cadastrar contas antes de lançar).
--   O manual do sistema não precisa de tabela: fica em docs/MANUAL.md.
--
-- COMO USAR
--   O sistema aplica sozinho ao abrir a primeira página. Manualmente:
--   phpMyAdmin > banco do sistema > aba SQL > cole este arquivo > Executar.
--
-- SEGURANÇA
--   Só adiciona uma coluna que ainda não existe. Pode rodar quantas vezes
--   quiser: na segunda vez não faz nada.
-- ============================================================

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
               AND COLUMN_NAME = 'onboarding_dismissed_at');
SET @sql := IF(@has = 0,
    'ALTER TABLE `users` ADD COLUMN `onboarding_dismissed_at` DATETIME NULL AFTER `last_login_at`',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Conferência: deve devolver 1
SELECT (SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
          AND COLUMN_NAME = 'onboarding_dismissed_at') AS `coluna_0011`;
