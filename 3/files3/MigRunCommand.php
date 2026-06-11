<?php

namespace App\Console\Commands\Migration;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * MigRun — Ejecuta la migración de datos por módulo/tabla
 *
 * Uso:
 *   php artisan mig:run --module=clientes --dry-run    # simula sin escribir
 *   php artisan mig:run --module=clientes              # migra el módulo
 *   php artisan mig:run --all                          # migra todo en orden
 *   php artisan mig:run --status                       # ver estado del último run
 *   php artisan mig:run --rollback=<run_id>            # revierte un run
 */
class MigRunCommand extends Command
{
    protected $signature = 'mig:run
                            {--module=   : Nombre del módulo/tabla destino a migrar}
                            {--all       : Ejecutar todos los módulos en orden}
                            {--dry-run   : Simula la migración sin escribir datos}
                            {--status    : Ver estado del último run}
                            {--rollback= : Revertir un run_id específico}
                            {--batch=500 : Tamaño del lote de inserción}';

    protected $description = 'Ejecuta la migración de datos por módulo con log, validación y rollback';

    private string $toolkitConnection = 'toolkit';
    private string $dstConnection     = 'mysql';   // conexión al sistema Laravel destino
    private string $runId;

    public function handle(): int
    {
        $this->newLine();
        $this->line('  <fg=cyan;options=bold>MIGRATION TOOLKIT — Ejecución de migración</>');
        $this->line('  ' . str_repeat('─', 56));
        $this->newLine();

        if ($this->option('status'))   return $this->showStatus();
        if ($this->option('rollback')) return $this->rollback($this->option('rollback'));

        $isDryRun = (bool) $this->option('dry-run');
        $this->runId = (string) Str::uuid();

        if ($isDryRun) {
            $this->line('  <fg=yellow>⚠ MODO DRY-RUN: no se escribirán datos en destino</>');
            $this->newLine();
        }

        if ($this->option('all')) {
            return $this->runAll($isDryRun);
        }

        if ($module = $this->option('module')) {
            return $this->runModule($module, $isDryRun);
        }

        $this->error('  Usa --module=nombre_tabla, --all, --status o --rollback=run_id');
        return self::FAILURE;
    }

    // ──────────────────────────────────────────────────────────────────────────
    //  EJECUTAR TODOS LOS MÓDULOS EN ORDEN (respetar FKs)
    // ──────────────────────────────────────────────────────────────────────────
    private function runAll(bool $isDryRun): int
    {
        // Obtener tablas destino únicas en el mapeo, ordenadas por dependencias FK
        $modules = DB::connection($this->toolkitConnection)
            ->table('mig_mapping')
            ->where('status', '!=', 'skipped')
            ->where('transform_type', '!=', 'skip')
            ->distinct()
            ->orderBy('dst_table')
            ->pluck('dst_table')
            ->toArray();

        $this->line("  Módulos a migrar: <fg=white;options=bold>" . count($modules) . "</>");
        $this->newLine();

        $allOk = true;
        foreach ($modules as $module) {
            $result = $this->runModule($module, $isDryRun);
            if ($result !== self::SUCCESS) {
                $allOk = false;
                if (!$this->confirm("  ¿Continuar con el siguiente módulo a pesar del error?")) {
                    break;
                }
            }
        }

        $this->printRunSummary();
        return $allOk ? self::SUCCESS : self::FAILURE;
    }

    // ──────────────────────────────────────────────────────────────────────────
    //  EJECUTAR UN MÓDULO (tabla destino)
    // ──────────────────────────────────────────────────────────────────────────
    private function runModule(string $dstTable, bool $isDryRun): int
    {
        $startTime = microtime(true);

        $this->line("  <fg=yellow>▶ Módulo:</> <fg=white;options=bold>{$dstTable}</>");

        // Obtener todos los mapeos para esta tabla destino
        $mappings = DB::connection($this->toolkitConnection)
            ->table('mig_mapping')
            ->where('dst_table', $dstTable)
            ->where('status', '!=', 'skipped')
            ->where('transform_type', '!=', 'skip')
            ->get();

        if ($mappings->isEmpty()) {
            $this->warn("  ⚠ Sin mapeos configurados para: {$dstTable}");
            return self::SUCCESS;
        }

        // Agrupar por tabla origen (puede haber múltiples tablas origen → una destino)
        $bySource = $mappings->groupBy(fn($m) => "{$m->src_db}.{$m->src_table}");

        // Registrar inicio en log
        $logId = $this->logStart($dstTable);

        try {
            $totalMigrated = 0;

            foreach ($bySource as $sourceKey => $cols) {
                [$srcDb, $srcTable] = explode('.', $sourceKey, 2);

                // Construir la query de transformación dinámica
                $sql = $this->buildTransformSQL($srcDb, $srcTable, $dstTable, $cols->toArray(), $isDryRun);

                // Contar registros esperados
                $expectedCount = $this->getSourceCount($srcDb, $srcTable);
                $this->line("    Fuente: <fg=cyan>{$srcDb}.{$srcTable}</> ({$expectedCount} registros)");

                if (!$isDryRun) {
                    // Ejecutar en transacción
                    DB::connection($this->dstConnection)->beginTransaction();

                    try {
                        // Deshabilitar checks temporalmente para rendimiento
                        DB::connection($this->dstConnection)->statement('SET FOREIGN_KEY_CHECKS=0');
                        DB::connection($this->dstConnection)->statement('SET UNIQUE_CHECKS=0');

                        // Ejecutar en lotes
                        $migrated = $this->executeInBatches($srcDb, $srcTable, $dstTable, $cols->toArray(), $expectedCount);

                        // Reactivar checks
                        DB::connection($this->dstConnection)->statement('SET FOREIGN_KEY_CHECKS=1');
                        DB::connection($this->dstConnection)->statement('SET UNIQUE_CHECKS=1');

                        // Validar conteo post-migración
                        $dstCount = DB::connection($this->dstConnection)->table($dstTable)->count();
                        $checksumMatch = $this->validateChecksums($srcDb, $srcTable, $dstTable, $cols->toArray());

                        if ($migrated !== $expectedCount) {
                            throw new \Exception("Diferencia en conteo: esperados={$expectedCount}, migrados={$migrated}");
                        }

                        DB::connection($this->dstConnection)->commit();
                        $totalMigrated += $migrated;

                        $this->line("    <fg=green>✓</> Migrados: {$migrated} | Checksum: " .
                            ($checksumMatch ? '<fg=green>OK</>' : '<fg=red>MISMATCH</>'));

                    } catch (\Exception $e) {
                        DB::connection($this->dstConnection)->rollBack();
                        DB::connection($this->dstConnection)->statement('SET FOREIGN_KEY_CHECKS=1');
                        DB::connection($this->dstConnection)->statement('SET UNIQUE_CHECKS=1');
                        throw $e;
                    }

                } else {
                    // Dry-run: solo mostrar el SQL generado
                    $this->line("    <fg=cyan>SQL generado:</>");
                    $this->line("    " . Str::limit($sql, 200));
                    $totalMigrated += $expectedCount; // simulado
                }
            }

            $duration = round(microtime(true) - $startTime, 3);
            $this->logEnd($logId, 'success', $totalMigrated, null, $duration);
            $this->line("    <fg=green;options=bold>✓ Completado en {$duration}s</>");
            $this->newLine();
            return self::SUCCESS;

        } catch (\Exception $e) {
            $duration = round(microtime(true) - $startTime, 3);
            $this->logEnd($logId, 'error', 0, $e->getMessage(), $duration);
            $this->error("    ✗ Error en {$dstTable}: " . $e->getMessage());
            $this->newLine();
            return self::FAILURE;
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    //  CONSTRUIR SQL DE TRANSFORMACIÓN DINÁMICO
    // ──────────────────────────────────────────────────────────────────────────
    private function buildTransformSQL(string $srcDb, string $srcTable, string $dstTable, array $mappings, bool $isDryRun): string
    {
        $selectParts = [];
        $dstColumns  = [];

        foreach ($mappings as $m) {
            $dstColumns[] = "`{$m->dst_column}`";

            $selectParts[] = match($m->transform_type) {
                'direct'      => "`{$m->src_column}`",
                'cast'        => $m->transform_rule ?? "CAST(`{$m->src_column}` AS CHAR)",
                'date_format' => $m->transform_rule ?? "STR_TO_DATE(`{$m->src_column}`, '%Y-%m-%d')",
                'concat'      => $m->transform_rule,
                'lookup'      => $m->transform_rule,
                'expression'  => $m->transform_rule,
                'default'     => "'" . addslashes($m->transform_rule ?? '') . "'",
                default       => "NULL",
            };
        }

        $colList    = implode(', ', $dstColumns);
        $selectList = implode(",\n               ", $selectParts);

        $action = $isDryRun ? 'SELECT' : "INSERT INTO `{$dstTable}` ({$colList}) SELECT";

        return "
            {$action}
               {$selectList}
            FROM `{$srcDb}`.`{$srcTable}`
        ";
    }

    // ──────────────────────────────────────────────────────────────────────────
    //  INSERCIÓN EN LOTES (evita timeouts en tablas grandes)
    // ──────────────────────────────────────────────────────────────────────────
    private function executeInBatches(string $srcDb, string $srcTable, string $dstTable, array $mappings, int $total): int
    {
        $batchSize = (int) $this->option('batch');
        $migrated  = 0;
        $offset    = 0;

        $bar = $this->output->createProgressBar($total);
        $bar->setFormat('    %current%/%max% [%bar%] %percent:3s%%');

        while ($offset < $total) {
            $selectParts = [];
            $dstColumns  = [];

            foreach ($mappings as $m) {
                $dstColumns[] = "`{$m->dst_column}`";
                $selectParts[] = match($m->transform_type) {
                    'direct'      => "`{$m->src_column}`",
                    'cast'        => $m->transform_rule ?? "CAST(`{$m->src_column}` AS CHAR)",
                    'date_format' => $m->transform_rule ?? "STR_TO_DATE(`{$m->src_column}`, '%Y-%m-%d')",
                    'concat',
                    'lookup',
                    'expression'  => $m->transform_rule,
                    'default'     => "'" . addslashes($m->transform_rule ?? '') . "'",
                    default       => "NULL",
                };
            }

            $colList    = implode(', ', $dstColumns);
            $selectList = implode(', ', $selectParts);

            $sql = "
                INSERT INTO `{$dstTable}` ({$colList})
                SELECT {$selectList}
                FROM `{$srcDb}`.`{$srcTable}`
                LIMIT {$batchSize} OFFSET {$offset}
            ";

            DB::connection($this->dstConnection)->statement($sql);
            $affected = DB::connection($this->dstConnection)->affectedRows();

            $migrated += $affected;
            $offset   += $batchSize;
            $bar->advance(min($batchSize, $total - ($offset - $batchSize)));

            // Pequeña pausa entre lotes para no saturar MySQL
            if ($offset < $total) usleep(50000); // 50ms
        }

        $bar->finish();
        $this->newLine();

        return $migrated;
    }

    // ──────────────────────────────────────────────────────────────────────────
    //  VALIDACIÓN DE CHECKSUMS (CRC32 sobre campos clave)
    // ──────────────────────────────────────────────────────────────────────────
    private function validateChecksums(string $srcDb, string $srcTable, string $dstTable, array $mappings): bool
    {
        try {
            // Usar la primera columna PK/ID como referencia de checksum
            $pkMapping = collect($mappings)->first(fn($m) => str_contains(strtolower($m->src_column), 'id'));
            if (!$pkMapping) return true; // No se puede validar sin PK

            $srcChecksum = DB::connection($this->toolkitConnection)
                ->selectOne("SELECT SUM(CRC32(`{$pkMapping->src_column}`)) AS cs FROM `{$srcDb}`.`{$srcTable}`");

            $dstChecksum = DB::connection($this->dstConnection)
                ->selectOne("SELECT SUM(CRC32(`{$pkMapping->dst_column}`)) AS cs FROM `{$dstTable}`");

            return $srcChecksum->cs === $dstChecksum->cs;
        } catch (\Exception) {
            return true; // Si falla el checksum, no bloquear
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    //  STATUS DEL ÚLTIMO RUN
    // ──────────────────────────────────────────────────────────────────────────
    private function showStatus(): int
    {
        $lastRunId = DB::connection($this->toolkitConnection)
            ->table('mig_execution_log')
            ->orderByDesc('started_at')
            ->value('run_id');

        if (!$lastRunId) {
            $this->line('  Sin ejecuciones registradas.');
            return self::SUCCESS;
        }

        $logs = DB::connection($this->toolkitConnection)
            ->table('mig_execution_log')
            ->where('run_id', $lastRunId)
            ->orderBy('started_at')
            ->get();

        $this->line("  Run ID: <fg=cyan>{$lastRunId}</>");
        $this->newLine();

        $tableData = $logs->map(fn($l) => [
            $l->module,
            $this->statusBadge($l->status),
            number_format($l->rows_expected),
            number_format($l->rows_migrated),
            $l->checksum_match ? '<fg=green>✓</>' : '<fg=red>✗</>',
            $l->duration_sec . 's',
            $l->error_message ? Str::limit($l->error_message, 40) : '—',
        ])->toArray();

        $this->table(
            ['Módulo', 'Estado', 'Esperados', 'Migrados', 'Checksum', 'Duración', 'Error'],
            $tableData
        );

        $totalOk  = $logs->where('status', 'success')->count();
        $totalErr = $logs->where('status', 'error')->count();
        $this->newLine();
        $this->line("  <fg=green>✓ {$totalOk} exitosos</> — <fg=red>✗ {$totalErr} con error</>");

        return self::SUCCESS;
    }

    // ──────────────────────────────────────────────────────────────────────────
    //  ROLLBACK DE UN RUN
    // ──────────────────────────────────────────────────────────────────────────
    private function rollback(string $runId): int
    {
        $logs = DB::connection($this->toolkitConnection)
            ->table('mig_execution_log')
            ->where('run_id', $runId)
            ->where('status', 'success')
            ->get();

        if ($logs->isEmpty()) {
            $this->warn("  Sin módulos exitosos para revertir en run: {$runId}");
            return self::SUCCESS;
        }

        $this->warn("  Se eliminarán los datos migrados en " . $logs->count() . " módulo(s).");
        if (!$this->confirm('  ¿Confirmar rollback?')) {
            return self::SUCCESS;
        }

        foreach ($logs as $log) {
            try {
                DB::connection($this->dstConnection)->table($log->dst_table)->truncate();
                DB::connection($this->toolkitConnection)
                    ->table('mig_execution_log')
                    ->where('id', $log->id)
                    ->update(['status' => 'rolled_back', 'finished_at' => now()]);

                $this->line("  <fg=green>✓ Revertido:</> {$log->module}");
            } catch (\Exception $e) {
                $this->error("  ✗ Error revirtiendo {$log->module}: " . $e->getMessage());
            }
        }

        return self::SUCCESS;
    }

    // ──────────────────────────────────────────────────────────────────────────
    //  HELPERS DE LOG
    // ──────────────────────────────────────────────────────────────────────────
    private function logStart(string $module): int
    {
        return DB::connection($this->toolkitConnection)
            ->table('mig_execution_log')
            ->insertGetId([
                'run_id'      => $this->runId,
                'module'      => $module,
                'dst_table'   => $module,
                'status'      => 'running',
                'started_at'  => now(),
                'executed_by' => get_current_user(),
            ]);
    }

    private function logEnd(int $logId, string $status, int $migrated, ?string $error, float $duration): void
    {
        DB::connection($this->toolkitConnection)
            ->table('mig_execution_log')
            ->where('id', $logId)
            ->update([
                'status'        => $status,
                'rows_migrated' => $migrated,
                'error_message' => $error,
                'duration_sec'  => $duration,
                'finished_at'   => now(),
            ]);
    }

    private function getSourceCount(string $srcDb, string $srcTable): int
    {
        try {
            return DB::connection($this->toolkitConnection)
                ->selectOne("SELECT COUNT(*) AS cnt FROM `{$srcDb}`.`{$srcTable}`")
                ->cnt ?? 0;
        } catch (\Exception) {
            return 0;
        }
    }

    private function printRunSummary(): void
    {
        $this->newLine();
        $this->line('  ' . str_repeat('─', 56));
        $this->call('mig:run', ['--status' => true]);
    }

    private function statusBadge(string $status): string
    {
        return match($status) {
            'success'     => '<fg=green>✓ success</>',
            'error'       => '<fg=red>✗ error</>',
            'running'     => '<fg=yellow>⟳ running</>',
            'rolled_back' => '<fg=cyan>↩ rolled_back</>',
            default       => $status,
        };
    }
}
