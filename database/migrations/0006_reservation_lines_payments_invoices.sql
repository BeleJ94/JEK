-- Réservation sur le modèle d'un document commercial : un en-tête (client, dépôt, dates, taxe), plusieurs lignes
-- d'articles, des paiements en un ou plusieurs versements, et une facture créée depuis la réservation.
-- Les réservations existantes (un article chacune) sont reprises : une ligne, et un paiement si elles étaient payées.

-- Lignes : quantité réservée et déjà livrée d'un article ; la retenue en stock est quantity - delivered_quantity.
CREATE TABLE reservation_lines (
    id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    reservation_id      INT UNSIGNED  NOT NULL,
    product_id          INT UNSIGNED  NOT NULL,
    quantity            DECIMAL(14,3) NOT NULL,
    delivered_quantity  DECIMAL(14,3) NOT NULL DEFAULT 0,
    unit_price          DECIMAL(14,2) NOT NULL DEFAULT 0,
    discount            DECIMAL(5,2)  NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_rl_reservation (reservation_id),
    KEY idx_rl_product (product_id),
    CONSTRAINT fk_rl_reservation FOREIGN KEY (reservation_id) REFERENCES reservations (id) ON DELETE CASCADE,
    CONSTRAINT fk_rl_product FOREIGN KEY (product_id) REFERENCES products (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO reservation_lines (reservation_id, product_id, quantity, delivered_quantity, unit_price)
SELECT id, product_id, quantity, IF(status = 'delivered', quantity, 0), unit_price FROM reservations;

-- Paiements : acompte à la réservation, versement à la livraison, solde…
CREATE TABLE reservation_payments (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    reservation_id  INT UNSIGNED  NOT NULL,
    paid_on         DATE          NOT NULL,
    amount          DECIMAL(14,2) NOT NULL,
    method          ENUM('cash','mobile','bank','cheque','other') NOT NULL DEFAULT 'cash',
    reference       VARCHAR(60)   NULL,
    created_by      INT UNSIGNED  NULL,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rp_reservation (reservation_id),
    KEY idx_rp_date (paid_on),
    CONSTRAINT fk_rp_reservation FOREIGN KEY (reservation_id) REFERENCES reservations (id) ON DELETE CASCADE,
    CONSTRAINT fk_rp_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO reservation_payments (reservation_id, paid_on, amount, method, created_by)
SELECT id, paid_on, ROUND(quantity * unit_price, 2), 'cash', created_by FROM reservations WHERE paid_on IS NOT NULL AND quantity * unit_price > 0;

-- En-tête : référence du client, livraison prévue, taux de taxe, total TTC et montant déjà payé (tenus par le service).
-- paid_on reste la date à laquelle la réservation a été soldée (NULL tant qu'il reste à payer).
ALTER TABLE reservations
    ADD COLUMN customer_ref VARCHAR(60)   NULL AFTER customer_id,
    ADD COLUMN due_on       DATE          NULL AFTER reserved_on,
    ADD COLUMN tax_rate     DECIMAL(5,2)  NOT NULL DEFAULT 0 AFTER due_on,
    ADD COLUMN total        DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER tax_rate,
    ADD COLUMN paid_amount  DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER total;

UPDATE reservations SET total = ROUND(quantity * unit_price, 2), paid_amount = IF(paid_on IS NULL, 0, ROUND(quantity * unit_price, 2));

ALTER TABLE reservations DROP FOREIGN KEY fk_res_product;
ALTER TABLE reservations DROP FOREIGN KEY fk_res_movement;
ALTER TABLE reservations
    DROP INDEX idx_res_status_product,
    DROP COLUMN product_id,
    DROP COLUMN quantity,
    DROP COLUMN unit_price,
    DROP COLUMN movement_id,
    ADD KEY idx_res_status (status, reserved_on);

-- Factures : une par réservation, numérotée sans trou (FAC-AAAA-0001). Elle reprend les lignes et les totaux de la
-- réservation, qui ne changent plus ; les paiements de la réservation sont ceux de la facture.
CREATE TABLE invoices (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    reference       VARCHAR(20)  NOT NULL,
    reservation_id  INT UNSIGNED NOT NULL,
    invoiced_on     DATE         NOT NULL,
    due_on          DATE         NULL,
    created_by      INT UNSIGNED NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_inv_reference (reference),
    UNIQUE KEY uq_inv_reservation (reservation_id),
    KEY idx_inv_date (invoiced_on),
    CONSTRAINT fk_inv_reservation FOREIGN KEY (reservation_id) REFERENCES reservations (id),
    CONSTRAINT fk_inv_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
