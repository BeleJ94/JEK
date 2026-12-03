-- Bons de livraison : chaque remise de marchandise devient un document numéroté (BL-AAAA-0001) avec ses lignes.
-- Retours clients : un avoir numéroté (AV-AAAA-0001) reprend de la marchandise livrée et diminue le total dû.

CREATE TABLE deliveries (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    reference       VARCHAR(20)  NOT NULL,
    reservation_id  INT UNSIGNED NOT NULL,
    delivered_on    DATE         NOT NULL,
    created_by      INT UNSIGNED NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_del_reference (reference),
    KEY idx_del_reservation (reservation_id),
    CONSTRAINT fk_del_reservation FOREIGN KEY (reservation_id) REFERENCES reservations (id),
    CONSTRAINT fk_del_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE delivery_lines (
    id           INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    delivery_id  INT UNSIGNED  NOT NULL,
    line_id      INT UNSIGNED  NOT NULL,
    quantity     DECIMAL(14,3) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_dl_delivery (delivery_id),
    CONSTRAINT fk_dl_delivery FOREIGN KEY (delivery_id) REFERENCES deliveries (id) ON DELETE CASCADE,
    CONSTRAINT fk_dl_line FOREIGN KEY (line_id) REFERENCES reservation_lines (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reprise des livraisons déjà faites : un bon par réservation et par jour de sortie (pièce = référence de la réservation).
INSERT INTO deliveries (reference, reservation_id, delivered_on, created_by, created_at)
SELECT CONCAT('BL-', YEAR(d.moved_on), '-', LPAD(ROW_NUMBER() OVER (PARTITION BY YEAR(d.moved_on) ORDER BY d.moved_on, d.first_id), 4, '0')),
       d.reservation_id, d.moved_on, d.created_by, d.created_at
  FROM (SELECT r.id AS reservation_id, m.moved_on, MIN(m.id) AS first_id, MIN(m.created_by) AS created_by, MIN(m.created_at) AS created_at
          FROM stock_movements m JOIN reservations r ON r.reference = m.document
         WHERE m.type = 'out' AND m.reason = 'sale'
         GROUP BY r.id, m.moved_on) d;

INSERT INTO delivery_lines (delivery_id, line_id, quantity)
SELECT d.id, l.id, SUM(m.quantity)
  FROM stock_movements m
  JOIN reservations r ON r.reference = m.document
  JOIN deliveries d ON d.reservation_id = r.id AND d.delivered_on = m.moved_on
  JOIN reservation_lines l ON l.reservation_id = r.id AND l.product_id = m.product_id
 WHERE m.type = 'out' AND m.reason = 'sale'
 GROUP BY d.id, l.id;

-- Retours : quantité reprise sur chaque ligne ; le montant facturé d'une ligne porte sur quantity - returned_quantity.
ALTER TABLE reservation_lines
    ADD COLUMN returned_quantity DECIMAL(14,3) NOT NULL DEFAULT 0 AFTER delivered_quantity;

CREATE TABLE credit_notes (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    reference       VARCHAR(20)   NOT NULL,
    reservation_id  INT UNSIGNED  NOT NULL,
    returned_on     DATE          NOT NULL,
    reason          VARCHAR(255)  NOT NULL,
    amount          DECIMAL(14,2) NOT NULL DEFAULT 0,
    created_by      INT UNSIGNED  NULL,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cn_reference (reference),
    KEY idx_cn_reservation (reservation_id),
    CONSTRAINT fk_cn_reservation FOREIGN KEY (reservation_id) REFERENCES reservations (id),
    CONSTRAINT fk_cn_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE credit_note_lines (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    credit_note_id  INT UNSIGNED  NOT NULL,
    line_id         INT UNSIGNED  NOT NULL,
    quantity        DECIMAL(14,3) NOT NULL,
    state           ENUM('good', 'bad') NOT NULL DEFAULT 'good',
    amount          DECIMAL(14,2) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_cnl_note (credit_note_id),
    CONSTRAINT fk_cnl_note FOREIGN KEY (credit_note_id) REFERENCES credit_notes (id) ON DELETE CASCADE,
    CONSTRAINT fk_cnl_line FOREIGN KEY (line_id) REFERENCES reservation_lines (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
