-- Taux de change, saisis par la Direction. Le dollar est la monnaie de référence : tous les montants restent enregistrés
-- en dollars ; un taux ne sert qu'à afficher un équivalent. rate est écrit comme on le dit : CDF = francs pour 1 dollar,
-- EUR = dollars pour 1 euro (App\Domain\Currency). Un taux ne se modifie pas : on en saisit un nouveau, le dernier saisi
-- à la date la plus récente s'applique. Migration additive.

CREATE TABLE exchange_rates (
    id            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    currency      CHAR(3)       NOT NULL,
    rate          DECIMAL(14,6) NOT NULL,
    effective_on  DATE          NOT NULL,
    created_by    INT UNSIGNED  NULL,
    created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_er_currency (currency, effective_on, id),
    CONSTRAINT fk_er_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
