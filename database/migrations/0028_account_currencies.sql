-- Caisses et paiements en francs et en euros. Le dollar reste la référence : prix, factures, reste à payer et totaux.
-- Un compte a une seule monnaie, fixée à sa création ; ses mouvements et son solde sont dans cette monnaie. Chaque mouvement
-- garde son équivalent en dollars (amount_usd) et le taux du jour où il a été fait (rate, écrit comme dans exchange_rates ;
-- vide pour un compte en dollars). reservation_payments.amount reste en dollars (ce qui est déduit de la facture) ; received
-- est la somme reçue dans la monnaie du client. L'existant est en dollars. Migration additive.

ALTER TABLE treasury_accounts ADD COLUMN currency CHAR(3) NOT NULL DEFAULT 'USD' AFTER kind;

ALTER TABLE treasury_movements
    ADD COLUMN amount_usd DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER amount,
    ADD COLUMN rate DECIMAL(14,6) NULL AFTER amount_usd;
UPDATE treasury_movements SET amount_usd = amount;

ALTER TABLE reservation_payments
    ADD COLUMN currency CHAR(3) NOT NULL DEFAULT 'USD' AFTER amount,
    ADD COLUMN received DECIMAL(14,2) NULL AFTER currency,
    ADD COLUMN rate DECIMAL(14,6) NULL AFTER received;

ALTER TABLE treasury_planned ADD COLUMN currency CHAR(3) NOT NULL DEFAULT 'USD' AFTER amount;
