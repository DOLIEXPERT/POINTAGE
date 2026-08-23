-- Index et clés étrangères pour llx_dolipointage_events
-- Ce fichier est exécuté APRÈS le .sql (garantit que la table existe)

ALTER TABLE llx_dolipointage_events ADD INDEX idx_dolipointage_events_user     (fk_user);
ALTER TABLE llx_dolipointage_events ADD INDEX idx_dolipointage_events_dt       (pointage_dt);
ALTER TABLE llx_dolipointage_events ADD INDEX idx_dolipointage_events_entity   (entity);
ALTER TABLE llx_dolipointage_events ADD INDEX idx_dolipointage_events_type     (type_pointage);
ALTER TABLE llx_dolipointage_events ADD INDEX idx_dolipointage_events_section  (section);
ALTER TABLE llx_dolipointage_events ADD INDEX idx_dolipointage_events_anomaly  (is_anomaly);
