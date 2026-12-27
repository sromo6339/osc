

<?php

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// Cargar configuración principal
$configPath = dirname(__DIR__) . '/config.php';

if (!is_file($configPath)) {
    throw new RuntimeException('No se encontró config.php: ' . $configPath);
}

$cfg = require $configPath;

if (!is_array($cfg)) {
    throw new RuntimeException('config.php debe devolver un array.');
}

date_default_timezone_set(
    $cfg['zona_horaria'] ?? 'America/Guayaquil'
);

// Ruta de la base de datos
$dbLocal = dirname(__DIR__) . '/data/cuestionario.sqlite';

$dbPath = getenv('SQLITE_PATH')
    ?: (getenv('VERCEL') ? '/tmp/cuestionario.db' : $dbLocal);


function conectar(): PDO
{
    global $dbPath, $dbLocal;

    $dir = dirname($dbPath);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('No se pudo crear la carpeta: ' . $dir);
    }

    // Si estamos en /tmp (Vercel) y no existe la BD, copiamos la local si existe
    if ($dbPath !== $dbLocal && !is_file($dbPath) && is_file($dbLocal)) {
        @copy($dbLocal, $dbPath);
    }

    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');

    $pdo->exec('CREATE TABLE IF NOT EXISTS preguntas (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        texto         TEXT NOT NULL,
        opcion_a      TEXT NOT NULL,
        opcion_b      TEXT NOT NULL,
        opcion_c      TEXT NOT NULL,
        opcion_d      TEXT NOT NULL,
        correcta      TEXT NOT NULL CHECK(correcta IN (\'a\',\'b\',\'c\',\'d\')),
        fallada       INTEGER NOT NULL DEFAULT 0,
        veces_fallada INTEGER NOT NULL DEFAULT 0,
        materia       TEXT NOT NULL DEFAULT \'\'
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS respuestas_log (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        pregunta_id INTEGER NOT NULL,
        elegida     TEXT NOT NULL,
        acierto     INTEGER NOT NULL,
        fecha       TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        modo        TEXT NOT NULL DEFAULT \'\',
        dia         TEXT NOT NULL DEFAULT \'\',
        semana      TEXT NOT NULL DEFAULT \'\',
        FOREIGN KEY (pregunta_id) REFERENCES preguntas(id)
    )');

    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_preguntas_materia ON preguntas(materia)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_log_pregunta ON respuestas_log(pregunta_id)');

    // AUTO-IMPORTAR CSV si la tabla está vacía
    $total = (int)$pdo->query('SELECT COUNT(*) FROM preguntas')->fetchColumn();
    if ($total === 0) {
        auto_importar_csv($pdo);
    }

    return $pdo;
}

function auto_importar_csv(PDO $pdo): void
{
    $rutas = [
        __DIR__ . '/../preguntas_limpio.csv',
        __DIR__ . '/preguntas_limpio.csv',
        __DIR__ . '/../preguntas.csv',
        '/var/task/preguntas_limpio.csv',
    ];
    $archivo = null;
    foreach ($rutas as $r) {
        if (is_file($r) && is_readable($r)) {
            $archivo = $r;
            break;
        }
    }
    if (!$archivo) {
        error_log('[cuestionario] No se encontró preguntas_limpio.csv');
        return;
    }

    $fh = fopen($archivo, 'rb');
    if (!$fh) return;

    $cabecera = fgetcsv($fh, 0, ',', '"', '');
    if (!$cabecera || $cabecera === [null]) { fclose($fh); return; }
    $cabecera[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$cabecera[0]);
    $cabecera = array_map(static fn($c) => strtolower(trim((string)$c)), $cabecera);

    $esperada = ['pregunta', 'opcion_a', 'opcion_b', 'opcion_c', 'opcion_d', 'correcta'];
    $indices = [];
    foreach ($esperada as $col) {
        $pos = array_search($col, $cabecera, true);
        if ($pos === false) { fclose($fh); return; }
        $indices[] = $pos;
    }
    $idxMateria = array_search('materia', $cabecera, true);
    $numCols = count($cabecera);

    $stmt = $pdo->prepare(
        'INSERT INTO preguntas (texto, opcion_a, opcion_b, opcion_c, opcion_d, correcta, materia)
         VALUES (:texto, :a, :b, :c, :d, :correcta, :materia)'
    );

    $pdo->beginTransaction();
    $n = 0;
    while (($fila = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        if ($fila === [null] || count($fila) !== $numCols) continue;
        $materia = $idxMateria !== false ? trim((string)$fila[$idxMateria]) : '';
        $vals = [];
        foreach ($indices as $i) $vals[] = trim((string)$fila[$i]);
        $vals[5] = strtolower($vals[5]);
        if (in_array('', array_slice($vals, 0, 5), true)) continue;
        if (!in_array($vals[5], ['a','b','c','d'], true)) continue;

        try {
            $stmt->execute([
                ':texto' => $vals[0], ':a' => $vals[1], ':b' => $vals[2],
                ':c' => $vals[3], ':d' => $vals[4], ':correcta' => $vals[5],
                ':materia' => $materia,
            ]);
            $n++;
        } catch (Throwable $e) {}
    }
    $pdo->commit();
    fclose($fh);
    error_log("[cuestionario] Auto-importadas $n preguntas desde $archivo");
}

function responder_json(array $datos, int $codigo = 200): never
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function exigir_metodo(string $metodo): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $metodo) {
        header('Allow: ' . $metodo);
        responder_json(['error' => 'Método no permitido. Usa ' . $metodo], 405);
    }
}

function manejar_error(Throwable $e): never
{
    error_log('[cuestionario] ' . get_class($e) . ': ' . $e->getMessage());
    responder_json(['error' => 'Error interno del servidor'], 500);
}

function formatear_pregunta(array $fila): array
{
    return [
        'id'       => (int) $fila['id'],
        'texto'    => $fila['texto'],
        'materia'  => (string) ($fila['materia'] ?? ''),
        'opciones' => [
            'a' => $fila['opcion_a'],
            'b' => $fila['opcion_b'],
            'c' => $fila['opcion_c'],
            'd' => $fila['opcion_d'],
        ],
    ];
}