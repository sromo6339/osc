<?php
declare(strict_types=1);

/**
 * lib/pdf.php — Generador mínimo de PDF en PHP puro (sin librerías ni extensiones).
 *
 * Usa las fuentes estándar Helvetica y Helvetica-Bold (incluidas en todo lector de PDF),
 * con codificación Windows-1252 para que salgan bien las tildes y la ñ.
 * Las coordenadas se miden en puntos desde la esquina SUPERIOR izquierda de la hoja A4.
 */
final class PdfSimple
{
    public const ANCHO = 595.28;
    public const ALTO  = 841.89;

    /** Anchos de Helvetica (milésimas de em) de los caracteres ASCII 32..126. */
    private const ANCHOS = [
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556,
        278, 278, 584, 584, 584, 556, 1015,
        667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611,
        278, 278, 278, 469, 556, 333,
        556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500,
        334, 260, 334, 584,
    ];

    /** @var list<string> contenido de cada página */
    private array $paginas = [];
    private int $actual = -1;
    private string $piePagina;

    public function __construct(string $piePagina = '')
    {
        $this->piePagina = $piePagina;
    }

    public function nuevaPagina(): void
    {
        $this->paginas[] = '';
        $this->actual++;
    }

    /** Escribe una línea de texto (y = posición de la línea base, medida desde arriba). */
    public function texto(float $x, float $y, string $texto, float $tam = 10.0, bool $negrita = false, array $rgb = [0, 0, 0]): void
    {
        $this->emitir(sprintf(
            'BT %.3F %.3F %.3F rg /%s %.2F Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET',
            $rgb[0], $rgb[1], $rgb[2], $negrita ? 'F2' : 'F1', $tam, $x, self::ALTO - $y, $this->escapar($texto)
        ));
    }

    /** Rectángulo relleno (yArriba = borde superior medido desde arriba). */
    public function rectangulo(float $x, float $yArriba, float $w, float $h, array $rgb): void
    {
        $this->emitir(sprintf(
            'q %.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f Q',
            $rgb[0], $rgb[1], $rgb[2], $x, self::ALTO - $yArriba - $h, $w, $h
        ));
    }

    public function linea(float $x1, float $y1, float $x2, float $y2, float $grosor = 0.5, array $rgb = [0.8, 0.8, 0.8]): void
    {
        $this->emitir(sprintf(
            'q %.3F %.3F %.3F RG %.2F w %.2F %.2F m %.2F %.2F l S Q',
            $rgb[0], $rgb[1], $rgb[2], $grosor, $x1, self::ALTO - $y1, $x2, self::ALTO - $y2
        ));
    }

    /** Ancho aproximado (en puntos) de un texto UTF-8 con Helvetica. */
    public function ancho(string $texto, float $tam, bool $negrita = false): float
    {
        $suma = 0;
        foreach (self::puntosDeCodigo($texto) as $cp) {
            if ($cp >= 32 && $cp <= 126) {
                $suma += self::ANCHOS[$cp - 32];
            } elseif ($cp === 0xBF) {
                $suma += 611;                 // ¿
            } elseif ($cp === 0xA1) {
                $suma += 333;                 // ¡
            } elseif ($cp >= 0xC0 && $cp <= 0xDE) {
                $suma += 700;                 // vocales y letras mayúsculas con tilde
            } else {
                $suma += 556;
            }
        }
        return $suma / 1000 * $tam * ($negrita ? 1.07 : 1.0);
    }

    /** Recorta el texto con "..." para que quepa en $max puntos de ancho. */
    public function recortar(string $texto, float $max, float $tam, bool $negrita = false): string
    {
        if ($this->ancho($texto, $tam, $negrita) <= $max) {
            return $texto;
        }
        $cps = self::puntosDeCodigo($texto);
        $res = '';
        foreach ($cps as $cp) {
            $candidato = $res . self::cpAUtf8($cp);
            if ($this->ancho($candidato . '...', $tam, $negrita) > $max) {
                break;
            }
            $res = $candidato;
        }
        return rtrim($res) . '...';
    }

    /** Construye el archivo PDF completo y devuelve sus bytes. */
    public function generar(): string
    {
        $total = count($this->paginas);

        // Pie de página con numeración (se dibuja al final, cuando ya se conoce el total).
        foreach ($this->paginas as $i => $_) {
            $this->actual = $i;
            $this->texto(40, self::ALTO - 26, $this->piePagina, 8, false, [0.5, 0.55, 0.6]);
            $etiqueta = 'Página ' . ($i + 1) . ' de ' . $total;
            $this->texto(self::ANCHO - 40 - $this->ancho($etiqueta, 8), self::ALTO - 26, $etiqueta, 8, false, [0.5, 0.55, 0.6]);
        }

        $objetos = [];
        $objetos[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        for ($i = 0; $i < $total; $i++) {
            $kids[] = (5 + 2 * $i) . ' 0 R';
        }
        $objetos[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $total . ' >>';
        $objetos[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objetos[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        foreach ($this->paginas as $i => $contenido) {
            $nPagina = 5 + 2 * $i;
            $nFlujo  = $nPagina + 1;
            $objetos[$nPagina] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] '
                . '/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
                self::ANCHO, self::ALTO, $nFlujo
            );
            $objetos[$nFlujo] = "<< /Length " . strlen($contenido) . " >>\nstream\n" . $contenido . "endstream";
        }

        $salida   = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets  = [];
        $cantidad = count($objetos);
        for ($n = 1; $n <= $cantidad; $n++) {
            $offsets[$n] = strlen($salida);
            $salida .= $n . " 0 obj\n" . $objetos[$n] . "\nendobj\n";
        }
        $inicioXref = strlen($salida);
        $salida .= "xref\n0 " . ($cantidad + 1) . "\n0000000000 65535 f \n";
        for ($n = 1; $n <= $cantidad; $n++) {
            $salida .= sprintf("%010d 00000 n \n", $offsets[$n]);
        }
        $salida .= "trailer\n<< /Size " . ($cantidad + 1) . " /Root 1 0 R >>\nstartxref\n" . $inicioXref . "\n%%EOF\n";

        return $salida;
    }

    // ------------------------------------------------------------------ interno

    private function emitir(string $operacion): void
    {
        $this->paginas[$this->actual] .= $operacion . "\n";
    }

    /** Convierte UTF-8 a Windows-1252 y escapa los caracteres especiales del PDF. */
    private function escapar(string $utf8): string
    {
        static $especiales = [
            0x20AC => 0x80, 0x201A => 0x82, 0x0192 => 0x83, 0x201E => 0x84, 0x2026 => 0x85,
            0x2020 => 0x86, 0x2021 => 0x87, 0x2018 => 0x91, 0x2019 => 0x92, 0x201C => 0x93,
            0x201D => 0x94, 0x2022 => 0x95, 0x2013 => 0x96, 0x2014 => 0x97, 0x2122 => 0x99,
        ];
        $res = '';
        foreach (self::puntosDeCodigo($utf8) as $cp) {
            if ($cp < 32) {
                $res .= ' ';
            } elseif ($cp < 0x80 || ($cp >= 0xA0 && $cp <= 0xFF)) {
                $res .= chr($cp);
            } elseif (isset($especiales[$cp])) {
                $res .= chr($especiales[$cp]);
            } else {
                $res .= '?';
            }
        }
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $res);
    }

    /** @return list<int> puntos de código Unicode de un texto UTF-8 (tolerante a bytes inválidos). */
    private static function puntosDeCodigo(string $s): array
    {
        $res = [];
        $n = strlen($s);
        $i = 0;
        while ($i < $n) {
            $c = ord($s[$i]);
            if ($c < 0x80) {
                $res[] = $c;
                $i++;
            } elseif ($c >= 0xC2 && $c < 0xE0 && $i + 1 < $n) {
                $res[] = (($c & 0x1F) << 6) | (ord($s[$i + 1]) & 0x3F);
                $i += 2;
            } elseif ($c >= 0xE0 && $c < 0xF0 && $i + 2 < $n) {
                $res[] = (($c & 0x0F) << 12) | ((ord($s[$i + 1]) & 0x3F) << 6) | (ord($s[$i + 2]) & 0x3F);
                $i += 3;
            } elseif ($c >= 0xF0 && $i + 3 < $n) {
                $res[] = 0x3F;                // emojis y similares: no existen en Helvetica
                $i += 4;
            } else {
                $res[] = 0x3F;
                $i++;
            }
        }
        return $res;
    }

    private static function cpAUtf8(int $cp): string
    {
        if ($cp < 0x80) {
            return chr($cp);
        }
        if ($cp < 0x800) {
            return chr(0xC0 | ($cp >> 6)) . chr(0x80 | ($cp & 0x3F));
        }
        return chr(0xE0 | ($cp >> 12)) . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
    }
}
