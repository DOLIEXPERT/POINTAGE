-- Copyright (C) 2026 DOLIEXPERT
--
-- Planning prévisionnel par employé — DOLIPOINTAGE
--
-- Une ligne = un créneau de travail d'un employé, pour un jour de semaine
-- et un scénario donnés.
--
-- Règles portées par ce schéma :
--   * jour_semaine suit la numérotation ISO de date('N') : 1 = lundi … 7 = dimanche.
--     Les 7 jours sont ouverts : samedi et dimanche sont des jours planifiables
--     comme les autres (décision client du 19/08/2026).
--   * Un jour de repos n'a AUCUNE ligne. Il n'existe pas de ligne « repos ».
--   * Deux créneaux par jour au maximum (ordre = 1 ou 2), aligné sur la colonne
--     events.section qui ne connaît que UNIQUE / MATIN / APREM.
--   * Un créneau ne franchit pas minuit : heure_fin > heure_debut.
--   * La durée théorique d'une journée n'est PAS stockée : elle se calcule en
--     sommant (heure_fin - heure_debut) des créneaux du jour.
--
-- Le préfixe llx_ est remplacé automatiquement par Dolibarr (_load_tables)

CREATE TABLE IF NOT EXISTS llx_dolipointage_planning (
    rowid           INT          NOT NULL AUTO_INCREMENT,
    entity          INT          NOT NULL DEFAULT 1,                    -- multi-société Dolibarr
    fk_user         INT          NOT NULL,                              -- FK applicative vers llx_user.rowid
    scenario        VARCHAR(10)  NOT NULL DEFAULT 'NORMAL',             -- NORMAL | DEGRADE (canicule…)
    jour_semaine    TINYINT      NOT NULL,                              -- 1 = lundi … 7 = dimanche
    ordre           TINYINT      NOT NULL DEFAULT 1,                    -- 1 = premier créneau, 2 = second
    heure_debut     TIME         NOT NULL,                              -- ex. 09:00:00
    heure_fin       TIME         NOT NULL,                              -- ex. 12:00:00
    date_creation   DATETIME     NOT NULL,
    fk_user_maj     INT          NULL,                                  -- dernier modificateur
    tms             TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (rowid),
    UNIQUE KEY uk_dolipointage_planning (entity, fk_user, scenario, jour_semaine, ordre),
    CONSTRAINT ck_dolipointage_planning_scenario CHECK (scenario IN ('NORMAL','DEGRADE')),
    CONSTRAINT ck_dolipointage_planning_jour     CHECK (jour_semaine BETWEEN 1 AND 7),
    CONSTRAINT ck_dolipointage_planning_ordre    CHECK (ordre IN (1,2)),
    CONSTRAINT ck_dolipointage_planning_horaire  CHECK (heure_fin > heure_debut)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
