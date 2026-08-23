-- Table des congés et absences justifiées — DOLIPOINTAGE
-- Le préfixe llx_ est remplacé automatiquement par Dolibarr (_load_tables)

CREATE TABLE IF NOT EXISTS llx_dolipointage_conges (
    rowid           INT          NOT NULL AUTO_INCREMENT,
    entity          INT          NOT NULL DEFAULT 1,
    fk_user         INT          NOT NULL,                              -- FK vers llx_user.rowid
    date_debut      DATE         NOT NULL,                              -- premier jour inclus
    date_fin        DATE         NOT NULL,                              -- dernier jour inclus
    type_conge      VARCHAR(20)  NOT NULL DEFAULT 'CP',                -- CP, RTT, MALADIE, FORMATION, AUTRE
    motif           VARCHAR(255) NULL,                                  -- motif libre
    statut          VARCHAR(10)  NOT NULL DEFAULT 'valide',             -- valide, annule
    fk_cree_par     INT          NOT NULL,                              -- FK vers llx_user.rowid (créateur)
    fk_valide_par   INT          NULL,                                  -- FK vers llx_user.rowid (valideur)
    date_creation   DATETIME     NOT NULL,
    tms             TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (rowid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
