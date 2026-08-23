ALTER TABLE llx_dolipointage_user_config ADD INDEX idx_dolipointage_user_config_user   (fk_user);
ALTER TABLE llx_dolipointage_user_config ADD INDEX idx_dolipointage_user_config_entity (entity);
