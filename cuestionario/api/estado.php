<?php
declare(strict_types=1);

/**
 * GET /api/estado.php
 * Resumen para la pantalla de inicio: qué día es, en qué modo estamos
 * y cuánto se lleva del plan de hoy.
 */
require __DIR__ . '/db.php';
require __DIR__ . '/../lib/plan.php';

try {
    exigir_metodo('GET');

    $pdo = conectar();
    $t   = ahora();
    $dia = $t->format('Y-m-d');

    responder_json([
        'fecha'      => $dia,
        'dia_semana' => DIAS_ES[(int) $t->format('N')],
        'modo'       => es_dia_habil($t) ? 'practica' : 'repaso',
        'practica'   => progreso_practica($pdo, $dia),
        'repaso'     => progreso_repaso($pdo, $dia),
    ]);
} catch (Throwable $e) {
    manejar_error($e);
}
