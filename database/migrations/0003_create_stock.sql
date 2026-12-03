-- Référentiel : catégories d'articles, dépôts, fournisseurs
CREATE TABLE categories (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(80)  NOT NULL,
    is_active   TINYINT(1)   NOT NULL DEFAULT 1,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_categories_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE warehouses (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    code        VARCHAR(10)  NOT NULL,
    name        VARCHAR(80)  NOT NULL,
    city        VARCHAR(80)  NULL,
    is_active   TINYINT(1)   NOT NULL DEFAULT 1,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_warehouses_code (code),
    UNIQUE KEY uq_warehouses_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO warehouses (code, name) VALUES ('DP', 'Dépôt principal');

CREATE TABLE suppliers (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(120) NOT NULL,
    contact     VARCHAR(120) NULL,
    phone       VARCHAR(30)  NULL,
    email       VARCHAR(190) NULL,
    address     VARCHAR(255) NULL,
    notes       VARCHAR(500) NULL,
    is_active   TINYINT(1)   NOT NULL DEFAULT 1,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_suppliers_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Articles. cost = coût unitaire moyen pondéré, recalculé à chaque entrée valorisée.
CREATE TABLE products (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    sku              VARCHAR(40)  NOT NULL,
    name             VARCHAR(150) NOT NULL,
    category_id      INT UNSIGNED NULL,
    unit             VARCHAR(20)  NOT NULL DEFAULT 'pièce',
    barcode          VARCHAR(60)  NULL,
    cost             DECIMAL(14,4) NOT NULL DEFAULT 0,
    price            DECIMAL(14,2) NULL,
    alert_threshold  DECIMAL(14,3) NOT NULL DEFAULT 0,
    notes            VARCHAR(500) NULL,
    is_active        TINYINT(1)   NOT NULL DEFAULT 1,
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_products_sku (sku),
    UNIQUE KEY uq_products_barcode (barcode),
    KEY idx_products_category (category_id),
    KEY idx_products_name (name),
    CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Niveau de stock d'un article dans un dépôt : tenu à jour par chaque mouvement, dans la même transaction.
CREATE TABLE stock_levels (
    product_id    INT UNSIGNED NOT NULL,
    warehouse_id  INT UNSIGNED NOT NULL,
    quantity      DECIMAL(14,3) NOT NULL DEFAULT 0,
    updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (product_id, warehouse_id),
    KEY idx_sl_warehouse (warehouse_id),
    CONSTRAINT fk_sl_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE,
    CONSTRAINT fk_sl_warehouse FOREIGN KEY (warehouse_id) REFERENCES warehouses (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mouvements de stock (ajout seul : une erreur se corrige par un mouvement inverse ou un ajustement).
--   in       : entrée dans warehouse_id                         quantity > 0
--   out      : sortie de warehouse_id                           quantity > 0
--   transfer : de warehouse_id vers to_warehouse_id             quantity > 0
--   adjust   : écart d'inventaire dans warehouse_id             quantity = écart signé (stock compté − stock théorique)
-- balance_after : stock de l'article dans warehouse_id après le mouvement.
CREATE TABLE stock_movements (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    reference        VARCHAR(20)  NOT NULL,
    type             ENUM('in','out','transfer','adjust') NOT NULL,
    reason           VARCHAR(20)  NOT NULL,
    product_id       INT UNSIGNED NOT NULL,
    warehouse_id     INT UNSIGNED NOT NULL,
    to_warehouse_id  INT UNSIGNED NULL,
    quantity         DECIMAL(14,3) NOT NULL,
    unit_cost        DECIMAL(14,4) NULL,
    balance_after    DECIMAL(14,3) NOT NULL,
    supplier_id      INT UNSIGNED NULL,
    document         VARCHAR(60)  NULL,
    moved_on         DATE         NOT NULL,
    notes            VARCHAR(255) NULL,
    created_by       INT UNSIGNED NULL,
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sm_reference (reference),
    KEY idx_sm_product_date (product_id, moved_on),
    KEY idx_sm_warehouse_date (warehouse_id, moved_on),
    KEY idx_sm_date (moved_on),
    KEY idx_sm_type_date (type, moved_on),
    CONSTRAINT fk_sm_product FOREIGN KEY (product_id) REFERENCES products (id),
    CONSTRAINT fk_sm_warehouse FOREIGN KEY (warehouse_id) REFERENCES warehouses (id),
    CONSTRAINT fk_sm_to_warehouse FOREIGN KEY (to_warehouse_id) REFERENCES warehouses (id),
    CONSTRAINT fk_sm_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE SET NULL,
    CONSTRAINT fk_sm_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
