<?php
declare(strict_types=1);

/**
 * enviar_reporte.php — Genera el reporte de estudio en PDF y lo envía por correo (solo CLI).
 *
 * Uso:
 *   php enviar_reporte.php              Genera el PDF (carpeta reportes/) y lo envía por correo.
 *   php enviar_reporte.php --solo-pdf   Solo genera el PDF, sin enviar nada (para probar).
 *
 * Configuración del correo: sección 'correo' de config.php
 * (necesitas una "contraseña de aplicación" de Gmail; ver las instrucciones que te di).
 * Cada ejecución queda anotada en data/envio_reportes.log.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Este script solo se puede ejecutar desde la línea de comandos.\n");
}

require __DIR__ . '/api/db.php';
require __DIR__ . '/lib/plan.php';
require __DIR__ . '/lib/reporte.php';
require __DIR__ . '/lib/correo.php';

/** Muestra el mensaje y lo anota en el archivo de registro. */
function registrar(string $linea): void
{
    echo $linea . "\n";
    $ruta = __DIR__ . '/data/envio_reportes.log';
    @file_put_contents($ruta, date('Y-m-d H:i:s') . '  ' . $linea . "\n", FILE_APPEND);
}

$soloPdf = in_array('--solo-pdf', $argv, true);

try {
    $pdo = conectar();
    $t   = ahora();

    $estadisticas = calcular_estadisticas($pdo, $t);
    $pdf          = construir_pdf($estadisticas);

    $carpeta = __DIR__ . '/reportes';
    if (!is_dir($carpeta) && !mkdir($carpeta, 0775, true) && !is_dir($carpeta)) {
        throw new RuntimeException('No se pudo crear la carpeta reportes/');
    }
    $nombre = 'reporte_' . $t->format('Y-m-d') . '.pdf';
    $ruta   = $carpeta . '/' . $nombre;
    if (file_put_contents($ruta, $pdf) === false) {
        throw new RuntimeException("No se pudo guardar el PDF en $ruta");
    }
    registrar("PDF generado: reportes/$nombre (" . number_format(strlen($pdf) / 1024, 1) . ' KB)');

    if ($soloPdf) {
        exit(0);
    }

    $cfg = config()['correo'];
    if (trim((string) $cfg['clave']) === '') {
        registrar('ERROR: falta la contraseña de aplicación de Gmail. Escríbela en config.php (correo → clave).');
        exit(1);
    }

    enviar_correo(
        $cfg,
        (string) $cfg['destino'],
        'Reporte de estudio - ' . $t->format('d/m/Y'),
        resumen_texto($estadisticas),
        [['nombre' => $nombre, 'tipo' => 'application/pdf', 'contenido' => $pdf]]
    );
    registrar('Correo enviado a ' . $cfg['destino']);
} catch (Throwable $e) {
    registrar('ERROR: ' . $e->getMessage());
    exit(1);
}
