<?php
declare(strict_types=1);

require __DIR__ . '/db.php';
require_once __DIR__ . '/limpieza.php';

try {
    exigir_metodo('GET');
    $pdo = conectar();
    limpiar_errores_si_toca($pdo);

    $total = (int)$pdo->query("
        SELECT COUNT(DISTINCT pregunta_id)
        FROM respuestas_log
        WHERE acierto = 0
    ")->fetchColumn();

    responder_json(['total' => $total]);

} catch (Throwable $e) {
    manejar_error($e);
}