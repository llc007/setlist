<?php

namespace App\Services;

class ChordTransposer
{
    /**
     * @var string[]
     */
    private const array ESCALAS_SOSTENIDOS = ['C', 'C#', 'D', 'D#', 'E', 'F', 'F#', 'G', 'G#', 'A', 'A#', 'B'];

    /**
     * @var string[]
     */
    private const array ESCALAS_BEMOLES = ['C', 'Db', 'D', 'Eb', 'E', 'F', 'Gb', 'G', 'Ab', 'A', 'Bb', 'B'];

    /**
     * @var string[]
     */
    private const array SEPARADORES_ACORDES = ['//', '/', '||', '|', '%', '-', '–'];

    /**
     * @var array<string, string>
     */
    private const array NOTAS_LATINAS = [
        'sol' => 'G',
        'do' => 'C',
        're' => 'D',
        'mi' => 'E',
        'fa' => 'F',
        'la' => 'A',
        'si' => 'B',
    ];

    /**
     * Calcula la diferencia de semitonos entre dos tonalidades (-6 a +6).
     */
    public static function semitonosEntre(string $desde, string $hasta): int
    {
        $raizDesde = self::extraerNotaRaiz($desde);
        $raizHasta = self::extraerNotaRaiz($hasta);

        $posDesde = self::posicionNota($raizDesde);
        $posHasta = self::posicionNota($raizHasta);

        if ($posDesde === null || $posHasta === null) {
            return 0;
        }

        $diff = $posHasta - $posDesde;

        if ($diff > 6) {
            $diff -= 12;
        } elseif ($diff < -6) {
            $diff += 12;
        }

        return $diff;
    }

    /**
     * Extrae la nota raíz de un acorde (ej: "F#m7" -> "F#", "Bb" -> "Bb").
     */
    public static function extraerNotaRaiz(string $acorde): string
    {
        if (preg_match('/^([A-G][b#]?)/i', trim($acorde), $match)) {
            $nota = strtoupper(substr($match[1], 0, 1));
            if (strlen($match[1]) > 1) {
                $alteracion = substr($match[1], 1, 1);
                $nota .= ($alteracion === 'b' ? 'b' : '#');
            }

            return $nota;
        }

        return $acorde;
    }

    /**
     * Obtiene la posición cromática de una nota (0-11).
     */
    public static function posicionNota(string $nota): ?int
    {
        $pos = array_search($nota, self::ESCALAS_SOSTENIDOS, true);
        if ($pos !== false) {
            return $pos;
        }

        $pos = array_search($nota, self::ESCALAS_BEMOLES, true);
        if ($pos !== false) {
            return $pos;
        }

        return null;
    }

    /**
     * Desplaza una nota individual N semitonos.
     */
    public static function shiftNota(string $nota, int $semitonos, bool $preferirBemoles = false): string
    {
        $pos = self::posicionNota($nota);
        if ($pos === null) {
            return $nota;
        }

        $nuevaPos = ($pos + $semitonos) % 12;
        if ($nuevaPos < 0) {
            $nuevaPos += 12;
        }

        return $preferirBemoles
            ? self::ESCALAS_BEMOLES[$nuevaPos]
            : self::ESCALAS_SOSTENIDOS[$nuevaPos];
    }

    /**
     * Transpone un acorde completo incluyendo sufijos, bajos compuestos y acordes unidos por guion (ej: G/B -> F/A, C-Cm -> D-Dm).
     */
    public static function transponerAcorde(string $acorde, int $semitonos, bool $preferirBemoles = false): string
    {
        if ($semitonos === 0 || empty($acorde)) {
            return $acorde;
        }

        if (str_contains($acorde, '-')) {
            $partes = explode('-', $acorde);
            if (count($partes) >= 2 && ! in_array('', $partes, true)) {
                $todasSonAcordes = true;
                foreach ($partes as $parte) {
                    if (! self::isAcordeSimple($parte)) {
                        $todasSonAcordes = false;
                        break;
                    }
                }

                if ($todasSonAcordes) {
                    return implode('-', array_map(
                        fn (string $parte): string => self::transponerAcorde($parte, $semitonos, $preferirBemoles),
                        $partes
                    ));
                }
            }
        }

        return (string) preg_replace_callback('/([A-G][b#]?)(.*)/', function ($match) use ($semitonos, $preferirBemoles) {
            $nota = $match[1];
            $resto = $match[2];

            if (str_contains($resto, '/')) {
                [$sufijo, $bajo] = explode('/', $resto, 2);
                $notaTrans = self::shiftNota($nota, $semitonos, $preferirBemoles);
                $bajoTrans = self::shiftNota($bajo, $semitonos, $preferirBemoles);

                return $notaTrans.$sufijo.'/'.$bajoTrans;
            }

            return self::shiftNota($nota, $semitonos, $preferirBemoles).$resto;
        }, $acorde);
    }

    /**
     * Determina si un token simple (sin guiones separadores) corresponde a un acorde en cifrado americano.
     */
    private static function isAcordeSimple(string $token): bool
    {
        return (bool) preg_match('/^[A-G][b#]?(m|maj|min|dim|aug|sus[24]?|add[0-9]+|[0-9]+|b[0-9]+|#[0-9]+|\+|\*|°|ø|-)*(\/[A-G][b#]?)?$/i', $token);
    }

    /**
     * Determina si un token de texto corresponde a un acorde musical.
     */
    public static function isAcordeToken(string $token): bool
    {
        $token = trim($token);
        if ($token === '' || in_array($token, self::SEPARADORES_ACORDES, true)) {
            return true;
        }

        if (self::isAcordeSimple($token)) {
            return true;
        }

        if (str_contains($token, '-')) {
            $partes = explode('-', $token);
            if (count($partes) >= 2 && ! in_array('', $partes, true)) {
                foreach ($partes as $parte) {
                    if (! self::isAcordeSimple($parte)) {
                        return false;
                    }
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Determina si una línea completa está compuesta predominantemente por acordes.
     */
    public static function isLineaDeAcordes(string $linea): bool
    {
        $palabras = array_values(array_filter(explode(' ', trim($linea)), fn (string $p): bool => $p !== ''));
        if (empty($palabras)) {
            return false;
        }

        $coincidencias = 0;
        $acordesReales = 0;

        foreach ($palabras as $p) {
            if (in_array($p, self::SEPARADORES_ACORDES, true)) {
                $coincidencias++;

                continue;
            }

            if (self::isAcordeToken($p)) {
                $coincidencias++;
                $acordesReales++;
            }
        }

        return $acordesReales > 0 && ($coincidencias / count($palabras)) >= 0.7;
    }

    /**
     * Convierte un acorde individual en cifrado latino (ej: SOL, REm7, FA#m, SOL/SI, DO-DOm) a cifrado americano.
     * Devuelve null si el token no es un acorde latino válido.
     */
    public static function convertirAcordeLatino(string $token): ?string
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        if (str_contains($token, '-')) {
            $partes = explode('-', $token);
            if (count($partes) >= 2 && ! in_array('', $partes, true)) {
                $convertidas = [];
                $huboConversion = false;

                foreach ($partes as $parte) {
                    $latino = self::convertirAcordeLatinoSimple($parte);
                    if ($latino !== null) {
                        $convertidas[] = $latino;
                        $huboConversion = true;
                    } elseif (self::isAcordeSimple($parte)) {
                        $convertidas[] = $parte;
                    } else {
                        return null;
                    }
                }

                return $huboConversion ? implode('-', $convertidas) : null;
            }
        }

        return self::convertirAcordeLatinoSimple($token);
    }

    private static function convertirAcordeLatinoSimple(string $token): ?string
    {
        if (! preg_match(
            '/^(sol|do|re|mi|fa|la|si)([#b])?((?:maj|min|dim|aug|sus[24]?|add[0-9]+|m|[0-9]+|b[0-9]+|#[0-9]+|\+|\*|°|ø)*)(?:\/((?:sol|do|re|mi|fa|la|si|[A-G])[#b]?))?$/i',
            $token,
            $match
        )) {
            return null;
        }

        $raizRaw = $match[1];
        $alteracion = $match[2] ?? '';
        $sufijo = $match[3] ?? '';
        $bajoRaw = $match[4] ?? '';

        // Evitar falsos positivos con palabras comunes en español en minúsculas sin sufijo musical (ej: "mi", "la", "si", "sol")
        if ($raizRaw === strtolower($raizRaw) && $alteracion === '' && $sufijo === '' && $bajoRaw === '') {
            return null;
        }

        $notaAmericana = self::NOTAS_LATINAS[strtolower($raizRaw)] ?? null;
        if ($notaAmericana === null) {
            return null;
        }

        $resultado = $notaAmericana.$alteracion.$sufijo;

        if ($bajoRaw !== '') {
            if (preg_match('/^(sol|do|re|mi|fa|la|si)([#b])?$/i', $bajoRaw, $bajoMatch)) {
                $notaBajo = self::NOTAS_LATINAS[strtolower($bajoMatch[1])] ?? $bajoMatch[1];
                $resultado .= '/'.$notaBajo.($bajoMatch[2] ?? '');
            } else {
                $resultado .= '/'.strtoupper(substr($bajoRaw, 0, 1)).substr($bajoRaw, 1);
            }
        }

        return $resultado;
    }

    /**
     * Normaliza una tonalidad individual convirtiéndola de cifrado latino a americano si corresponde.
     */
    public static function normalizarTono(string $tono): string
    {
        $tono = trim($tono);
        if ($tono === '') {
            return '';
        }

        return self::convertirAcordeLatino($tono) ?? $tono;
    }

    /**
     * Convierte líneas y corchetes con acordes en cifrado latino (DO, RE, MI, FA, SOL, LA, SI)
     * a cifrado americano preservando la alineación sobre la letra.
     */
    public static function normalizarAcordesLatinos(string $texto): string
    {
        if (trim($texto) === '') {
            return $texto;
        }

        $lineas = explode("\n", str_replace(["\r\n", "\r"], "\n", $texto));
        $resultado = [];

        foreach ($lineas as $linea) {
            if (trim($linea) === '') {
                $resultado[] = $linea;

                continue;
            }

            if (preg_match('/^(\s*\[[^\]]+\])(\s+)(.+)$/', $linea, $m) && self::isSectionHeader($m[1])) {
                $resto = $m[3];
                if (self::isLineaDeAcordesIncluyendoLatinos($resto)) {
                    $resultado[] = $m[1].$m[2].self::convertirLineaDeAcordesLatinos($resto);

                    continue;
                }
            }

            if (self::isLineaDeAcordesIncluyendoLatinos($linea)) {
                $resultado[] = self::convertirLineaDeAcordesLatinos($linea);

                continue;
            }

            if (str_contains($linea, '[')) {
                $resultado[] = (string) preg_replace_callback('/\[([^\]]+)\]/', function (array $match): string {
                    $convertido = self::convertirAcordeLatino($match[1]);

                    return $convertido !== null ? '['.$convertido.']' : $match[0];
                }, $linea);

                continue;
            }

            $resultado[] = $linea;
        }

        return implode("\n", $resultado);
    }

    private static function isLineaDeAcordesIncluyendoLatinos(string $linea): bool
    {
        $palabras = array_values(array_filter(explode(' ', trim($linea)), fn (string $p): bool => $p !== ''));
        if (empty($palabras)) {
            return false;
        }

        $coincidencias = 0;
        $acordesReales = 0;

        foreach ($palabras as $p) {
            if (in_array($p, self::SEPARADORES_ACORDES, true)) {
                $coincidencias++;

                continue;
            }

            if (self::isAcordeToken($p) || self::convertirAcordeLatino($p) !== null) {
                $coincidencias++;
                $acordesReales++;
            }
        }

        return $acordesReales > 0 && ($coincidencias / count($palabras)) >= 0.7;
    }

    private static function convertirLineaDeAcordesLatinos(string $linea): string
    {
        $tokens = preg_split('/(\s+)/', $linea, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($tokens === false) {
            return $linea;
        }

        $total = count($tokens);

        for ($i = 0; $i < $total; $i++) {
            $token = $tokens[$i];
            if (trim($token) === '') {
                continue;
            }

            $convertido = self::convertirAcordeLatino($token);
            if ($convertido === null) {
                continue;
            }

            $diff = strlen($token) - strlen($convertido);
            $tokens[$i] = $convertido;

            if ($diff > 0 && isset($tokens[$i + 1]) && trim($tokens[$i + 1]) === '' && isset($tokens[$i + 2])) {
                $tokens[$i + 1] .= str_repeat(' ', $diff);
            } elseif ($diff < 0 && isset($tokens[$i + 1]) && trim($tokens[$i + 1]) === '') {
                $nuevoLargo = max(1, strlen($tokens[$i + 1]) + $diff);
                $tokens[$i + 1] = str_repeat(' ', $nuevoLargo);
            }
        }

        return implode('', $tokens);
    }

    /**
     * Transpone el texto completo de una canción (líneas de acordes y [Acordes] entre corchetes).
     */
    public static function transponerTexto(string $texto, int $semitonos, bool $preferirBemoles = false): string
    {
        if ($semitonos === 0 || empty($texto)) {
            return $texto;
        }

        $lineas = explode("\n", $texto);
        $resultado = [];

        foreach ($lineas as $lineaOriginal) {
            $linea = rtrim($lineaOriginal, "\r\n");

            if (empty(trim($linea))) {
                $resultado[] = $lineaOriginal;

                continue;
            }

            // Encabezados de sección tipo [Intro] o [Intro] G D Em (el contenido no es un acorde)
            if (preg_match('/^\s*\[([^\]]+)\]\s*(.*)$/', $linea, $m) && ! self::isAcordeToken($m[1])) {
                $header = '['.$m[1].']';
                $resto = $m[2];
                if (! empty(trim($resto))) {
                    $tokens = preg_split('/(\s+)/', $resto, -1, PREG_SPLIT_DELIM_CAPTURE);
                    $restoTrans = '';
                    foreach ($tokens as $token) {
                        if (trim($token) === '' || ! self::isAcordeToken($token)) {
                            $restoTrans .= $token;
                        } else {
                            $restoTrans .= self::transponerAcorde($token, $semitonos, $preferirBemoles);
                        }
                    }
                    $resultado[] = $header.' '.ltrim($restoTrans);
                } else {
                    $resultado[] = $lineaOriginal;
                }

                continue;
            }

            // Línea de acordes estilo Cifra Club sobre la letra
            if (self::isLineaDeAcordes($linea)) {
                $tokens = preg_split('/(\s+)/', $linea, -1, PREG_SPLIT_DELIM_CAPTURE);
                $lineaTrans = '';
                foreach ($tokens as $token) {
                    if (trim($token) === '' || ! self::isAcordeToken($token)) {
                        $lineaTrans .= $token;
                    } else {
                        $lineaTrans .= self::transponerAcorde($token, $semitonos, $preferirBemoles);
                    }
                }
                $resultado[] = $lineaTrans;

                continue;
            }

            // Letra con acordes entre corchetes tipo [G]Sé que mi [D]Redentor
            if (str_contains($linea, '[')) {
                $lineaTrans = preg_replace_callback('/\[([^\]]+)\]/', function ($match) use ($semitonos, $preferirBemoles) {
                    $contenido = $match[1];
                    if (self::isAcordeToken($contenido)) {
                        return '['.self::transponerAcorde($contenido, $semitonos, $preferirBemoles).']';
                    }

                    return $match[0];
                }, $linea);
                $resultado[] = $lineaTrans;

                continue;
            }

            // Línea de letra normal
            $resultado[] = $lineaOriginal;
        }

        return implode("\n", $resultado);
    }

    /**
     * Determina si una línea es un encabezado de sección musical (ej. [Coro], [Estrofa 2], Coro:, etc.).
     */
    public static function isSectionHeader(string $linea): bool
    {
        $linea = trim($linea);
        if ($linea === '') {
            return false;
        }

        // Encabezados en corchetes: [Intro], [Estrofa 1], [Coro], [Puente], etc.
        if (preg_match('/^\s*\[([^\]]+)\]/i', $linea, $m)) {
            return ! self::isAcordeToken($m[1]);
        }

        $secciones = 'intro|estrofa|verso|verse|coro|chorus|puente|bridge|pre-?coro|pre-?chorus|solo|outro|final|coda|interludio|interlude|instrumental';

        // Sin corchetes con dos puntos: "Coro:", "Estrofa 1:", "Puente:"
        if (preg_match('/^\s*('.$secciones.')(\s+\d+)?\s*:/i', $linea)) {
            return true;
        }

        // Línea aislada que sólo contiene el nombre de la sección: "Coro", "Estrofa 2"
        if (preg_match('/^\s*('.$secciones.')(\s+\d+)?\s*$/i', $linea)) {
            return true;
        }

        return false;
    }

    /**
     * Divide las líneas de una canción en dos columnas equilibradas de forma inteligente.
     * La columna 2 siempre comenzará con el inicio de una sección (ej. [Coro], [Estrofa 2], etc.)
     * cuando existan secciones identificables en la canción.
     *
     * @param  array<int, string>  $lineas
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    public static function dividirLineasEnDosColumnas(array $lineas): array
    {
        $totalLineas = count($lineas);
        if ($totalLineas <= 1) {
            return [$lineas, []];
        }

        // 1. Agrupar las líneas en bloques/secciones
        $secciones = [];
        $seccionActual = [
            'esHeader' => false,
            'header' => null,
            'lineas' => [],
        ];

        foreach ($lineas as $lineaOriginal) {
            $linea = rtrim($lineaOriginal, "\r\n");
            $esHeader = self::isSectionHeader($linea);

            if ($esHeader && (! empty($seccionActual['lineas']) || $seccionActual['esHeader'])) {
                $secciones[] = $seccionActual;
                $seccionActual = [
                    'esHeader' => true,
                    'header' => trim($linea),
                    'lineas' => [$lineaOriginal],
                ];
            } else {
                if ($esHeader) {
                    $seccionActual['esHeader'] = true;
                    $seccionActual['header'] = trim($linea);
                }
                $seccionActual['lineas'][] = $lineaOriginal;
            }
        }

        if (! empty($seccionActual['lineas'])) {
            $secciones[] = $seccionActual;
        }

        $numSecciones = count($secciones);

        // Función para calcular peso visual aproximado de una línea
        $pesoLinea = function (string $l): float {
            $t = trim($l);
            if ($t === '') {
                return 0.4;
            }
            if (self::isSectionHeader($l)) {
                return 1.6;
            }
            if (self::isLineaDeAcordes($l) || str_contains($l, '[')) {
                return 1.3;
            }

            return 1.0;
        };

        // Calcular peso de cada sección
        $pesosSecciones = [];
        $pesoTotal = 0.0;
        foreach ($secciones as $idx => $sec) {
            $p = 0.0;
            foreach ($sec['lineas'] as $l) {
                $p += $pesoLinea($l);
            }
            $pesosSecciones[$idx] = $p;
            $pesoTotal += $p;
        }

        // 2. Buscar punto de división óptimo donde la sección candidata empiece con encabezado
        $candidatosHeader = [];
        for ($i = 1; $i < $numSecciones; $i++) {
            if ($secciones[$i]['esHeader']) {
                $candidatosHeader[] = $i;
            }
        }

        $mejorIndiceSeccion = null;

        if (! empty($candidatosHeader)) {
            $mejorScore = PHP_FLOAT_MAX;

            foreach ($candidatosHeader as $candIdx) {
                $pesoCol1 = 0.0;
                for ($j = 0; $j < $candIdx; $j++) {
                    $pesoCol1 += $pesosSecciones[$j];
                }
                $pesoCol2 = $pesoTotal - $pesoCol1;

                $diff = abs($pesoCol1 - $pesoCol2);

                // Pequeña preferencia a que columna 1 sea igual o ligeramente mayor que columna 2
                if ($pesoCol1 < $pesoCol2) {
                    $diff += 0.5;
                }

                // Bonificación a secciones principales (Coro, Estrofa, Puente, Verso)
                $hdr = strtolower($secciones[$candIdx]['header'] ?? '');
                if (preg_match('/(coro|chorus|estrofa|verso|verse|puente|bridge)/i', $hdr)) {
                    $diff -= 0.6;
                }

                if ($diff < $mejorScore) {
                    $mejorScore = $diff;
                    $mejorIndiceSeccion = $candIdx;
                }
            }
        }

        // 3. Fallback: Si no hay encabezados de sección a partir del índice 1
        if ($mejorIndiceSeccion === null) {
            // Intentar dividir por estrofas (líneas en blanco)
            $lineasVacias = [];
            foreach ($lineas as $idx => $l) {
                if (trim($l) === '' && $idx > 0 && $idx < $totalLineas - 1) {
                    $lineasVacias[] = $idx;
                }
            }

            if (! empty($lineasVacias)) {
                $mitad = $totalLineas / 2;
                $mejorLineaVacia = null;
                $menorDistancia = PHP_FLOAT_MAX;

                foreach ($lineasVacias as $lv) {
                    $dist = abs($lv - $mitad);
                    if ($dist < $menorDistancia) {
                        $menorDistancia = $dist;
                        $mejorLineaVacia = $lv;
                    }
                }

                $col1 = array_slice($lineas, 0, $mejorLineaVacia);
                $col2 = array_slice($lineas, $mejorLineaVacia + 1);
            } else {
                // Si no hay líneas vacías, dividir por la mitad de líneas
                $corte = (int) ceil($totalLineas / 2);
                $col1 = array_slice($lineas, 0, $corte);
                $col2 = array_slice($lineas, $corte);
            }
        } else {
            // Unir líneas de secciones para columna 1 y columna 2
            $col1 = [];
            for ($i = 0; $i < $mejorIndiceSeccion; $i++) {
                foreach ($secciones[$i]['lineas'] as $l) {
                    $col1[] = $l;
                }
            }

            $col2 = [];
            for ($i = $mejorIndiceSeccion; $i < $numSecciones; $i++) {
                foreach ($secciones[$i]['lineas'] as $l) {
                    $col2[] = $l;
                }
            }
        }

        // 4. Limpiar líneas vacías al final de col1 y al inicio de col2
        while (! empty($col1) && trim(end($col1)) === '') {
            array_pop($col1);
        }

        while (! empty($col2) && trim(reset($col2)) === '') {
            array_shift($col2);
        }

        return [$col1, $col2];
    }

    /**
     * Divide el texto de una canción en dos columnas equilibradas de forma inteligente.
     *
     * @return array{0: string, 1: string}
     */
    public static function dividirTextoEnDosColumnas(string $texto): array
    {
        [$col1, $col2] = self::dividirLineasEnDosColumnas(explode("\n", $texto));

        return [implode("\n", $col1), implode("\n", $col2)];
    }

    /**
     * Renderiza la letra y acordes en formato HTML seguro con resaltado de acordes y secciones.
     */
    public static function renderHtml(string $texto, int $semitonos = 0, int $tamanio = 13, int $columnas = 1): string
    {
        if (trim($texto) === '') {
            return '';
        }

        $lineas = explode("\n", str_replace(["\r\n", "\r"], "\n", $texto));
        $style = 'font-size: '.$tamanio.'px;';

        if ($columnas === 2) {
            [$col1Lineas, $col2Lineas] = self::dividirLineasEnDosColumnas($lineas);

            if (! empty($col2Lineas)) {
                $htmlCol1 = self::renderBloqueLineas($col1Lineas, $semitonos);
                $htmlCol2 = self::renderBloqueLineas($col2Lineas, $semitonos);

                return '<div style="'.$style.'" class="font-mono leading-relaxed tracking-wide grid grid-cols-1 md:grid-cols-2 gap-8 lg:gap-12">'
                    .'<div class="space-y-1 min-w-0">'.$htmlCol1.'</div>'
                    .'<div class="space-y-1 min-w-0 md:border-l md:border-dashed md:border-zinc-200 dark:md:border-zinc-800 md:pl-8 lg:md:pl-12">'.$htmlCol2.'</div>'
                    .'</div>';
            }
        }

        $html = self::renderBloqueLineas($lineas, $semitonos);

        return '<div style="'.$style.'" class="font-mono leading-relaxed tracking-wide space-y-1">'.$html.'</div>';
    }

    /**
     * @param  array<int, string>  $lineas
     */
    private static function renderBloqueLineas(array $lineas, int $semitonos = 0): string
    {
        $html = '';

        foreach ($lineas as $lineaOriginal) {
            $linea = rtrim($lineaOriginal);

            if (empty(trim($linea))) {
                $html .= '<div class="h-3"></div>';

                continue;
            }

            if (self::isSectionHeader($linea)) {
                if (preg_match('/^\s*(\[[^\]]+\])\s*(.*)$/', $linea, $m)) {
                    $header = htmlspecialchars($m[1]);
                    $resto = trim($m[2]);
                } else {
                    $header = '['.htmlspecialchars(rtrim(trim($linea), ':')).']';
                    $resto = '';
                }

                $html .= '<div class="pt-3 first:pt-0 pb-1 break-inside-avoid">';
                $html .= '<span class="font-bold text-zinc-500 dark:text-zinc-400 text-xs sm:text-sm tracking-wider uppercase">'.$header.'</span>';

                if ($resto !== '') {
                    $html .= ' ';
                    $tokens = preg_split('/(\s+)/', $resto, -1, PREG_SPLIT_DELIM_CAPTURE);
                    foreach ($tokens as $token) {
                        if (trim($token) === '') {
                            $html .= $token;
                        } else {
                            $acorde = htmlspecialchars($token);
                            if ($semitonos !== 0 && self::isAcordeToken($acorde)) {
                                $acorde = self::transponerAcorde($acorde, $semitonos);
                            }
                            $html .= '<span class="font-bold text-[#1ed760]">'.$acorde.'</span>';
                        }
                    }
                }

                $html .= '</div>';

                continue;
            }

            if (self::isLineaDeAcordes($linea)) {
                $html .= '<div class="font-bold text-[#1ed760] whitespace-pre leading-none pt-2 pb-0.5 break-inside-avoid">';

                $tokens = preg_split('/(\s+)/', $linea, -1, PREG_SPLIT_DELIM_CAPTURE);
                foreach ($tokens as $token) {
                    if (trim($token) === '') {
                        $html .= $token;
                    } else {
                        $acorde = htmlspecialchars($token);
                        if ($semitonos !== 0 && self::isAcordeToken($acorde)) {
                            $acorde = self::transponerAcorde($acorde, $semitonos);
                        }
                        $html .= '<span>'.$acorde.'</span>';
                    }
                }

                $html .= '</div>';

                continue;
            }

            if (str_contains($linea, '[')) {
                $html .= '<div class="flex flex-wrap items-end gap-y-3 pt-1 pb-1 break-inside-avoid">';
                $partes = preg_split('/(\[[^\]]+\])/', $linea, -1, PREG_SPLIT_DELIM_CAPTURE);
                $acordeActual = '';

                foreach ($partes as $parte) {
                    if (preg_match('/\[([^\]]+)\]/', $parte, $coincidencias)) {
                        $acordeActual = htmlspecialchars($coincidencias[1]);
                        if ($semitonos !== 0) {
                            $acordeActual = self::transponerAcorde($acordeActual, $semitonos);
                        }
                    } else {
                        $textoSegmento = htmlspecialchars($parte);
                        $html .= '<div class="inline-flex flex-col justify-end text-left pr-1.5">';
                        $html .= '<span class="font-bold text-[#1ed760] text-[0.9em] h-4 leading-none font-mono">'.$acordeActual.'</span>';
                        $html .= '<span class="text-zinc-900 dark:text-zinc-100 leading-tight">'.($textoSegmento !== '' ? $textoSegmento : '&nbsp;').'</span>';
                        $html .= '</div>';
                        $acordeActual = '';
                    }
                }
                $html .= '</div>';

                continue;
            }

            $html .= '<div class="text-zinc-900 dark:text-zinc-100 whitespace-pre leading-relaxed py-0.5 break-inside-avoid">'.htmlspecialchars($linea).'</div>';
        }

        return $html;
    }
}
