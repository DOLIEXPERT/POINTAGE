-- Copyright (C) 2026 DOLIEXPERT
--
-- Table des badges NFC physiques — DOLIPOINTAGE
-- Un badge = un UID NFC rattaché à un employé (équivalent NFC du QR token)
-- Le préfixe llx_ est remplacé automatiquement par Dolibarr (_load_tables)

CREATE TABLE IF NOT EXISTS llx_dolipointage_badges (
    rowid           INT          NOT NULL AUTO_INCREMENT,
    entity          INT          NOT NULL DEFAULT 1,                   -- multi-société Dolibarr
    fk_user         INT          NOT NULL,                             -- FK vers llx_user.rowid
    uid_hex         VARCHAR(32)  NOT NULL,                             -- UID en hexa MAJUSCULES sans séparateur (ex: 04A3B2C1)
    uid_type        VARCHAR(20)  NOT NULL DEFAULT 'MIFARE',           -- type de puce : MIFARE, NTAG, ULTRALIGHT...
    label           VARCHAR(100) NULL,                                 -- libellé libre (ex: "Badge bleu - Christophe")
    revoked         TINYINT(1)   NOT NULL DEFAULT 0,                  -- 1 = badge révoqué (perdu / volé)
    revoked_dt      DATETIME     NULL,                                 -- date de révocation
    fk_revoked_by   INT          NULL,                                 -- FK vers llx_user.rowid (qui a révoqué)
    date_creation   DATETIME     NOT NULL,
    tms             TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (rowid),
    UNIQUE KEY uk_dolipointage_badge_uid (entity, uid_hex)            -- un UID unique par entité
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
