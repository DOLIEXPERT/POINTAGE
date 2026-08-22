ALTER TABLE llx_dolipointage_pending_badges ADD INDEX idx_dolipointage_pending_last   (last_seen);
ALTER TABLE llx_dolipointage_pending_badges ADD INDEX idx_dolipointage_pending_entity (entity);
