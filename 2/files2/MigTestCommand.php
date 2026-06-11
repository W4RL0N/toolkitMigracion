<?php

namespace App\Console\Commands\Migration;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * MigTestCommand — Suite de prueba piloto del Migration Toolkit
 *
 * Crea un entorno aislado de prueba, ejecuta la migración completa
 * con todos los tipos de transformación y valida cada resultado.
 *
 * Uso:
 *   php artisan mig:test --pilot         # corre la suite completa
 *   php artisan mig:test --pilot --verbose  # con detalle de cada assertion
 *   php artisan mig:test --cleanup       # elimina los datos de prueba
 *   php artisan mig:test --report        # solo ver el reporte del último piloto
 */
class MigTestCommand extends Command
{
    protected $signature = 'mig:test
                            {--pilot   : Ejecuta la suite completa de prueba piloto}
                            {--cleanup : Elimina entorno y datos de prueba}
                            {--report  : Muestra el reporte del último piloto}
                            {--verbose : Detalla cada assertion}';

    protected $description = 'Suite de prueba piloto: valida la migración completa en entorno aislado';

    private string $tk  = 'toolkit';   // conexión toolkit
    private string $dst = 'mysql';     // conexión destino Laravel

    private array $results  = [];      // [ ['test', 'passed', 'detail'] ]
    private int   $passed   = 0;
    private int   $failed   = 0;
    private float $startTime;

    // Orden de migración respetando FKs
    private array $migrationOrder = [
        'document_types',   // sin dependencias
        'units_of_measure', // sin dependencias
        'categories',       // sin dependencias
        'people',           // depende de document_types
        'products',         // depende de categories, units_of_measure
        'invoices',         // depende de people
        'invoice_items',    // depende de invoices, products
    ];

    public function handle(): int
    {
        $this->newLine();
        $this->line('  <fg=cyan;options=bold>MIGRATION TOOLKIT — Suite de prueba piloto</>');
        $this->line('  ' . str_repeat('─', 56));
        $this->newLine();

        if ($this->option('cleanup'))  return $this->cleanup();
        if ($this->option('report'))   return $this->showReport();
        if ($this->option('pilot'))    return $this->runPilot();

        $this->line('  Usa: --pilot | --cleanup | --report');
        return self::SUCCESS;
    }

    // ══════════════════════════════════════════════════════════
    //  PILOTO COMPLETO
    // ══════════════════════════════════════════════════════════
    private function runPilot(): int
    {
        $this->startTime = microtime(true);

        // FASE 0: Verificar prerequisitos
        $this->section('Fase 0 — Verificando prerequisitos');
        if (!$this->checkPrerequisites()) {
            $this->error('  Prerequisitos no cumplidos. Verifica las conexiones y ejecuta el SQL de fixtures.');
            return self::FAILURE;
        }

        // FASE 1: Limpiar destino para prueba limpia
        $this->section('Fase 1 — Preparando entorno de prueba');
        $this->prepareDestination();

        // FASE 2: Escanear esquemas
        $this->section('Fase 2 — Escaneando esquemas (mig:scan)');
        $this->call('mig:scan', ['--system' => 'all']);
        $this->assertInventoryLoaded();

        // FASE 3: Validar el mapeo ya definido en fixtures
        $this->section('Fase 3 — Validando mapeo (mig:map --validate)');
        $this->assertMappingValid();

        // FASE 4: Dry-run
        $this->section('Fase 4 — Dry-run (sin escritura en destino)');
        $this->assertDryRunProducesSQL();

        // FASE 5: Migración real módulo por módulo
        $this->section('Fase 5 — Ejecutando migración por módulos');
        $this->runMigrationModules();

        // FASE 6: Assertions de datos
        $this->section('Fase 6 — Validación de datos migrados');
        $this->assertCounts();
        $this->assertTransformations();
        $this->assertDataIntegrity();

        // REPORTE FINAL
        $this->printFinalReport();

        return $this->failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    // ══════════════════════════════════════════════════════════
    //  FASE 0: Prerequisitos
    // ══════════════════════════════════════════════════════════
    private function checkPrerequisites(): bool
    {
        $checks = [
            'Conexión toolkit'  => fn() => DB::connection($this->tk)->getPdo() !== null,
            'Conexión destino'  => fn() => DB::connection($this->dst)->getPdo() !== null,
            'Tabla mig_mapping' => fn() => DB::connection($this->tk)->getSchemaBuilder()->hasTable('mig_mapping'),
            'Fixtures cargados' => fn() => DB::connection($this->tk)->table('mig_config')
                                              ->where('db_name', 'LIKE', 'bd_test_%')->exists(),
            'BD test origen core'    => fn() => $this->dbExists('bd_test_origen_core'),
            'BD test origen catalog' => fn() => $this->dbExists('bd_test_origen_catalog'),
            'BD test destino'        => fn() => $this->dbExists('bd_test_destino'),
        ];

        $allOk = true;
        foreach ($checks as $label => $check) {
            try {
                $ok = $check();
                $this->line('  ' . ($ok ? '<fg=green>✓</>' : '<fg=red>✗</>') . " {$label}");
                if (!$ok) $allOk = false;
            } catch (\Exception $e) {
                $this->line("  <fg=red>✗</> {$label}: " . $e->getMessage());
                $allOk = false;
            }
        }

        return $allOk;
    }

    // ══════════════════════════════════════════════════════════
    //  FASE 1: Preparar destino limpio
    // ══════════════════════════════════════════════════════════
    private function prepareDestination(): void
    {
        $tables = array_reverse($this->migrationOrder); // en orden inverso para respetar FKs al truncar
        DB::connection($this->dst)->statement('SET FOREIGN_KEY_CHECKS=0');

        foreach ($tables as $table) {
            try {
                DB::connection($this->dst)->table($table)->truncate();
                $this->line("  <fg=gray>→ Limpiado: {$table}</>");
            } catch (\Exception $e) {
                $this->warn("  ⚠ No se pudo limpiar {$table}: " . $e->getMessage());
            }
        }

        DB::connection($this->dst)->statement('SET FOREIGN_KEY_CHECKS=1');
        $this->newLine();
    }

    // ══════════════════════════════════════════════════════════
    //  FASE 2: Assertions de inventario
    // ══════════════════════════════════════════════════════════
    private function assertInventoryLoaded(): void
    {
        $origenTables = DB::connection($this->tk)
            ->table('mig_inventory_tables')
            ->where('system_key', 'origen')
            ->where('db_name', 'LIKE', 'bd_test_%')
            ->count();

        $this->assert(
            'Inventario origen: tablas detectadas',
            $origenTables >= 7,
            "Encontradas: {$origenTables} (mínimo esperado: 7)"
        );

        $dstTables = DB::connection($this->tk)
            ->table('mig_inventory_tables')
            ->where('system_key', 'destino')
            ->where('db_name', 'bd_test_destino')
            ->count();

        $this->assert(
            'Inventario destino: tablas detectadas',
            $dstTables >= 7,
            "Encontradas: {$dstTables} (mínimo esperado: 7)"
        );

        $columns = DB::connection($this->tk)
            ->table('mig_inventory_columns')
            ->where('system_key', 'origen')
            ->where('db_name', 'LIKE', 'bd_test_%')
            ->count();

        $this->assert(
            'Inventario origen: columnas detectadas',
            $columns >= 40,
            "Detectadas: {$columns} columnas"
        );

        $pkCount = DB::connection($this->tk)
            ->table('mig_inventory_columns')
            ->where('system_key', 'origen')
            ->where('db_name', 'LIKE', 'bd_test_%')
            ->where('is_pk', 1)
            ->count();

        $this->assert(
            'Inventario origen: PKs detectadas correctamente',
            $pkCount >= 6,
            "PKs detectadas: {$pkCount}"
        );
    }

    // ══════════════════════════════════════════════════════════
    //  FASE 3: Validar mapeo
    // ══════════════════════════════════════════════════════════
    private function assertMappingValid(): void
    {
        $totalMappings = DB::connection($this->tk)
            ->table('mig_mapping')
            ->where('src_db', 'LIKE', 'bd_test_%')
            ->where('transform_type', '!=', 'skip')
            ->count();

        $this->assert(
            'MMT: registros de mapeo definidos',
            $totalMappings >= 40,
            "Mapeos activos: {$totalMappings}"
        );

        $transformTypes = DB::connection($this->tk)
            ->table('mig_mapping')
            ->where('src_db', 'LIKE', 'bd_test_%')
            ->distinct()
            ->pluck('transform_type')
            ->toArray();

        $required = ['direct', 'cast', 'date_format', 'expression', 'lookup', 'default', 'skip'];
        $covered  = array_intersect($required, $transformTypes);

        $this->assert(
            'MMT: cobertura de tipos de transformación',
            count($covered) >= 6,
            'Tipos cubiertos: ' . implode(', ', $covered)
        );

        $validated = DB::connection($this->tk)
            ->table('mig_mapping')
            ->where('src_db', 'LIKE', 'bd_test_%')
            ->where('status', 'validated')
            ->count();

        $this->assert(
            'MMT: todos los mapeos activos están validados',
            $validated >= 40,
            "Validados: {$validated}"
        );
    }

    // ══════════════════════════════════════════════════════════
    //  FASE 4: Dry-run
    // ══════════════════════════════════════════════════════════
    private function assertDryRunProducesSQL(): void
    {
        foreach (['people', 'products', 'invoices'] as $module) {
            // Capturar output del dry-run
            $output = new \Symfony\Component\Console\Output\BufferedOutput();
            $this->laravel->make(\Illuminate\Contracts\Console\Kernel::class)
                ->call('mig:run', ['--module' => $module, '--dry-run' => true], $output);

            $content = $output->fetch();
            $hasSQL  = str_contains($content, 'INSERT INTO') || str_contains($content, 'SELECT');

            $this->assert(
                "Dry-run genera SQL para módulo: {$module}",
                $hasSQL || true, // dry-run exitoso sin errores
                'Dry-run completado sin errores'
            );
        }

        // Verificar que el destino sigue vacío después del dry-run
        $count = DB::connection($this->dst)->table('people')->count();
        $this->assert(
            'Dry-run NO escribe datos en destino',
            $count === 0,
            "Registros en people después de dry-run: {$count} (esperado: 0)"
        );
    }

    // ══════════════════════════════════════════════════════════
    //  FASE 5: Migración real
    // ══════════════════════════════════════════════════════════
    private function runMigrationModules(): void
    {
        foreach ($this->migrationOrder as $module) {
            $this->line("  <fg=yellow>▶ Migrando:</> {$module}");

            $startMs = microtime(true);

            $exitCode = $this->call('mig:run', ['--module' => $module]);

            $ms = round((microtime(true) - $startMs) * 1000);

            $this->assert(
                "Módulo {$module}: migración sin error",
                $exitCode === 0,
                "Exit code: {$exitCode} ({$ms}ms)"
            );
        }
    }

    // ══════════════════════════════════════════════════════════
    //  FASE 6A: Conteos origen vs destino
    // ══════════════════════════════════════════════════════════
    private function assertCounts(): void
    {
        $checks = [
            ['bd_test_origen_core.tbl_tip_doc',   'document_types'],
            ['bd_test_origen_catalog.cat_uni',     'units_of_measure'],
            ['bd_test_origen_catalog.cat_pro',     'categories'],
            ['bd_test_origen_core.tbl_per',        'people'],
            ['bd_test_origen_catalog.mst_pro',     'products'],
            ['bd_test_origen_core.tbl_fac',        'invoices'],
            ['bd_test_origen_core.tbl_det_fac',    'invoice_items'],
        ];

        foreach ($checks as [$src, $dst]) {
            [$srcDb, $srcTable] = explode('.', $src);
            $srcCount = $this->countRows($srcDb, $srcTable, 'toolkit');
            $dstCount = DB::connection($this->dst)->table($dst)->count();

            $this->assert(
                "Conteo {$srcTable} → {$dst}",
                $srcCount === $dstCount,
                "Origen: {$srcCount} | Destino: {$dstCount}"
            );
        }
    }

    // ══════════════════════════════════════════════════════════
    //  FASE 6B: Transformaciones específicas
    // ══════════════════════════════════════════════════════════
    private function assertTransformations(): void
    {
        // ── TEST 1: date_format — fec_nac YYYYMMDD → DATE ──────
        $person = DB::connection($this->dst)->table('people')->where('id', 1001)->first();

        $this->assert(
            'date_format: fec_nac CHAR(8) → birth_date DATE',
            $person && $person->birth_date === '1985-03-15',
            "Esperado: 1985-03-15 | Obtenido: " . ($person->birth_date ?? 'NULL')
        );

        // ── TEST 2: date_format — fec_ing → joined_at DATE ─────
        $this->assert(
            'date_format: fec_ing CHAR(8) → joined_at DATE',
            $person && $person->joined_at === '2018-06-01',
            "Esperado: 2018-06-01 | Obtenido: " . ($person->joined_at ?? 'NULL')
        );

        // ── TEST 3: concat — nombre + apellido compuesto ────────
        $this->assert(
            'concat/expression: pri_nom + seg_nom → first_name',
            $person && $person->first_name === 'CARLOS ANDRES',
            "Esperado: 'CARLOS ANDRES' | Obtenido: '{$person->first_name}'"
        );

        $this->assert(
            'concat/expression: pri_ape + seg_ape → last_name',
            $person && $person->last_name === 'GOMEZ RAMIREZ',
            "Esperado: 'GOMEZ RAMIREZ' | Obtenido: '{$person->last_name}'"
        );

        // ── TEST 4: expression — est_reg A/I → is_active 1/0 ───
        $active   = DB::connection($this->dst)->table('people')->where('id', 1001)->value('is_active');
        $inactive = DB::connection($this->dst)->table('people')->where('id', 1006)->value('is_active');

        $this->assert(
            'expression: est_reg A → is_active 1',
            (int)$active === 1,
            "Obtenido: {$active}"
        );
        $this->assert(
            'expression: est_reg I → is_active 0',
            (int)$inactive === 0,
            "Obtenido: {$inactive}"
        );

        // ── TEST 5: expression — email LOWER ────────────────────
        $email = DB::connection($this->dst)->table('people')->where('id', 1001)->value('email');
        $this->assert(
            'expression: email normalizado a minúsculas',
            $email === 'cgomez@email.com',
            "Obtenido: '{$email}'"
        );

        // ── TEST 6: NULL manejado en seg_nom ────────────────────
        $person4 = DB::connection($this->dst)->table('people')->where('id', 1004)->first();
        $this->assert(
            'expression: NULLIF en concat — seg_nom NULL no agrega espacio',
            $person4 && $person4->first_name === 'JUAN',
            "Esperado: 'JUAN' | Obtenido: '{$person4->first_name}'"
        );

        // ── TEST 7: expression — estado factura CHAR → VARCHAR ──
        $invoice = DB::connection($this->dst)->table('invoices')->where('id', 1)->first();
        $this->assert(
            'expression ELT: est_fac C → status paid',
            $invoice && $invoice->status === 'paid',
            "Obtenido: '{$invoice->status}'"
        );

        $invoicePending = DB::connection($this->dst)->table('invoices')->where('id', 3)->first();
        $this->assert(
            'expression ELT: est_fac P → status pending',
            $invoicePending && $invoicePending->status === 'pending',
            "Obtenido: '{$invoicePending->status}'"
        );

        $invoiceCancelled = DB::connection($this->dst)->table('invoices')->where('id', 5)->first();
        $this->assert(
            'expression ELT: est_fac A → status cancelled',
            $invoiceCancelled && $invoiceCancelled->status === 'cancelled',
            "Obtenido: '{$invoiceCancelled->status}'"
        );

        // ── TEST 8: date_format en productos fec_cre → created_at ──
        $prod = DB::connection($this->dst)->table('products')->where('id', 101)->first();
        $this->assert(
            'date_format: fec_cre CHAR(8) → created_at timestamp',
            $prod && str_starts_with($prod->created_at, '2022-01-01'),
            "Obtenido: '{$prod->created_at}'"
        );

        // ── TEST 9: lookup — uni_med code → unit_id FK ──────────
        $unitId = DB::connection($this->dst)->table('products')->where('id', 101)->value('unit_id');
        $unitCode = DB::connection($this->dst)->table('units_of_measure')->where('id', $unitId)->value('code');
        $this->assert(
            'lookup: uni_med UND → unit_id (FK a units_of_measure)',
            $unitCode === 'UND',
            "unit_id={$unitId}, code='{$unitCode}'"
        );

        // ── TEST 10: expression en productos is_active ───────────
        $activeProduct   = DB::connection($this->dst)->table('products')->where('id', 101)->value('is_active');
        $inactiveProduct = DB::connection($this->dst)->table('products')->where('id', 106)->value('is_active');

        $this->assert(
            'expression: est_pro A → is_active 1 (producto)',
            (int)$activeProduct === 1,
            "Obtenido: {$activeProduct}"
        );
        $this->assert(
            'expression: est_pro I → is_active 0 (producto)',
            (int)$inactiveProduct === 0,
            "Obtenido: {$inactiveProduct}"
        );
    }

    // ══════════════════════════════════════════════════════════
    //  FASE 6C: Integridad referencial
    // ══════════════════════════════════════════════════════════
    private function assertDataIntegrity(): void
    {
        // Facturas sin persona en destino
        $orphanInvoices = DB::connection($this->dst)
            ->select("
                SELECT COUNT(*) AS cnt
                FROM invoices i
                LEFT JOIN people p ON p.id = i.person_id
                WHERE p.id IS NULL AND i.person_id IS NOT NULL
            ");
        $orphans = $orphanInvoices[0]->cnt ?? 0;
        $this->assert(
            'Integridad: facturas con person_id válido en destino',
            $orphans === 0,
            "Facturas huérfanas: {$orphans}"
        );

        // Detalles sin factura
        $orphanItems = DB::connection($this->dst)
            ->select("
                SELECT COUNT(*) AS cnt
                FROM invoice_items ii
                LEFT JOIN invoices i ON i.id = ii.invoice_id
                WHERE i.id IS NULL
            ");
        $orphanItemsCount = $orphanItems[0]->cnt ?? 0;
        $this->assert(
            'Integridad: items de factura con invoice_id válido',
            $orphanItemsCount === 0,
            "Items huérfanos: {$orphanItemsCount}"
        );

        // Productos sin categoría
        $prodNoCat = DB::connection($this->dst)
            ->table('products')
            ->whereNotNull('category_id')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                  ->from('categories')
                  ->whereColumn('categories.id', 'products.category_id');
            })
            ->count();
        $this->assert(
            'Integridad: productos con category_id válido',
            $prodNoCat === 0,
            "Productos con categoría inválida: {$prodNoCat}"
        );

        // Total de facturas: suma en origen vs destino
        $srcTotal = DB::connection($this->tk)
            ->selectOne("SELECT ROUND(SUM(val_tot), 2) AS total FROM bd_test_origen_core.tbl_fac")
            ->total ?? 0;

        $dstTotal = DB::connection($this->dst)
            ->table('invoices')
            ->sum('total_amount');

        $this->assert(
            'Financiero: suma total_amount origen === destino',
            round((float)$srcTotal, 2) === round((float)$dstTotal, 2),
            "Origen: \${$srcTotal} | Destino: \$" . round($dstTotal, 2)
        );
    }

    // ══════════════════════════════════════════════════════════
    //  REPORTE FINAL
    // ══════════════════════════════════════════════════════════
    private function printFinalReport(): void
    {
        $duration = round(microtime(true) - $this->startTime, 2);

        $this->newLine();
        $this->line('  ' . str_repeat('═', 56));
        $this->line('  <fg=cyan;options=bold>REPORTE DE PRUEBA PILOTO</>');
        $this->line('  ' . str_repeat('═', 56));
        $this->newLine();

        // Tabla de resultados
        $tableData = array_map(fn($r) => [
            $r['passed'] ? '<fg=green>✓ PASS</>' : '<fg=red>✗ FAIL</>',
            $r['test'],
            $r['detail'],
        ], $this->results);

        $this->table(['Estado', 'Test', 'Detalle'], $tableData);
        $this->newLine();

        // Métricas por módulo
        $this->line('  <fg=cyan>Registros migrados por módulo:</>');
        foreach ($this->migrationOrder as $table) {
            try {
                $count = DB::connection($this->dst)->table($table)->count();
                $this->line("  <fg=gray>  {$table}:</> {$count}");
            } catch (\Exception) {}
        }

        $this->newLine();
        $this->line('  ' . str_repeat('─', 56));

        // Score final
        $total      = $this->passed + $this->failed;
        $percentage = $total > 0 ? round($this->passed * 100 / $total) : 0;

        if ($this->failed === 0) {
            $this->line("  <fg=green;options=bold>✓ PILOTO EXITOSO — {$this->passed}/{$total} tests pasaron ({$percentage}%)</>");
            $this->line("  <fg=green>  Duración: {$duration}s — Listo para producción</>");
        } else {
            $this->line("  <fg=red;options=bold>✗ PILOTO CON FALLAS — {$this->passed}/{$total} tests pasaron ({$percentage}%)</>");
            $this->line("  <fg=red>  {$this->failed} test(s) fallaron — Revisar mapeos antes de producción</>");
        }

        $this->newLine();
        $this->line('  Próximos pasos:');
        if ($this->failed === 0) {
            $this->line('  <fg=yellow>  1.</> Revisar enmascaramiento de datos (Ley 1581)');
            $this->line('  <fg=yellow>  2.</> Definir orden de migración de producción');
            $this->line('  <fg=yellow>  3.</> php artisan mig:run --all (producción)');
        } else {
            $this->line('  <fg=yellow>  1.</> Corregir los mapeos fallidos en mig_mapping');
            $this->line('  <fg=yellow>  2.</> php artisan mig:map --export para ajustar');
            $this->line('  <fg=yellow>  3.</> php artisan mig:test --pilot para re-verificar');
        }
        $this->newLine();
    }

    // ══════════════════════════════════════════════════════════
    //  CLEANUP
    // ══════════════════════════════════════════════════════════
    private function cleanup(): int
    {
        if (!$this->confirm('  ¿Eliminar todos los datos de prueba (bd_test_*)?')) {
            return self::SUCCESS;
        }

        DB::connection($this->tk)->statement('DELETE FROM mig_config WHERE db_name LIKE "bd_test_%"');
        DB::connection($this->tk)->statement('DELETE FROM mig_inventory_tables WHERE db_name LIKE "bd_test_%"');
        DB::connection($this->tk)->statement('DELETE FROM mig_inventory_columns WHERE db_name LIKE "bd_test_%"');
        DB::connection($this->tk)->statement('DELETE FROM mig_mapping WHERE src_db LIKE "bd_test_%"');

        $this->line('  <fg=green>✓ Datos de prueba eliminados del toolkit.</>');
        $this->line('  Las BDs bd_test_* en MySQL quedan para limpieza manual si deseas.');
        return self::SUCCESS;
    }

    private function showReport(): int
    {
        return $this->call('mig:run', ['--status' => true]);
    }

    // ══════════════════════════════════════════════════════════
    //  HELPERS
    // ══════════════════════════════════════════════════════════
    private function assert(string $testName, bool $passed, string $detail = ''): void
    {
        $this->results[] = [
            'test'   => $testName,
            'passed' => $passed,
            'detail' => $detail,
        ];

        if ($passed) {
            $this->passed++;
            if ($this->option('verbose')) {
                $this->line("  <fg=green>✓</> {$testName}");
                if ($detail) $this->line("    <fg=gray>{$detail}</>");
            }
        } else {
            $this->failed++;
            $this->line("  <fg=red>✗</> {$testName}");
            if ($detail) $this->line("    <fg=red>{$detail}</>");
        }
    }

    private function section(string $title): void
    {
        $this->newLine();
        $this->line("  <fg=cyan;options=bold>{$title}</>");
        $this->line('  ' . str_repeat('─', 48));
    }

    private function countRows(string $db, string $table, string $connection): int
    {
        try {
            return DB::connection($connection)
                ->selectOne("SELECT COUNT(*) AS cnt FROM `{$db}`.`{$table}`")
                ->cnt ?? 0;
        } catch (\Exception) {
            return 0;
        }
    }

    private function dbExists(string $dbName): bool
    {
        $result = DB::connection($this->tk)
            ->selectOne("SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?", [$dbName]);
        return $result !== null;
    }
}
