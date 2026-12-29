-- Contrôle des entrées et des retours.
--  - une demande du dépôt (stock_requests) porte désormais sur une sortie ou sur une entrée hors achat ;
--  - un retour client constaté par le dépôt attend le Financier ou la Direction (return_requests) : le stock, l'avoir et la
--    dette du client ne changent qu'à l'accord, qui crée l'avoir (credit_note_id).
ALTER TABLE stock_requests
    ADD COLUMN type ENUM('out','in') NOT NULL DEFAULT 'out' AFTER reference;

CREATE TABLE return_requests (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    reference VARCHAR(40) NOT NULL,
    reservation_id INT UNSIGNED NOT NULL,
    status ENUM('pending','approved','refused','cancelled') NOT NULL DEFAULT 'pending',
    state ENUM('good','bad') NOT NULL DEFAULT 'good',
    reason VARCHAR(255) NOT NULL,
    returned_on DATE NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_by INT UNSIGNED NULL,
    decided_at DATETIME NULL,
    decision_note VARCHAR(255) NULL,
    credit_note_id INT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_rrq_reference (reference),
    KEY idx_rrq_status (status, id),
    CONSTRAINT fk_rrq_reservation FOREIGN KEY (reservation_id) REFERENCES reservations (id) ON DELETE CASCADE,
    CONSTRAINT fk_rrq_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_rrq_decider FOREIGN KEY (decided_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_rrq_credit FOREIGN KEY (credit_note_id) REFERENCES credit_notes (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE return_request_lines (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id INT UNSIGNED NOT NULL,
    line_id INT UNSIGNED NOT NULL,
    quantity DECIMAL(14,3) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_rrl_line (request_id, line_id),
    CONSTRAINT fk_rrl_request FOREIGN KEY (request_id) REFERENCES return_requests (id) ON DELETE CASCADE,
    CONSTRAINT fk_rrl_line FOREIGN KEY (line_id) REFERENCES reservation_lines (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
