<?php
declare(strict_types=1);

/**
 * lib/plan.php — Lógica del plan de estudio semanal.
 *
 *  - Lunes a viernes: PRÁCTICA. Cada día se responden 80 preguntas repartidas por materia
 *    (ver 'cuotas' en config.php). Ninguna pregunta se repite dentro de la misma semana
 *    y primero salen las que nunca se han resuelto.
 *  - Sábado y domingo: REPASO. Solo salen las preguntas falladas; cada una se presenta
 *    una vez por día de repaso.
 */

/** Nombres de los días (1 = lunes ... 7 = domingo). */
const DIAS_ES = [1 => 'lunes', 2 => 'martes', 3 => 'miércoles', 4 => 'jueves', 5 => 'viernes', 6 => 'sábado', 7 => 'domingo'];

/**
 * Fecha y hora actuales en la zona horaria configurada.
 * Para probar sin esperar al día real: define CUESTIONARIO_FECHA="2026-12-19 10:00".
 */
function ahora(): DateTimeImmutable
{
    $zona = new DateTimeZone(date_default_timezone_get());
    $simulada = getenv('CUESTIONARIO_FECHA');
    if (is_string($simulada) && $simulada !== '') {
        try {
            return new DateTimeImmutable($simulada, $zona);
        } catch (Throwable) {
            // Fecha simulada inválida: se usa la hora real.
        }
    }
    return new DateTimeImmutable('now', $zona);
}

/** ¿Es lunes a viernes? */
function es_dia_habil(DateTimeImmutable $t): bool
{
    return (int) $t->format('N') <= 5;
}

/** Fecha (AAAA-MM-DD) del lunes de la semana de $t. Sábado y domingo pertenecen a la semana que termina. */
function lunes_de_la_semana(DateTimeImmutable $t): string
{
    $retroceso = (int) $t->format('N') - 1;
    return $t->modify('-' . $retroceso . ' days')->format('Y-m-d');
}

/**
 * Progreso de la práctica de un día, por materia.
 *
 * @return array{meta:int,hechas:int,restantes:int,materias:list<array{materia:string,meta:int,hechas:int}>}
 */
function progreso_practica(PDO $pdo, string $dia): array
{
    $cuotas = config()['cuotas'];

    $stmt = $pdo->prepare(
        "SELECT p.materia AS materia, COUNT(*) AS n
           FROM respuestas_log r
           JOIN preguntas p ON p.id = r.pregunta_id
          WHERE r.dia = :dia AND r.modo = 'practica'
          GROUP BY p.materia"
    );
    $stmt->execute([':dia' => $dia]);
    $hechasPorMateria = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

    $materias = [];
    $hechas   = 0;
    foreach ($cuotas as $materia => $meta) {
        $h = (int) ($hechasPorMateria[$materia] ?? 0);
        $materias[] = ['materia' => (string) $materia, 'meta' => (int) $meta, 'hechas' => $h];
        $hechas += min($h, (int) $meta);
    }
    $meta = (int) array_sum($cuotas);

    return ['meta' => $meta, 'hechas' => $hechas, 'restantes' => $meta - $hechas, 'materias' => $materias];
}

/**
 * Elige la siguiente pregunta de práctica para hoy.
 *
 * Reglas: la materia se sortea con probabilidad proporcional a lo que le falta por
 * completar hoy; dentro de la materia no puede haber salido esta semana y se prefieren
 * las menos respondidas (las nunca resueltas primero).
 *
 * @return array{fila:?array<string,mixed>,motivo:?string} motivo: 'dia_completo' | 'sin_preguntas'
 */
function siguiente_pregunta_practica(PDO $pdo, DateTimeImmutable $t): array
{
    $progreso = progreso_practica($pdo, $t->format('Y-m-d'));

    // Cuánto falta hoy en cada materia.
    $faltan = [];
    foreach ($progreso['materias'] as $m) {
        $resto = $m['meta'] - $m['hechas'];
        if ($resto > 0) {
            $faltan[$m['materia']] = $resto;
        }
    }
    if ($faltan === []) {
        return ['fila' => null, 'motivo' => 'dia_completo'];
    }

    $stmt = $pdo->prepare(
        "SELECT p.*
           FROM preguntas p
           LEFT JOIN (SELECT pregunta_id, COUNT(*) AS n, MAX(fecha) AS ultima
                        FROM respuestas_log GROUP BY pregunta_id) l ON l.pregunta_id = p.id
          WHERE p.materia = :materia
            AND NOT EXISTS (SELECT 1 FROM respuestas_log r
                             WHERE r.pregunta_id = p.id AND r.semana = :semana)
          ORDER BY COALESCE(l.n, 0) ASC, COALESCE(l.ultima, '') ASC, RANDOM()
          LIMIT 1"
    );
    $semana = lunes_de_la_semana($t);

    while ($faltan !== []) {
        // Sorteo ponderado por lo que falta de cada materia.
        $tiro = random_int(1, (int) array_sum($faltan));
        $elegida = (string) array_key_first($faltan);
        foreach ($faltan as $materia => $resto) {
            $tiro -= $resto;
            if ($tiro <= 0) {
                $elegida = (string) $materia;
                break;
            }
        }

        $stmt->execute([':materia' => $elegida, ':semana' => $semana]);
        $fila = $stmt->fetch();
        $stmt->closeCursor();
        if ($fila !== false) {
            return ['fila' => $fila, 'motivo' => null];
        }
        // Esa materia no tiene más preguntas disponibles esta semana: se descarta.
        unset($faltan[$elegida]);
    }

    return ['fila' => null, 'motivo' => 'sin_preguntas'];
}

/**
 * Progreso del repaso de un día.
 *
 * @return array{pendientes:int,hechas_hoy:int,disponibles_hoy:int}
 */
function progreso_repaso(PDO $pdo, string $dia): array
{
    $pendientes = (int) $pdo->query('SELECT COUNT(*) FROM preguntas WHERE fallada = 1')->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT COUNT(DISTINCT pregunta_id) FROM respuestas_log WHERE dia = :dia AND modo = 'repaso'"
    );
    $stmt->execute([':dia' => $dia]);
    $hechas = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM preguntas p
          WHERE p.fallada = 1
            AND NOT EXISTS (SELECT 1 FROM respuestas_log r
                             WHERE r.pregunta_id = p.id AND r.dia = :dia AND r.modo = 'repaso')"
    );
    $stmt->execute([':dia' => $dia]);
    $disponibles = (int) $stmt->fetchColumn();

    return ['pendientes' => $pendientes, 'hechas_hoy' => $hechas, 'disponibles_hoy' => $disponibles];
}

/**
 * Siguiente pregunta de repaso: una fallada que aún no se haya presentado hoy.
 *
 * @return array<string,mixed>|null
 */
function siguiente_pregunta_repaso(PDO $pdo, string $dia): ?array
{
    $stmt = $pdo->prepare(
        "SELECT p.* FROM preguntas p
          WHERE p.fallada = 1
            AND NOT EXISTS (SELECT 1 FROM respuestas_log r
                             WHERE r.pregunta_id = p.id AND r.dia = :dia AND r.modo = 'repaso')
          ORDER BY RANDOM() LIMIT 1"
    );
    $stmt->execute([':dia' => $dia]);
    $fila = $stmt->fetch();
    return $fila === false ? null : $fila;
}
