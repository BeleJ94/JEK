-- Clients
CREATE TABLE customers (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(120) NOT NULL,
    contact     VARCHAR(120) NULL,
    phone       VARCHAR(30)  NULL,
    email       VARCHAR(190) NULL,
    address     VARCHAR(255) NULL,
    notes       VARCHAR(500) NULL,
    is_active   TINYINT(1)   NOT NULL DEFAULT 1,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_customers_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Réservations : une quantité d'un article en bon état, dans un dépôt, retenue pour un client.
--   open      : la marchandise est retenue (stock_levels.reserved_quantity) ; payée si paid_on est renseigné
--   delivered : remise au client — un mouvement de sortie (movement_id) a diminué le stock et libéré la retenue
--   cancelled : retenue libérée sans sortie de stock
CREATE TABLE reservations (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    reference      VARCHAR(20)  NOT NULL,
    customer_id    INT UNSIGNED NOT NULL,
    product_id     INT UNSIGNED NOT NULL,
    warehouse_id   INT UNSIGNED NOT NULL,
    quantity       DECIMAL(14,3) NOT NULL,
    unit_price     DECIMAL(14,2) NOT NULL DEFAULT 0,
    reserved_on    DATE         NOT NULL,
    status         ENUM('open','delivered','cancelled') NOT NULL DEFAULT 'open',
    paid_on        DATE         NULL,
    delivered_on   DATE         NULL,
    movement_id    BIGINT UNSIGNED NULL,
    cancel_reason  VARCHAR(255) NULL,
    notes          VARCHAR(255) NULL,
    created_by     INT UNSIGNED NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_res_reference (reference),
    KEY idx_res_status_product (status, product_id),
    KEY idx_res_customer (customer_id, reserved_on),
    KEY idx_res_date (reserved_on),
    CONSTRAINT fk_res_customer FOREIGN KEY (customer_id) REFERENCES customers (id),
    CONSTRAINT fk_res_product FOREIGN KEY (product_id) REFERENCES products (id),
    CONSTRAINT fk_res_warehouse FOREIGN KEY (warehouse_id) REFERENCES warehouses (id),
    CONSTRAINT fk_res_movement FOREIGN KEY (movement_id) REFERENCES stock_movements (id) ON DELETE SET NULL,
    CONSTRAINT fk_res_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
