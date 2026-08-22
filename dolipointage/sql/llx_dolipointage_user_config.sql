-- Table de configuration individuelle par employé
-- Horaires théoriques, seuils de retard, etc.

CREATE TABLE IF NOT EXISTS llx_dolipointage_user_config (
    rowid               INT          NOT NULL AUTO_INCREMENT,
    entity              INT          NOT NULL DEFAULT 1,
    fk_user             INT          NOT NULL,                         -- FK vers llx_user.rowid
    heure_entree_matin  TIME         NULL DEFAULT '08:00:00',          -- heure théorique arrivée matin
    heure_entree_aprem  TIME         NULL DEFAULT '13:30:00',          -- heure théorique arrivée après-midi
    seuil_retard_matin  SMALLINT     NOT NULL DEFAULT 10,              -- tolérance retard matin (minutes)
    seuil_retard_aprem  SMALLINT     NOT NULL DEFAULT 10,              -- tolérance retard après-midi (minutes)
    duree_journee       SMALLINT     NOT NULL DEFAULT 480,             -- durée journée théorique en minutes (480=8h)
    alerte_retard       TINYINT(1)   NOT NULL DEFAULT 1,               -- 1 = alertes activées pour cet employé
    date_creation       DATETIME     NOT NULL,
    tms                 TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (rowid),
    UNIQUE KEY uk_dolipointage_user_config (entity, fk_user)           -- 1 ligne max par employé/entity
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
