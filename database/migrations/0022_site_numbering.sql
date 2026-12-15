-- Préfixe de site sur les numéros : quand le réglage « site_prefix » est actif, les nouveaux documents portent le code du
-- site et sont numérotés par site : FAC-LSH-2026-0001, BL-KIN-2026-0001, TR-LSH-2026-0001… Les numéros existants ne
-- changent pas. Les colonnes de numéro passent à 32 caractères (code de site jusqu'à 10). Migration additive.

CREATE TABLE app_settings (
    name        VARCHAR(40)  NOT NULL,
    value       VARCHAR(255) NULL,
    updated_by  INT UNSIGNED NULL,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (name),
    CONSTRAINT fk_settings_user FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO app_settings (name, value) VALUES ('site_prefix', '0');

ALTER TABLE stock_movements  MODIFY reference VARCHAR(32) NOT NULL;
ALTER TABLE reservations     MODIFY reference VARCHAR(32) NOT NULL;
ALTER TABLE invoices         MODIFY reference VARCHAR(32) NOT NULL;
ALTER TABLE deliveries       MODIFY reference VARCHAR(32) NOT NULL;
ALTER TABLE credit_notes     MODIFY reference VARCHAR(32) NOT NULL;
ALTER TABLE stock_vouchers   MODIFY reference VARCHAR(32) NOT NULL;
ALTER TABLE cash_closings    MODIFY reference VARCHAR(32) NOT NULL;
ALTER TABLE treasury_movements MODIFY reference VARCHAR(32) NOT NULL;
ALTER TABLE site_transfers   MODIFY reference VARCHAR(32) NOT NULL;
