<?php

namespace App\Console\Commands\Migration;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Config;

/**
 * MigScan — Escanea los esquemas de ambos sistemas y puebla mig_inventory_*
 *
 * Uso:
 *   php artisan mig:scan                      # escanea todo
 *   php artisan mig:scan --system=origen      # solo origen
 *   php artisan mig:scan --system=destino     # solo destino
 *   php artisan mig:scan --sample             # incluye muestras de datos
 */
class MigScanCommand extends Command
{
    protected $signature = 'mig:scan
                            {--system=all : origen | destino | all}
                            {--sample     : Captura hasta 3 valores de muestra por columna}';

    protected $description = 'Escanea esquemas de origen y destino y genera el inventario automático';

    // Conexión donde vive la BD de trabajo (bd_migration_toolkit)
    private string $toolkitConnection = 'toolkit';

    public function handle(): int
    {
        $this->newLine();
        $this->line('  <fg=cyan;options=bold>MIGRATION TOOLKIT — Inventario de esquemas</>');
        $this->line('  ' . str_repeat('─', 48));
        $this->newLine();

        $system = $this->option('system');
        $withSamples = $this->option('sample');

        $configs = $this->getDatabaseConfigs($system);

        if (empty($configs)) {
            $this->error('  No se encontraron BDs configuradas para: ' . $system);
            return self::FAILURE;
        }

        foreach ($configs as $cfg) {
            $this->scanDatabase($cfg['system_key'], $cfg['db_name'], $cfg['connection'], $withSamples);
        }

        $this->printSummary();

        return self::SUCCESS;
    }

    /**
     * Lee la configuración de BDs desde mig_config (o desde config/migration.php como fallback)
     */
    private function getDatabaseConfigs(string $system): array
    {
        $query = DB::connection($this->toolkitConnection)
            ->table('mig_config')
            ->where('active', 1);

        if ($system !== 'all') {
            $query->where('system_key', $system);
        }

        return $query->get()->map(fn($row) => [
            'system_key' => $row->system_key,
            'db_name'    => $row->db_name,
            // Cada BD origen/destino tiene su propia key en config/database.php
            'connection' => $row->system_key === 'destino'
                ? config('migration.destination_connection', 'mysql')
                : config('migration.source_connection_prefix', 'origen_') . $row->db_name,
        ])->toArray();
    }

    /**
     * Escanea una BD completa: tablas y columnas
     */
    private function scanDatabase(string $systemKey, string $dbName, string $connection, bool $withSamples): void
    {
        $this->line("  <fg=yellow>▶ Escaneando</> <fg=white;options=bold>{$systemKey}</> → <fg=cyan>{$dbName}</>");

        try {
            // Obtener todas las tablas de esta BD
            $tables = DB::connection($connection)
                ->select("
                    SELECT
                        t.TABLE_NAME,
                        t.ENGINE,
                        IFNULL(t.TABLE_ROWS, 0) AS row_count,
                        IFNULL(ROUND(t.DATA_LENGTH / 1024), 0) AS data_size_kb
                    FROM INFORMATION_SCHEMA.TABLES t
                    WHERE t.TABLE_SCHEMA = ?
                      AND t.TABLE_TYPE = 'BASE TABLE'
                    ORDER BY t.TABLE_NAME
                ", [$dbName]);

            $bar = $this->output->createProgressBar(count($tables));
            $bar->setFormat('  %current%/%max% [%bar%] %message%');

            foreach ($tables as $table) {
                $bar->setMessage($table->TABLE_NAME);
                $this->upsertTable($systemKey, $dbName, $table);
                $this->scanColumns($systemKey, $dbName, $table->TABLE_NAME, $connection, $withSamples);
                $bar->advance();
            }

            $bar->finish();
            $this->newLine();

            $colCount = DB::connection($this->toolkitConnection)
                ->table('mig_inventory_columns')
                ->where('system_key', $systemKey)
                ->where('db_name', $dbName)
                ->count();

            $this->line("    <fg=green>✓</> {$dbName}: " . count($tables) . " tablas, {$colCount} columnas");
            $this->newLine();

        } catch (\Exception $e) {
            $this->newLine();
            $this->error("  ✗ Error escaneando {$dbName}: " . $e->getMessage());
        }
    }

    /**
     * Guarda o actualiza el registro de una tabla
     */
    private function upsertTable(string $systemKey, string $dbName, object $table): void
    {
        // Obtener info de PKs e índices con una query directa al toolkit
        $pkInfo = DB::connection($this->toolkitConnection)->select("
            SELECT
                GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS pk_columns,
                COUNT(*) AS pk_count
            FROM INFORMATION_SCHEMA.STATISTICS
            WHERE TABLE_SCHEMA = ?
              AND TABLE_NAME = ?
              AND INDEX_NAME = 'PRIMARY'
        ", [$dbName, $table->TABLE_NAME]);

        $fkCount = DB::connection($this->toolkitConnection)->select("
            SELECT COUNT(*) AS cnt
            FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
              AND REFERENCED_TABLE_NAME IS NOT NULL
        ", [$dbName, $table->TABLE_NAME]);

        DB::connection($this->toolkitConnection)
            ->table('mig_inventory_tables')
            ->upsert([
                'system_key'   => $systemKey,
                'db_name'      => $dbName,
                'table_name'   => $table->TABLE_NAME,
                'engine'       => $table->ENGINE ?? 'InnoDB',
                'row_count'    => $table->row_count,
                'data_size_kb' => $table->data_size_kb,
                'has_pk'       => !empty($pkInfo[0]->pk_columns) ? 1 : 0,
                'pk_columns'   => $pkInfo[0]->pk_columns ?? null,
                'fk_count'     => $fkCount[0]->cnt ?? 0,
                'scanned_at'   => now(),
            ], ['system_key', 'db_name', 'table_name'], [
                'engine', 'row_count', 'data_size_kb', 'has_pk',
                'pk_columns', 'fk_count', 'scanned_at',
            ]);
    }

    /**
     * Escanea y guarda todas las columnas de una tabla
     */
    private function scanColumns(string $systemKey, string $dbName, string $tableName, string $connection, bool $withSamples): void
    {
        $columns = DB::connection($connection)->select("
            SELECT
                c.COLUMN_NAME,
                c.ORDINAL_POSITION,
                c.DATA_TYPE,
                c.COLUMN_TYPE,
                IF(c.IS_NULLABLE = 'YES', 1, 0)          AS is_nullable,
                c.COLUMN_DEFAULT,
                IF(c.COLUMN_KEY = 'PRI', 1, 0)           AS is_pk,
                IF(c.COLUMN_KEY = 'UNI', 1, 0)           AS is_unique,
                IF(c.EXTRA LIKE '%auto_increment%', 1, 0) AS is_auto_increment,
                k.REFERENCED_TABLE_NAME,
                k.REFERENCED_COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS c
            LEFT JOIN INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
                ON k.TABLE_SCHEMA = c.TABLE_SCHEMA
               AND k.TABLE_NAME = c.TABLE_NAME
               AND k.COLUMN_NAME = c.COLUMN_NAME
               AND k.REFERENCED_TABLE_NAME IS NOT NULL
            WHERE c.TABLE_SCHEMA = ?
              AND c.TABLE_NAME = ?
            ORDER BY c.ORDINAL_POSITION
        ", [$dbName, $tableName]);

        foreach ($columns as $col) {
            $sampleValues = null;

            // Muestreo opcional de valores reales
            if ($withSamples && !in_array($col->DATA_TYPE, ['blob', 'mediumblob', 'longblob', 'text'])) {
                try {
                    $samples = DB::connection($connection)
                        ->table($tableName)
                        ->whereNotNull($col->COLUMN_NAME)
                        ->distinct()
                        ->limit(3)
                        ->pluck($col->COLUMN_NAME)
                        ->toArray();
                    $sampleValues = implode(' | ', array_map('strval', $samples));
                } catch (\Exception) {
                    $sampleValues = null;
                }
            }

            DB::connection($this->toolkitConnection)
                ->table('mig_inventory_columns')
                ->upsert([
                    'system_key'         => $systemKey,
                    'db_name'            => $dbName,
                    'table_name'         => $tableName,
                    'column_name'        => $col->COLUMN_NAME,
                    'ordinal_position'   => $col->ORDINAL_POSITION,
                    'data_type'          => $col->DATA_TYPE,
                    'full_type'          => $col->COLUMN_TYPE,
                    'is_nullable'        => $col->is_nullable,
                    'column_default'     => $col->COLUMN_DEFAULT,
                    'is_pk'              => $col->is_pk,
                    'is_fk'              => $col->REFERENCED_TABLE_NAME ? 1 : 0,
                    'is_unique'          => $col->is_unique,
                    'is_auto_increment'  => $col->is_auto_increment,
                    'referenced_table'   => $col->REFERENCED_TABLE_NAME,
                    'referenced_column'  => $col->REFERENCED_COLUMN_NAME,
                    'sample_values'      => $sampleValues,
                    'scanned_at'         => now(),
                ], ['system_key', 'db_name', 'table_name', 'column_name'], [
                    'ordinal_position', 'data_type', 'full_type', 'is_nullable',
                    'column_default', 'is_pk', 'is_fk', 'is_unique',
                    'is_auto_increment', 'referenced_table', 'referenced_column',
                    'sample_values', 'scanned_at',
                ]);
        }
    }

    /**
     * Imprime el resumen final en consola
     */
    private function printSummary(): void
    {
        $this->line('  <fg=cyan;options=bold>Resumen del inventario</>');
        $this->line('  ' . str_repeat('─', 48));

        $rows = DB::connection($this->toolkitConnection)
            ->table('mig_inventory_columns')
            ->selectRaw("
                system_key,
                COUNT(DISTINCT db_name)                          AS bases,
                COUNT(DISTINCT CONCAT(db_name,'.',table_name))   AS tablas,
                COUNT(*)                                         AS columnas,
                SUM(is_pk)                                       AS pks,
                SUM(is_fk)                                       AS fks
            ")
            ->groupBy('system_key')
            ->get();

        $headers = ['Sistema', 'BDs', 'Tablas', 'Columnas', 'PKs', 'FKs'];
        $data = $rows->map(fn($r) => [
            strtoupper($r->system_key),
            $r->bases,
            $r->tablas,
            $r->columnas,
            $r->pks,
            $r->fks,
        ])->toArray();

        $this->table($headers, $data);
        $this->newLine();
        $this->line('  <fg=green>✓ Inventario completado.</> Siguiente paso:');
        $this->line('  <fg=yellow>  php artisan mig:map --report</>   Ver cobertura del mapeo');
        $this->line('  <fg=yellow>  php artisan mig:map --auto</>     Intentar mapeo automático por similitud');
        $this->newLine();
    }
}
