-- Livraison à crédit : une réservation qui n'est pas entièrement payée ne se livre que si le Financier (ou la Direction)
-- l'autorise. credit_at renseigné = autorisée ; vide = la marchandise attend le paiement complet.
-- Migration additive : aucune réservation existante n'est autorisée d'office.

ALTER TABLE reservations
    ADD COLUMN credit_at   DATETIME     NULL AFTER paid_on,
    ADD COLUMN credit_by   INT UNSIGNED NULL AFTER credit_at,
    ADD COLUMN credit_note VARCHAR(255) NULL AFTER credit_by,
    ADD CONSTRAINT fk_res_credit_user FOREIGN KEY (credit_by) REFERENCES users (id) ON DELETE SET NULL;
