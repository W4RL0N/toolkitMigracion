-- ============================================================
--  MIGRATION TOOLKIT — Inventario automático de esquemas
--  Ejecutar en el servidor MySQL que tenga acceso a AMBAS BDs
--  Paso 1: crea la base de datos de trabajo
-- ============================================================

CREATE DATABASE IF NOT EXISTS bd_migration_toolkit
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE bd_migration_toolkit;

-- ------------------------------------------------------------
--  Tabla de configuración: qué BDs escanear
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS mig_config (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  system_key    ENUM('origen','destino') NOT NULL,
  db_name       VARCHAR(100) NOT NULL,
  description   VARCHAR(255),
  active        TINYINT(1) DEFAULT 1,
  created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_system_db (system_key, db_name)
);

-- ⚡ EDITA AQUÍ: registra todas las BDs de ambos sistemas
-- Sistema ORIGEN (PHP puro) — agrega una fila por cada BD
INSERT IGNORE INTO mig_config (system_key, db_name, description) VALUES
  ('origen',  'bd_origen_1',  'BD principal sistema legado'),
  ('origen',  'bd_origen_2',  'BD módulo X sistema legado'),
  ('origen',  'bd_origen_3',  'BD módulo Y sistema legado');

-- Sistema DESTINO (Laravel) — normalmente una sola BD
INSERT IGNORE INTO mig_config (system_key, db_name, description) VALUES
  ('destino', 'bd_laravel',   'BD sistema nuevo Laravel');

-- ------------------------------------------------------------
--  Tabla de inventario de tablas
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS mig_inventory_tables (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  system_key      ENUM('origen','destino') NOT NULL,
  db_name         VARCHAR(100) NOT NULL,
  table_name      VARCHAR(100) NOT NULL,
  engine          VARCHAR(50),
  row_count       BIGINT DEFAULT 0,
  data_size_kb    BIGINT DEFAULT 0,
  has_pk          TINYINT(1) DEFAULT 0,
  pk_columns      VARCHAR(255),
  fk_count        INT DEFAULT 0,
  index_count     INT DEFAULT 0,
  scanned_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_table (system_key, db_name, table_name)
);

-- ------------------------------------------------------------
--  Tabla de inventario de columnas (el diccionario real)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS mig_inventory_columns (
  id                  INT AUTO_INCREMENT PRIMARY KEY,
  system_key          ENUM('origen','destino') NOT NULL,
  db_name             VARCHAR(100) NOT NULL,
  table_name          VARCHAR(100) NOT NULL,
  column_name         VARCHAR(100) NOT NULL,
  ordinal_position    INT,
  data_type           VARCHAR(50),
  full_type           VARCHAR(100),  -- ej: varchar(255), decimal(10,2)
  is_nullable         TINYINT(1) DEFAULT 1,
  column_default      TEXT,
  is_pk               TINYINT(1) DEFAULT 0,
  is_fk               TINYINT(1) DEFAULT 0,
  is_unique           TINYINT(1) DEFAULT 0,
  is_auto_increment   TINYINT(1) DEFAULT 0,
  referenced_table    VARCHAR(100),  -- si es FK
  referenced_column   VARCHAR(100),
  sample_values       TEXT,          -- se llena después con muestreo
  scanned_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_col (system_key, db_name, table_name, column_name)
);

-- ------------------------------------------------------------
--  Tabla maestra de mapeo (MMT) — corazón de la migración
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS mig_mapping (
  id                  INT AUTO_INCREMENT PRIMARY KEY,
  -- Origen
  src_db              VARCHAR(100) NOT NULL,
  src_table           VARCHAR(100) NOT NULL,
  src_column          VARCHAR(100),               -- NULL si es columna calculada
  -- Destino
  dst_table           VARCHAR(100) NOT NULL,
  dst_column          VARCHAR(100) NOT NULL,
  -- Transformación
  transform_type      ENUM(
                        'direct',        -- copia directa, mismo tipo
                        'cast',          -- cambio de tipo: INT→VARCHAR etc.
                        'date_format',   -- conversión de formato de fecha
                        'concat',        -- concatenar varios campos
                        'lookup',        -- tabla de referencia/catálogo
                        'expression',    -- expresión SQL libre
                        'default',       -- valor fijo, sin origen
                        'skip'           -- campo ignorado en esta migración
                      ) DEFAULT 'direct',
  transform_rule      TEXT,                       -- SQL expression o patrón
  -- Calidad y estado
  status              ENUM('pending','validated','skipped','error') DEFAULT 'pending',
  validated_by        VARCHAR(100),
  notes               TEXT,
  -- Gobernanza
  data_classification ENUM('public','internal','confidential','sensitive') DEFAULT 'internal',
  -- Control
  created_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_src (src_db, src_table),
  INDEX idx_dst (dst_table),
  INDEX idx_status (status)
);

-- ------------------------------------------------------------
--  Log de ejecuciones de migración
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS mig_execution_log (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  run_id          VARCHAR(36) NOT NULL,           -- UUID por ejecución
  module          VARCHAR(100) NOT NULL,           -- nombre del dominio/módulo
  dst_table       VARCHAR(100),
  status          ENUM('running','success','error','rolled_back') DEFAULT 'running',
  rows_expected   BIGINT DEFAULT 0,
  rows_migrated   BIGINT DEFAULT 0,
  rows_failed     BIGINT DEFAULT 0,
  checksum_src    BIGINT,
  checksum_dst    BIGINT,
  checksum_match  TINYINT(1),
  error_message   TEXT,
  sql_executed    TEXT,
  started_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  finished_at     TIMESTAMP NULL,
  duration_sec    DECIMAL(10,3),
  executed_by     VARCHAR(100),
  INDEX idx_run (run_id),
  INDEX idx_status (status),
  INDEX idx_module (module)
);

-- ============================================================
--  STORED PROCEDURE: escanear una BD específica
--  Uso: CALL sp_scan_database('origen', 'bd_origen_1');
-- ============================================================
DROP PROCEDURE IF EXISTS sp_scan_database;
DELIMITER $$

CREATE PROCEDURE sp_scan_database(
  IN p_system_key VARCHAR(10),
  IN p_db_name    VARCHAR(100)
)
BEGIN
  DECLARE done INT DEFAULT 0;
  DECLARE v_table VARCHAR(100);
  DECLARE v_engine VARCHAR(50);
  DECLARE v_rows BIGINT;
  DECLARE v_size BIGINT;

  DECLARE cur_tables CURSOR FOR
    SELECT TABLE_NAME, ENGINE,
           IFNULL(TABLE_ROWS, 0),
           IFNULL(ROUND(DATA_LENGTH / 1024), 0)
    FROM INFORMATION_SCHEMA.TABLES
    WHERE TABLE_SCHEMA = p_db_name
      AND TABLE_TYPE = 'BASE TABLE';

  DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = 1;

  -- Escanear tablas
  OPEN cur_tables;
  scan_loop: LOOP
    FETCH cur_tables INTO v_table, v_engine, v_rows, v_size;
    IF done THEN LEAVE scan_loop; END IF;

    INSERT INTO mig_inventory_tables
      (system_key, db_name, table_name, engine, row_count, data_size_kb,
       has_pk, pk_columns, fk_count, index_count)
    SELECT
      p_system_key, p_db_name, v_table, v_engine, v_rows, v_size,
      -- ¿Tiene PK?
      MAX(CASE WHEN COLUMN_KEY = 'PRI' THEN 1 ELSE 0 END),
      GROUP_CONCAT(CASE WHEN COLUMN_KEY = 'PRI' THEN COLUMN_NAME END ORDER BY ORDINAL_POSITION),
      -- Contar FKs
      (SELECT COUNT(*) FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
       WHERE TABLE_SCHEMA = p_db_name AND TABLE_NAME = v_table
         AND REFERENCED_TABLE_NAME IS NOT NULL),
      -- Contar índices
      (SELECT COUNT(DISTINCT INDEX_NAME) FROM INFORMATION_SCHEMA.STATISTICS
       WHERE TABLE_SCHEMA = p_db_name AND TABLE_NAME = v_table)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = p_db_name AND TABLE_NAME = v_table
    ON DUPLICATE KEY UPDATE
      engine = VALUES(engine),
      row_count = VALUES(row_count),
      data_size_kb = VALUES(data_size_kb),
      has_pk = VALUES(has_pk),
      pk_columns = VALUES(pk_columns),
      fk_count = VALUES(fk_count),
      index_count = VALUES(index_count),
      scanned_at = CURRENT_TIMESTAMP;

    -- Escanear columnas de esta tabla
    INSERT INTO mig_inventory_columns
      (system_key, db_name, table_name, column_name, ordinal_position,
       data_type, full_type, is_nullable, column_default,
       is_pk, is_unique, is_auto_increment)
    SELECT
      p_system_key, p_db_name, v_table, COLUMN_NAME, ORDINAL_POSITION,
      DATA_TYPE,
      COLUMN_TYPE,
      IF(IS_NULLABLE = 'YES', 1, 0),
      COLUMN_DEFAULT,
      IF(COLUMN_KEY = 'PRI', 1, 0),
      IF(COLUMN_KEY = 'UNI', 1, 0),
      IF(EXTRA LIKE '%auto_increment%', 1, 0)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = p_db_name AND TABLE_NAME = v_table
    ON DUPLICATE KEY UPDATE
      ordinal_position  = VALUES(ordinal_position),
      data_type         = VALUES(data_type),
      full_type         = VALUES(full_type),
      is_nullable       = VALUES(is_nullable),
      column_default    = VALUES(column_default),
      is_pk             = VALUES(is_pk),
      is_unique         = VALUES(is_unique),
      is_auto_increment = VALUES(is_auto_increment),
      scanned_at        = CURRENT_TIMESTAMP;

    -- Registrar FKs
    UPDATE mig_inventory_columns c
    JOIN INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
      ON k.TABLE_SCHEMA = p_db_name
     AND k.TABLE_NAME = v_table
     AND k.COLUMN_NAME = c.column_name
     AND k.REFERENCED_TABLE_NAME IS NOT NULL
    SET c.is_fk = 1,
        c.referenced_table  = k.REFERENCED_TABLE_NAME,
        c.referenced_column = k.REFERENCED_COLUMN_NAME
    WHERE c.system_key = p_system_key
      AND c.db_name = p_db_name
      AND c.table_name = v_table;

  END LOOP;
  CLOSE cur_tables;

  SELECT CONCAT('✅ Escaneado: ', p_db_name,
                ' — Tablas: ', COUNT(DISTINCT table_name),
                ' — Columnas: ', COUNT(*)) AS resultado
  FROM mig_inventory_columns
  WHERE system_key = p_system_key AND db_name = p_db_name;

END$$
DELIMITER ;

-- ============================================================
--  STORED PROCEDURE: escanear TODOS los sistemas configurados
--  Uso: CALL sp_scan_all();
-- ============================================================
DROP PROCEDURE IF EXISTS sp_scan_all;
DELIMITER $$

CREATE PROCEDURE sp_scan_all()
BEGIN
  DECLARE done INT DEFAULT 0;
  DECLARE v_system VARCHAR(10);
  DECLARE v_db     VARCHAR(100);

  DECLARE cur CURSOR FOR
    SELECT system_key, db_name FROM mig_config WHERE active = 1;
  DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = 1;

  OPEN cur;
  loop_dbs: LOOP
    FETCH cur INTO v_system, v_db;
    IF done THEN LEAVE loop_dbs; END IF;
    CALL sp_scan_database(v_system, v_db);
  END LOOP;
  CLOSE cur;

  -- Resumen final
  SELECT
    system_key,
    COUNT(DISTINCT db_name)    AS bases_de_datos,
    COUNT(DISTINCT CONCAT(db_name,'.',table_name)) AS tablas,
    COUNT(*)                   AS columnas_totales,
    SUM(is_pk)                 AS pks,
    SUM(is_fk)                 AS fks
  FROM mig_inventory_columns
  GROUP BY system_key;
END$$
DELIMITER ;

-- ============================================================
--  VIEW: reporte de cobertura del mapeo
-- ============================================================
CREATE OR REPLACE VIEW vw_mapping_coverage AS
SELECT
  c.db_name,
  c.table_name,
  COUNT(c.id)                                   AS total_columnas,
  COUNT(m.id)                                   AS mapeadas,
  SUM(CASE WHEN m.status = 'validated' THEN 1 ELSE 0 END) AS validadas,
  SUM(CASE WHEN m.transform_type = 'skip' THEN 1 ELSE 0 END) AS ignoradas,
  ROUND(COUNT(m.id) * 100.0 / COUNT(c.id), 1)  AS pct_cobertura
FROM mig_inventory_columns c
LEFT JOIN mig_mapping m
  ON m.src_db = c.db_name AND m.src_table = c.table_name AND m.src_column = c.column_name
WHERE c.system_key = 'origen'
GROUP BY c.db_name, c.table_name
ORDER BY pct_cobertura ASC;

-- ============================================================
--  VIEW: reporte de salud de migración
-- ============================================================
CREATE OR REPLACE VIEW vw_migration_health AS
SELECT
  module,
  MAX(started_at) AS ultima_ejecucion,
  status,
  rows_expected,
  rows_migrated,
  rows_expected - rows_migrated AS diferencia,
  checksum_match,
  ROUND(duration_sec, 2) AS segundos
FROM mig_execution_log
WHERE run_id = (
  SELECT run_id FROM mig_execution_log ORDER BY started_at DESC LIMIT 1
)
GROUP BY module, status, rows_expected, rows_migrated, checksum_match, duration_sec;
