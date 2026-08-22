-- Copyright (C) 2026 DOLIEXPERT
--
-- Table des événements de pointage (entrées / sorties)
-- Le préfixe llx_ est remplacé automatiquement par Dolibarr (_load_tables)

CREATE TABLE IF NOT EXISTS llx_dolipointage_events (
    rowid           INT          NOT NULL AUTO_INCREMENT,
    entity          INT          NOT NULL DEFAULT 1,                   -- multi-société Dolibarr
    fk_user         INT          NOT NULL,                             -- FK vers llx_user.rowid
    pointage_dt     DATETIME ,                             -- horodatage exact du pointage
    type_pointage   VARCHAR(3)   NOT NULL DEFAULT 'IN',               -- 'IN' ou 'OUT'
    section         VARCHAR(10)  NOT NULL DEFAULT 'UNIQUE',           -- 'UNIQUE', 'MATIN' ou 'APREM'
    ip_address      VARCHAR(45)  NULL,                                 -- IPv4 ou IPv6
    user_agent      VARCHAR(255) NULL,                                 -- navigateur mobile (traçabilité)
    is_anomaly      TINYINT(1)   NOT NULL DEFAULT 0,                  -- 1 si anomalie détectée
    anomaly_type    VARCHAR(50)  NULL,                                 -- type anomalie : DOUBLE_IN, NO_IN, etc.
    corrected       TINYINT(1)   NOT NULL DEFAULT 0,                  -- 1 si corrigé manuellement
    fk_corrected_by INT          NULL,                                 -- FK vers llx_user.rowid (correcteur)
    correction_note VARCHAR(500) NULL,                                 -- motif de la correction (obligatoire)
    correction_dt   DATETIME     NULL,                                 -- date/heure de la correction
    date_creation   DATETIME     NOT NULL,                             -- date de création de l'enregistrement
    tms             TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (rowid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
