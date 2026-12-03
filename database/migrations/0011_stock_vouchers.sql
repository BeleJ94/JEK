-- Bons de stock : un bon justifie un mouvement saisi à la main et réunit tous ses articles
-- (bon d'entrée BE, de sortie BS, de transfert BT, fiche d'inventaire INV, changement d'état BC).
-- Chaque ligne du bon reste un mouvement de stock (stock_movements.voucher_id).
-- Les sorties d'une livraison (bon de livraison BL) et les entrées d'un retour client (avoir AV) n'ont pas de bon de stock.
CREATE TABLE stock_vouchers (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    reference        VARCHAR(20)  NOT NULL,
    type             ENUM('in','out','transfer','adjust','downgrade','restore') NOT NULL,
    state            ENUM('good','bad') NOT NULL DEFAULT 'good',
    reason           VARCHAR(20)  NOT NULL,
    warehouse_id     INT UNSIGNED NOT NULL,
    to_warehouse_id  INT UNSIGNED NULL,
    supplier_id      INT UNSIGNED NULL,
    document         VARCHAR(60)  NULL,
    moved_on         DATE         NOT NULL,
    notes            VARCHAR(255) NULL,
    received_by      VARCHAR(120) NULL,
    signed_file      VARCHAR(80)  NULL,
    signed_name      VARCHAR(255) NULL,
    signed_mime      VARCHAR(60)  NULL,
    signed_at        DATETIME     NULL,
    signed_by        INT UNSIGNED NULL,
    created_by       INT UNSIGNED NULL,
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sv_reference (reference),
    KEY idx_sv_date (moved_on),
    KEY idx_sv_type_date (type, moved_on),
    CONSTRAINT fk_sv_warehouse FOREIGN KEY (warehouse_id) REFERENCES warehouses (id),
    CONSTRAINT fk_sv_to_warehouse FOREIGN KEY (to_warehouse_id) REFERENCES warehouses (id),
    CONSTRAINT fk_sv_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE SET NULL,
    CONSTRAINT fk_sv_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_sv_signed_by FOREIGN KEY (signed_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE stock_movements
    ADD COLUMN voucher_id BIGINT UNSIGNED NULL AFTER reference,
    ADD KEY idx_sm_voucher (voucher_id),
    ADD CONSTRAINT fk_sm_voucher FOREIGN KEY (voucher_id) REFERENCES stock_vouchers (id);

-- Reprise des mouvements existants : un bon par groupe de mouvements de même type, état, motif, dépôt, destination,
-- fournisseur, pièce, date et auteur. Numérotation par préfixe et par année, dans l'ordre des dates.
INSERT INTO stock_vouchers (reference, type, state, reason, warehouse_id, to_warehouse_id, supplier_id, document, moved_on, notes, created_by, created_at)
SELECT CONCAT(g.prefix, '-', g.y, '-', LPAD(g.n, GREATEST(4, CHAR_LENGTH(g.n)), '0')),
       g.type, g.state, g.reason, g.warehouse_id, g.to_warehouse_id, g.supplier_id, g.document, g.moved_on, g.notes, g.created_by, g.created_at
  FROM (
    SELECT x.*, ROW_NUMBER() OVER (PARTITION BY x.prefix, x.y ORDER BY x.moved_on, x.first_id) AS n
      FROM (
        SELECT CASE m.type WHEN 'in' THEN 'BE' WHEN 'out' THEN 'BS' WHEN 'transfer' THEN 'BT' WHEN 'adjust' THEN 'INV' ELSE 'BC' END AS prefix,
               YEAR(m.moved_on) AS y, m.type, m.state, m.reason, m.warehouse_id, m.to_warehouse_id, m.supplier_id, m.document, m.moved_on, m.created_by,
               MIN(m.id) AS first_id, MIN(m.created_at) AS created_at, IF(COUNT(DISTINCT m.notes) = 1, MIN(m.notes), NULL) AS notes
          FROM stock_movements m
         WHERE NOT (m.reason = 'sale' AND COALESCE(m.document, '') LIKE 'RES-%') AND NOT (m.reason = 'return' AND COALESCE(m.document, '') LIKE 'AV-%')
         GROUP BY m.type, m.state, m.reason, m.warehouse_id, m.to_warehouse_id, m.supplier_id, m.document, m.moved_on, m.created_by
      ) x
  ) g
 ORDER BY g.moved_on, g.first_id;

UPDATE stock_movements m
  JOIN stock_vouchers v ON v.type = m.type AND v.state = m.state AND v.reason = m.reason AND v.warehouse_id = m.warehouse_id
       AND v.to_warehouse_id <=> m.to_warehouse_id AND v.supplier_id <=> m.supplier_id AND v.document <=> m.document
       AND v.moved_on = m.moved_on AND v.created_by <=> m.created_by
   SET m.voucher_id = v.id
 WHERE NOT (m.reason = 'sale' AND COALESCE(m.document, '') LIKE 'RES-%') AND NOT (m.reason = 'return' AND COALESCE(m.document, '') LIKE 'AV-%');
