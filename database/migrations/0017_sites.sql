-- Sites : un site (ville, agence) regroupe un ou plusieurs dépôts. Le stock d'un site est la somme de ses dépôts.
-- Les dépôts existants sont rattachés au site « Siège », créé ici ; aucune donnée n'est modifiée par ailleurs.
-- user_sites : sites accessibles à un utilisateur. Sans ligne, l'utilisateur voit tous les sites ; la Direction et
-- l'Audit voient toujours tous les sites (App\Security\SiteScope).

CREATE TABLE sites (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    code        VARCHAR(10)  NOT NULL,
    name        VARCHAR(80)  NOT NULL,
    city        VARCHAR(80)  NULL,
    address     VARCHAR(255) NULL,
    is_active   TINYINT(1)   NOT NULL DEFAULT 1,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sites_code (code),
    UNIQUE KEY uq_sites_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO sites (code, name) VALUES ('SIEGE', 'Siège');

ALTER TABLE warehouses ADD COLUMN site_id INT UNSIGNED NULL AFTER id;
UPDATE warehouses SET site_id = (SELECT id FROM sites WHERE code = 'SIEGE');
ALTER TABLE warehouses
    MODIFY site_id INT UNSIGNED NOT NULL,
    ADD KEY idx_warehouses_site (site_id),
    ADD CONSTRAINT fk_warehouses_site FOREIGN KEY (site_id) REFERENCES sites (id);

CREATE TABLE user_sites (
    user_id  INT UNSIGNED NOT NULL,
    site_id  INT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, site_id),
    KEY idx_us_site (site_id),
    CONSTRAINT fk_us_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_us_site FOREIGN KEY (site_id) REFERENCES sites (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
