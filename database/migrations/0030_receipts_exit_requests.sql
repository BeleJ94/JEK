-- Sorties conditionnées par la caisse.
--  - chaque versement reçoit un reçu de caisse numéroté (REC-AAAA-0001) ; les anciens sont numérotés dans leur ordre ;
--  - une livraison à crédit autorisée porte un numéro d'accord (ACC-AAAA-0001), qui remplace le reçu ;
--  - le bon de livraison garde la preuve du paiement (reçus ou accord) au moment de la remise ;
--  - une sortie hors vente demandée par le dépôt attend l'accord de la Direction (stock_requests) : le stock ne bouge qu'après.
ALTER TABLE reservation_payments
    ADD COLUMN receipt VARCHAR(40) NULL AFTER reference,
    ADD UNIQUE KEY uq_rp_receipt (receipt);

UPDATE reservation_payments y
  JOIN (SELECT id, CONCAT('REC-', YEAR(paid_on), '-', LPAD(ROW_NUMBER() OVER (PARTITION BY YEAR(paid_on) ORDER BY id), 4, '0')) AS n FROM reservation_payments) x ON x.id = y.id
   SET y.receipt = x.n;

ALTER TABLE reservations
    ADD COLUMN credit_reference VARCHAR(40) NULL AFTER credit_note,
    ADD UNIQUE KEY uq_res_credit (credit_reference);

UPDATE reservations r
  JOIN (SELECT id, CONCAT('ACC-', YEAR(credit_at), '-', LPAD(ROW_NUMBER() OVER (PARTITION BY YEAR(credit_at) ORDER BY id), 4, '0')) AS n FROM reservations WHERE credit_at IS NOT NULL) x ON x.id = r.id
   SET r.credit_reference = x.n;

ALTER TABLE deliveries
    ADD COLUMN proof TEXT NULL AFTER delivered_on;

CREATE TABLE stock_requests (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    reference VARCHAR(40) NOT NULL,
    status ENUM('pending','approved','refused','cancelled') NOT NULL DEFAULT 'pending',
    state ENUM('good','bad') NOT NULL DEFAULT 'good',
    reason VARCHAR(20) NOT NULL,
    warehouse_id INT UNSIGNED NOT NULL,
    document VARCHAR(60) NULL,
    notes VARCHAR(255) NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_by INT UNSIGNED NULL,
    decided_at DATETIME NULL,
    decision_note VARCHAR(255) NULL,
    voucher_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_srq_reference (reference),
    KEY idx_srq_status (status, id),
    CONSTRAINT fk_srq_warehouse FOREIGN KEY (warehouse_id) REFERENCES warehouses (id),
    CONSTRAINT fk_srq_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_srq_decider FOREIGN KEY (decided_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_srq_voucher FOREIGN KEY (voucher_id) REFERENCES stock_vouchers (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_request_lines (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id INT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    quantity DECIMAL(14,3) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_srl_product (request_id, product_id),
    CONSTRAINT fk_srl_request FOREIGN KEY (request_id) REFERENCES stock_requests (id) ON DELETE CASCADE,
    CONSTRAINT fk_srl_product FOREIGN KEY (product_id) REFERENCES products (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
