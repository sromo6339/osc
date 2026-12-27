<?php
declare(strict_types=1);

/**
 * GET /api/todas.php
 * Devuelve TODAS las preguntas con su respuesta correcta (para consulta/estudio).
 * Parámetro opcional: ?materia=Derecho%20Registral
 */
require __DIR__ . '/db.php';

try {
    exigir_metodo('GET');

    $pdo     = conectar();
    $materia = isset($_GET['materia']) ? trim((string) $_GET['materia']) : '';

    if ($materia !== '') {
        $st = $pdo->prepare(
            'SELECT id, texto, opcion_a, opcion_b, opcion_c, opcion_d, correcta, materia
               FROM preguntas WHERE materia = :m ORDER BY id'
        );
        $st->execute([':m' => $materia]);
        $filas = $st->fetchAll();
    } else {
        $filas = $pdo->query(
            'SELECT id, texto, opcion_a, opcion_b, opcion_c, opcion_d, correcta, materia
               FROM preguntas ORDER BY id'
        )->fetchAll();
    }

    $out = array_map(static fn($f) => [
        'id'       => (int) $f['id'],
        'texto'    => $f['texto'],
        'materia'  => $f['materia'],
        'opciones' => [
            'a' => $f['opcion_a'],
            'b' => $f['opcion_b'],
            'c' => $f['opcion_c'],
            'd' => $f['opcion_d'],
        ],
        'correcta'       => $f['correcta'],
        'texto_correcta' => $f['opcion_' . $f['correcta']],
    ], $filas);

    responder_json(['total' => count($out), 'preguntas' => $out]);
} catch (Throwable $e) {
    manejar_error($e);
}