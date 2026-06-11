-- ============================================================
--  MIGRATION TOOLKIT — Fixtures de prueba piloto
--
--  Simula un escenario real:
--    bd_test_origen_core    → módulo principal del sistema legado PHP
--    bd_test_origen_catalog → módulo de catálogos del sistema legado
--    bd_test_destino        → esquema nuevo estilo Laravel
--
--  Ejecutar ANTES de correr:  php artisan mig:test --pilot
--  Limpiar después con:       php artisan mig:test --cleanup
-- ============================================================


-- ============================================================
--  SISTEMA ORIGEN — BD 1: Core de clientes y documentos
-- ============================================================
DROP DATABASE IF EXISTS bd_test_origen_core;
CREATE DATABASE bd_test_origen_core CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE bd_test_origen_core;

-- Tabla de personas (nomenclatura legada, campos abreviados)
CREATE TABLE tbl_per (
  cod_per     INT          NOT NULL,
  tip_doc     CHAR(2)      NOT NULL DEFAULT 'CC',   -- CC, NIT, PA, CE
  num_doc     VARCHAR(20)  NOT NULL,
  pri_nom     VARCHAR(50)  NOT NULL,
  seg_nom     VARCHAR(50)  DEFAULT NULL,
  pri_ape     VARCHAR(50)  NOT NULL,
  seg_ape     VARCHAR(50)  DEFAULT NULL,
  fec_nac     CHAR(8)      DEFAULT NULL,            -- formato YYYYMMDD
  tel_per     VARCHAR(20)  DEFAULT NULL,
  cel_per     VARCHAR(20)  DEFAULT NULL,
  dir_per     VARCHAR(200) DEFAULT NULL,
  eml_per     VARCHAR(100) DEFAULT NULL,
  est_reg     CHAR(1)      NOT NULL DEFAULT 'A',    -- A=Activo, I=Inactivo
  fec_ing     CHAR(8)      NOT NULL,                -- fecha ingreso YYYYMMDD
  usu_cre     VARCHAR(50)  DEFAULT NULL,
  PRIMARY KEY (cod_per),
  UNIQUE KEY uq_doc (tip_doc, num_doc)
) ENGINE=InnoDB;

-- Tabla de tipos de documento (catálogo local)
CREATE TABLE tbl_tip_doc (
  cod_tip   CHAR(2)      NOT NULL,
  des_tip   VARCHAR(50)  NOT NULL,
  PRIMARY KEY (cod_tip)
) ENGINE=InnoDB;

-- Tabla de facturas
CREATE TABLE tbl_fac (
  num_fac     INT           NOT NULL AUTO_INCREMENT,
  cod_per     INT           NOT NULL,
  fec_fac     CHAR(8)       NOT NULL,               -- YYYYMMDD
  val_sub     DECIMAL(14,2) NOT NULL DEFAULT 0,
  val_imp     DECIMAL(14,2) NOT NULL DEFAULT 0,
  val_tot     DECIMAL(14,2) NOT NULL DEFAULT 0,
  est_fac     CHAR(1)       NOT NULL DEFAULT 'P',   -- P=Pendiente, C=Cancelada, A=Anulada
  obs_fac     TEXT          DEFAULT NULL,
  usu_cre     VARCHAR(50)   DEFAULT NULL,
  fec_cre     DATETIME      DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (num_fac),
  KEY idx_per (cod_per)
) ENGINE=InnoDB;

-- Tabla de detalle de factura
CREATE TABLE tbl_det_fac (
  id_det      INT           NOT NULL AUTO_INCREMENT,
  num_fac     INT           NOT NULL,
  cod_pro     INT           NOT NULL,
  can_det     DECIMAL(10,3) NOT NULL DEFAULT 1,
  pre_det     DECIMAL(14,2) NOT NULL,
  des_det     DECIMAL(5,2)  NOT NULL DEFAULT 0,     -- % descuento
  val_det     DECIMAL(14,2) NOT NULL,
  PRIMARY KEY (id_det),
  KEY idx_fac (num_fac),
  KEY idx_pro (cod_pro)
) ENGINE=InnoDB;

-- ──────────────────────────────────────────────────────────────
--  DATOS DE PRUEBA — Sistema origen BD 1
-- ──────────────────────────────────────────────────────────────

INSERT INTO tbl_tip_doc VALUES
  ('CC', 'Cédula de ciudadanía'),
  ('NI', 'NIT'),
  ('PA', 'Pasaporte'),
  ('CE', 'Cédula de extranjería'),
  ('TI', 'Tarjeta de identidad');

INSERT INTO tbl_per (cod_per, tip_doc, num_doc, pri_nom, seg_nom, pri_ape, seg_ape, fec_nac, tel_per, cel_per, dir_per, eml_per, est_reg, fec_ing, usu_cre) VALUES
  (1001, 'CC', '71234567',  'CARLOS',  'ANDRES',  'GOMEZ',    'RAMIREZ',  '19850315', '6042345678', '3001234567', 'CL 50 # 80-20 APTO 301',  'cgomez@email.com',  'A', '20180601', 'admin'),
  (1002, 'CC', '43876543',  'MARIA',   'ELENA',   'LOPEZ',    'VARGAS',   '19920710', '6044567890', '3112345678', 'CR 70 # 45-12',            'mlopez@email.com',  'A', '20190315', 'admin'),
  (1003, 'NI', '900123456', 'EMPRESA', NULL,      'SAS',      NULL,       NULL,       '6041234567', '3201234567', 'AV EL POBLADO # 10-50',   'info@empresa.com',  'A', '20200101', 'admin'),
  (1004, 'CC', '98765432',  'JUAN',    NULL,      'MARTINEZ', 'PEREZ',    '19781220', NULL,         '3009876543', 'CL 10 # 20-30',            'jmartinez@mail.com','A', '20210601', 'admin'),
  (1005, 'CE', 'E123456',   'LAURA',   'SOFIA',   'SMITH',    NULL,       '19950825', '6043456789', '3151234567', 'CR 80 # 30-15 OF 202',    'lsmith@email.com',  'A', '20220315', 'admin'),
  (1006, 'CC', '55544433',  'PEDRO',   'PABLO',   'HERRERA',  'CASTRO',   '19681105', '6042223344', '3102223344', 'CL 33 # 55-66',            NULL,                'I', '20150801', 'admin'),
  (1007, 'CC', '12345678',  'ANA',     'LUCIA',   'TORRES',   'MORA',     '20010214', NULL,         '3207654321', 'CL 80 # 90-12 APTO 5B',   'altorres@mail.com', 'A', '20230101', 'admin'),
  (1008, 'CC', '87654321',  'DIEGO',   NULL,      'SILVA',    'LEON',     '19900630', '6045678901', '3161234567', 'AV LAURELES # 20-40',     'dsilva@corp.com',   'A', '20200601', 'admin'),
  (1009, 'NI', '800987654', 'GRUPO',   NULL,      'LTDA',     NULL,       NULL,       '6047890123', '3181234567', 'CR 43A # 1-50 PISO 3',    'contacto@grupo.com','A', '20170101', 'admin'),
  (1010, 'CC', '32109876',  'SOFIA',   'CAROLINA','MEDINA',   'JIMENEZ',  '19981230', NULL,         '3199876543', 'CL 25 # 43-12',            'scmedina@email.com','A', '20230601', 'admin');

INSERT INTO tbl_fac (num_fac, cod_per, fec_fac, val_sub, val_imp, val_tot, est_fac, obs_fac, usu_cre) VALUES
  (1, 1001, '20240115', 840336.13, 159663.87, 1000000.00, 'C', NULL,             'vendedor1'),
  (2, 1002, '20240116', 420168.07,  79831.93,  500000.00, 'C', NULL,             'vendedor1'),
  (3, 1003, '20240117', 2521008.40, 478991.60, 3000000.00, 'P', 'Cliente VIP',  'vendedor2'),
  (4, 1001, '20240120', 210084.03,  39915.97,  250000.00, 'P', NULL,             'vendedor1'),
  (5, 1005, '20240125', 630252.10, 119747.90,  750000.00, 'A', 'Anulada error', 'vendedor2'),
  (6, 1008, '20240201', 1260504.20, 239495.80, 1500000.00, 'C', NULL,           'vendedor1');

INSERT INTO tbl_det_fac (num_fac, cod_pro, can_det, pre_det, des_det, val_det) VALUES
  (1, 101, 2.000, 420168.07, 0.00,  840336.14),
  (2, 102, 1.000, 420168.07, 0.00,  420168.07),
  (3, 103, 3.000, 840336.13, 0.00, 2521008.39),
  (4, 101, 1.000, 210084.03, 0.00,  210084.03),
  (5, 104, 1.000, 630252.10, 0.00,  630252.10),
  (6, 103, 1.000, 1260504.20, 0.00, 1260504.20);


-- ============================================================
--  SISTEMA ORIGEN — BD 2: Catálogos y productos
-- ============================================================
DROP DATABASE IF EXISTS bd_test_origen_catalog;
CREATE DATABASE bd_test_origen_catalog CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE bd_test_origen_catalog;

-- Categorías de producto
CREATE TABLE cat_pro (
  id_cat    INT          NOT NULL AUTO_INCREMENT,
  nom_cat   VARCHAR(100) NOT NULL,
  des_cat   TEXT         DEFAULT NULL,
  act_cat   TINYINT(1)   NOT NULL DEFAULT 1,
  PRIMARY KEY (id_cat)
) ENGINE=InnoDB;

-- Productos
CREATE TABLE mst_pro (
  cod_pro    INT           NOT NULL,
  id_cat     INT           NOT NULL,
  ref_pro    VARCHAR(50)   DEFAULT NULL,             -- referencia interna
  nom_pro    VARCHAR(200)  NOT NULL,
  des_pro    TEXT          DEFAULT NULL,
  pre_cos    DECIMAL(14,2) NOT NULL DEFAULT 0,       -- precio de costo
  pre_ven    DECIMAL(14,2) NOT NULL DEFAULT 0,       -- precio de venta
  uni_med    VARCHAR(20)   NOT NULL DEFAULT 'UND',   -- unidad de medida
  stk_min    INT           NOT NULL DEFAULT 0,
  stk_act    INT           NOT NULL DEFAULT 0,
  est_pro    CHAR(1)       NOT NULL DEFAULT 'A',
  fec_cre    CHAR(8)       DEFAULT NULL,             -- YYYYMMDD
  PRIMARY KEY (cod_pro),
  KEY idx_cat (id_cat)
) ENGINE=InnoDB;

-- Unidades de medida (catálogo)
CREATE TABLE cat_uni (
  cod_uni   VARCHAR(10)  NOT NULL,
  des_uni   VARCHAR(50)  NOT NULL,
  PRIMARY KEY (cod_uni)
) ENGINE=InnoDB;

-- ──────────────────────────────────────────────────────────────
--  DATOS DE PRUEBA — Sistema origen BD 2
-- ──────────────────────────────────────────────────────────────

INSERT INTO cat_uni VALUES
  ('UND', 'Unidad'),
  ('KG',  'Kilogramo'),
  ('LT',  'Litro'),
  ('MT',  'Metro'),
  ('CJ',  'Caja'),
  ('PAR', 'Par');

INSERT INTO cat_pro (id_cat, nom_cat, des_cat, act_cat) VALUES
  (1, 'Electrónica',    'Dispositivos y accesorios electrónicos', 1),
  (2, 'Papelería',      'Artículos de oficina y papelería',       1),
  (3, 'Servicios',      'Servicios profesionales',                1),
  (4, 'Mantenimiento',  'Servicios de mantenimiento',             0);

INSERT INTO mst_pro (cod_pro, id_cat, ref_pro, nom_pro, des_pro, pre_cos, pre_ven, uni_med, stk_min, stk_act, est_pro, fec_cre) VALUES
  (101, 1, 'ELEC-001', 'Teclado USB mecánico',        'Teclado USB 104 teclas retroiluminado',  200000, 350000, 'UND', 5,  12, 'A', '20220101'),
  (102, 1, 'ELEC-002', 'Mouse inalámbrico ergonómico','Mouse 1600 DPI recargable',               80000,  150000, 'UND', 5,  8,  'A', '20220101'),
  (103, 3, 'SERV-001', 'Consultoría TI hora',         'Hora de consultoría tecnológica',         0,    1500000, 'UND', 0,  0,  'A', '20220101'),
  (104, 2, 'PAP-001',  'Resma papel A4 500 hojas',    'Papel bond blanco 75g',                   8000,   15000,  'CJ', 10, 45, 'A', '20220101'),
  (105, 1, 'ELEC-003', 'Monitor 24 pulgadas FHD',     'Monitor LED 24" Full HD HDMI',           450000, 750000, 'UND', 2,  5,  'A', '20230101'),
  (106, 4, 'MNT-001',  'Mantenimiento preventivo PC', 'Mantenimiento preventivo por equipo',    50000,  120000, 'UND', 0,  0,  'I', '20210101');


-- ============================================================
--  SISTEMA DESTINO — Esquema Laravel (convención estándar)
-- ============================================================
DROP DATABASE IF EXISTS bd_test_destino;
CREATE DATABASE bd_test_destino CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE bd_test_destino;

-- Tabla de tipos de documento (catálogo normalizado)
CREATE TABLE document_types (
  id          BIGINT       NOT NULL AUTO_INCREMENT,
  code        VARCHAR(5)   NOT NULL,
  name        VARCHAR(100) NOT NULL,
  created_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
  updated_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_code (code)
) ENGINE=InnoDB;

-- Tabla de personas (convención Laravel)
CREATE TABLE people (
  id                BIGINT       NOT NULL AUTO_INCREMENT,
  document_type_id  BIGINT       DEFAULT NULL,
  document_number   VARCHAR(20)  DEFAULT NULL,
  first_name        VARCHAR(100) NOT NULL,
  last_name         VARCHAR(100) NOT NULL,
  birth_date        DATE         DEFAULT NULL,
  phone             VARCHAR(20)  DEFAULT NULL,
  mobile            VARCHAR(20)  DEFAULT NULL,
  address           VARCHAR(255) DEFAULT NULL,
  email             VARCHAR(150) DEFAULT NULL,
  is_active         TINYINT(1)   NOT NULL DEFAULT 1,
  joined_at         DATE         DEFAULT NULL,
  created_at        TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
  updated_at        TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_doc (document_type_id, document_number),
  KEY idx_email (email)
) ENGINE=InnoDB;

-- Tabla de categorías
CREATE TABLE categories (
  id          BIGINT       NOT NULL AUTO_INCREMENT,
  name        VARCHAR(150) NOT NULL,
  description TEXT         DEFAULT NULL,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  created_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
  updated_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB;

-- Tabla de unidades de medida
CREATE TABLE units_of_measure (
  id          BIGINT      NOT NULL AUTO_INCREMENT,
  code        VARCHAR(10) NOT NULL,
  description VARCHAR(100) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_code (code)
) ENGINE=InnoDB;

-- Tabla de productos
CREATE TABLE products (
  id              BIGINT        NOT NULL AUTO_INCREMENT,
  category_id     BIGINT        DEFAULT NULL,
  unit_id         BIGINT        DEFAULT NULL,
  sku             VARCHAR(50)   DEFAULT NULL,
  name            VARCHAR(250)  NOT NULL,
  description     TEXT          DEFAULT NULL,
  cost_price      DECIMAL(14,2) NOT NULL DEFAULT 0,
  sale_price      DECIMAL(14,2) NOT NULL DEFAULT 0,
  min_stock       INT           NOT NULL DEFAULT 0,
  current_stock   INT           NOT NULL DEFAULT 0,
  is_active       TINYINT(1)    NOT NULL DEFAULT 1,
  created_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
  updated_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sku (sku),
  KEY idx_category (category_id)
) ENGINE=InnoDB;

-- Tabla de facturas
CREATE TABLE invoices (
  id              BIGINT        NOT NULL AUTO_INCREMENT,
  person_id       BIGINT        DEFAULT NULL,
  invoice_date    DATE          NOT NULL,
  subtotal        DECIMAL(14,2) NOT NULL DEFAULT 0,
  tax_amount      DECIMAL(14,2) NOT NULL DEFAULT 0,
  total_amount    DECIMAL(14,2) NOT NULL DEFAULT 0,
  status          VARCHAR(20)   NOT NULL DEFAULT 'pending',  -- pending, paid, cancelled
  notes           TEXT          DEFAULT NULL,
  created_by      VARCHAR(100)  DEFAULT NULL,
  created_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
  updated_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_person (person_id),
  KEY idx_date (invoice_date)
) ENGINE=InnoDB;

-- Tabla de detalle de factura
CREATE TABLE invoice_items (
  id           BIGINT        NOT NULL AUTO_INCREMENT,
  invoice_id   BIGINT        NOT NULL,
  product_id   BIGINT        DEFAULT NULL,
  quantity     DECIMAL(10,3) NOT NULL DEFAULT 1,
  unit_price   DECIMAL(14,2) NOT NULL,
  discount_pct DECIMAL(5,2)  NOT NULL DEFAULT 0,
  line_total   DECIMAL(14,2) NOT NULL,
  created_at   TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_invoice (invoice_id),
  KEY idx_product (product_id)
) ENGINE=InnoDB;


-- ============================================================
--  MAPEOS PILOTO para bd_migration_toolkit
--  Registrar las BDs de prueba en mig_config
-- ============================================================
USE bd_migration_toolkit;

-- Limpiar datos de prueba anteriores
DELETE FROM mig_config      WHERE db_name LIKE 'bd_test_%';
DELETE FROM mig_inventory_tables  WHERE db_name LIKE 'bd_test_%';
DELETE FROM mig_inventory_columns WHERE db_name LIKE 'bd_test_%';
DELETE FROM mig_mapping           WHERE src_db LIKE 'bd_test_%' OR dst_table IN (
  'document_types','people','categories','units_of_measure','products','invoices','invoice_items'
);

-- Registrar BDs de prueba
INSERT INTO mig_config (system_key, db_name, description) VALUES
  ('origen',  'bd_test_origen_core',    'TEST — BD core del sistema legado'),
  ('origen',  'bd_test_origen_catalog', 'TEST — BD catálogos del sistema legado'),
  ('destino', 'bd_test_destino',        'TEST — BD del sistema Laravel');

-- ──────────────────────────────────────────────────────────────
--  MAPEOS DEFINIDOS (escenario piloto completo)
--  Cubre todos los transform_type del toolkit
-- ──────────────────────────────────────────────────────────────

-- Módulo: document_types (catálogo, transform: direct)
INSERT INTO mig_mapping (src_db, src_table, src_column, dst_table, dst_column, transform_type, transform_rule, status, notes) VALUES
  ('bd_test_origen_core', 'tbl_tip_doc', 'cod_tip', 'document_types', 'code',   'direct',  NULL,           'validated', 'PK natural → code'),
  ('bd_test_origen_core', 'tbl_tip_doc', 'des_tip', 'document_types', 'name',   'direct',  NULL,           'validated', 'Descripción directa'),
  ('bd_test_origen_core', 'tbl_tip_doc', NULL,       'document_types', 'created_at', 'default', 'NOW()',   'validated', 'Fecha de carga');

-- Módulo: units_of_measure (catálogo, transform: direct)
INSERT INTO mig_mapping (src_db, src_table, src_column, dst_table, dst_column, transform_type, transform_rule, status, notes) VALUES
  ('bd_test_origen_catalog', 'cat_uni', 'cod_uni', 'units_of_measure', 'code',        'direct', NULL, 'validated', ''),
  ('bd_test_origen_catalog', 'cat_uni', 'des_uni', 'units_of_measure', 'description', 'direct', NULL, 'validated', '');

-- Módulo: categories (transform: direct + expression)
INSERT INTO mig_mapping (src_db, src_table, src_column, dst_table, dst_column, transform_type, transform_rule, status, notes) VALUES
  ('bd_test_origen_catalog', 'cat_pro', 'id_cat',  'categories', 'id',          'direct',     NULL,                          'validated', ''),
  ('bd_test_origen_catalog', 'cat_pro', 'nom_cat', 'categories', 'name',        'direct',     NULL,                          'validated', ''),
  ('bd_test_origen_catalog', 'cat_pro', 'des_cat', 'categories', 'description', 'direct',     NULL,                          'validated', ''),
  ('bd_test_origen_catalog', 'cat_pro', 'act_cat', 'categories', 'is_active',   'direct',     NULL,                          'validated', 'TINYINT compatible');

-- Módulo: people (escenario complejo: concat, cast, date_format, expression)
INSERT INTO mig_mapping (src_db, src_table, src_column, dst_table, dst_column, transform_type, transform_rule, status, notes) VALUES
  ('bd_test_origen_core', 'tbl_per', 'cod_per',  'people', 'id',               'direct',      NULL,
   'validated', 'PK legada → id destino'),
  -- Buscar document_type_id por code
  ('bd_test_origen_core', 'tbl_per', 'tip_doc',  'people', 'document_type_id', 'lookup',
   '(SELECT id FROM bd_test_destino.document_types WHERE code = `tip_doc`)',
   'validated', 'FK lookup por código'),
  ('bd_test_origen_core', 'tbl_per', 'num_doc',  'people', 'document_number',  'direct',      NULL,           'validated', ''),
  -- Nombre: concat de hasta 4 campos con TRIM y NULLIF
  ('bd_test_origen_core', 'tbl_per', 'pri_nom',  'people', 'first_name',       'expression',
   'TRIM(CONCAT_WS(" ", NULLIF(TRIM(`pri_nom`),""), NULLIF(TRIM(`seg_nom`),"")))' ,
   'validated', 'Concatena pri_nom + seg_nom'),
  ('bd_test_origen_core', 'tbl_per', 'pri_ape',  'people', 'last_name',        'expression',
   'TRIM(CONCAT_WS(" ", NULLIF(TRIM(`pri_ape`),""), NULLIF(TRIM(`seg_ape`),"")))' ,
   'validated', 'Concatena pri_ape + seg_ape'),
  -- Fecha YYYYMMDD → DATE
  ('bd_test_origen_core', 'tbl_per', 'fec_nac',  'people', 'birth_date',       'date_format',
   'IF(`fec_nac` IS NULL OR `fec_nac`="", NULL, STR_TO_DATE(`fec_nac`, "%Y%m%d"))',
   'validated', 'CHAR(8) YYYYMMDD → DATE'),
  ('bd_test_origen_core', 'tbl_per', 'tel_per',  'people', 'phone',            'direct',      NULL,           'validated', ''),
  ('bd_test_origen_core', 'tbl_per', 'cel_per',  'people', 'mobile',           'direct',      NULL,           'validated', ''),
  ('bd_test_origen_core', 'tbl_per', 'dir_per',  'people', 'address',          'direct',      NULL,           'validated', ''),
  ('bd_test_origen_core', 'tbl_per', 'eml_per',  'people', 'email',            'expression',
   'IF(`eml_per` IS NULL, NULL, LOWER(TRIM(`eml_per`)))',
   'validated', 'Normaliza email a minúsculas'),
  -- Estado A/I → booleano
  ('bd_test_origen_core', 'tbl_per', 'est_reg',  'people', 'is_active',        'expression',
   'IF(`est_reg` = "A", 1, 0)',
   'validated', 'CHAR A/I → TINYINT 1/0'),
  -- Fecha ingreso YYYYMMDD → DATE
  ('bd_test_origen_core', 'tbl_per', 'fec_ing',  'people', 'joined_at',        'date_format',
   'IF(`fec_ing` IS NULL OR `fec_ing`="", NULL, STR_TO_DATE(`fec_ing`, "%Y%m%d"))',
   'validated', 'CHAR(8) YYYYMMDD → DATE'),
  -- Campos que NO se migran
  ('bd_test_origen_core', 'tbl_per', 'seg_nom',  'people', 'first_name',       'skip',        NULL,           'skipped',   'Incluido en first_name'),
  ('bd_test_origen_core', 'tbl_per', 'seg_ape',  'people', 'last_name',        'skip',        NULL,           'skipped',   'Incluido en last_name'),
  ('bd_test_origen_core', 'tbl_per', 'usu_cre',  'people', 'created_by',       'skip',        NULL,           'skipped',   'No existe en destino');

-- Módulo: products
INSERT INTO mig_mapping (src_db, src_table, src_column, dst_table, dst_column, transform_type, transform_rule, status, notes) VALUES
  ('bd_test_origen_catalog', 'mst_pro', 'cod_pro', 'products', 'id',            'direct',     NULL,           'validated', ''),
  ('bd_test_origen_catalog', 'mst_pro', 'id_cat',  'products', 'category_id',   'direct',     NULL,           'validated', 'FK directa, mismos IDs'),
  -- Buscar unit_id por code
  ('bd_test_origen_catalog', 'mst_pro', 'uni_med', 'products', 'unit_id',       'lookup',
   '(SELECT id FROM bd_test_destino.units_of_measure WHERE code = `uni_med`)',
   'validated', 'FK lookup unidad de medida'),
  ('bd_test_origen_catalog', 'mst_pro', 'ref_pro', 'products', 'sku',           'direct',     NULL,           'validated', ''),
  ('bd_test_origen_catalog', 'mst_pro', 'nom_pro', 'products', 'name',          'direct',     NULL,           'validated', ''),
  ('bd_test_origen_catalog', 'mst_pro', 'des_pro', 'products', 'description',   'direct',     NULL,           'validated', ''),
  ('bd_test_origen_catalog', 'mst_pro', 'pre_cos', 'products', 'cost_price',    'direct',     NULL,           'validated', ''),
  ('bd_test_origen_catalog', 'mst_pro', 'pre_ven', 'products', 'sale_price',    'direct',     NULL,           'validated', ''),
  ('bd_test_origen_catalog', 'mst_pro', 'stk_min', 'products', 'min_stock',     'direct',     NULL,           'validated', ''),
  ('bd_test_origen_catalog', 'mst_pro', 'stk_act', 'products', 'current_stock', 'direct',     NULL,           'validated', ''),
  ('bd_test_origen_catalog', 'mst_pro', 'est_pro', 'products', 'is_active',     'expression',
   'IF(`est_pro` = "A", 1, 0)',
   'validated', 'CHAR A/I → TINYINT'),
  -- Fecha de creación del producto YYYYMMDD → TIMESTAMP
  ('bd_test_origen_catalog', 'mst_pro', 'fec_cre', 'products', 'created_at',    'date_format',
   'IF(`fec_cre` IS NULL, NOW(), STR_TO_DATE(`fec_cre`, "%Y%m%d"))',
   'validated', 'CHAR(8) → TIMESTAMP');

-- Módulo: invoices (estado CHAR → VARCHAR semántico)
INSERT INTO mig_mapping (src_db, src_table, src_column, dst_table, dst_column, transform_type, transform_rule, status, notes) VALUES
  ('bd_test_origen_core', 'tbl_fac', 'num_fac',  'invoices', 'id',           'direct',     NULL,           'validated', ''),
  ('bd_test_origen_core', 'tbl_fac', 'cod_per',  'invoices', 'person_id',    'direct',     NULL,           'validated', 'FK directa'),
  ('bd_test_origen_core', 'tbl_fac', 'fec_fac',  'invoices', 'invoice_date', 'date_format',
   'STR_TO_DATE(`fec_fac`, "%Y%m%d")',
   'validated', 'CHAR(8) → DATE'),
  ('bd_test_origen_core', 'tbl_fac', 'val_sub',  'invoices', 'subtotal',     'direct',     NULL,           'validated', ''),
  ('bd_test_origen_core', 'tbl_fac', 'val_imp',  'invoices', 'tax_amount',   'direct',     NULL,           'validated', ''),
  ('bd_test_origen_core', 'tbl_fac', 'val_tot',  'invoices', 'total_amount', 'direct',     NULL,           'validated', ''),
  -- Estado CHAR P/C/A → VARCHAR semántico
  ('bd_test_origen_core', 'tbl_fac', 'est_fac',  'invoices', 'status',       'expression',
   'ELT(FIELD(`est_fac`,"P","C","A"), "pending","paid","cancelled")',
   'validated', 'P→pending, C→paid, A→cancelled'),
  ('bd_test_origen_core', 'tbl_fac', 'obs_fac',  'invoices', 'notes',        'direct',     NULL,           'validated', ''),
  ('bd_test_origen_core', 'tbl_fac', 'usu_cre',  'invoices', 'created_by',   'direct',     NULL,           'validated', '');

-- Módulo: invoice_items
INSERT INTO mig_mapping (src_db, src_table, src_column, dst_table, dst_column, transform_type, transform_rule, status, notes) VALUES
  ('bd_test_origen_core', 'tbl_det_fac', 'id_det',  'invoice_items', 'id',          'direct', NULL, 'validated', ''),
  ('bd_test_origen_core', 'tbl_det_fac', 'num_fac',  'invoice_items', 'invoice_id', 'direct', NULL, 'validated', 'FK directa'),
  ('bd_test_origen_core', 'tbl_det_fac', 'cod_pro',  'invoice_items', 'product_id', 'direct', NULL, 'validated', 'FK directa'),
  ('bd_test_origen_core', 'tbl_det_fac', 'can_det',  'invoice_items', 'quantity',   'direct', NULL, 'validated', ''),
  ('bd_test_origen_core', 'tbl_det_fac', 'pre_det',  'invoice_items', 'unit_price', 'direct', NULL, 'validated', ''),
  ('bd_test_origen_core', 'tbl_det_fac', 'des_det',  'invoice_items', 'discount_pct','direct',NULL, 'validated', ''),
  ('bd_test_origen_core', 'tbl_det_fac', 'val_det',  'invoice_items', 'line_total', 'direct', NULL, 'validated', '');

SELECT '✅ Fixtures de prueba cargados correctamente.' AS resultado;
SELECT COUNT(*) AS mapeos_definidos FROM mig_mapping WHERE src_db LIKE 'bd_test_%';
