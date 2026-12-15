-- Transferts entre sites, en deux temps (bon TS-AAAA-0001) :
--   expédition : le stock sort du dépôt d'origine (mouvement « sortie », motif « transit ») et le bon passe « en transit » ;
--   réception  : le site d'arrivée saisit les quantités reçues, qui entrent dans le dépôt de destination (mouvement
--                « entrée », motif « transit ») ; un manque (envoyé − reçu) reste noté sur la ligne comme écart ;
--   annulation : tant que rien n'est reçu, le stock revient dans le dépôt d'origine (entrée « transit »).
-- Un transfert entre deux dépôts d'un même site reste immédiat (mouvement « transfert »).

CREATE TABLE site_transfers (
    id                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    reference         VARCHAR(20)   NOT NULL,
    from_warehouse_id INT UNSIGNED  NOT NULL,
    to_warehouse_id   INT UNSIGNED  NOT NULL,
    status            ENUM('transit','received','cancelled') NOT NULL DEFAULT 'transit',
    state             ENUM('good','bad') NOT NULL DEFAULT 'good',
    shipped_on        DATE          NOT NULL,
    carrier           VARCHAR(120)  NULL,
    notes             VARCHAR(255)  NULL,
    received_on       DATE          NULL,
    receipt_notes     VARCHAR(255)  NULL,
    cancel_reason     VARCHAR(255)  NULL,
    created_by        INT UNSIGNED  NULL,
    received_by       INT UNSIGNED  NULL,
    cancelled_by      INT UNSIGNED  NULL,
    created_at        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    received_at       DATETIME      NULL,
    cancelled_at      DATETIME      NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_st_reference (reference),
    KEY idx_st_status (status, shipped_on),
    KEY idx_st_from (from_warehouse_id),
    KEY idx_st_to (to_warehouse_id),
    CONSTRAINT fk_st_from FOREIGN KEY (from_warehouse_id) REFERENCES warehouses (id),
    CONSTRAINT fk_st_to FOREIGN KEY (to_warehouse_id) REFERENCES warehouses (id),
    CONSTRAINT fk_st_created FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_st_received FOREIGN KEY (received_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_st_cancelled FOREIGN KEY (cancelled_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE site_transfer_lines (
    id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    transfer_id         INT UNSIGNED  NOT NULL,
    product_id          INT UNSIGNED  NOT NULL,
    quantity            DECIMAL(14,3) NOT NULL,
    received_quantity   DECIMAL(14,3) NULL,
    unit_cost           DECIMAL(14,4) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_stl_product (transfer_id, product_id),
    CONSTRAINT fk_stl_transfer FOREIGN KEY (transfer_id) REFERENCES site_transfers (id) ON DELETE CASCADE,
    CONSTRAINT fk_stl_product FOREIGN KEY (product_id) REFERENCES products (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE stock_movements
    ADD COLUMN transfer_id INT UNSIGNED NULL AFTER voucher_id,
    ADD KEY idx_sm_transfer (transfer_id),
    ADD CONSTRAINT fk_sm_transfer FOREIGN KEY (transfer_id) REFERENCES site_transfers (id) ON DELETE SET NULL;
