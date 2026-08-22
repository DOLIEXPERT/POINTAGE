-- Table de configuration globale du module
-- Complément à llx_const pour les paramètres propres à DOLIPOINTAGE

CREATE TABLE IF NOT EXISTS llx_dolipointage_config (
    rowid           INT          NOT NULL AUTO_INCREMENT,
    entity          INT          NOT NULL DEFAULT 1,
    param_key       VARCHAR(100) NOT NULL,                             -- nom du paramètre
    param_value     TEXT         NULL,                                 -- valeur (texte libre)
    date_creation   DATETIME     NOT NULL,
    tms             TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (rowid),
    UNIQUE KEY uk_dolipointage_config_key (entity, param_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
