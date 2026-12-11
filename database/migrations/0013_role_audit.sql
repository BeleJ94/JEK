-- Rôle « Audit » : lecture seule de tout et audit des mouvements de stock (/audit), sans rien enregistrer.
ALTER TABLE users MODIFY role ENUM('admin','manager','clerk','viewer','finance','audit') NOT NULL DEFAULT 'viewer';
