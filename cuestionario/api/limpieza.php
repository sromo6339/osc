<?php
declare(strict_types=1);

function limpiar_errores_si_toca(PDO $pdo): void
{
    $ahora     = new DateTime('now');
    $diaSemana = (int)$ahora->format('w'); // 0 = domingo
    $hora      = (int)$ahora->format('G'); // 0..23

    if ($diaSemana !== 0 || $hora < 12) {
        return;
    }

    $marca = __DIR__ . '/../data/ultima_limpieza.txt';
    @mkdir(dirname($marca), 0775, true);
    $hoy    = $ahora->format('Y-m-d');
    $ultima = is_file($marca) ? trim((string)file_get_contents($marca)) : '';

    if ($ultima === $hoy) {
        return;
    }

    $pdo->exec("DELETE FROM respuestas_log WHERE acierto = 0");
    @file_put_contents($marca, $hoy);
}