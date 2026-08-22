ALTER TABLE llx_dolipointage_badges ADD INDEX idx_dolipointage_badges_user    (fk_user);
ALTER TABLE llx_dolipointage_badges ADD INDEX idx_dolipointage_badges_entity  (entity);
ALTER TABLE llx_dolipointage_badges ADD INDEX idx_dolipointage_badges_revoked (revoked);
