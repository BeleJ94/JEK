-- Utilisateurs et rôles : admin = Direction, manager = Gestionnaire de stock, clerk = Magasinier, viewer = Consultation
CREATE TABLE users (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    email          VARCHAR(190) NOT NULL,
    password_hash  VARCHAR(255) NOT NULL,
    first_name     VARCHAR(80)  NOT NULL,
    last_name      VARCHAR(80)  NOT NULL,
    role           ENUM('admin','manager','clerk','viewer') NOT NULL DEFAULT 'viewer',
    locale         CHAR(2)      NOT NULL DEFAULT 'fr',
    is_active      TINYINT(1)   NOT NULL DEFAULT 1,
    failed_logins  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    locked_until   DATETIME     NULL,
    last_login_at  DATETIME     NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
