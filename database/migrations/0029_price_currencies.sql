-- Prix et coûts saisis en francs ou en euros. Le dollar reste la base des calculs :
--  - article : price reste le prix en dollars (recalculé à chaque nouveau taux) ; price_amount est le prix fixé dans price_currency ;
--  - ligne de réservation / facture : prix et taux figés à la date de la réservation ;
--  - commande fournisseur : monnaie et taux figés à la date de la commande ;
--  - entrée de stock : coût saisi dans sa monnaie, converti au taux du jour de l'entrée.
-- Six décimales : 500 FC font 0,178571 $, pas 0,18 $.
ALTER TABLE products
    MODIFY price DECIMAL(14,6) NULL,
    ADD COLUMN price_currency CHAR(3) NOT NULL DEFAULT 'USD' AFTER price,
    ADD COLUMN price_amount DECIMAL(14,2) NULL AFTER price_currency;

ALTER TABLE reservation_lines
    MODIFY unit_price DECIMAL(14,6) NOT NULL DEFAULT 0,
    ADD COLUMN price_currency CHAR(3) NOT NULL DEFAULT 'USD' AFTER unit_price,
    ADD COLUMN price_amount DECIMAL(14,2) NULL AFTER price_currency,
    ADD COLUMN price_rate DECIMAL(18,6) NULL AFTER price_amount;

ALTER TABLE purchase_orders
    ADD COLUMN currency CHAR(3) NOT NULL DEFAULT 'USD' AFTER notes,
    ADD COLUMN rate DECIMAL(18,6) NULL AFTER currency;

ALTER TABLE purchase_order_lines
    MODIFY unit_cost DECIMAL(14,6) NOT NULL,
    ADD COLUMN cost_amount DECIMAL(14,4) NULL AFTER unit_cost;

ALTER TABLE stock_movements
    ADD COLUMN cost_currency CHAR(3) NULL AFTER unit_cost,
    ADD COLUMN cost_amount DECIMAL(14,4) NULL AFTER cost_currency;
