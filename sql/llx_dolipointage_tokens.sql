-- Table des tokens QR personnels par employé
-- Un token = un QR Code unique permettant l'identification automatique

CREATE TABLE IF NOT EXISTS llx_dolipointage_tokens (
    rowid           INT          NOT NULL AUTO_INCREMENT,
    entity          INT          NOT NULL DEFAULT 1,
    fk_user         INT          NOT NULL,                             -- FK vers llx_user.rowid
    token_hash      VARCHAR(128) NOT NULL,                             -- hash HMAC-SHA256 (hex)
    token_public    VARCHAR(32)  NOT NULL,                             -- partie publique (dans l'URL du QR)
    revoked         TINYINT(1)   NOT NULL DEFAULT 0,                  -- 1 = token révoqué (QR invalide)
    revoked_dt      DATETIME     NULL,                                 -- date de révocation
    fk_revoked_by   INT          NULL,                                 -- qui a révoqué
    date_creation   DATETIME     NOT NULL,
    tms             TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (rowid),
    UNIQUE KEY uk_dolipointage_token_public (token_public)            -- token_public doit être unique
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
