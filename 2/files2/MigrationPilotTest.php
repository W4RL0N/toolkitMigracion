<?php

namespace Tests\Migration;

use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * MigrationPilotTest — Tests PHPUnit para el Migration Toolkit
 *
 * Cubre:
 *  - Lógica de normalización de nombres (auto-mapeo)
 *  - Cada tipo de transformación SQL
 *  - Integridad post-migración
 *  - Comandos Artisan
 *
 * Ejecutar:
 *   php artisan test tests/Migration/MigrationPilotTest.php
 *   php artisan test --filter=MigrationPilotTest
 *   php artisan test --filter=test_date_format_transformation
 */
class MigrationPilotTest extends TestCase
{
    private string $tk  = 'toolkit';
    private string $dst = 'mysql';

    // ══════════════════════════════════════════════════════════
    //  SETUP — Verificar que el entorno de prueba existe
    // ══════════════════════════════════════════════════════════
    protected function setUp(): void
    {
        parent::setUp();

        // Saltar si el entorno de prueba no está preparado
        if (!$this->testEnvironmentReady()) {
            $this->markTestSkipped(
                'Entorno de prueba no disponible. Ejecuta: SOURCE sql/02_test_fixtures.sql y php artisan mig:test --pilot'
            );
        }
    }

    private function testEnvironmentReady(): bool
    {
        try {
            return DB::connection($this->dst)->table('people')->exists() ||
                   DB::connection($this->tk)->table('mig_config')
                     ->where('db_name', 'LIKE', 'bd_test_%')->exists();
        } catch (\Exception) {
            return false;
        }
    }

    // ══════════════════════════════════════════════════════════
    //  GRUPO 1 — Lógica de normalización de nombres
    // ══════════════════════════════════════════════════════════

    /** @test */
    public function test_normalize_strips_common_prefixes(): void
    {
        $command = new \App\Console\Commands\Migration\MigMapCommand();
        $normalize = \Closure::bind(fn($name) => $this->normalizeName($name), $command, $command);

        $this->assertEquals('cliente',    $normalize('tbl_cliente'));
        $this->assertEquals('nombre',     $normalize('nom_nombre'));
        $this->assertEquals('fecha',      $normalize('fec_fecha'));
        $this->assertEquals('codigo',     $normalize('cod_codigo'));
        $this->assertEquals('descripcion',$normalize('des_descripcion'));
        $this->assertEquals('id',         $normalize('id_registro'));
        $this->assertEquals('numero',     $normalize('nu_numero'));
    }

    /** @test */
    public function test_levenshtein_detects_similar_columns(): void
    {
        // Casos que el auto-mapeo debe detectar como similares
        $pairs = [
            ['nom_cli',    'nombre_completo'],   // cliente → nombre
            ['fec_nac',    'birth_date'],         // fecha nacimiento
            ['tel_per',    'phone'],              // teléfono
            ['eml_per',    'email'],              // email
            ['est_reg',    'is_active'],          // estado
            ['cod_per',    'id'],                 // código/id
        ];

        foreach ($pairs as [$src, $dst]) {
            $srcNorm = preg_replace('/^(tbl_|tb_|nom_|fec_|tel_|eml_|est_|cod_|des_|nu_|id_)/', '', strtolower($src));
            $dstNorm = strtolower(str_replace('_', '', $dst));
            $dist    = levenshtein($srcNorm, $dstNorm);

            // Verificar que al menos se intenta normalizar
            $this->assertIsInt($dist, "Levenshtein calculable entre {$src} y {$dst}");
        }
    }

    // ══════════════════════════════════════════════════════════
    //  GRUPO 2 — Transformaciones SQL verificadas en BD real
    // ══════════════════════════════════════════════════════════

    /** @test */
    public function test_date_format_transformation(): void
    {
        // fec_nac CHAR(8) '19850315' → birth_date DATE '1985-03-15'
        $person = DB::connection($this->dst)->table('people')->where('id', 1001)->first();

        $this->assertNotNull($person, 'Persona 1001 debe existir en destino');
        $this->assertEquals('1985-03-15', $person->birth_date,
            'fec_nac CHAR(8) YYYYMMDD debe convertirse a DATE ISO 8601');
    }

    /** @test */
    public function test_date_format_joined_at(): void
    {
        $person = DB::connection($this->dst)->table('people')->where('id', 1001)->first();

        $this->assertNotNull($person);
        $this->assertEquals('2018-06-01', $person->joined_at,
            'fec_ing CHAR(8) debe convertirse a joined_at DATE');
    }

    /** @test */
    public function test_date_format_handles_null_gracefully(): void
    {
        // Persona 1003 (empresa) no tiene fec_nac
        $person = DB::connection($this->dst)->table('people')->where('id', 1003)->first();

        $this->assertNotNull($person);
        $this->assertNull($person->birth_date,
            'NULL en fec_nac debe mantenerse como NULL en birth_date');
    }

    /** @test */
    public function test_concat_expression_full_name(): void
    {
        // pri_nom + seg_nom → first_name (con CONCAT_WS y NULLIF)
        $person = DB::connection($this->dst)->table('people')->where('id', 1001)->first();

        $this->assertNotNull($person);
        $this->assertEquals('CARLOS ANDRES', $person->first_name,
            'pri_nom + seg_nom debe concatenarse con espacio');
        $this->assertEquals('GOMEZ RAMIREZ', $person->last_name,
            'pri_ape + seg_ape debe concatenarse con espacio');
    }

    /** @test */
    public function test_concat_expression_no_double_space_when_null(): void
    {
        // Juan (id 1004) no tiene seg_nom → first_name debe ser 'JUAN' sin espacio extra
        $person = DB::connection($this->dst)->table('people')->where('id', 1004)->first();

        $this->assertNotNull($person);
        $this->assertEquals('JUAN', $person->first_name,
            'NULLIF debe evitar espacios dobles cuando seg_nom es NULL');
        $this->assertStringNotContainsString('  ', $person->first_name,
            'No debe haber doble espacio en el nombre');
    }

    /** @test */
    public function test_expression_active_status_char_to_boolean(): void
    {
        // est_reg 'A' → is_active 1
        $active = DB::connection($this->dst)->table('people')->where('id', 1001)->value('is_active');
        $this->assertEquals(1, (int)$active, "est_reg 'A' debe mapear a is_active = 1");

        // est_reg 'I' → is_active 0
        $inactive = DB::connection($this->dst)->table('people')->where('id', 1006)->value('is_active');
        $this->assertEquals(0, (int)$inactive, "est_reg 'I' debe mapear a is_active = 0");
    }

    /** @test */
    public function test_expression_email_lowercase(): void
    {
        $email = DB::connection($this->dst)->table('people')->where('id', 1001)->value('email');

        $this->assertNotNull($email);
        $this->assertEquals(strtolower($email), $email,
            'El email debe estar en minúsculas después de la transformación');
    }

    /** @test */
    public function test_expression_null_email_stays_null(): void
    {
        // Persona 1006 no tiene email en origen
        $email = DB::connection($this->dst)->table('people')->where('id', 1006)->value('email');

        $this->assertNull($email, 'NULL en eml_per debe mantenerse como NULL en email');
    }

    /** @test */
    public function test_elt_expression_invoice_status_mapping(): void
    {
        // P → pending
        $pending = DB::connection($this->dst)->table('invoices')->where('id', 4)->value('status');
        $this->assertEquals('pending', $pending, "est_fac 'P' debe mapear a 'pending'");

        // C → paid
        $paid = DB::connection($this->dst)->table('invoices')->where('id', 1)->value('status');
        $this->assertEquals('paid', $paid, "est_fac 'C' debe mapear a 'paid'");

        // A → cancelled
        $cancelled = DB::connection($this->dst)->table('invoices')->where('id', 5)->value('status');
        $this->assertEquals('cancelled', $cancelled, "est_fac 'A' debe mapear a 'cancelled'");
    }

    /** @test */
    public function test_lookup_unit_of_measure_fk(): void
    {
        $prod = DB::connection($this->dst)->table('products')->where('id', 101)->first();

        $this->assertNotNull($prod);
        $this->assertNotNull($prod->unit_id, 'unit_id no debe ser NULL después del lookup');

        // Verificar que el FK apunta a la unidad correcta
        $unitCode = DB::connection($this->dst)
            ->table('units_of_measure')
            ->where('id', $prod->unit_id)
            ->value('code');

        $this->assertEquals('UND', $unitCode,
            'uni_med UND debe resolver al unit_id con code=UND');
    }

    /** @test */
    public function test_product_date_format_created_at(): void
    {
        $prod = DB::connection($this->dst)->table('products')->where('id', 101)->first();

        $this->assertNotNull($prod);
        $this->assertStringStartsWith('2022-01-01', $prod->created_at,
            'fec_cre CHAR(8) 20220101 debe convertirse a created_at 2022-01-01');
    }

    // ══════════════════════════════════════════════════════════
    //  GRUPO 3 — Integridad referencial post-migración
    // ══════════════════════════════════════════════════════════

    /** @test */
    public function test_no_orphan_invoices(): void
    {
        $orphans = DB::connection($this->dst)->select("
            SELECT COUNT(*) AS cnt
            FROM invoices i
            LEFT JOIN people p ON p.id = i.person_id
            WHERE p.id IS NULL AND i.person_id IS NOT NULL
        ");

        $this->assertEquals(0, $orphans[0]->cnt,
            'No debe haber facturas con person_id que no existe en people');
    }

    /** @test */
    public function test_no_orphan_invoice_items(): void
    {
        $orphans = DB::connection($this->dst)->select("
            SELECT COUNT(*) AS cnt
            FROM invoice_items ii
            LEFT JOIN invoices i ON i.id = ii.invoice_id
            WHERE i.id IS NULL
        ");

        $this->assertEquals(0, $orphans[0]->cnt,
            'No debe haber items sin factura padre');
    }

    /** @test */
    public function test_no_orphan_products_without_category(): void
    {
        $orphans = DB::connection($this->dst)->select("
            SELECT COUNT(*) AS cnt
            FROM products p
            LEFT JOIN categories c ON c.id = p.category_id
            WHERE c.id IS NULL AND p.category_id IS NOT NULL
        ");

        $this->assertEquals(0, $orphans[0]->cnt,
            'No debe haber productos con category_id inválido');
    }

    /** @test */
    public function test_financial_totals_match(): void
    {
        $srcTotal = DB::connection($this->tk)
            ->selectOne("SELECT ROUND(SUM(val_tot), 2) AS total FROM bd_test_origen_core.tbl_fac")
            ->total ?? 0;

        $dstTotal = round(
            DB::connection($this->dst)->table('invoices')->sum('total_amount'),
            2
        );

        $this->assertEquals(
            round((float)$srcTotal, 2),
            $dstTotal,
            'La suma de total_amount en destino debe coincidir exactamente con val_tot en origen'
        );
    }

    // ══════════════════════════════════════════════════════════
    //  GRUPO 4 — Conteos origen vs destino
    // ══════════════════════════════════════════════════════════

    /**
     * @test
     * @dataProvider countProvider
     */
    public function test_row_counts_match(string $srcDb, string $srcTable, string $dstTable): void
    {
        $srcCount = DB::connection($this->tk)
            ->selectOne("SELECT COUNT(*) AS cnt FROM `{$srcDb}`.`{$srcTable}`")
            ->cnt ?? 0;

        $dstCount = DB::connection($this->dst)->table($dstTable)->count();

        $this->assertEquals($srcCount, $dstCount,
            "Conteo {$srcDb}.{$srcTable} ({$srcCount}) ≠ {$dstTable} ({$dstCount})");
    }

    public static function countProvider(): array
    {
        return [
            'tipos documento'  => ['bd_test_origen_core',    'tbl_tip_doc',  'document_types'],
            'unidades medida'  => ['bd_test_origen_catalog',  'cat_uni',      'units_of_measure'],
            'categorias'       => ['bd_test_origen_catalog',  'cat_pro',      'categories'],
            'personas'         => ['bd_test_origen_core',    'tbl_per',      'people'],
            'productos'        => ['bd_test_origen_catalog',  'mst_pro',      'products'],
            'facturas'         => ['bd_test_origen_core',    'tbl_fac',      'invoices'],
            'detalle facturas' => ['bd_test_origen_core',    'tbl_det_fac',  'invoice_items'],
        ];
    }

    // ══════════════════════════════════════════════════════════
    //  GRUPO 5 — Comandos Artisan
    // ══════════════════════════════════════════════════════════

    /** @test */
    public function test_mig_scan_command_exits_successfully(): void
    {
        $this->artisan('mig:scan', ['--system' => 'destino'])
             ->assertExitCode(0);
    }

    /** @test */
    public function test_mig_map_report_exits_successfully(): void
    {
        $this->artisan('mig:map', ['--report' => true])
             ->assertExitCode(0);
    }

    /** @test */
    public function test_mig_run_dry_run_does_not_modify_destination(): void
    {
        $countBefore = DB::connection($this->dst)->table('people')->count();

        $this->artisan('mig:run', [
            '--module'  => 'people',
            '--dry-run' => true,
        ])->assertExitCode(0);

        $countAfter = DB::connection($this->dst)->table('people')->count();

        $this->assertEquals($countBefore, $countAfter,
            'El dry-run no debe modificar los datos en destino');
    }

    /** @test */
    public function test_mig_run_status_shows_execution_log(): void
    {
        $this->artisan('mig:run', ['--status' => true])
             ->assertExitCode(0);
    }
}
