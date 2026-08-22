-- Copyright (C) 2026 DOLIEXPERT
--
-- File d'attente des badges NFC vus mais non encore attribués à un employé.
-- Alimentée par api_pointer.php quand un UID inconnu est présenté à la pointeuse,
-- consommée par admin/badges.php pour l'enrôlement en un clic.
-- Le préfixe llx_ est remplacé automatiquement par Dolibarr (_load_tables).

CREATE TABLE IF NOT EXISTS llx_dolipointage_pending_badges (
    rowid       INT          NOT NULL AUTO_INCREMENT,
    entity      INT          NOT NULL DEFAULT 1,                   -- multi-société Dolibarr
    uid_hex     VARCHAR(32)  NOT NULL,                             -- UID en hexa MAJUSCULES, sans séparateur
    first_seen  DATETIME     NOT NULL,                             -- premier scan
    last_seen   DATETIME     NOT NULL,                             -- dernier scan (sert à la purge auto)
    scan_count  INT          NOT NULL DEFAULT 1,                   -- nombre total de scans
    tms         TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (rowid),
    UNIQUE KEY uk_dolipointage_pending_uid (entity, uid_hex)       -- un UID = au plus une ligne par entité
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
