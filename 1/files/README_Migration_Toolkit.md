# Migration Toolkit

Herramienta de migración automatizada entre sistemas de información con estructuras de base de datos distintas. Diseñada para el escenario **sistema legado PHP puro → sistema nuevo Laravel/Vue**, ambos sobre MySQL, con múltiples bases de datos de origen y una base de datos de destino normalizada.

Implementa gobernanza del dato según la **Ley 1581 de 2012** (Habeas Data, Colombia).

---

## Índice

- [Arquitectura del sistema](#arquitectura-del-sistema)
- [Prerequisitos](#prerequisitos)
- [Instalación](#instalación)
- [Configuración](#configuración)
- [Flujo de trabajo](#flujo-de-trabajo)
- [Referencia de comandos](#referencia-de-comandos)
- [Prueba piloto](#prueba-piloto)
- [Estructura del proyecto](#estructura-del-proyecto)
- [Tipos de transformación](#tipos-de-transformación)
- [Gobernanza del dato](#gobernanza-del-dato)
- [Preguntas frecuentes](#preguntas-frecuentes)

---

## Arquitectura del sistema

```
┌─────────────────────────────────────────────────────────────────┐
│  SISTEMA ORIGEN — PHP legacy                                     │
│  bd_origen_1 · bd_origen_2 · bd_origen_N  (MySQL)               │
│  Múltiples BDs · Nomenclatura abreviada · Sin documentación      │
└──────────────────────────┬──────────────────────────────────────┘
                           │  mig:scan
                           ▼
┌─────────────────────────────────────────────────────────────────┐
│  bd_migration_toolkit  (BD de trabajo — solo TI)                │
│                                                                  │
│  mig_config            BDs registradas para escanear            │
│  mig_inventory_tables  Catálogo de tablas (ambos sistemas)      │
│  mig_inventory_columns Diccionario de columnas                  │
│  mig_mapping (MMT)     Tabla maestra de mapeo                   │
│  mig_execution_log     Log de cada ejecución                    │
└──────────┬──────────────────────────────────────────────────────┘
           │  mig:map --auto / --export / --import / --validate
           │  mig:run --module / --all / --dry-run
           ▼
┌─────────────────────────────────────────────────────────────────┐
│  SISTEMA DESTINO — Laravel + Vue                                 │
│  bd_laravel  (MySQL normalizado · Convención Eloquent)           │
└─────────────────────────────────────────────────────────────────┘
```

### Flujo de los 3 comandos principales

```
mig:scan          mig:map                    mig:run
─────────         ──────────                 ────────
Escanea    ──►   Genera         ──►  Valida  ──►  Ejecuta por módulo
INFORMATION       sugerencias        mapeo        con transacción,
SCHEMA            por similitud      (--validate) lotes y rollback
de ambos          (Levenshtein)
sistemas          ──► Exporta CSV
                      para revisión
                      humana
                  ──► Importa CSV
                      corregido
```

---

## Prerequisitos

| Requerimiento | Versión mínima |
|---|---|
| PHP | 8.1 |
| Laravel | 9.x o superior |
| MySQL | 5.7 o superior |
| Node.js | 16+ (solo para herramientas opcionales) |
| Composer | 2.x |
| Acceso de red | El servidor Laravel debe poder conectarse a las BDs de origen |

---

## Instalación

### 1. Clonar o copiar los archivos al proyecto Laravel

```
app/
└── Console/
    └── Commands/
        └── Migration/
            ├── MigScanCommand.php
            ├── MigMapCommand.php
            ├── MigRunCommand.php
            └── MigTestCommand.php

config/
└── migration.php

sql/
├── 01_inventory_schema.sql
└── 02_test_fixtures.sql     ← solo para entorno de prueba

tests/
└── Migration/
    └── MigrationPilotTest.php
```

### 2. Registrar los comandos

En `app/Console/Kernel.php`:

```php
protected $commands = [
    \App\Console\Commands\Migration\MigScanCommand::class,
    \App\Console\Commands\Migration\MigMapCommand::class,
    \App\Console\Commands\Migration\MigRunCommand::class,
    \App\Console\Commands\Migration\MigTestCommand::class,
];
```

### 3. Crear la base de datos de trabajo del toolkit

```bash
mysql -u root -p < sql/01_inventory_schema.sql
```

### 4. Publicar la configuración

```bash
php artisan vendor:publish --tag=migration-config
# o copiar manualmente config/migration.php al proyecto
```

---

## Configuración

### config/database.php — Agregar las conexiones necesarias

```php
'connections' => [

    // ── BD del toolkit (inventario, mapeo, logs) ──────────────
    'toolkit' => [
        'driver'    => 'mysql',
        'host'      => env('DB_TOOLKIT_HOST', '127.0.0.1'),
        'port'      => env('DB_TOOLKIT_PORT', '3306'),
        'database'  => 'bd_migration_toolkit',
        'username'  => env('DB_TOOLKIT_USER'),
        'password'  => env('DB_TOOLKIT_PASS'),
        'charset'   => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix'    => '',
    ],

    // ── Sistema destino (Laravel — normalmente 'mysql') ───────
    'mysql' => [
        'driver'    => 'mysql',
        'host'      => env('DB_HOST', '127.0.0.1'),
        'database'  => env('DB_DATABASE'),
        'username'  => env('DB_USERNAME'),
        'password'  => env('DB_PASSWORD'),
        'charset'   => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix'    => '',
    ],

    // ── Una conexión por cada BD del sistema origen ───────────
    // Convención: {MIG_SOURCE_PREFIX}{db_name}
    // Ejemplo con prefix 'origen_': 'origen_bd_clientes'
    'origen_bd_clientes' => [
        'driver'    => 'mysql',
        'host'      => env('DB_LEGACY_HOST'),
        'port'      => env('DB_LEGACY_PORT', '3306'),
        'database'  => 'bd_clientes',
        'username'  => env('DB_LEGACY_USER'),
        'password'  => env('DB_LEGACY_PASS'),
        'charset'   => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix'    => '',
    ],
    // Repetir para cada BD de origen...
],
```

### .env — Variables de entorno

```env
# Sistema destino (Laravel)
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=bd_laravel
DB_USERNAME=app_user
DB_PASSWORD=secret

# Sistema origen (PHP legacy)
DB_LEGACY_HOST=192.168.1.10
DB_LEGACY_PORT=3306
DB_LEGACY_USER=legacy_readonly
DB_LEGACY_PASS=secret

# Toolkit
DB_TOOLKIT_HOST=127.0.0.1
DB_TOOLKIT_USER=toolkit_user
DB_TOOLKIT_PASS=secret

# Configuración de migración
MIG_TOOLKIT_CONNECTION=toolkit
MIG_SOURCE_PREFIX=origen_
MIG_DESTINATION_CONNECTION=mysql
MIG_BATCH_SIZE=500
```

> **Buena práctica de seguridad:** El usuario de BD de origen debe tener solo permisos `SELECT` sobre las BDs a migrar. Nunca conceder `WRITE` al sistema legado desde el proceso de migración.

### Registrar las BDs de origen en mig_config

```sql
USE bd_migration_toolkit;

INSERT INTO mig_config (system_key, db_name, description) VALUES
  ('origen',  'bd_clientes',    'Módulo clientes y personas'),
  ('origen',  'bd_inventario',  'Módulo productos e inventario'),
  ('origen',  'bd_facturacion', 'Módulo facturación y documentos'),
  ('destino', 'bd_laravel',     'Sistema nuevo Laravel');
```

---

## Flujo de trabajo

### Paso 1 — Escanear los esquemas

```bash
php artisan mig:scan
```

Recorre `INFORMATION_SCHEMA` de todas las BDs registradas y construye el diccionario completo. Idempotente: se puede ejecutar múltiples veces.

```bash
# Solo el sistema origen
php artisan mig:scan --system=origen

# Con muestras de valores reales por columna (más lento, más información)
php artisan mig:scan --sample
```

---

### Paso 2 — Generar sugerencias de mapeo automático

```bash
php artisan mig:map --auto
```

Normaliza nombres de columnas (elimina prefijos como `tbl_`, `fec_`, `nom_`, `cod_`, etc.) y aplica distancia Levenshtein para detectar correspondencias. Las coincidencias exactas quedan en estado `validated`; las aproximadas en `pending`.

---

### Paso 3 — Exportar para revisión del equipo funcional

```bash
php artisan mig:map --export=docs/mapeo_revision.csv
```

El archivo CSV se abre en Excel. Por cada fila con `status=pending`:

1. Verificar o corregir `dst_table` y `dst_column`
2. Ajustar `transform_type` según la tabla de tipos (ver sección [Tipos de transformación](#tipos-de-transformación))
3. Escribir `transform_rule` si aplica
4. Cambiar `status` a `validated` cuando esté revisada
5. Poner `skip` en las columnas que no se migran

---

### Paso 4 — Importar el mapeo revisado

```bash
php artisan mig:map --import=docs/mapeo_revision.csv
```

---

### Paso 5 — Ver cobertura y validar

```bash
# Cobertura por tabla con semáforo de colores
php artisan mig:map --report

# Validar integridad antes de migrar
php artisan mig:map --validate
```

`--validate` verifica: columnas sin mapear, destinos marcados como `REVISAR`, mapeos con errores. Sale con código de error si hay problemas bloqueantes.

---

### Paso 6 — Dry-run (simular sin escribir)

```bash
# Simular un módulo
php artisan mig:run --module=personas --dry-run

# Simular todo
php artisan mig:run --all --dry-run
```

Muestra el SQL de transformación generado dinámicamente sin ejecutar ningún `INSERT`. Permite revisar la lógica completa antes de tocar la BD de destino.

---

### Paso 7 — Migración módulo por módulo

```bash
# Migrar en orden respetando las FKs (tablas padre primero)
php artisan mig:run --module=paises
php artisan mig:run --module=departamentos
php artisan mig:run --module=personas
php artisan mig:run --module=productos
php artisan mig:run --module=facturas
```

Cada módulo: construye el `INSERT INTO … SELECT` con transformaciones → ejecuta en lotes → valida conteo y checksum → commit si todo cuadra, rollback automático si no.

---

### Paso 8 — Ver estado y log

```bash
php artisan mig:run --status
```

---

### Paso 9 — Si algo falla: rollback

```bash
# Obtener el run_id del comando --status
php artisan mig:run --rollback=550e8400-e29b-41d4-a716-446655440000
```

---

### Paso 10 — Migración completa

```bash
php artisan mig:run --all
```

---

## Referencia de comandos

### `mig:scan`

| Opción | Descripción |
|---|---|
| `--system=all` | Escanea origen y destino (por defecto) |
| `--system=origen` | Solo escanea las BDs de origen |
| `--system=destino` | Solo escanea las BDs de destino |
| `--sample` | Captura hasta 3 valores de muestra por columna |

### `mig:map`

| Opción | Descripción |
|---|---|
| `--report` | Muestra cobertura por tabla (% mapeado, validado, ignorado) |
| `--auto` | Genera sugerencias de mapeo por similitud de nombres |
| `--export=archivo.csv` | Exporta la MMT a CSV para revisión en Excel |
| `--import=archivo.csv` | Importa la MMT revisada desde CSV |
| `--validate` | Valida la MMT antes de migrar |

### `mig:run`

| Opción | Descripción |
|---|---|
| `--module=tabla_destino` | Migra el módulo correspondiente a esa tabla destino |
| `--all` | Ejecuta todos los módulos en orden |
| `--dry-run` | Simula sin escribir datos |
| `--status` | Ver estado del último run (log de ejecución) |
| `--rollback=run_id` | Revierte todos los módulos de un run específico |
| `--batch=500` | Tamaño de lote de inserción (default: 500) |

### `mig:test`

| Opción | Descripción |
|---|---|
| `--pilot` | Ejecuta la suite completa de prueba piloto |
| `--pilot --verbose` | Suite completa con detalle de cada assertion |
| `--cleanup` | Elimina datos del entorno de prueba |
| `--report` | Muestra el reporte del último piloto |

---

## Prueba piloto

La prueba piloto crea un entorno completamente aislado con datos representativos que cubren todos los tipos de transformación.

### Preparar el entorno

```bash
# 1. Cargar los fixtures (crea bd_test_origen_core, bd_test_origen_catalog, bd_test_destino)
mysql -u root -p < sql/02_test_fixtures.sql

# 2. Agregar las conexiones de prueba a config/database.php
# (ver el bloque de ejemplo en sql/02_test_fixtures.sql)
```

### Ejecutar el piloto

```bash
php artisan mig:test --pilot
```

El piloto corre 6 fases automáticas y genera un reporte con semáforo de estado:

```
Fase 0 — Verificando prerequisitos
Fase 1 — Preparando entorno de prueba
Fase 2 — Escaneando esquemas (mig:scan)
Fase 3 — Validando mapeo (mig:map --validate)
Fase 4 — Dry-run (sin escritura en destino)
Fase 5 — Ejecutando migración por módulos
Fase 6 — Validación de datos migrados (20+ assertions)
```

### Ejecutar los tests PHPUnit

```bash
# Suite completa
php artisan test tests/Migration/MigrationPilotTest.php

# Solo un grupo de tests
php artisan test --filter=test_date_format
php artisan test --filter=test_expression
php artisan test --filter=test_row_counts_match
php artisan test --filter=test_no_orphan
```

### Escenarios cubiertos por el piloto

| Escenario | Transform type | Descripción |
|---|---|---|
| Campos de mismo tipo | `direct` | Copia directa sin transformación |
| Cambio de tipo de dato | `cast` | `INT` → `VARCHAR`, `CHAR` → `INT` |
| Fechas en formato legado | `date_format` | `CHAR(8)` `YYYYMMDD` → `DATE` `ISO 8601` |
| Nombres compuestos | `expression` / `concat` | `pri_nom + seg_nom` → `first_name` con NULLIF |
| Estado `CHAR` → booleano | `expression` | `'A'/'I'` → `1/0` |
| Estado `CHAR` → `VARCHAR` | `expression` + ELT | `'P'/'C'/'A'` → `'pending'/'paid'/'cancelled'` |
| FK por código | `lookup` | `uni_med='UND'` → `unit_id` por SELECT |
| Valor fijo | `default` | Insertar `NOW()` o constante sin columna origen |
| Columnas omitidas | `skip` | Campos que no se migran |
| NULL en campos opcionales | `expression` + NULLIF | Preservar `NULL`, evitar espacios vacíos |

---

## Estructura del proyecto

```
migration-toolkit/
│
├── app/Console/Commands/Migration/
│   ├── MigScanCommand.php        Escanea INFORMATION_SCHEMA y puebla el inventario
│   ├── MigMapCommand.php         Gestiona la Tabla Maestra de Mapeo (MMT)
│   ├── MigRunCommand.php         Ejecuta la migración con log y rollback
│   └── MigTestCommand.php        Suite de prueba piloto automatizada
│
├── config/
│   └── migration.php             Configuración: conexiones, lotes, patrones sensibles
│
├── sql/
│   ├── 01_inventory_schema.sql   Schema de bd_migration_toolkit + stored procedures
│   └── 02_test_fixtures.sql      Datos de prueba: 2 BDs origen + 1 destino + mapeos
│
├── tests/Migration/
│   └── MigrationPilotTest.php    Suite PHPUnit: 25+ tests en 5 grupos
│
└── docs/
    └── README.md                 Esta documentación
```

### Tablas del toolkit

| Tabla | Propósito |
|---|---|
| `mig_config` | Registro de BDs a escanear (origen/destino) |
| `mig_inventory_tables` | Catálogo de tablas con motor, conteo de filas, PKs y FKs |
| `mig_inventory_columns` | Diccionario de columnas con tipos, nullabilidad y valores de muestra |
| `mig_mapping` (MMT) | Mapeo campo a campo con tipo de transformación y regla SQL |
| `mig_execution_log` | Log de cada ejecución: estado, conteos, checksums y duración |

---

## Tipos de transformación

| `transform_type` | Cuándo usarlo | Ejemplo de `transform_rule` |
|---|---|---|
| `direct` | Mismo tipo, distinto nombre | *(vacío)* |
| `cast` | Cambio de tipo de dato | `CAST(\`cod_cli\` AS CHAR)` |
| `date_format` | Fecha en formato no estándar | `STR_TO_DATE(\`fec_nac\`, '%Y%m%d')` |
| `concat` | Unir campos del mismo origen | `CONCAT(\`pri_nom\`, ' ', \`pri_ape\`)` |
| `lookup` | Resolver FK por valor de código | `(SELECT id FROM cats WHERE code = \`tipo\`)` |
| `expression` | Lógica condicional o SQL libre | `IF(\`est\`='A',1,0)` |
| `default` | Valor fijo sin columna origen | `'CO'` / `NOW()` |
| `skip` | Campo que no se migra | *(vacío)* |

---

## Gobernanza del dato

El toolkit implementa medidas de cumplimiento de la **Ley 1581 de 2012** (Habeas Data, Colombia):

**Clasificación de campos:** La MMT incluye la columna `data_classification` con valores `public`, `internal`, `confidential` y `sensitive`. Los campos identificados como sensibles (cédulas, correos, teléfonos, direcciones) deben clasificarse antes de la migración.

**Zona de staging aislada:** Los datos crudos del origen se procesan en una BD intermedia (`bd_migration_toolkit`) con acceso restringido exclusivamente al equipo de TI autorizado. Esta BD no debe ser accesible desde la aplicación en producción.

**Trazabilidad completa:** Cada ejecución queda registrada en `mig_execution_log` con: usuario ejecutor, timestamp, conteo de filas, resultado de checksum y cualquier error. Este log es el soporte de auditoría.

**Patrones sensibles detectados automáticamente:** El archivo `config/migration.php` contiene la lista de patrones de nombres de columna que el toolkit marcará automáticamente como sensibles durante el escaneo.

**Principio de mínimo privilegio:** La conexión al sistema origen debe usar un usuario MySQL con permisos `SELECT` exclusivamente, nunca `WRITE`.

> **Nota:** El enmascaramiento y pseudoanonimización de datos sensibles durante la migración es responsabilidad del equipo de TI y debe implementarse como una fase adicional antes de cualquier exposición de datos a entornos no productivos.

---

## Preguntas frecuentes

**¿Qué pasa si el proceso de migración falla a mitad?**
Cada módulo corre dentro de una transacción. Si el conteo de filas migradas no coincide con el origen, se ejecuta `ROLLBACK` automático. La tabla `mig_execution_log` registra el error con detalle. Puedes reintentar el módulo fallido sin afectar los módulos ya completados.

**¿Puedo migrar solo algunos módulos y dejar otros para después?**
Sí. El comando `--module=nombre` permite migrar una tabla a la vez. El toolkit lleva registro de qué módulos ya se completaron en el último `run_id`. Solo debes respetar el orden de dependencias FK (tablas padre antes que tablas hijas).

**¿El sistema origen queda afectado?**
No. El toolkit solo hace operaciones `SELECT` sobre las BDs de origen. Nunca escribe en el sistema legado.

**¿Qué hago si el auto-mapeo sugiere correspondencias incorrectas?**
Exporta el CSV con `mig:map --export`, corrige las filas problemáticas (cambia `dst_column` y ajusta `transform_type`) y reimporta con `mig:map --import`. El comando `--auto` nunca sobreescribe mapeos existentes.

**¿Puedo agregar campos calculados en el destino que no existen en el origen?**
Sí. En la MMT deja `src_column` en `NULL` y usa `transform_type = 'default'` con la expresión o valor fijo en `transform_rule`. Por ejemplo: `transform_rule = 'NOW()'` para poblar `created_at`.

**¿La migración soporta tablas con millones de registros?**
Sí. El parámetro `--batch` controla el tamaño de lote (default: 500 registros). Para tablas grandes aumenta el batch o ajusta los timeouts de MySQL. Los índices y constraints del destino se deshabilitan durante la carga y se reactivan al final para máximo rendimiento.
