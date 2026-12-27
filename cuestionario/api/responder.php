<?php
declare(strict_types=1);

require __DIR__ . '/db.php';

try {
    exigir_metodo('POST');
    $pdo = conectar();

    $body = json_decode(file_get_contents('php://input'), true);
    $id      = isset($body['id']) ? (int)$body['id'] : 0;
    $elegida = isset($body['elegida']) ? strtolower((string)$body['elegida']) : '';

    if ($id <= 0 || !in_array($elegida, ['a','b','c','d'], true)) {
        responder_json(['error' => 'Datos inválidos'], 400);
    }

    $stmt = $pdo->prepare("SELECT id, correcta, opcion_a, opcion_b, opcion_c, opcion_d, materia FROM preguntas WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $p = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$p) {
        responder_json(['error' => 'Pregunta no encontrada'], 404);
    }

    $correcta = strtolower($p['correcta']);
    $acierto  = ($elegida === $correcta) ? 1 : 0;

    // Si falla, actualizar contador fallada en preguntas (opcional pero útil)
    if (!$acierto) {
        $upd = $pdo->prepare("UPDATE preguntas SET fallada = 1, veces_fallada = veces_fallada + 1 WHERE id = :id");
        $upd->execute([':id' => $id]);
    }

    $ins = $pdo->prepare("
        INSERT INTO respuestas_log (pregunta_id, elegida, acierto, fecha, modo, dia, semana)
        VALUES (:pid, :elegida, :acierto, datetime('now', 'localtime'), :modo, :dia, :semana)
    ");
    $ins->execute([
        ':pid'     => $id,
        ':elegida' => $elegida,
        ':acierto' => $acierto,
        ':modo'    => '',
        ':dia'     => date('Y-m-d'),
        ':semana'  => date('Y-m-d'),
    ]);

    responder_json([
        'acierto'        => (bool)$acierto,
        'correcta'       => $correcta,
        'texto_correcta' => $p['opcion_' . $correcta] ?? '',
        'materia'        => (string)($p['materia'] ?? ''),
    ]);

} catch (Throwable $e) {
    manejar_error($e);
}