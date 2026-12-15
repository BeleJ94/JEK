-- Caisses d'un utilisateur : comptes de trésorerie qu'il tient (ex. le caissier de la Caisse 1).
-- Sans ligne, l'utilisateur voit tous les comptes de ses sites. Avec des lignes, il ne voit en trésorerie que ces comptes
-- et, parmi les factures confiées par un autre site, seulement celles confiées à ces comptes. La Direction et l'Audit
-- voient toujours tout (App\Security\SiteScope). Migration additive.

CREATE TABLE user_accounts (
    user_id     INT UNSIGNED NOT NULL,
    account_id  INT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, account_id),
    KEY idx_ua_account (account_id),
    CONSTRAINT fk_ua_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_ua_account FOREIGN KEY (account_id) REFERENCES treasury_accounts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
