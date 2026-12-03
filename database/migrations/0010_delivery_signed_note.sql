-- Bon de livraison signé : après la remise, le client signe le bon ; le bon signé (accusé de réception) est déposé
-- dans le système. Le fichier est rangé hors du site (storage/deliveries), la table en garde la trace.

ALTER TABLE deliveries
    ADD COLUMN received_by VARCHAR(120) NULL AFTER delivered_on,
    ADD COLUMN signed_file VARCHAR(80)  NULL AFTER received_by,
    ADD COLUMN signed_name VARCHAR(255) NULL AFTER signed_file,
    ADD COLUMN signed_mime VARCHAR(60)  NULL AFTER signed_name,
    ADD COLUMN signed_at   DATETIME     NULL AFTER signed_mime,
    ADD COLUMN signed_by   INT UNSIGNED NULL AFTER signed_at,
    ADD KEY idx_del_date (delivered_on),
    ADD CONSTRAINT fk_del_signed_by FOREIGN KEY (signed_by) REFERENCES users (id) ON DELETE SET NULL;
