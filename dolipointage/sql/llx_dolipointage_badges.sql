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

    -- ── Présentations refusées faute de périmètre ────────────────────
    --
    -- La pointeuse refuse le badge d'un compte sorti du périmètre du pointage
    -- (statut OUT_OF_SCOPE) et n'enregistre rien. Sans ces deux colonnes, rien
    -- ne garderait la mémoire du passage : devant un « j'ai badgé, pourtant »,
    -- il n'y aurait ni pointage, ni trace.
    --
    -- ÉCRASÉES à chaque refus, et non empilées : deux colonnes qui ne
    -- grossissent pas, plutôt qu'un journal qui enfle. Ce qu'on a besoin de
    -- savoir, c'est combien de fois et quand pour la dernière — pas la liste.
    --
    -- NULL par défaut, et non 0 : sinon « ce badge n'a jamais été refusé » et
    -- « il l'a été zéro fois depuis qu'on compte » cesseraient de se
    -- distinguer. C'est la leçon du constat 4.19.
    refus_perimetre_dt  DATETIME  NULL DEFAULT NULL,                   -- dernière présentation refusée
    refus_perimetre_nb  INT       NULL DEFAULT NULL,                   -- combien depuis l'enrôlement

    date_creation   DATETIME     NOT NULL,
    tms             TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (rowid),
    UNIQUE KEY uk_dolipointage_badge_uid (entity, uid_hex)            -- un UID unique par entité
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
