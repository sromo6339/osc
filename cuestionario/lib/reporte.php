<?php
declare(strict_types=1);

/**
 * lib/reporte.php — Estadísticas del estudio y construcción del PDF del reporte.
 *
 * Cada pregunta se clasifica en UNA sola categoría según su historial
 * (n = veces respondida, e = veces fallada):
 *   pendientes         n = 0                    nunca se ha resuelto
 *   correctas_una_vez  n = 1 y e = 0            acertada una sola vez (aún no ha vuelto a salir)
 *   dominadas          n >= 2 y e = 0           salió repetida y siempre se respondió bien
 *   fallo1_corregida   e = 1 y ya no está fallada   fallada una vez y corregida después
 *   fallo1_pendiente   e = 1 y sigue fallada        fallada una vez, aún sin repasar
 *   recurrentes        e >= 2                   errores recurrentes
 * Así las categorías suman exactamente el total de preguntas.
 */

require_once __DIR__ . '/pdf.php';
require_once __DIR__ . '/plan.php';

/** Texto de porcentaje con coma decimal, p. ej. "72,5 %". */
function etiqueta_pct(int $parte, int $todo): string
{
    if ($todo <= 0) {
        return '—';
    }
    return str_replace('.', ',', sprintf('%.1F', $parte / $todo * 100)) . ' %';
}

/**
 * Calcula todas las cifras del reporte.
 *
 * @return array<string,mixed>
 */
function calcular_estadisticas(PDO $pdo, DateTimeImmutable $t): array
{
    $cfg    = config();
    $cuotas = $cfg['cuotas'];

    $nuevo = static fn(): array => [
        'total' => 0, 'pendientes' => 0, 'correctas_una_vez' => 0, 'dominadas' => 0,
        'fallo1_corregida' => 0, 'fallo1_pendiente' => 0, 'recurrentes' => 0,
        'recurrentes_pendientes' => 0, 'resp_correctas' => 0, 'resp_incorrectas' => 0,
    ];

    $global = $nuevo();
    $porMateria = [];
    $recurrentes = [];

    $sql = 'SELECT p.id, p.texto, p.materia, p.fallada, COALESCE(l.n, 0) AS n, COALESCE(l.a, 0) AS a
              FROM preguntas p
              LEFT JOIN (SELECT pregunta_id, COUNT(*) AS n, SUM(acierto) AS a
                           FROM respuestas_log GROUP BY pregunta_id) l ON l.pregunta_id = p.id';

    foreach ($pdo->query($sql) as $f) {
        $materia = trim((string) $f['materia']) !== '' ? (string) $f['materia'] : 'Sin materia';
        $porMateria[$materia] ??= $nuevo();

        $n = (int) $f['n'];
        $a = (int) $f['a'];
        $e = $n - $a;
        $fallada = (int) $f['fallada'] === 1;

        $categoria = match (true) {
            $n === 0              => 'pendientes',
            $e === 0 && $n === 1  => 'correctas_una_vez',
            $e === 0              => 'dominadas',
            $e === 1 && $fallada  => 'fallo1_pendiente',
            $e === 1              => 'fallo1_corregida',
            default               => 'recurrentes',
        };

        foreach ([&$global, &$porMateria[$materia]] as &$b) {
            $b['total']++;
            $b[$categoria]++;
            $b['resp_correctas']   += $a;
            $b['resp_incorrectas'] += $e;
            if ($categoria === 'recurrentes' && $fallada) {
                $b['recurrentes_pendientes']++;
            }
        }
        unset($b);

        if ($categoria === 'recurrentes') {
            $recurrentes[] = ['materia' => $materia, 'texto' => (string) $f['texto'], 'errores' => $e, 'pendiente' => $fallada];
        }
    }

    // Materias en el orden del plan y después las demás por orden alfabético.
    $ordenadas = [];
    foreach (array_keys($cuotas) as $m) {
        if (isset($porMateria[$m])) {
            $ordenadas[$m] = $porMateria[$m];
        } else {
            $ordenadas[(string) $m] = $nuevo();
        }
    }
    $otras = array_diff_key($porMateria, $ordenadas);
    ksort($otras);
    $ordenadas += $otras;

    usort($recurrentes, static fn(array $x, array $y): int =>
        [$y['errores'], $x['materia'], $x['texto']] <=> [$x['errores'], $y['materia'], $y['texto']]);
    $limite = 40;

    // Actividad de hoy.
    $dia = $t->format('Y-m-d');
    $stmt = $pdo->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(acierto), 0) AS a FROM respuestas_log WHERE dia = :dia');
    $stmt->execute([':dia' => $dia]);
    $hoyFila = $stmt->fetch();
    $hoyN = (int) $hoyFila['n'];
    $hoyA = (int) $hoyFila['a'];
    $habil = es_dia_habil($t);

    return [
        'generado'        => $t,
        'global'          => $global,
        'materias'        => $ordenadas,
        'recurrentes'     => array_slice($recurrentes, 0, $limite),
        'recurrentes_mas' => max(0, count($recurrentes) - $limite),
        'hoy'             => [
            'modo'        => $habil ? 'practica' : 'repaso',
            'respondidas' => $hoyN,
            'correctas'   => $hoyA,
            'incorrectas' => $hoyN - $hoyA,
            'practica'    => $habil ? progreso_practica($pdo, $dia) : null,
            'repaso'      => $habil ? null : progreso_repaso($pdo, $dia),
        ],
    ];
}

/** Texto plano del cuerpo del correo con las cifras principales. */
function resumen_texto(array $e): string
{
    $g = $e['global'];
    /** @var DateTimeImmutable $t */
    $t = $e['generado'];
    $l = [];
    $l[] = 'Reporte de estudio del ' . $t->format('d/m/Y') . ' (generado a las ' . $t->format('H:i') . ').';
    $l[] = '';
    $l[] = 'Total de preguntas en el cuestionario: ' . $g['total'];
    $l[] = 'Dominadas (repetidas y siempre bien):  ' . $g['dominadas'];
    $l[] = 'Correctas una sola vez:                ' . $g['correctas_una_vez'];
    $l[] = 'Pendientes (nunca resueltas):          ' . $g['pendientes'];
    $l[] = 'Falladas una vez y ya corregidas:      ' . $g['fallo1_corregida'];
    $l[] = 'Falladas una vez, por repasar:         ' . $g['fallo1_pendiente'];
    $l[] = 'Con errores recurrentes (2 o más):     ' . $g['recurrentes'];
    $l[] = '';
    $l[] = 'Hoy: ' . $e['hoy']['respondidas'] . ' respondidas (' . $e['hoy']['correctas'] . ' correctas, '
         . $e['hoy']['incorrectas'] . ' incorrectas).';
    $l[] = '';
    $l[] = 'El detalle por materia está en el PDF adjunto.';
    return implode("\n", $l) . "\n";
}

/** Construye el PDF del reporte y devuelve sus bytes. */
function construir_pdf(array $e): string
{
    /** @var DateTimeImmutable $t */
    $t = $e['generado'];
    $g = $e['global'];

    $azul  = [0.12, 0.31, 0.85];
    $gris  = [0.38, 0.42, 0.48];
    $negro = [0.10, 0.12, 0.16];
    $izq   = 40.0;
    $y     = 46.0;
    $limiteInferior = PdfSimple::ALTO - 55;

    $pdf = new PdfSimple('Cuestionario de estudio');
    $pdf->nuevaPagina();

    // Encabezado.
    $pdf->texto($izq, $y + 16, 'Reporte de estudio', 22, true, $azul);
    $y += 26;
    $pdf->texto($izq, $y + 10, 'Generado el ' . $t->format('d/m/Y') . ' a las ' . $t->format('H:i')
        . '  ·  Semana del ' . (new DateTimeImmutable(lunes_de_la_semana($t)))->format('d/m/Y'), 9.5, false, $gris);
    $y += 22;

    $titulo = function (string $texto) use ($pdf, &$y, $izq, $azul, $limiteInferior): void {
        if ($y + 70 > $limiteInferior) {
            $pdf->nuevaPagina();
            $y = 46.0;
        }
        $y += 12;
        $pdf->texto($izq, $y + 10, $texto, 12.5, true, $azul);
        $y += 20;
    };

    /**
     * Dibuja una tabla. Columnas: ['t' => título, 'w' => ancho, 'a' => 'l'|'r'].
     * Cada celda es un texto o ['pct' => float, 'txt' => texto] (con barrita de progreso).
     */
    $tabla = function (array $cols, array $filas, int $filaTotal = -1) use ($pdf, &$y, $izq, $negro, $limiteInferior): void {
        $alto = 18.0;
        $anchoTotal = (float) array_sum(array_column($cols, 'w'));

        $cabecera = function () use ($pdf, &$y, $izq, $cols, $negro, $alto, $anchoTotal): void {
            $pdf->rectangulo($izq, $y, $anchoTotal, $alto, [0.90, 0.93, 0.97]);
            $x = $izq;
            foreach ($cols as $c) {
                $txt = $pdf->recortar($c['t'], $c['w'] - 10, 8.5, true);
                $tx  = $c['a'] === 'r' ? $x + $c['w'] - 6 - $pdf->ancho($txt, 8.5, true) : $x + 6;
                $pdf->texto($tx, $y + 12.5, $txt, 8.5, true, $negro);
                $x += $c['w'];
            }
            $y += $alto;
        };

        $cabecera();
        foreach ($filas as $i => $fila) {
            if ($y + $alto > $limiteInferior) {
                $pdf->nuevaPagina();
                $y = 46.0;
                $cabecera();
            }
            $esTotal = ($i === $filaTotal);
            if ($esTotal) {
                $pdf->rectangulo($izq, $y, $anchoTotal, $alto, [0.96, 0.97, 0.99]);
            }
            $x = $izq;
            foreach ($cols as $k => $c) {
                $celda = $fila[$k];
                $pct = null;
                if (is_array($celda)) {
                    $pct   = $celda['pct'];
                    $celda = $celda['txt'];
                }
                $txt = $pdf->recortar((string) $celda, $c['w'] - 12, 9, $esTotal);
                $tx  = $c['a'] === 'r' ? $x + $c['w'] - 6 - $pdf->ancho($txt, 9, $esTotal) : $x + 6;
                $pdf->texto($tx, $y + 12.5, $txt, 9, $esTotal, $negro);
                if ($pct !== null) {
                    $pdf->rectangulo($x + 6, $y + 6, 26, 6, [0.88, 0.90, 0.93]);
                    $pdf->rectangulo($x + 6, $y + 6, 26 * max(0.0, min(100.0, $pct)) / 100, 6, [0.09, 0.50, 0.24]);
                }
                $x += $c['w'];
            }
            $pdf->linea($izq, $y + $alto, $izq + $anchoTotal, $y + $alto, 0.4, [0.82, 0.85, 0.90]);
            $y += $alto;
        }
    };

    // 1) Resumen general -----------------------------------------------------
    $titulo('Resumen general');
    $tot = $g['total'];
    $fila = static fn(string $c, int $n): array => [$c, (string) $n, etiqueta_pct($n, $tot)];
    $tabla(
        [['t' => 'Concepto', 'w' => 335, 'a' => 'l'], ['t' => 'Preguntas', 'w' => 80, 'a' => 'r'], ['t' => '% del total', 'w' => 100, 'a' => 'r']],
        [
            $fila('Total de preguntas en el cuestionario', $tot),
            $fila('Dominadas (repetidas y siempre respondidas bien)', $g['dominadas']),
            $fila('Correctas una sola vez (aún no han vuelto a salir)', $g['correctas_una_vez']),
            $fila('Pendientes (nunca resueltas; salen de lunes a viernes)', $g['pendientes']),
            $fila('Falladas una vez y ya corregidas en el repaso', $g['fallo1_corregida']),
            $fila('Falladas una vez, pendientes de repasar (sáb. y dom.)', $g['fallo1_pendiente']),
            $fila('Con errores recurrentes (2 o más fallos)', $g['recurrentes']),
        ],
        0
    );
    $y += 4;
    $pdf->texto($izq, $y + 8, 'Con errores recurrentes y aún pendientes de repasar: ' . $g['recurrentes_pendientes'] . '.', 8.5, false, $gris);
    $y += 14;

    // 2) Dominio por materia ---------------------------------------------------
    $titulo('Dominio por materia');
    $filas = [];
    foreach ($e['materias'] as $nombre => $m) {
        $resp = $m['resp_correctas'] + $m['resp_incorrectas'];
        $filas[] = [
            (string) $nombre, (string) $m['total'], (string) $m['pendientes'], (string) $m['dominadas'],
            (string) $m['resp_correctas'], (string) $m['resp_incorrectas'],
            ['pct' => $resp > 0 ? $m['resp_correctas'] / $resp * 100 : null, 'txt' => etiqueta_pct($m['resp_correctas'], $resp)],
        ];
    }
    $respG = $g['resp_correctas'] + $g['resp_incorrectas'];
    $filas[] = [
        'Total', (string) $g['total'], (string) $g['pendientes'], (string) $g['dominadas'],
        (string) $g['resp_correctas'], (string) $g['resp_incorrectas'],
        ['pct' => $respG > 0 ? $g['resp_correctas'] / $respG * 100 : null, 'txt' => etiqueta_pct($g['resp_correctas'], $respG)],
    ];
    $tabla(
        [
            ['t' => 'Materia', 'w' => 150, 'a' => 'l'], ['t' => 'Preguntas', 'w' => 52, 'a' => 'r'],
            ['t' => 'Pendientes', 'w' => 58, 'a' => 'r'], ['t' => 'Dominadas', 'w' => 58, 'a' => 'r'],
            ['t' => 'Correctas', 'w' => 54, 'a' => 'r'], ['t' => 'Incorrectas', 'w' => 60, 'a' => 'r'],
            ['t' => '% de dominio', 'w' => 83, 'a' => 'r'],
        ],
        $filas,
        count($filas) - 1
    );
    $y += 4;
    $pdf->texto($izq, $y + 8, 'Correctas / Incorrectas = respuestas dadas. % de dominio = correctas ÷ (correctas + incorrectas).', 8.5, false, $gris);
    $y += 14;

    // 3) Actividad de hoy ------------------------------------------------------
    $h = $e['hoy'];
    $titulo('Actividad de hoy');
    $pdf->texto($izq, $y + 9, 'Respondidas hoy: ' . $h['respondidas'] . '   ·   Correctas: ' . $h['correctas']
        . '   ·   Incorrectas: ' . $h['incorrectas'] . '   ·   Acierto: ' . etiqueta_pct($h['correctas'], $h['respondidas']), 9.5, false, $negro);
    $y += 18;
    if ($h['practica'] !== null) {
        $p = $h['practica'];
        $filas = [];
        foreach ($p['materias'] as $m) {
            $filas[] = [$m['materia'], (string) $m['hechas'], (string) $m['meta']];
        }
        $filas[] = ['Total del día', (string) $p['hechas'], (string) $p['meta']];
        $tabla(
            [['t' => 'Plan de hoy por materia', 'w' => 335, 'a' => 'l'], ['t' => 'Hechas', 'w' => 90, 'a' => 'r'], ['t' => 'Meta', 'w' => 90, 'a' => 'r']],
            $filas,
            count($filas) - 1
        );
    } else {
        $r = $h['repaso'];
        $pdf->texto($izq, $y + 9, 'Repaso de fin de semana: ' . $r['hechas_hoy'] . ' repasadas hoy   ·   '
            . 'Preguntas falladas aún pendientes: ' . $r['pendientes'] . '.', 9.5, false, $negro);
        $y += 16;
    }

    // 4) Errores recurrentes --------------------------------------------------
    $titulo('Preguntas con errores recurrentes (2 o más fallos)');
    if ($e['recurrentes'] === []) {
        $pdf->texto($izq, $y + 9, 'Ninguna por ahora.', 9.5, false, $negro);
        $y += 16;
    } else {
        $filas = [];
        foreach ($e['recurrentes'] as $i => $r) {
            $filas[] = [(string) ($i + 1), $r['materia'], $r['texto'], (string) $r['errores'], $r['pendiente'] ? 'Pendiente' : 'Corregida'];
        }
        $tabla(
            [
                ['t' => '#', 'w' => 26, 'a' => 'l'], ['t' => 'Materia', 'w' => 142, 'a' => 'l'],
                ['t' => 'Pregunta', 'w' => 238, 'a' => 'l'], ['t' => 'Fallos', 'w' => 46, 'a' => 'r'],
                ['t' => 'Estado', 'w' => 63, 'a' => 'l'],
            ],
            $filas
        );
        if ($e['recurrentes_mas'] > 0) {
            $y += 4;
            $pdf->texto($izq, $y + 8, '... y ' . $e['recurrentes_mas'] . ' más con errores recurrentes (se muestran las 40 con más fallos).', 8.5, false, $gris);
            $y += 14;
        }
    }

    // 5) Cómo leer el reporte -------------------------------------------------
    $titulo('Cómo leer este reporte');
    $notas = [
        'Dominadas: ya salieron 2 o más veces y siempre se respondieron bien.',
        'Pendientes: todavía no se han resuelto; saldrán de lunes a viernes hasta completarse.',
        'Falladas una vez y corregidas: se fallaron una vez y después se acertaron en el repaso.',
        'Errores recurrentes: preguntas falladas 2 o más veces.',
    ];
    foreach ($notas as $n) {
        if ($y + 14 > $limiteInferior) {
            $pdf->nuevaPagina();
            $y = 46.0;
        }
        $pdf->texto($izq, $y + 9, '•  ' . $n, 8.5, false, $gris);
        $y += 13;
    }

    return $pdf->generar();
}
