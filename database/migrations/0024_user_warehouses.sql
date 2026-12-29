-- Dépôts d'un magasinier. Sans ligne, il voit tous les dépôts de ses sites ; avec des lignes, seulement ceux-là
-- (App\Security\SiteScope). Migration additive.

CREATE TABLE user_warehouses (
    user_id       INT UNSIGNED NOT NULL,
    warehouse_id  INT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, warehouse_id),
    KEY idx_uw_warehouse (warehouse_id),
    CONSTRAINT fk_uw_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_uw_warehouse FOREIGN KEY (warehouse_id) REFERENCES warehouses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
