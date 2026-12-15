-- Transfert de facture pour encaissement : une facture d'un site (dépôt de livraison, ex. Lubumbashi) peut être confiée à
-- un compte de trésorerie d'un autre site (ex. Caisse 1 de Kinshasa) où le client vient payer. Ce site voit alors la
-- facture et l'encaisse ; l'argent entre dans ce compte. Le site d'origine garde la facture et peut reprendre le transfert.
-- Migration additive : aucune donnée existante n'est modifiée.

ALTER TABLE invoices
    ADD COLUMN collect_account_id INT UNSIGNED NULL AFTER due_on,
    ADD COLUMN collect_note VARCHAR(255) NULL AFTER collect_account_id,
    ADD COLUMN collect_by INT UNSIGNED NULL AFTER collect_note,
    ADD COLUMN collect_at DATETIME NULL AFTER collect_by,
    ADD KEY idx_inv_collect (collect_account_id),
    ADD CONSTRAINT fk_inv_collect_account FOREIGN KEY (collect_account_id) REFERENCES treasury_accounts (id),
    ADD CONSTRAINT fk_inv_collect_user FOREIGN KEY (collect_by) REFERENCES users (id) ON DELETE SET NULL;
