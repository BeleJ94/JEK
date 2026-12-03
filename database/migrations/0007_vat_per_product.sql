-- TVA réglée article par article : chaque article dit si la TVA s'applique et à quel taux.
-- La ligne de réservation garde le taux appliqué le jour de la saisie ; le taux unique de l'en-tête disparaît.

ALTER TABLE products
    ADD COLUMN tax_enabled TINYINT(1)   NOT NULL DEFAULT 0 AFTER price,
    ADD COLUMN tax_rate    DECIMAL(5,2) NOT NULL DEFAULT 16.00 AFTER tax_enabled;

ALTER TABLE reservation_lines
    ADD COLUMN tax_rate DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER discount;

UPDATE reservation_lines l JOIN reservations r ON r.id = l.reservation_id SET l.tax_rate = r.tax_rate;

ALTER TABLE reservations DROP COLUMN tax_rate;
