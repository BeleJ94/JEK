-- Trésorerie : comptes (caisse, mobile money, banque), mouvements numérotés TR-AAAA-0001 et clôtures de caisse CL-AAAA-0001.
-- Un mouvement ne se modifie pas : une erreur se corrige par un mouvement inverse. amount est signé (+ entrée, − sortie) ;
-- balance_after est le solde du compte après le mouvement, dans l'ordre d'enregistrement (comme le stock).

CREATE TABLE treasury_accounts (
    id               INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    code             VARCHAR(10)   NOT NULL,
    name             VARCHAR(80)   NOT NULL,
    kind             ENUM('cash','mobile','bank') NOT NULL,
    number           VARCHAR(60)   NULL,
    opening_balance  DECIMAL(14,2) NOT NULL DEFAULT 0,
    opened_on        DATE          NOT NULL,
    balance          DECIMAL(14,2) NOT NULL DEFAULT 0,
    is_active        TINYINT(1)    NOT NULL DEFAULT 1,
    created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ta_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cash_closings (
    id           INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    reference    VARCHAR(20)   NOT NULL,
    account_id   INT UNSIGNED  NOT NULL,
    closed_on    DATE          NOT NULL,
    expected     DECIMAL(14,2) NOT NULL,
    counted      DECIMAL(14,2) NOT NULL,
    difference   DECIMAL(14,2) NOT NULL,
    notes        VARCHAR(255)  NULL,
    created_by   INT UNSIGNED  NULL,
    created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cc_reference (reference),
    UNIQUE KEY uq_cc_day (account_id, closed_on),
    CONSTRAINT fk_cc_account FOREIGN KEY (account_id) REFERENCES treasury_accounts (id),
    CONSTRAINT fk_cc_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE treasury_movements (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    reference       VARCHAR(20)   NOT NULL,
    account_id      INT UNSIGNED  NOT NULL,
    type            ENUM('in','out','transfer_in','transfer_out','adjust') NOT NULL,
    category        VARCHAR(30)   NOT NULL,
    amount          DECIMAL(14,2) NOT NULL,
    balance_after   DECIMAL(14,2) NOT NULL,
    moved_on        DATE          NOT NULL,
    label           VARCHAR(160)  NULL,
    counterpart     VARCHAR(120)  NULL,
    document        VARCHAR(60)   NULL,
    supplier_id     INT UNSIGNED  NULL,
    reservation_id  INT UNSIGNED  NULL,
    payment_id      INT UNSIGNED  NULL,
    linked_id       BIGINT UNSIGNED NULL,
    closing_id      INT UNSIGNED  NULL,
    proof_file      VARCHAR(80)   NULL,
    proof_name      VARCHAR(255)  NULL,
    proof_mime      VARCHAR(60)   NULL,
    proof_at        DATETIME      NULL,
    proof_by        INT UNSIGNED  NULL,
    created_by      INT UNSIGNED  NULL,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tm_reference (reference),
    UNIQUE KEY uq_tm_payment (payment_id),
    KEY idx_tm_account_date (account_id, moved_on),
    KEY idx_tm_date (moved_on),
    KEY idx_tm_category (category, moved_on),
    CONSTRAINT fk_tm_account FOREIGN KEY (account_id) REFERENCES treasury_accounts (id),
    CONSTRAINT fk_tm_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE SET NULL,
    CONSTRAINT fk_tm_reservation FOREIGN KEY (reservation_id) REFERENCES reservations (id) ON DELETE SET NULL,
    CONSTRAINT fk_tm_payment FOREIGN KEY (payment_id) REFERENCES reservation_payments (id) ON DELETE SET NULL,
    CONSTRAINT fk_tm_closing FOREIGN KEY (closing_id) REFERENCES cash_closings (id) ON DELETE SET NULL,
    CONSTRAINT fk_tm_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_tm_proof_by FOREIGN KEY (proof_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Comptes de départ (renommables par la Direction), ouverts à la date du premier paiement client connu.
INSERT INTO treasury_accounts (code, name, kind, opened_on)
SELECT x.code, x.name, x.kind, COALESCE((SELECT MIN(paid_on) FROM reservation_payments), CURDATE())
  FROM (SELECT 'CAISSE' AS code, 'Caisse principale' AS name, 'cash' AS kind, 1 AS o
        UNION ALL SELECT 'MOMO', 'Mobile money', 'mobile', 2
        UNION ALL SELECT 'BANQUE', 'Banque', 'bank', 3) x
 ORDER BY x.o;

-- Reprise des paiements clients déjà enregistrés : espèces et « autre » en caisse, mobile money, virement et chèque en banque.
INSERT INTO treasury_movements (reference, account_id, type, category, amount, balance_after, moved_on, label, counterpart, reservation_id, payment_id, created_by, created_at)
SELECT CONCAT('TR-', YEAR(p.paid_on), '-', LPAD(ROW_NUMBER() OVER (PARTITION BY YEAR(p.paid_on) ORDER BY p.paid_on, p.id), 4, '0')),
       a.id, 'in', 'customer_payment', p.amount,
       SUM(p.amount) OVER (PARTITION BY a.id ORDER BY p.paid_on, p.id),
       p.paid_on, CONCAT(r.reference, IF(p.reference IS NULL OR p.reference = '', '', CONCAT(' · ', p.reference))), c.name,
       p.reservation_id, p.id, p.created_by, p.created_at
  FROM reservation_payments p
  JOIN reservations r ON r.id = p.reservation_id
  JOIN customers c ON c.id = r.customer_id
  JOIN treasury_accounts a ON a.code = CASE p.method WHEN 'mobile' THEN 'MOMO' WHEN 'bank' THEN 'BANQUE' WHEN 'cheque' THEN 'BANQUE' ELSE 'CAISSE' END;

UPDATE treasury_accounts a
   SET a.balance = a.opening_balance + COALESCE((SELECT SUM(m.amount) FROM treasury_movements m WHERE m.account_id = a.id), 0);
