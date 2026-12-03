-- État de la marchandise : bon état (vendable) ou mauvais état (abîmé, périmé…).
-- stock_levels.quantity = quantité en bon état ; bad_quantity = quantité en mauvais état. Le stock physique est leur somme.
-- reserved_quantity = part du bon état retenue pour des clients (réservations ouvertes) ; disponible = quantity − reserved_quantity.
ALTER TABLE stock_levels
    ADD COLUMN reserved_quantity DECIMAL(14,3) NOT NULL DEFAULT 0 AFTER quantity,
    ADD COLUMN bad_quantity DECIMAL(14,3) NOT NULL DEFAULT 0 AFTER reserved_quantity;

-- Mouvements : state = état du stock touché ; balance_after = stock de cet état dans warehouse_id après le mouvement.
--   downgrade : déclassement, du bon vers le mauvais état, dans warehouse_id     quantity > 0, state = 'bad'
--   restore   : remise en état, du mauvais vers le bon état, dans warehouse_id   quantity > 0, state = 'bad'
ALTER TABLE stock_movements
    MODIFY type ENUM('in','out','transfer','adjust','downgrade','restore') NOT NULL,
    ADD COLUMN state ENUM('good','bad') NOT NULL DEFAULT 'good' AFTER type,
    ADD KEY idx_sm_state_date (state, moved_on);
