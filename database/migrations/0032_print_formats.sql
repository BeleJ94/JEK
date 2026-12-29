-- Impression sur imprimante à ticket (POS) : format proposé pour les documents d'une caisse ou d'un dépôt, message de bas
-- de ticket, et ouverture de l'impression dès qu'un paiement est enregistré (caisses). Par défaut : A4, comme avant.
ALTER TABLE treasury_accounts
    ADD COLUMN print_format ENUM('a4','80','58') NOT NULL DEFAULT 'a4',
    ADD COLUMN print_message VARCHAR(200) NULL,
    ADD COLUMN print_auto TINYINT(1) NOT NULL DEFAULT 0;

ALTER TABLE warehouses
    ADD COLUMN print_format ENUM('a4','80','58') NOT NULL DEFAULT 'a4',
    ADD COLUMN print_message VARCHAR(200) NULL;
