-- Rôle « Financier » : tous les chiffres (coûts, prix, factures, paiements, rapports), sans toucher au stock.
ALTER TABLE users MODIFY role ENUM('admin','manager','clerk','viewer','finance') NOT NULL DEFAULT 'viewer';
