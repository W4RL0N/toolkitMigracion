<?php

namespace App\Console\Commands\Migration;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * MigMap — Gestiona la Tabla Maestra de Mapeo (MMT)
 *
 * Flujo correcto con esquema real desconocido:
 *   1. php artisan mig:scan              → descubre el esquema real
 *   2. php artisan mig:map --profile     → analiza los patrones de nomenclatura reales
 *   3. php artisan mig:map --auto        → genera mapeos usando los patrones descubiertos
 *   4. php artisan mig:map --export      → exporta para revisión humana
 *   5. php artisan mig:map --import      → importa el CSV corregido
 *   6. php artisan mig:map --validate    → valida antes de migrar
 *   7. php artisan mig:map --report      → cobertura actual
 */
class MigMapCommand extends Command
{
    protected $signature = 'mig:map
                            {--profile  : Analiza el esquema real y descubre patrones de nomenclatura}
                            {--report   : Muestra reporte de cobertura del mapeo}
                            {--auto     : Genera sugerencias usando los patrones descubiertos por --profile}
                            {--export=  : Exporta MMT a archivo CSV}
                            {--import=  : Importa MMT desde archivo CSV}
                            {--validate : Valida la MMT antes de migrar}';

    protected $description = 'Gestiona el mapeo entre esquemas origen y destino';

    private string $toolkitConnection = 'toolkit';

    // Prefijos de reserva si aún no se ha corrido --profile
    // Solo se usan como último recurso
    private array $fallbackPrefixes = [
        'tbl_', 'tb_', 't_', 'fld_', 'f_', 'col_', 'c_',
        'id_', 'nb_', 'nm_', 'ds_', 'cd_', 'nu_', 'fc_',
        'fec_', 'nom_', 'des_', 'cod_', 'tip_', 'est_',
        'val_', 'can_', 'pre_', 'per_', 'pro_', 'cli_',
    ];

    // Prefijos descubiertos en el esquema real (se cargan desde la BD)
    private array $discoveredPrefixes = [];

    public function handle(): int
    {
        $this->newLine();
        $this->line('  <fg=cyan;options=bold>MIGRATION TOOLKIT — Mapeo de esquemas</>');
        $this->line('  ' . str_repeat('─', 56));
        $this->newLine();

        // Cargar prefijos descubiertos antes de cualquier operación
        $this->loadDiscoveredPrefixes();

        if ($this->option('profile'))  return $this->profileNamingPatterns();
        if ($this->option('report'))   return $this->showReport();
        if ($this->option('auto'))     return $this->generateAutoMapping();
        if ($this->option('export'))   return $this->exportMapping($this->option('export'));
        if ($this->option('import'))   return $this->importMapping($this->option('import'));
        if ($this->option('validate')) return $this->validateMapping();

        $this->line('  Usa una opción: --profile | --report | --auto | --export=file.csv | --import=file.csv | --validate');
        $this->newLine();
        $this->line('  <fg=yellow>Flujo recomendado con esquema desconocido:</>');
        $this->line('  1. php artisan mig:scan');
        $this->line('  2. php artisan mig:map --profile     ← descubre los prefijos reales');
        $this->line('  3. php artisan mig:map --auto        ← usa los prefijos descubiertos');
        $this->line('  4. php artisan mig:map --export=mapeo.csv');
        return self::SUCCESS;
    }

    // ══════════════════════════════════════════════════════════
    //  FASE NUEVA: PERFILADO DE NOMENCLATURA
    //  Lee el esquema REAL del scan y descubre los patrones
    // ══════════════════════════════════════════════════════════
    private function profileNamingPatterns(): int
    {
        $this->line('  <fg=yellow>Analizando patrones de nomenclatura del esquema real...</>');
        $this->newLine();

        // Verificar que el scan ya se ejecutó
        $totalCols = DB::connection($this->toolkitConnection)
            ->table('mig_inventory_columns')
            ->where('system_key', 'origen')
            ->count();

        if ($totalCols === 0) {
            $this->error('  Sin datos en el inventario. Ejecuta primero: php artisan mig:scan');
            return self::FAILURE;
        }

        $this->line("  Analizando <fg=white;options=bold>{$totalCols}</> columnas del sistema origen...");
        $this->newLine();

        // Obtener todos los nombres reales de columnas y tablas del origen
        $allColumns = DB::connection($this->toolkitConnection)
            ->table('mig_inventory_columns')
            ->where('system_key', 'origen')
            ->get(['db_name', 'table_name', 'column_name', 'data_type']);

        $allTables = DB::connection($this->toolkitConnection)
            ->table('mig_inventory_tables')
            ->where('system_key', 'origen')
            ->pluck('table_name')
            ->toArray();

        // ── ANÁLISIS 1: Prefijos de nombre de tabla ─────────────
        $tablePrefixes = $this->extractPrefixes($allTables, minFrequency: 2);

        // ── ANÁLISIS 2: Prefijos de nombre de columna ───────────
        $columnNames = $allColumns->pluck('column_name')->toArray();
        $columnPrefixes = $this->extractPrefixes($columnNames, minFrequency: 3);

        // ── ANÁLISIS 3: Patrones de tipo de dato por nombre ─────
        $typePatterns = $this->analyzeTypePatterns($allColumns);

        // ── ANÁLISIS 4: Longitud promedio de columnas ───────────
        $avgLen = collect($columnNames)->avg(fn($n) => strlen($n));
        $hasAbbrevStyle = $avgLen < 12; // Nombres < 12 chars → probablemente abreviados

        // ── MOSTRAR RESULTADOS ──────────────────────────────────

        $this->line('  <fg=cyan;options=bold>┌─ Resumen del esquema origen ─────────────────────────────┐</>');
        $this->line("  │  Tablas escaneadas:    <fg=white;options=bold>" . count($allTables) . "</>");
        $this->line("  │  Columnas escaneadas:  <fg=white;options=bold>{$totalCols}</>");
        $this->line("  │  Longitud media nombre: <fg=white;options=bold>" . round($avgLen, 1) . " caracteres</>");
        $this->line("  │  Estilo nomenclatura:  <fg=white;options=bold>" . ($hasAbbrevStyle ? 'Abreviado (probable legacy)' : 'Descriptivo') . "</>");
        $this->line('  <fg=cyan;options=bold>└──────────────────────────────────────────────────────────┘</>');
        $this->newLine();

        // Tabla de nombres de tabla para contexto
        $this->line('  <fg=cyan>Tablas detectadas en el origen:</>');
        $tableChunks = array_chunk($allTables, 4);
        foreach ($tableChunks as $chunk) {
            $this->line('    ' . implode('   ', array_map(fn($t) => "<fg=white>{$t}</>", $chunk)));
        }
        $this->newLine();

        // Prefijos de tablas detectados
        if (!empty($tablePrefixes)) {
            $this->line('  <fg=cyan>Prefijos detectados en nombres de TABLAS:</>');
            $tableData = array_map(fn($p, $freq) => [
                "<fg=yellow>{$p}</>",
                $freq,
                $this->examplesWithPrefix($allTables, $p, 3),
                '<fg=green>Sí</>',
            ], array_keys($tablePrefixes), $tablePrefixes);
            $this->table(['Prefijo', 'Frecuencia', 'Ejemplos', 'Agregar a normalización'], $tableData);
        } else {
            $this->line('  <fg=gray>Sin prefijos recurrentes en nombres de tablas.</> (nomenclatura descriptiva)');
        }
        $this->newLine();

        // Prefijos de columnas detectados
        if (!empty($columnPrefixes)) {
            $this->line('  <fg=cyan>Prefijos detectados en nombres de COLUMNAS:</>');
            $colData = array_map(fn($p, $freq) => [
                "<fg=yellow>{$p}</>",
                $freq,
                $this->examplesWithPrefix($columnNames, $p, 4),
            ], array_keys($columnPrefixes), $columnPrefixes);
            $this->table(['Prefijo', 'Frecuencia', 'Ejemplos de columnas'], $colData);
        } else {
            $this->line('  <fg=gray>Sin prefijos recurrentes en nombres de columnas.</>');
        }
        $this->newLine();

        // Patrones de tipo de dato por sufijo de nombre
        if (!empty($typePatterns)) {
            $this->line('  <fg=cyan>Patrones de tipo detectados (útil para inferir transformaciones):</>');
            $typeData = array_map(fn($pattern) => [
                $pattern['suffix'],
                $pattern['type'],
                $pattern['count'],
                $pattern['examples'],
                $pattern['suggested_transform'],
            ], $typePatterns);
            $this->table(['Sufijo en nombre', 'Tipo SQL', 'Frecuencia', 'Ejemplos', 'Transform sugerido'], $typeData);
        }
        $this->newLine();

        // ── GUARDAR EN BD ────────────────────────────────────────
        $allDiscovered = array_unique(array_merge(
            array_keys($tablePrefixes),
            array_keys($columnPrefixes)
        ));

        $this->saveDiscoveredPrefixes($allDiscovered, $typePatterns);

        // ── RESUMEN Y SIGUIENTE PASO ─────────────────────────────
        $count = count($allDiscovered);
        if ($count > 0) {
            $this->line("  <fg=green>✓</> <fg=white;options=bold>{$count}</> prefijos guardados para el auto-mapeo.");
            $this->newLine();
            $this->line('  <fg=yellow>Siguiente paso:</> ejecuta el mapeo automático con los patrones descubiertos:');
            $this->line('  <fg=white>  php artisan mig:map --auto</>');
        } else {
            $this->line('  <fg=yellow>Sin prefijos que normalizar.</> Los nombres parecen descriptivos.');
            $this->line('  Puedes correr: <fg=white>php artisan mig:map --auto</> directamente.');
        }
        $this->newLine();

        return self::SUCCESS;
    }

    // ══════════════════════════════════════════════════════════
    //  ANÁLISIS DE PREFIJOS
    //  Extrae el token antes del primer '_' y mide su frecuencia
    // ══════════════════════════════════════════════════════════
    private function extractPrefixes(array $names, int $minFrequency = 2): array
    {
        $counts = [];

        foreach ($names as $name) {
            $lower = strtolower($name);

            // Extraer todos los posibles prefijos (1 a 4 tokens antes de '_')
            if (str_contains($lower, '_')) {
                $parts = explode('_', $lower);

                // Prefijo de 1 token: "tbl" de "tbl_clientes"
                $p1 = $parts[0] . '_';
                if (strlen($parts[0]) >= 2 && strlen($parts[0]) <= 5) {
                    $counts[$p1] = ($counts[$p1] ?? 0) + 1;
                }

                // Prefijo de 2 tokens: "tbl_per" de "tbl_per_nombre"
                if (count($parts) >= 3) {
                    $p2 = $parts[0] . '_' . $parts[1] . '_';
                    if (strlen($p2) <= 10) {
                        $counts[$p2] = ($counts[$p2] ?? 0) + 1;
                    }
                }
            }
        }

        // Filtrar por frecuencia mínima y ordenar de mayor a menor
        $filtered = array_filter($counts, fn($c) => $c >= $minFrequency);
        arsort($filtered);

        // Eliminar prefijos redundantes (si "tbl_per_" existe y tiene freq >= "tbl_", ambos son válidos)
        return $filtered;
    }

    // ══════════════════════════════════════════════════════════
    //  ANÁLISIS DE PATRONES DE TIPO
    //  Detecta sufijos que correlacionan con tipos de dato
    //  Ejemplo: columnas terminadas en "_fec" suelen ser CHAR que guardan fechas
    // ══════════════════════════════════════════════════════════
    private function analyzeTypePatterns($columns): array
    {
        // Agrupa columnas por [sufijo_de_nombre → tipo_SQL]
        $patterns = [];

        foreach ($columns as $col) {
            $nameLower = strtolower($col->column_name);
            $parts = explode('_', $nameLower);
            $lastPart = end($parts);  // último token del nombre

            if (strlen($lastPart) < 2) continue;

            $key = "{$lastPart}|{$col->data_type}";
            if (!isset($patterns[$key])) {
                $patterns[$key] = [
                    'suffix'   => $lastPart,
                    'type'     => $col->data_type,
                    'count'    => 0,
                    'examples' => [],
                ];
            }
            $patterns[$key]['count']++;
            if (count($patterns[$key]['examples']) < 3) {
                $patterns[$key]['examples'][] = $col->column_name;
            }
        }

        // Filtrar: solo patrones con al menos 2 ocurrencias
        $patterns = array_filter($patterns, fn($p) => $p['count'] >= 2);

        // Agregar transform sugerido basado en tipo + sufijo
        foreach ($patterns as &$p) {
            $p['examples'] = implode(', ', $p['examples']);
            $p['suggested_transform'] = $this->suggestTransformFromPattern($p['suffix'], $p['type']);
        }

        // Ordenar por frecuencia
        usort($patterns, fn($a, $b) => $b['count'] - $a['count']);

        return array_slice($patterns, 0, 15); // top 15
    }

    private function suggestTransformFromPattern(string $suffix, string $type): string
    {
        $dateTypes   = ['char', 'varchar'];
        $dateSuffixes = ['fec', 'fecha', 'date', 'dt', 'fch'];
        $boolSuffixes = ['est', 'act', 'estado', 'activo', 'flag', 'ind'];
        $numSuffixes  = ['val', 'mto', 'precio', 'pre', 'can', 'qty', 'num'];

        if (in_array($suffix, $dateSuffixes) && in_array($type, $dateTypes)) return 'date_format';
        if (in_array($suffix, $boolSuffixes) && in_array($type, ['char', 'tinyint', 'int'])) return 'expression';
        if (in_array($suffix, $numSuffixes))  return 'direct o cast';

        return 'direct';
    }

    // ══════════════════════════════════════════════════════════
    //  PERSISTIR PREFIJOS EN BD
    // ══════════════════════════════════════════════════════════
    private function saveDiscoveredPrefixes(array $prefixes, array $typePatterns): void
    {
        // Crear tabla si no existe
        DB::connection($this->toolkitConnection)->statement("
            CREATE TABLE IF NOT EXISTS mig_prefix_patterns (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                pattern_type ENUM('table_prefix','column_prefix','type_pattern') NOT NULL,
                pattern      VARCHAR(50) NOT NULL,
                frequency    INT DEFAULT 0,
                metadata     TEXT,
                discovered_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_pattern (pattern_type, pattern)
            ) ENGINE=InnoDB
        ");

        // Guardar prefijos de columnas/tablas
        foreach ($prefixes as $prefix) {
            DB::connection($this->toolkitConnection)->statement("
                INSERT INTO mig_prefix_patterns (pattern_type, pattern, frequency)
                VALUES ('column_prefix', ?, 1)
                ON DUPLICATE KEY UPDATE frequency = frequency + 1, discovered_at = NOW()
            ", [$prefix]);
        }

        // Guardar patrones de tipo (para mejorar inferencia de transform_type)
        foreach ($typePatterns as $p) {
            DB::connection($this->toolkitConnection)->statement("
                INSERT INTO mig_prefix_patterns (pattern_type, pattern, frequency, metadata)
                VALUES ('type_pattern', ?, ?, ?)
                ON DUPLICATE KEY UPDATE frequency = ?, metadata = ?, discovered_at = NOW()
            ", [
                $p['suffix'],
                $p['count'],
                json_encode(['type' => $p['type'], 'transform' => $p['suggested_transform']]),
                $p['count'],
                json_encode(['type' => $p['type'], 'transform' => $p['suggested_transform']]),
            ]);
        }
    }

    // ══════════════════════════════════════════════════════════
    //  CARGAR PREFIJOS DESCUBIERTOS DESDE BD
    //  Se llama al inicio de handle() para tenerlos disponibles
    // ══════════════════════════════════════════════════════════
    private function loadDiscoveredPrefixes(): void
    {
        try {
            $rows = DB::connection($this->toolkitConnection)
                ->table('mig_prefix_patterns')
                ->where('pattern_type', 'column_prefix')
                ->orderByDesc('frequency')
                ->pluck('pattern')
                ->toArray();

            $this->discoveredPrefixes = $rows;
        } catch (\Exception) {
            // La tabla puede no existir aún (antes del primer --profile)
            $this->discoveredPrefixes = [];
        }
    }

    // ══════════════════════════════════════════════════════════
    //  REPORTE DE COBERTURA
    // ══════════════════════════════════════════════════════════
    private function showReport(): int
    {
        $rows = DB::connection($this->toolkitConnection)
            ->select("
                SELECT
                    c.db_name,
                    c.table_name,
                    COUNT(c.id)                                                   AS total_cols,
                    COUNT(m.id)                                                   AS mapeadas,
                    SUM(CASE WHEN m.status = 'validated' THEN 1 ELSE 0 END)      AS validadas,
                    SUM(CASE WHEN m.transform_type = 'skip' THEN 1 ELSE 0 END)   AS ignoradas,
                    ROUND(COUNT(m.id) * 100.0 / COUNT(c.id), 0)                  AS pct
                FROM mig_inventory_columns c
                LEFT JOIN mig_mapping m
                    ON m.src_db = c.db_name
                   AND m.src_table = c.table_name
                   AND m.src_column = c.column_name
                WHERE c.system_key = 'origen'
                GROUP BY c.db_name, c.table_name
                ORDER BY pct ASC, c.db_name, c.table_name
            ");

        $tableData = array_map(fn($r) => [
            $r->db_name,
            $r->table_name,
            $r->total_cols,
            $r->mapeadas,
            $r->validadas,
            $r->ignoradas,
            $this->colorPct($r->pct) . '%',
        ], $rows);

        $this->table(
            ['BD origen', 'Tabla', 'Columnas', 'Mapeadas', 'Validadas', 'Ignoradas', 'Cobertura'],
            $tableData
        );

        $total    = array_sum(array_column($rows, 'total_cols'));
        $mapeadas = array_sum(array_column($rows, 'mapeadas'));
        $pctTotal = $total > 0 ? round($mapeadas * 100 / $total) : 0;

        $this->newLine();
        $this->line("  Total columnas: <fg=white;options=bold>{$total}</> — Mapeadas: <fg=white;options=bold>{$mapeadas}</> — Cobertura global: " . $this->colorPct($pctTotal) . "%");
        $this->newLine();

        return self::SUCCESS;
    }

    // ══════════════════════════════════════════════════════════
    //  AUTO-MAPEO POR SIMILITUD
    //  Ahora usa los prefijos descubiertos por --profile
    // ══════════════════════════════════════════════════════════
    private function generateAutoMapping(): int
    {
        // Advertir si no se ha corrido --profile
        if (empty($this->discoveredPrefixes)) {
            $this->warn('  ⚠ No se han descubierto prefijos todavía.');
            $this->line('  Se usarán los prefijos de reserva. Para mejores resultados ejecuta primero:');
            $this->line('  <fg=yellow>  php artisan mig:map --profile</>');
            $this->newLine();
        } else {
            $count = count($this->discoveredPrefixes);
            $this->line("  <fg=green>✓</> Usando <fg=white;options=bold>{$count}</> prefijos descubiertos del esquema real.");
        }

        // Cargar también los patrones de tipo descubiertos (para inferencia de transform)
        $discoveredTypePatterns = $this->loadTypePatterns();

        $this->line('  <fg=yellow>Generando sugerencias de mapeo automático...</>');
        $this->newLine();

        $srcColumns = DB::connection($this->toolkitConnection)
            ->table('mig_inventory_columns')
            ->where('system_key', 'origen')
            ->get(['db_name', 'table_name', 'column_name', 'data_type', 'full_type']);

        $dstColumns = DB::connection($this->toolkitConnection)
            ->table('mig_inventory_columns')
            ->where('system_key', 'destino')
            ->get(['db_name', 'table_name', 'column_name', 'data_type', 'full_type']);

        $suggestions = 0;
        $skipped     = 0;
        $exactMatch  = 0;
        $fuzzyMatch  = 0;
        $noMatch     = 0;

        foreach ($srcColumns as $src) {
            $exists = DB::connection($this->toolkitConnection)
                ->table('mig_mapping')
                ->where('src_db', $src->db_name)
                ->where('src_table', $src->table_name)
                ->where('src_column', $src->column_name)
                ->exists();

            if ($exists) { $skipped++; continue; }

            $srcNorm = $this->normalizeName($src->column_name);
            $best       = null;
            $bestScore  = PHP_INT_MAX;

            foreach ($dstColumns as $dst) {
                $dstNorm = $this->normalizeName($dst->column_name);

                if ($srcNorm === $dstNorm) {
                    $best = $dst; $bestScore = 0; break;
                }

                $dist = levenshtein($srcNorm, $dstNorm);
                if ($dist < $bestScore && $dist <= 4) {
                    $best = $dst; $bestScore = $dist;
                }
            }

            // Inferir transform_type: primero desde patrones descubiertos, luego por regla
            $transformType = 'direct';
            $transformRule = null;

            if ($best) {
                $transformType = $this->inferTransformTypeFromPatterns(
                    $src->column_name, $src->data_type,
                    $best->data_type, $discoveredTypePatterns
                );
                $transformRule = $this->inferTransformRule(
                    $src->column_name, $src->data_type,
                    $best->column_name, $best->data_type
                );

                if ($bestScore === 0) $exactMatch++;
                else $fuzzyMatch++;
            } else {
                $noMatch++;
            }

            DB::connection($this->toolkitConnection)
                ->table('mig_mapping')
                ->insertOrIgnore([
                    'src_db'         => $src->db_name,
                    'src_table'      => $src->table_name,
                    'src_column'     => $src->column_name,
                    'dst_table'      => $best?->table_name ?? 'REVISAR',
                    'dst_column'     => $best?->column_name ?? 'REVISAR',
                    'transform_type' => $best ? $transformType : 'skip',
                    'transform_rule' => $transformRule,
                    'status'         => $best && $bestScore === 0 ? 'validated' : 'pending',
                    'notes'          => $best
                        ? "Auto [{$src->column_name}→{$best->column_name}] dist={$bestScore} norm=[{$srcNorm}→{$this->normalizeName($best->column_name)}]"
                        : 'Sin correspondencia — revisar manualmente',
                    'created_at'     => now(),
                    'updated_at'     => now(),
                ]);

            $suggestions++;
        }

        $this->line("  <fg=green>✓ Coincidencia exacta:</>    {$exactMatch}  (status: validated)");
        $this->line("  <fg=yellow>⚠ Coincidencia fuzzy:</>    {$fuzzyMatch}  (status: pending — revisar)");
        $this->line("  <fg=red>✗ Sin correspondencia:</>  {$noMatch}  (status: skip — mapear manualmente)");
        $this->line("  <fg=gray>↷ Ya mapeadas (omitidas):</> {$skipped}");
        $this->newLine();
        $this->line('  <fg=yellow>Próximos pasos:</>');
        $this->line('  <fg=white>  php artisan mig:map --report</>    Ver cobertura actual');
        $this->line('  <fg=white>  php artisan mig:map --export=mapeo_revision.csv</>   Exportar para revisión');
        $this->newLine();

        return self::SUCCESS;
    }

    // ══════════════════════════════════════════════════════════
    //  EXPORTAR MMT A CSV
    // ══════════════════════════════════════════════════════════
    private function exportMapping(string $filename): int
    {
        $rows = DB::connection($this->toolkitConnection)
            ->table('mig_mapping')
            ->orderBy('src_db')
            ->orderBy('src_table')
            ->get();

        $fp = fopen($filename, 'w');
        fprintf($fp, chr(0xEF).chr(0xBB).chr(0xBF)); // BOM UTF-8 para Excel

        fputcsv($fp, [
            'id', 'src_db', 'src_table', 'src_column',
            'dst_table', 'dst_column',
            'transform_type', 'transform_rule',
            'status', 'data_classification', 'notes'
        ]);

        foreach ($rows as $row) {
            fputcsv($fp, [
                $row->id, $row->src_db, $row->src_table, $row->src_column,
                $row->dst_table, $row->dst_column,
                $row->transform_type, $row->transform_rule,
                $row->status, $row->data_classification, $row->notes
            ]);
        }

        fclose($fp);

        $this->line("  <fg=green>✓</> Exportado: <fg=white>{$filename}</> (" . $rows->count() . " registros)");
        $this->newLine();

        return self::SUCCESS;
    }

    // ══════════════════════════════════════════════════════════
    //  IMPORTAR MMT DESDE CSV
    // ══════════════════════════════════════════════════════════
    private function importMapping(string $filename): int
    {
        if (!file_exists($filename)) {
            $this->error("  Archivo no encontrado: {$filename}");
            return self::FAILURE;
        }

        $fp      = fopen($filename, 'r');
        $headers = fgetcsv($fp);
        $updated = 0;
        $errors  = 0;

        while (($row = fgetcsv($fp)) !== false) {
            try {
                $data = array_combine($headers, $row);

                DB::connection($this->toolkitConnection)
                    ->table('mig_mapping')
                    ->where('id', $data['id'])
                    ->update([
                        'dst_table'           => $data['dst_table'],
                        'dst_column'          => $data['dst_column'],
                        'transform_type'      => $data['transform_type'],
                        'transform_rule'      => $data['transform_rule'] ?: null,
                        'status'              => $data['status'],
                        'data_classification' => $data['data_classification'],
                        'notes'               => $data['notes'],
                        'updated_at'          => now(),
                    ]);

                $updated++;
            } catch (\Exception $e) {
                $errors++;
                $this->warn("  Fila con error: " . implode(',', $row ?? []));
            }
        }

        fclose($fp);

        $this->line("  <fg=green>✓</> Importados: <fg=white;options=bold>{$updated}</> registros. Errores: {$errors}");
        return self::SUCCESS;
    }

    // ══════════════════════════════════════════════════════════
    //  VALIDAR MMT ANTES DE MIGRAR
    // ══════════════════════════════════════════════════════════
    private function validateMapping(): int
    {
        $this->line('  <fg=yellow>Validando integridad del mapeo...</>');
        $this->newLine();

        $issues = [];

        $unmapped = DB::connection($this->toolkitConnection)->select("
            SELECT c.db_name, c.table_name, c.column_name
            FROM mig_inventory_columns c
            LEFT JOIN mig_mapping m
                ON m.src_db = c.db_name
               AND m.src_table = c.table_name
               AND m.src_column = c.column_name
            WHERE c.system_key = 'origen'
              AND m.id IS NULL
            LIMIT 20
        ");

        if (!empty($unmapped)) {
            $issues[] = count($unmapped) . ' columnas de origen sin mapear.';
            foreach ($unmapped as $u) {
                $this->warn("  ⚠ Sin mapeo: {$u->db_name}.{$u->table_name}.{$u->column_name}");
            }
        }

        $pendingReview = DB::connection($this->toolkitConnection)
            ->table('mig_mapping')->where('dst_column', 'REVISAR')->count();
        if ($pendingReview > 0) $issues[] = "{$pendingReview} mapeos con destino 'REVISAR' sin resolver.";

        $withErrors = DB::connection($this->toolkitConnection)
            ->table('mig_mapping')->where('status', 'error')->count();
        if ($withErrors > 0) $issues[] = "{$withErrors} mapeos con status 'error'.";

        if (empty($issues)) {
            $this->line('  <fg=green>✓ El mapeo está listo para migrar.</>');
            $this->newLine();
            $this->line('  Siguiente paso:');
            $this->line('  <fg=yellow>  php artisan mig:run --module=<tabla_destino> --dry-run</>');
            return self::SUCCESS;
        }

        $this->newLine();
        $this->line('  <fg=red>✗ Se encontraron ' . count($issues) . ' problema(s):</>');
        foreach ($issues as $issue) {
            $this->line("  • {$issue}");
        }

        return self::FAILURE;
    }

    // ══════════════════════════════════════════════════════════
    //  HELPERS
    // ══════════════════════════════════════════════════════════

    /**
     * Normaliza un nombre de columna/tabla eliminando los prefijos
     * descubiertos por --profile. Si no hay prefijos descubiertos,
     * usa la lista de reserva.
     */
    private function normalizeName(string $name): string
    {
        $name = strtolower(trim($name));
        $name = str_replace(['-', ' '], '_', $name);

        // Usar prefijos del esquema REAL si ya se ejecutó --profile
        $prefixes = !empty($this->discoveredPrefixes)
            ? $this->discoveredPrefixes
            : $this->fallbackPrefixes;

        // Ordenar de más largo a más corto para evitar recortes parciales
        usort($prefixes, fn($a, $b) => strlen($b) - strlen($a));

        foreach ($prefixes as $prefix) {
            if (str_starts_with($name, strtolower($prefix))) {
                $stripped = substr($name, strlen($prefix));
                // Solo aplicar si el resultado tiene al menos 2 caracteres
                if (strlen($stripped) >= 2) {
                    return $stripped;
                }
            }
        }

        return $name;
    }

    private function loadTypePatterns(): array
    {
        try {
            $rows = DB::connection($this->toolkitConnection)
                ->table('mig_prefix_patterns')
                ->where('pattern_type', 'type_pattern')
                ->get(['pattern', 'metadata']);

            $result = [];
            foreach ($rows as $row) {
                $meta = json_decode($row->metadata, true);
                $result[$row->pattern] = $meta ?? [];
            }
            return $result;
        } catch (\Exception) {
            return [];
        }
    }

    private function inferTransformTypeFromPatterns(
        string $srcCol, string $srcType, string $dstType, array $typePatterns
    ): string {
        if ($srcType === $dstType) return 'direct';

        // Verificar si el sufijo del nombre tiene un patrón descubierto
        $nameLower = strtolower($srcCol);
        $parts     = explode('_', $nameLower);
        $lastPart  = end($parts);

        if (isset($typePatterns[$lastPart])) {
            return $typePatterns[$lastPart]['transform'] ?? 'direct';
        }

        // Reglas base por tipo
        if (in_array($srcType, ['char', 'varchar']) && in_array($dstType, ['date', 'datetime'])) return 'date_format';
        if (in_array($srcType, ['int', 'bigint'])   && in_array($dstType, ['varchar', 'char']))  return 'cast';
        if (in_array($srcType, ['varchar', 'char']) && in_array($dstType, ['int', 'bigint']))    return 'cast';

        return 'direct';
    }

    private function inferTransformRule(string $srcCol, string $srcType, string $dstCol, string $dstType): ?string
    {
        if (in_array($srcType, ['char', 'varchar']) && in_array($dstType, ['date', 'datetime'])) {
            return "IF(`{$srcCol}` IS NULL OR `{$srcCol}`='', NULL, STR_TO_DATE(`{$srcCol}`, '%Y%m%d'))";
        }
        if (in_array($srcType, ['int', 'bigint']) && in_array($dstType, ['varchar', 'char'])) {
            return "CAST(`{$srcCol}` AS CHAR)";
        }
        return null;
    }

    private function examplesWithPrefix(array $names, string $prefix, int $limit = 3): string
    {
        $examples = array_filter($names, fn($n) => str_starts_with(strtolower($n), strtolower($prefix)));
        return implode(', ', array_slice(array_values($examples), 0, $limit));
    }

    private function colorPct(int $pct): string
    {
        if ($pct >= 80) return "<fg=green>{$pct}</>";
        if ($pct >= 50) return "<fg=yellow>{$pct}</>";
        return "<fg=red>{$pct}</>";
    }
}
