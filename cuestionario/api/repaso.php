<?php
declare(strict_types=1);

require __DIR__ . '/db.php';
require_once __DIR__ . '/limpieza.php';

try {
    exigir_metodo('GET');
    $pdo = conectar();

    // Limpieza automática domingo >= 12:00
    limpiar_errores_si_toca($pdo);

    $totalErrores = (int)$pdo->query("
        SELECT COUNT(DISTINCT pregunta_id)
        FROM respuestas_log
        WHERE acierto = 0
    ")->fetchColumn();

    if ($totalErrores === 0) {
        responder_json([
            'error'  => 'No tienes errores pendientes por repasar. ¡Buen trabajo! 🎉',
            'codigo' => 'sin_errores',
        ], 404);
    }

    // Pregunta fallada aleatoria
    $stmt = $pdo->query("
        SELECT p.id, p.texto, p.materia, p.opcion_a, p.opcion_b, p.opcion_c, p.opcion_d, p.correcta
        FROM preguntas p
        WHERE EXISTS (
            SELECT 1 FROM respuestas_log r
            WHERE r.pregunta_id = p.id AND r.acierto = 0
        )
        ORDER BY RANDOM()
        LIMIT 1
    ");
    $fila = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$fila) {
        responder_json([
            'error'  => 'No tienes errores pendientes por repasar.',
            'codigo' => 'sin_errores',
        ], 404);
    }

    responder_json([
        'id'       => (int)$fila['id'],
        'texto'    => $fila['texto'],
        'materia'  => (string)($fila['materia'] ?? ''),
        'opciones' => [
            'a' => $fila['opcion_a'],
            'b' => $fila['opcion_b'],
            'c' => $fila['opcion_c'],
            'd' => $fila['opcion_d'],
        ],
        'progreso' => [
            'actual' => 1,
            'total'  => $totalErrores,
        ],
    ]);

} catch (Throwable $e) {
    manejar_error($e);
}