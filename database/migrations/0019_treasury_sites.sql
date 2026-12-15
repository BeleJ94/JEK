-- Trésorerie par site : chaque compte (caisse, mobile money, banque) et chaque échéance appartient à un site.
-- Les comptes et échéances existants sont rattachés au premier site (le Siège). Migration additive.
-- Un virement peut aller vers un compte d'un autre site : la sortie est vue par le site d'origine, l'entrée par le site
-- qui reçoit (App\Services\TreasuryService::transfer).

ALTER TABLE treasury_accounts ADD COLUMN site_id INT UNSIGNED NULL AFTER id;
UPDATE treasury_accounts SET site_id = (SELECT MIN(id) FROM sites);
ALTER TABLE treasury_accounts
    MODIFY site_id INT UNSIGNED NOT NULL,
    ADD KEY idx_ta_site (site_id),
    ADD CONSTRAINT fk_ta_site FOREIGN KEY (site_id) REFERENCES sites (id);

ALTER TABLE treasury_planned ADD COLUMN site_id INT UNSIGNED NULL AFTER id;
UPDATE treasury_planned p LEFT JOIN treasury_accounts a ON a.id = p.account_id
   SET p.site_id = COALESCE(a.site_id, (SELECT MIN(id) FROM sites));
ALTER TABLE treasury_planned
    MODIFY site_id INT UNSIGNED NOT NULL,
    ADD KEY idx_tp_site (site_id),
    ADD CONSTRAINT fk_tp_site FOREIGN KEY (site_id) REFERENCES sites (id);
