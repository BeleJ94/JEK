-- Commandes fournisseurs (bons CF-AAAA-0001) : commande d'articles à un fournisseur pour un dépôt, réceptions
-- partielles (chaque réception crée les entrées « Achat » au coût de la commande, justifiées par un bon d'entrée BE),
-- paiements au fournisseur depuis la trésorerie. Dette fournisseur = valeur reçue − payé. Migration additive.

CREATE TABLE purchase_orders (
    id             INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    reference      VARCHAR(32)   NOT NULL,
    supplier_id    INT UNSIGNED  NOT NULL,
    warehouse_id   INT UNSIGNED  NOT NULL,
    status         ENUM('open','partial','received','closed','cancelled') NOT NULL DEFAULT 'open',
    ordered_on     DATE          NOT NULL,
    expected_on    DATE          NULL,
    supplier_ref   VARCHAR(60)   NULL,
    notes          VARCHAR(255)  NULL,
    total          DECIMAL(14,2) NOT NULL DEFAULT 0,
    received_value DECIMAL(14,2) NOT NULL DEFAULT 0,
    paid_amount    DECIMAL(14,2) NOT NULL DEFAULT 0,
    close_reason   VARCHAR(255)  NULL,
    created_by     INT UNSIGNED  NULL,
    created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    closed_by      INT UNSIGNED  NULL,
    closed_at      DATETIME      NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_po_reference (reference),
    KEY idx_po_supplier (supplier_id),
    KEY idx_po_status (status, expected_on),
    CONSTRAINT fk_po_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id),
    CONSTRAINT fk_po_warehouse FOREIGN KEY (warehouse_id) REFERENCES warehouses (id),
    CONSTRAINT fk_po_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_po_closer FOREIGN KEY (closed_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE purchase_order_lines (
    id                 INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    order_id           INT UNSIGNED  NOT NULL,
    product_id         INT UNSIGNED  NOT NULL,
    quantity           DECIMAL(14,3) NOT NULL,
    received_quantity  DECIMAL(14,3) NOT NULL DEFAULT 0,
    unit_cost          DECIMAL(14,4) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pol_product (order_id, product_id),
    CONSTRAINT fk_pol_order FOREIGN KEY (order_id) REFERENCES purchase_orders (id),
    CONSTRAINT fk_pol_product FOREIGN KEY (product_id) REFERENCES products (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE purchase_receipts (
    id           INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    order_id     INT UNSIGNED    NOT NULL,
    voucher_id   BIGINT UNSIGNED NOT NULL,
    received_on  DATE            NOT NULL,
    document     VARCHAR(60)     NULL,
    value        DECIMAL(14,2)   NOT NULL,
    created_by   INT UNSIGNED    NULL,
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_pr_order (order_id),
    CONSTRAINT fk_pr_order FOREIGN KEY (order_id) REFERENCES purchase_orders (id),
    CONSTRAINT fk_pr_voucher FOREIGN KEY (voucher_id) REFERENCES stock_vouchers (id),
    CONSTRAINT fk_pr_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE treasury_movements
    ADD COLUMN purchase_order_id INT UNSIGNED NULL AFTER supplier_id,
    ADD KEY idx_tm_purchase (purchase_order_id),
    ADD CONSTRAINT fk_tm_purchase FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders (id);
