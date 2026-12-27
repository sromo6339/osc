<?php
declare(strict_types=1);

/**
 * importar.php — Importador de preguntas (solo línea de comandos).
 *
 * Uso:
 *   php importar.php archivo.csv             Importa un CSV (UTF-8) con cabecera:
 *                                            pregunta,opcion_a,opcion_b,opcion_c,opcion_d,correcta
 *                                            (las columnas extra, como "materia", se ignoran)
 *   php importar.php --limpiar archivo.csv   Borra TODAS las preguntas y el historial antes de importar.
 *   php importar.php                         Carga 5 preguntas de ejemplo para probar.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Este script solo se puede ejecutar desde la línea de comandos.\n");
}

require __DIR__ . '/api/db.php';

/** Inserta una pregunta con sentencia preparada. */
function insertar(PDOStatement $stmt, array $f): void
{
    $stmt->execute([
        ':texto' => $f[0], ':a' => $f[1], ':b' => $f[2],
        ':c'     => $f[3], ':d' => $f[4], ':correcta' => $f[5],
        ':materia' => $f[6] ?? '',
    ]);
}

/** Vacía las tablas y reinicia los contadores de id. */
function limpiar_base(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec('DELETE FROM respuestas_log');
    $pdo->exec('DELETE FROM preguntas');
    $pdo->exec("DELETE FROM sqlite_sequence WHERE name IN ('preguntas','respuestas_log')");
    $pdo->commit();
    echo "Base de datos vaciada (preguntas e historial).\n";
}

// Separar opciones (--limpiar) del nombre de archivo.
$limpiar = false;
$archivo = null;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--limpiar') {
        $limpiar = true;
    } elseif ($archivo === null) {
        $archivo = $arg;
    }
}

try {
    $pdo  = conectar();
    $stmt = $pdo->prepare(
        'INSERT INTO preguntas (texto, opcion_a, opcion_b, opcion_c, opcion_d, correcta, materia)
         VALUES (:texto, :a, :b, :c, :d, :correcta, :materia)'
    );
} catch (Throwable $e) {
    fwrite(STDERR, "No se pudo abrir la base de datos: " . $e->getMessage() . "\n");
    fwrite(STDERR, "¿Está activo pdo_sqlite? Comprueba con: php -m | findstr sqlite\n");
    exit(1);
}

$insertadas = 0;
$errores    = 0;
$mensajes   = []; // Detalle de las primeras filas con error.

// ---------------------------------------------------------------------------
// Modo ejemplo: sin argumentos
// ---------------------------------------------------------------------------
if ($archivo === null) {
    $ejemplos = [
        ['¿Cuál es la capital de Francia?', 'Madrid', 'París', 'Roma', 'Berlín', 'b'],
        ['¿Cuántos planetas tiene el Sistema Solar?', '7', '8', '9', '10', 'b'],
        ['¿Quién escribió "Don Quijote de la Mancha"?', 'Miguel de Cervantes', 'Lope de Vega', 'Quevedo', 'Góngora', 'a'],
        ['¿Cuál es el océano más grande del mundo?', 'Atlántico', 'Índico', 'Pacífico', 'Ártico', 'c'],
        ['¿En qué año llegó el ser humano a la Luna?', '1959', '1965', '1969', '1975', 'c'],
    ];

    if ($limpiar) {
        limpiar_base($pdo);
    }
    echo "Sin archivo: cargando 5 preguntas de ejemplo...\n";
    $pdo->beginTransaction();
    foreach ($ejemplos as $fila) {
        insertar($stmt, [...$fila, 'Cultura general']);
        $insertadas++;
    }
    $pdo->commit();

    echo "Listo. Insertadas: $insertadas\n";
    exit(0);
}

// ---------------------------------------------------------------------------
// Modo CSV
// ---------------------------------------------------------------------------
$ruta = $archivo;
if (!is_file($ruta) || !is_readable($ruta)) {
    fwrite(STDERR, "No se encuentra o no se puede leer el archivo: $ruta\n");
    exit(1);
}

$fh = fopen($ruta, 'rb');
if ($fh === false) {
    fwrite(STDERR, "No se pudo abrir el archivo: $ruta\n");
    exit(1);
}

// Cabecera (se elimina el BOM UTF-8 que añade Excel, si existe).
$cabecera = fgetcsv($fh, 0, ',', '"', '');
if ($cabecera === false || $cabecera === [null]) {
    fwrite(STDERR, "El archivo está vacío.\n");
    exit(1);
}
$cabecera[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $cabecera[0]);
$cabecera    = array_map(static fn($c) => strtolower(trim((string) $c)), $cabecera);

$esperada = ['pregunta', 'opcion_a', 'opcion_b', 'opcion_c', 'opcion_d', 'correcta'];

// Localizar cada columna obligatoria por su nombre; las columnas extra se ignoran.
$indices = [];
foreach ($esperada as $nombre) {
    $pos = array_search($nombre, $cabecera, true);
    if ($pos === false) {
        fwrite(STDERR, "Cabecera incorrecta: falta la columna \"$nombre\".\n");
        fwrite(STDERR, "  Esperadas: " . implode(',', $esperada) . "\n");
        fwrite(STDERR, "  Recibidas: " . implode(',', $cabecera) . "\n");
        exit(1);
    }
    $indices[] = $pos;
}
$numColumnas = count($cabecera);
// La columna "materia" es opcional: si existe se guarda; si no, queda vacía.
$idxMateria = array_search('materia', $cabecera, true);
if ($idxMateria !== false) {
    echo "Columna \"materia\" detectada: se guardará con cada pregunta.\n";
}
$extras = array_values(array_diff($cabecera, $esperada, ['materia']));
if ($extras !== []) {
    echo "Columnas extra ignoradas: " . implode(', ', $extras) . "\n";
}

// La cabecera es válida: ahora sí se puede vaciar la base de datos si se pidió.
if ($limpiar) {
    limpiar_base($pdo);
}

echo "Importando $ruta ...\n";

$linea     = 1; // La cabecera es la línea 1.
$procesadas = 0;
$pdo->beginTransaction();

while (($fila = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    $linea++;

    // Saltar líneas completamente vacías.
    if ($fila === [null]) {
        continue;
    }
    $procesadas++;

    $motivo = null;

    if (count($fila) !== $numColumnas) {
        $motivo = "se esperaban $numColumnas columnas y hay " . count($fila);
    } else {
        // Quedarse solo con las 6 columnas obligatorias, en orden.
        $materia = $idxMateria !== false ? trim((string) $fila[$idxMateria]) : '';
        $fila = array_map(static fn($i) => trim((string) $fila[$i]), $indices);
        $fila[] = $materia; // posición 6
        $fila[5] = strtolower($fila[5]);

        if (in_array('', array_slice($fila, 0, 5), true)) {
            $motivo = 'hay campos de texto vacíos';
        } elseif (!in_array($fila[5], ['a', 'b', 'c', 'd'], true)) {
            $motivo = 'la columna "correcta" debe ser a, b, c o d';
        } elseif (preg_match('//u', implode('', $fila)) !== 1) {
            $motivo = 'el texto no es UTF-8 válido (guarda el CSV como UTF-8)';
        }
    }

    if ($motivo === null) {
        try {
            insertar($stmt, $fila);
            $insertadas++;
        } catch (Throwable $e) {
            $motivo = 'error al insertar: ' . $e->getMessage();
        }
    }

    if ($motivo !== null) {
        $errores++;
        if (count($mensajes) < 20) {
            $mensajes[] = "  Línea $linea: $motivo";
        }
    }

    // Progreso y confirmación de la transacción cada 100 filas.
    if ($procesadas % 100 === 0) {
        $pdo->commit();
        $pdo->beginTransaction();
        echo "  ... $procesadas filas procesadas ($insertadas insertadas, $errores con error)\n";
    }
}

$pdo->commit();
fclose($fh);

echo "\n==== Resumen ====\n";
echo "Filas procesadas: $procesadas\n";
echo "Insertadas:       $insertadas\n";
echo "Errores:          $errores\n";

if ($mensajes !== []) {
    echo "\nPrimeros errores:\n" . implode("\n", $mensajes) . "\n";
    if ($errores > count($mensajes)) {
        echo "  (y " . ($errores - count($mensajes)) . " más)\n";
    }
}

exit($errores > 0 ? 2 : 0);
