-- Trésorerie, deuxième étape : détail du comptage de caisse par coupure et échéancier (sorties et entrées planifiées).
-- Migration additive : aucune donnée existante n'est modifiée.

-- Billetage de la clôture : {"20000": 512, "10000": 300, ...} (coupure => nombre). NULL si le montant a été saisi directement.
ALTER TABLE cash_closings ADD COLUMN IF NOT EXISTS denominations TEXT NULL AFTER counted;

-- Échéancier : loyer, salaires, échéance fournisseur, apport attendu… Une ligne « réglée » est reliée au mouvement qui l'a payée ;
-- une ligne mensuelle crée l'échéance du mois suivant quand elle est réglée.
CREATE TABLE treasury_planned (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    direction    ENUM('in','out') NOT NULL,
    category     VARCHAR(30)  NOT NULL,
    label        VARCHAR(160) NOT NULL,
    counterpart  VARCHAR(120) NULL,
    amount       DECIMAL(14,2) NOT NULL,
    due_on       DATE         NOT NULL,
    account_id   INT UNSIGNED NULL,
    recurrence   ENUM('none','monthly') NOT NULL DEFAULT 'none',
    movement_id  BIGINT UNSIGNED NULL,
    settled_on   DATE         NULL,
    created_by   INT UNSIGNED NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_planned_due (movement_id, due_on),
    CONSTRAINT fk_planned_account FOREIGN KEY (account_id) REFERENCES treasury_accounts (id),
    CONSTRAINT fk_planned_movement FOREIGN KEY (movement_id) REFERENCES treasury_movements (id),
    CONSTRAINT fk_planned_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
