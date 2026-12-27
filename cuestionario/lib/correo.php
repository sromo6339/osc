<?php
declare(strict_types=1);

/**
 * lib/correo.php — Cliente SMTP mínimo (PHP puro) para enviar un correo con adjuntos.
 *
 * Soporta:  'ssl'     conexión cifrada desde el inicio (Gmail: puerto 465)
 *           'tls'     STARTTLS (Gmail: puerto 587)
 *           'ninguno' sin cifrar (solo para pruebas en tu propio equipo)
 * Autenticación: AUTH PLAIN con usuario y contraseña de aplicación.
 */

/** Lee una respuesta SMTP (puede tener varias líneas) y devuelve [código, texto]. */
function smtp_leer($fp): array
{
    $texto = '';
    while (($linea = fgets($fp, 2048)) !== false) {
        $texto .= $linea;
        if (strlen($linea) >= 4 && $linea[3] === ' ') {
            return [(int) substr($linea, 0, 3), trim($texto)];
        }
        if (strlen($linea) < 4) {
            break;
        }
    }
    throw new RuntimeException('El servidor de correo no respondió o cerró la conexión (revisa internet, servidor y puerto).');
}

/** Envía un comando y comprueba que el código de respuesta sea uno de los esperados. */
function smtp_comando($fp, string $comando, array $esperados, string $descripcion): string
{
    fwrite($fp, $comando . "\r\n");
    [$codigo, $texto] = smtp_leer($fp);
    if (!in_array($codigo, $esperados, true)) {
        $pista = '';
        if ($codigo === 535) {
            $pista = ' → Usuario o contraseña de aplicación incorrectos (usa la contraseña de 16 letras de Gmail, no tu contraseña normal).';
        }
        throw new RuntimeException("Falló $descripcion: $texto$pista");
    }
    return $texto;
}

/** Codifica un texto para una cabecera de correo (acepta tildes). */
function mime_cabecera(string $texto): string
{
    return preg_match('/^[\x20-\x7E]*$/', $texto) === 1 ? $texto : '=?UTF-8?B?' . base64_encode($texto) . '?=';
}

/**
 * Envía un correo de texto plano con archivos adjuntos.
 *
 * @param array<string,mixed> $cfg      Sección 'correo' de config.php
 * @param list<array{nombre:string,tipo:string,contenido:string}> $adjuntos
 */
function enviar_correo(array $cfg, string $para, string $asunto, string $cuerpo, array $adjuntos = []): void
{
    $cifrado = (string) $cfg['cifrado'];
    if (in_array($cifrado, ['ssl', 'tls'], true) && !extension_loaded('openssl')) {
        throw new RuntimeException('Falta activar la extensión openssl: en php.ini quita el ";" de la línea ;extension=openssl y vuelve a intentar.');
    }

    // --- Opciones de seguridad del certificado ---
    $verificar = (bool) ($cfg['verificar_certificado'] ?? true);
    $ssl = [
        'verify_peer'       => $verificar,
        'verify_peer_name'  => $verificar,
        'allow_self_signed' => !$verificar,
        'peer_name'         => (string) $cfg['servidor'],
    ];
    $cafile = (string) ($cfg['cafile'] ?? '');
    if ($cafile === '' && is_file(__DIR__ . '/../cacert.pem')) {
        $cafile = __DIR__ . '/../cacert.pem'; // si guardas cacert.pem junto a config.php se usa solo
    }
    if ($cafile !== '') {
        $ssl['cafile'] = $cafile;
    }
    $contexto = stream_context_create(['ssl' => $ssl]);

    // --- Conexión ---
    $direccion = ($cifrado === 'ssl' ? 'ssl' : 'tcp') . '://' . $cfg['servidor'] . ':' . $cfg['puerto'];
    // Se recogen los avisos de PHP durante la conexión: con errores de certificado
    // $errstr llega vacío y el detalle de OpenSSL viene en esos avisos.
    $avisos = [];
    set_error_handler(static function (int $nivel, string $mensaje) use (&$avisos): bool {
        $avisos[] = $mensaje;
        return true;
    });
    try {
        $fp = stream_socket_client($direccion, $errno, $errstr, 30, STREAM_CLIENT_CONNECT, $contexto);
    } finally {
        restore_error_handler();
    }
    if ($fp === false) {
        $detalle = trim($errstr . ' ' . implode(' ', $avisos));
        $detalle = trim((string) preg_replace(['/\s+/', '/stream_socket_client\(\): /'], [' ', ''], $detalle));
        $pista = '';
        $esCertificado = stripos($detalle, 'certificate') !== false
            || stripos($detalle, 'OpenSSL') !== false
            || ($errno === 0 && $cifrado === 'ssl');
        if ($esCertificado) {
            $pista = ' → Windows no encontró los certificados de confianza. Descarga https://curl.se/ca/cacert.pem '
                   . 'y guárdalo junto a config.php con el nombre cacert.pem.';
        }
        throw new RuntimeException("No se pudo conectar a {$cfg['servidor']}:{$cfg['puerto']}: $detalle.$pista");
    }
    stream_set_timeout($fp, 30);

    try {
        [$codigo, $texto] = smtp_leer($fp);
        if ($codigo !== 220) {
            throw new RuntimeException("El servidor no aceptó la conexión: $texto");
        }
        smtp_comando($fp, 'EHLO cuestionario.local', [250], 'el saludo EHLO');

        if ($cifrado === 'tls') {
            smtp_comando($fp, 'STARTTLS', [220], 'STARTTLS');
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('No se pudo activar el cifrado TLS (¿certificados de Windows? ver cacert.pem).');
            }
            smtp_comando($fp, 'EHLO cuestionario.local', [250], 'el saludo EHLO');
        }

        // Autenticación (AUTH PLAIN: \0usuario\0clave en base64). Si falla, el mensaje no incluye la clave.
        $credenciales = base64_encode("\0" . $cfg['usuario'] . "\0" . $cfg['clave']);
        smtp_comando($fp, 'AUTH PLAIN ' . $credenciales, [235], 'el inicio de sesión (usuario/contraseña)');

        smtp_comando($fp, 'MAIL FROM:<' . $cfg['remitente'] . '>', [250], 'MAIL FROM');
        smtp_comando($fp, 'RCPT TO:<' . $para . '>', [250, 251], 'RCPT TO (destinatario)');
        smtp_comando($fp, 'DATA', [354], 'DATA');

        // --- Mensaje MIME ---
        $limite = 'cuestionario_' . bin2hex(random_bytes(8));
        $msg  = 'From: Cuestionario de estudio <' . $cfg['remitente'] . ">\r\n";
        $msg .= 'To: <' . $para . ">\r\n";
        $msg .= 'Subject: ' . mime_cabecera($asunto) . "\r\n";
        $msg .= 'Date: ' . date('r') . "\r\n";
        $msg .= 'Message-ID: <' . bin2hex(random_bytes(10)) . "@cuestionario.local>\r\n";
        $msg .= "MIME-Version: 1.0\r\n";
        $msg .= 'Content-Type: multipart/mixed; boundary="' . $limite . "\"\r\n\r\n";

        $msg .= '--' . $limite . "\r\n";
        $msg .= "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n";
        $msg .= chunk_split(base64_encode($cuerpo), 76, "\r\n");

        foreach ($adjuntos as $a) {
            $nombre = str_replace(['"', "\r", "\n"], '', $a['nombre']);
            $msg .= '--' . $limite . "\r\n";
            $msg .= 'Content-Type: ' . $a['tipo'] . '; name="' . $nombre . "\"\r\n";
            $msg .= "Content-Transfer-Encoding: base64\r\n";
            $msg .= 'Content-Disposition: attachment; filename="' . $nombre . "\"\r\n\r\n";
            $msg .= chunk_split(base64_encode($a['contenido']), 76, "\r\n");
        }
        $msg .= '--' . $limite . "--\r\n";

        // Dot-stuffing: una línea que empieza por "." se escribe con otro "." delante.
        $msg = preg_replace('/^\./m', '..', $msg);

        fwrite($fp, $msg . "\r\n.\r\n");
        [$codigo, $texto] = smtp_leer($fp);
        if ($codigo !== 250) {
            throw new RuntimeException("El servidor rechazó el mensaje: $texto");
        }

        @fwrite($fp, "QUIT\r\n");
    } finally {
        fclose($fp);
    }
}
