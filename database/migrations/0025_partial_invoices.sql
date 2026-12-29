-- Factures partielles, numérotées d'après leur facture (FAC-2026-0001-1, FAC-2026-0001-2…) : un document par versement qui ne règle pas toute la facture d'un coup. Il fige ce
-- qui était dû, déjà payé et versé ce jour-là, avec les articles et le client du moment (snapshot, JSON). Ce n'est pas une
-- vente : aucun total, rapport ni TVA ne le compte. Les versements existants reçoivent le leur, au total actuel de leur
-- facture. Migration additive.

CREATE TABLE partial_invoices (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    reference       VARCHAR(32)   NOT NULL,
    payment_id      INT UNSIGNED  NOT NULL,
    reservation_id  INT UNSIGNED  NOT NULL,
    total           DECIMAL(14,2) NOT NULL,
    paid_before     DECIMAL(14,2) NOT NULL,
    amount          DECIMAL(14,2) NOT NULL,
    balance         DECIMAL(14,2) NOT NULL,
    snapshot        LONGTEXT      NOT NULL,
    created_by      INT UNSIGNED  NULL,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pi_reference (reference),
    UNIQUE KEY uq_pi_payment (payment_id),
    KEY idx_pi_reservation (reservation_id),
    CONSTRAINT fk_pi_payment FOREIGN KEY (payment_id) REFERENCES reservation_payments (id) ON DELETE CASCADE,
    CONSTRAINT fk_pi_reservation FOREIGN KEY (reservation_id) REFERENCES reservations (id) ON DELETE CASCADE,
    CONSTRAINT fk_pi_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET SESSION group_concat_max_len = 16777216;

INSERT INTO partial_invoices (reference, payment_id, reservation_id, total, paid_before, amount, balance, snapshot, created_by, created_at)
SELECT CONCAT(i.reference, '-', ROW_NUMBER() OVER (PARTITION BY x.reservation_id ORDER BY x.paid_on, x.id)),
       x.id, x.reservation_id, r.total, x.cumul - x.amount, x.amount, r.total - x.cumul,
       CONCAT('{"invoice":', JSON_QUOTE(i.reference), ',"reservation":', JSON_QUOTE(r.reference),
              ',"customer_ref":', COALESCE(JSON_QUOTE(r.customer_ref), 'null'), ',"warehouse":', JSON_QUOTE(w.name),
              ',"customer":', JSON_OBJECT('customer_name', c.name, 'customer_contact', c.contact, 'customer_phone', c.phone, 'customer_address', c.address),
              ',"lines":[', COALESCE((SELECT GROUP_CONCAT(JSON_OBJECT('sku', p.sku, 'product_name', p.name, 'unit', p.unit, 'unit_price', l.unit_price,
                    'discount', l.discount, 'tax_rate', l.tax_rate, 'returned_quantity', l.returned_quantity, 'billed', l.quantity - l.returned_quantity,
                    'line_total', ROUND((l.quantity - l.returned_quantity) * l.unit_price * (1 - l.discount / 100), 2)) ORDER BY l.id SEPARATOR ',')
                  FROM reservation_lines l JOIN products p ON p.id = l.product_id WHERE l.reservation_id = r.id), ''),
              '],"previous":[', COALESCE((SELECT GROUP_CONCAT(JSON_OBJECT('paid_on', y.paid_on, 'method', y.method, 'reference', y.reference, 'amount', y.amount)
                    ORDER BY y.paid_on, y.id SEPARATOR ',')
                  FROM reservation_payments y WHERE y.reservation_id = r.id AND (y.paid_on < x.paid_on OR (y.paid_on = x.paid_on AND y.id < x.id))), ''), ']}'),
       x.created_by, x.created_at
  FROM (SELECT y.*, SUM(y.amount) OVER (PARTITION BY y.reservation_id ORDER BY y.paid_on, y.id) AS cumul FROM reservation_payments y) x
  JOIN reservations r ON r.id = x.reservation_id
  JOIN invoices i ON i.reservation_id = r.id
  JOIN customers c ON c.id = r.customer_id
  JOIN warehouses w ON w.id = r.warehouse_id
 WHERE NOT (x.cumul = x.amount AND x.amount >= r.total);
