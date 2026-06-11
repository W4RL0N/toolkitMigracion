# Migration Toolkit — Laravel + MySQL

Herramienta de migración automatizada entre dos sistemas MySQL con esquemas
estructuralmente distintos. Diseñada para el escenario: **sistema legado PHP
puro → sistema nuevo Laravel/Vue**, múltiples BDs de origen, una BD de destino,
con trazabilidad completa y cumplimiento de gobernanza del dato (Ley 1581/2012).

---

## Arquitectura del flujo

```
FASE 1           FASE 2          FASE 3           FASE 4         FASE 5
─────────        ────────        ────────         ────────       ────────
mig:scan   ──►  mig:map    ──►  revisión    ──►  mig:run   ──►  mig:run
                --auto          manual CSV        --dry-run      --all
                --export        (negocio)         --module=X
```

---

## Instalación

### 1. Copiar archivos al proyecto Laravel

```
app/Console/Commands/Migration/MigScanCommand.php
app/Console/Commands/Migration/MigMapCommand.php
app/Console/Commands/Migration/MigRunCommand.php
config/migration.php
sql/01_inventory_schema.sql
```

### 2. Registrar los comandos en app/Console/Kernel.php

```php
protected $commands = [
    \App\Console\Commands\Migration\MigScanCommand::class,
    \App\Console\Commands\Migration\MigMapCommand::class,
    \App\Console\Commands\Migration\MigRunCommand::class,
];
```

### 3. Crear la BD de trabajo del toolkit

```sql
-- Ejecutar en MySQL con acceso a AMBOS sistemas
SOURCE sql/01_inventory_schema.sql;
```

### 4. Configurar conexiones en config/database.php

```php
'connections' => [

    // BD del toolkit (inventario, mapeo, logs)
    'toolkit' => [
        'driver'   => 'mysql',
        'host'     => env('DB_HOST', '127.0.0.1'),
        'database' => 'bd_migration_toolkit',
        'username' => env('DB_USERNAME'),
        'password' => env('DB_PASSWORD'),
        'charset'  => 'utf8mb4',
        'prefix'   => '',
    ],

    // Sistema DESTINO — Laravel (normalmente 'mysql' ya existe)
    'mysql' => [
        'driver'   => 'mysql',
        'host'     => env('DB_HOST'),
        'database' => env('DB_DATABASE'),
        'username' => env('DB_USERNAME'),
        'password' => env('DB_PASSWORD'),
        'charset'  => 'utf8mb4',
        'prefix'   => '',
    ],

    // Por cada BD del sistema ORIGEN — una conexión por BD
    'origen_bd_origen_1' => [
        'driver'   => 'mysql',
        'host'     => env('DB_LEGACY_HOST', '127.0.0.1'),
        'database' => 'bd_origen_1',
        'username' => env('DB_LEGACY_USER'),
        'password' => env('DB_LEGACY_PASS'),
        'charset'  => 'utf8mb4',
        'prefix'   => '',
    ],
    // ... una entrada por cada BD de origen
],
```

### 5. Variables de entorno (.env)

```env
# Sistema origen (legado PHP)
DB_LEGACY_HOST=192.168.1.10
DB_LEGACY_USER=user_legacy
DB_LEGACY_PASS=password_legacy

# Toolkit
MIG_TOOLKIT_CONNECTION=toolkit
MIG_SOURCE_PREFIX=origen_
MIG_DESTINATION_CONNECTION=mysql
MIG_BATCH_SIZE=500
```

### 6. Registrar las BDs de origen en mig_config

```sql
USE bd_migration_toolkit;

INSERT INTO mig_config (system_key, db_name, description) VALUES
  ('origen',  'bd_origen_1', 'BD módulo clientes'),
  ('origen',  'bd_origen_2', 'BD módulo inventario'),
  ('destino', 'bd_laravel',  'Sistema nuevo Laravel');
```

---

## Flujo de uso — Prueba piloto

### Paso 1: Escanear los esquemas (5 min)

```bash
# Escanear todos los sistemas configurados
php artisan mig:scan

# Con muestras de valores reales (más lento, más información)
php artisan mig:scan --sample

# Solo el sistema origen
php artisan mig:scan --system=origen
```

**Qué hace:** Recorre `INFORMATION_SCHEMA` de todas las BDs registradas y
puebla `mig_inventory_tables` y `mig_inventory_columns` con el diccionario
completo de ambos esquemas.

---

### Paso 2: Generar mapeo automático (2 min)

```bash
php artisan mig:map --auto
```

**Qué hace:** Compara nombres de columnas normalizados (quita prefijos como
`fld_`, `tb_`, `nom_`, `fec_`, etc.) y usa distancia Levenshtein para encontrar
correspondencias. Marca las coincidencias exactas como `validated` y las
aproximadas como `pending`.

---

### Paso 3: Exportar para revisión humana (1 min)

```bash
php artisan mig:map --export=docs/mapeo_revision.csv
```

Abre el CSV en Excel. Para cada fila con `status=pending`:
- Confirma o corrige `dst_table` y `dst_column`
- Ajusta `transform_type` si es necesario
- Cambia `status` a `validated` cuando esté revisada
- Marca como `skip` las columnas que no se migran

**Tipos de transformación disponibles:**

| transform_type | Uso | Ejemplo de transform_rule |
|---|---|---|
| `direct` | Copia directa mismo tipo | *(vacío)* |
| `cast` | Cambio de tipo de dato | `CAST(\`cod_cli\` AS CHAR)` |
| `date_format` | Conversión de formato fecha | `STR_TO_DATE(\`fec\`, '%d/%m/%Y')` |
| `concat` | Concatenar campos | `CONCAT(\`pri_nom\`, ' ', \`pri_ape\`)` |
| `lookup` | Tabla catálogo | `(SELECT nuevo_id FROM cat WHERE old_id = \`tipo\`)` |
| `expression` | SQL libre | `IF(\`activo\`=1, 'A', 'I')` |
| `default` | Valor fijo | `'CO'` |
| `skip` | No migrar | *(vacío)* |

---

### Paso 4: Importar mapeo revisado (1 min)

```bash
php artisan mig:map --import=docs/mapeo_revision.csv
```

---

### Paso 5: Validar antes de migrar

```bash
php artisan mig:map --validate
```

Verifica: columnas sin mapear, destinos pendientes de revisión, errores previos.

---

### Paso 6: Prueba piloto — Dry run (sin escribir datos)

```bash
# Simular un módulo específico
php artisan mig:run --module=personas --dry-run

# Simular todo
php artisan mig:run --all --dry-run
```

**Qué hace:** Genera y muestra el SQL de transformación sin ejecutar ningún
`INSERT`. Permite verificar la lógica antes de tocar la BD de destino.

---

### Paso 7: Migrar un módulo piloto

```bash
# Migrar solo el módulo más simple primero (sin FKs entrantes)
php artisan mig:run --module=paises
php artisan mig:run --module=departamentos
php artisan mig:run --module=personas
```

Cada módulo:
1. Lee los mapeos de `mig_mapping` para esa tabla destino
2. Construye el `INSERT INTO ... SELECT` con transformaciones
3. Ejecuta en lotes de 500 registros (configurable)
4. Valida conteo y checksum
5. Hace commit si todo cuadra, rollback automático si no

---

### Paso 8: Ver estado

```bash
php artisan mig:run --status
```

---

### Paso 9 (si algo falla): Rollback

```bash
# Obtener el run_id del --status
php artisan mig:run --rollback=uuid-del-run
```

---

### Paso 10: Migración completa

```bash
php artisan mig:run --all
```

---

## Reporte de cobertura

```bash
php artisan mig:map --report
```

Muestra por tabla: total columnas, mapeadas, validadas, ignoradas y % cobertura.
Columnas en rojo = menos del 50% mapeadas (prioridad de revisión).

---

## Tablas del toolkit

| Tabla | Propósito |
|---|---|
| `mig_config` | BDs registradas para escanear |
| `mig_inventory_tables` | Catálogo de tablas de ambos sistemas |
| `mig_inventory_columns` | Diccionario completo de columnas |
| `mig_mapping` | Tabla maestra de mapeo (MMT) |
| `mig_execution_log` | Log de cada ejecución con resultado |

---

## Comandos rápidos de referencia

```bash
# Inventario
php artisan mig:scan
php artisan mig:scan --sample

# Mapeo
php artisan mig:map --auto
php artisan mig:map --report
php artisan mig:map --export=archivo.csv
php artisan mig:map --import=archivo.csv
php artisan mig:map --validate

# Migración
php artisan mig:run --module=tabla_destino --dry-run
php artisan mig:run --module=tabla_destino
php artisan mig:run --all --dry-run
php artisan mig:run --all
php artisan mig:run --status
php artisan mig:run --rollback=run-uuid
```
