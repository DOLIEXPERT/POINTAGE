ALTER TABLE llx_dolipointage_tokens ADD INDEX idx_dolipointage_tokens_user    (fk_user);
ALTER TABLE llx_dolipointage_tokens ADD INDEX idx_dolipointage_tokens_entity  (entity);
ALTER TABLE llx_dolipointage_tokens ADD INDEX idx_dolipointage_tokens_revoked (revoked);
