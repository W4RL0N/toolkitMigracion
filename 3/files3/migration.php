<?php

/**
 * config/migration.php
 *
 * Configuración del Migration Toolkit.
 * Define las conexiones, opciones de rendimiento y límites de gobernanza.
 */

return [

    /*
    |--------------------------------------------------------------------------
    | Conexión a la BD de trabajo del toolkit
    |--------------------------------------------------------------------------
    | Esta BD (bd_migration_toolkit) almacena el inventario, el mapeo y los logs.
    | Agrégala a config/database.php con la key 'toolkit'.
    */
    'toolkit_connection' => env('MIG_TOOLKIT_CONNECTION', 'toolkit'),

    /*
    |--------------------------------------------------------------------------
    | Conexión al sistema origen (PHP legacy)
    |--------------------------------------------------------------------------
    | Para múltiples BDs de origen, el toolkit buscará conexiones con el nombre:
    |   {source_connection_prefix}{db_name}
    | Ejemplo: si prefix='origen_' y db_name='clientes', usa conexión 'origen_clientes'
    | Todas deben estar definidas en config/database.php
    */
    'source_connection_prefix' => env('MIG_SOURCE_PREFIX', 'origen_'),

    /*
    |--------------------------------------------------------------------------
    | Conexión al sistema destino (Laravel)
    |--------------------------------------------------------------------------
    */
    'destination_connection' => env('MIG_DESTINATION_CONNECTION', 'mysql'),

    /*
    |--------------------------------------------------------------------------
    | Rendimiento
    |--------------------------------------------------------------------------
    */
    'batch_size'         => env('MIG_BATCH_SIZE', 500),     // registros por lote
    'batch_pause_ms'     => env('MIG_BATCH_PAUSE', 50),     // pausa entre lotes (ms)
    'max_sample_values'  => env('MIG_SAMPLE_VALUES', 3),    // valores de muestra por columna

    /*
    |--------------------------------------------------------------------------
    | Gobernanza — Ley 1581 de 2012
    |--------------------------------------------------------------------------
    | Campos que deben ser tratados como sensibles.
    | El toolkit advertirá si detecta estos patrones en los nombres de columnas.
    */
    'sensitive_patterns' => [
        // Identificadores personales
        'cedula', 'nit', 'rut', 'dni', 'passport', 'pasaporte',
        // Datos de contacto
        'email', 'correo', 'telefono', 'celular', 'phone', 'movil',
        // Datos financieros
        'cuenta', 'tarjeta', 'card', 'salario', 'sueldo',
        // Datos de salud
        'diagnostico', 'enfermedad', 'medicamento',
        // Datos biométricos
        'huella', 'biometrico', 'firma',
    ],

    /*
    |--------------------------------------------------------------------------
    | Orden de migración por módulos
    |--------------------------------------------------------------------------
    | Define el orden en que se migran los módulos para respetar las FKs.
    | Las tablas padre deben ir antes que las tablas hijas.
    | Si está vacío, el toolkit ordena alfabéticamente.
    */
    'migration_order' => [
        // Ejemplo:
        // 'paises',
        // 'departamentos',
        // 'ciudades',
        // 'personas',
        // 'usuarios',
        // 'productos',
        // 'pedidos',
        // 'detalle_pedidos',
    ],

    /*
    |--------------------------------------------------------------------------
    | Opciones de validación
    |--------------------------------------------------------------------------
    */
    'validation' => [
        'require_100_pct_mapping' => false,  // si true, falla si hay columnas sin mapear
        'checksum_on_pk_only'     => true,   // más rápido: checksum solo en PKs
        'abort_on_count_mismatch' => true,   // si los conteos no cuadran, hace rollback
        'count_tolerance_pct'     => 0,      // % de tolerancia en diferencia de conteos (0 = exacto)
    ],

];
