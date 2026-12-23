<?php

namespace App\Services\Ppq;

use App\Support\Albaran;
use App\Support\Dinero;
use App\Support\NumeroAlbaran;
use Smalot\PdfParser\Parser;

/**
 * Extrae los datos de un albarán de Calleja desde el PDF adjunto: número, fecha,
 * orden de compra y monto. Devuelve también una traza de debug (texto extraído,
 * regexes usadas y candidatos de monto) para poder afinar las expresiones según
 * el formato real del PDF.
 */
class AlbaranParser
{
    /** Palabras que suelen anteceder al monto total en el albarán. */
    private const KEYWORDS_MONTO = 'total|monto|valor|neto|importe|a\s*pagar|gran\s*total';

    /**
     * @return array{numero: ?string, fecha: ?string, oc: ?string, sala: ?string, numero_control_referenciado: ?string, monto: ?float, nombre_sala: ?string, debug: array<string, mixed>}
     */
    public function desdePdf(string $pdfBytes): array
    {
        $texto = '';
        $error = null;
        try {
            $parser = new Parser;
            $texto = $parser->parseContent($pdfBytes)->getText();
        } catch (\Throwable $e) {
            $error = 'No se pudo leer el PDF: '.$e->getMessage();
        }

        return $this->desdeTexto($texto, $error);
    }

    /**
     * @return array{numero: ?string, fecha: ?string, oc: ?string, sala: ?string, numero_control_referenciado: ?string, monto: ?float, nombre_sala: ?string, debug: array<string, mixed>}
     */
    public function desdeTexto(string $texto, ?string $error = null): array
    {
        $texto = (string) $texto;
        $debug = [
            'error' => $error,
            'texto_largo' => strlen($texto),
            'texto_preview' => mb_substr(trim($texto), 0, 800),
            'regex' => [],
            'candidatos_monto' => [],
        ];

        $oc = $this->buscar($texto, '/(?:orden\s*de\s*compra|orden|o\.?\s*c\.?|OC)\D{0,15}(\d{8,})/i', $debug, 'oc');
        // Formato actual de Calleja: «Pedido de Compras 00/6492/26 de Fecha 23/09/2026 Ref.
        // 26090911006492». La OC es la referencia que sigue a «Ref.»: de 11 a 15 dígitos, porque
        // termina en el número del pedido sin rellenar (el mismo 6492 de «00/6492/26»).
        $oc ??= $this->buscar($texto, '/Pedido\s+de\s+Compras[^\n]*?Ref\.?\s*(\d{11,15})\b/i', $debug, 'oc_pedido');
        if (preg_match('/\bAC04\s*-\s*Albar[aá]n\s+Devoluci[oó]n\b/iu', $texto)) {
            return $this->devolucion($texto, $oc, $debug);
        }
        // Código canónico del albarán (AC01/0936/00/9359), no la palabra "Total":
        // prefijo + 3 grupos numéricos, tolerando espacios y descartando el "/año".
        $numero = $this->buscar($texto, '/([A-Za-z]{1,4}\s*\d+(?:\s*\/\s*\d+){2,3})/', $debug, 'numero');
        $numero = $numero !== null ? preg_replace('/\s+/', '', $numero) : null;
        $fecha = $this->fecha($texto, $debug);
        $monto = $this->monto($texto, $debug);
        // Nombre de sala si el PDF lo trae en texto ("SÚPER SELECTOS …"). Best-effort:
        // en muchos albaranes va en el logo/imagen y NO se puede extraer -> null.
        $nombreSala = $this->nombreSala($texto, $debug);

        return ['numero' => $numero, 'fecha' => $fecha, 'oc' => $oc, 'monto' => $monto, 'nombre_sala' => $nombreSala,
            'sala' => Albaran::salaDesdeNumero($numero), 'numero_control_referenciado' => null, 'debug' => $debug];
    }

    /** La AC04 imprime las etiquetas y después los valores de cada columna. */
    private function devolucion(string $texto, ?string $oc, array $debug): array
    {
        $sala = $this->buscar($texto, '/^\h*(\d{1,4})\h*\/\h+(?=\p{L})/mu', $debug, 'sala_devolucion');
        $nota = $this->buscar($texto, '/AC04\s*-\s*Albar[aá]n\s+Devoluci[oó]n\s+(\d{1,10})\b/iu', $debug, 'nota_devolucion');
        $fecha = $this->buscar($texto, '/AC04\s*-\s*Albar[aá]n\s+Devoluci[oó]n\s+\d{1,10}\s+(\d{2}\/\d{2}\/\d{4})\b/iu', $debug, 'fecha_devolucion');
        $numero = $sala !== null && $nota !== null ? NumeroAlbaran::desde('AC04/'.$sala.'/00/'.$nota) : null;
        $referencia = null;
        if (preg_match_all('/\bDTE[\s-]*03[\s-]*([A-Z]\d{3}P\d{3})[\s-]*(\d{15})\b/i', $texto, $referencias, PREG_SET_ORDER)) {
            $controles = array_unique(array_map(fn ($m) => 'DTE-03-'.strtoupper($m[1]).'-'.$m[2], $referencias));
            $referencia = count($controles) === 1 ? reset($controles) : null;
        }
        if ($referencia === null && preg_match('/\bDTE[\s-]*03/i', $texto)) {
            $debug['error'] = 'La referencia al CCF es ilegible o ambigua.';
        }
        $dinero = '(\d+(?:[.,]\d{3})*[.,]\d{2})';
        $monto = null;
        $total = null;
        $tabla = '/Gravado\s+Exento\s+I\.?\s*V\.?\s*A\.?\s+TOTAL\s+'.$dinero.'\s+'.$dinero.'\s+'.$dinero.'\s+'.$dinero.'\b/iu';
        if (preg_match($tabla, $texto, $totales)) {
            $valores = array_map(fn ($v) => $this->normalizarMonto($v), array_slice($totales, 1));
            if (! in_array(null, $valores, true)) {
                $suma = Dinero::sumar(Dinero::sumar($valores[0], $valores[1]), $valores[2]);
                if (Dinero::comparar(Dinero::redondear($suma), Dinero::redondear($valores[3])) === 0) {
                    $monto = $valores[0];
                    $total = $valores[3];
                }
            }
        }
        $debug['regex']['total_devolucion'] = ['patron' => $tabla, 'match' => $total];

        $lineas = $this->lineasDevolucion($texto);
        $importeLineas = array_reduce($lineas, fn ($suma, $fila) => Dinero::sumar($suma, $fila['importe']), '0');
        if ($monto === null || Dinero::comparar(Dinero::redondear($importeLineas), Dinero::redondear($monto)) !== 0) {
            $lineas = [];
        }

        return ['numero' => $numero?->canonico, 'fecha' => $fecha ?? $this->fecha($texto, $debug), 'oc' => $oc,
            'sala' => $numero?->sala, 'numero_control_referenciado' => $referencia,
            'monto' => $monto, 'total' => $total, 'nombre_sala' => $this->nombreSala($texto, $debug),
            'lineas' => $lineas, 'debug' => $debug];
    }

    private function lineasDevolucion(string $texto): array
    {
        $decimal = '\d+(?:[.,]\d+)?';
        if (! preg_match('/Exento\h*Gravado\h*\R(.+?)\R\h*Gravado\s+Exento\s+I\.?\s*V\.?\s*A\.?\s+TOTAL/su', $texto, $tabla)) {
            return [];
        }
        $renglones = array_values(array_filter(array_map('trim', preg_split('/\R/u', trim($tabla[1]))), fn ($v) => $v !== ''));
        $patron = '/^\h*(\d+)\h+(\d{8,14})\h+(.+?)\h+('.$decimal.')\h+('.$decimal.')\h+('.$decimal.')\h+('.$decimal.')\h*$/mu';
        preg_match_all($patron, implode("\n", $renglones), $filas, PREG_SET_ORDER);
        $columnas = $filas === [];
        if ($columnas) {
            // Siete columnas completas, cada una con una entrada por producto.
            if (count($renglones) === 0 || count($renglones) % 7 !== 0) {
                return [];
            }
            $n = intdiv(count($renglones), 7);
            for ($i = 0; $i < $n; $i++) {
                $fila = [''];
                for ($columna = 0; $columna < 7; $columna++) {
                    $fila[] = $renglones[$columna * $n + $i];
                }
                if (! preg_match('/^\d+$/', $fila[1]) || ! preg_match('/^\d{8,14}$/', $fila[2])
                    || ! preg_match('/\p{L}/u', $fila[3])) {
                    return [];
                }
                foreach (array_slice($fila, 4) as $valor) {
                    if (! preg_match('/^'.$decimal.'$/', $valor)) {
                        return [];
                    }
                }
                $filas[] = $fila;
            }
        } elseif (count($filas) !== count($renglones)) {
            return [];
        }
        preg_match_all('/^\h*\d+\h+\d{8,14}\h+/mu', $texto, $candidatas);
        if (! $columnas && count($candidatas[0]) !== count($filas)) {
            return [];
        }

        // Las cantidades impresas corroboran el cociente, si están disponibles.
        $partes = preg_split('/Recibido\h+Por/iu', $texto);
        if (count($partes) > 2) {
            return [];
        }
        $facturadas = null;
        if (count($partes) === 2) {
            $bloque = trim(preg_split('/\(-\)\h*Iva\h+Retenido/iu', $partes[1])[0]);
            $valores = preg_split('/\s+/u', $bloque);
            if (count($valores) !== 2 * count($filas)) {
                return [];
            }
            $facturadas = [];
            foreach ($filas as $i => $fila) {
                $cero = $valores[$columnas ? $i : $i * 2];
                $facturada = $valores[$columnas ? count($filas) + $i : $i * 2 + 1];
                if (! preg_match('/^0[.,]000$/', $cero) || ! preg_match('/^'.$decimal.'$/', $facturada)) {
                    return [];
                }
                $facturadas[] = str_replace(',', '.', $facturada);
            }
        }

        $lineas = [];
        foreach ($filas as $i => $fila) {
            $costo = str_replace(',', '.', $fila[6]);
            $importe = str_replace(',', '.', $fila[7]);
            if (Dinero::comparar($costo, '0') <= 0 || Dinero::comparar($importe, '0') <= 0
                || Dinero::comparar(str_replace(',', '.', $fila[5]), '0') !== 0) {
                return [];
            }
            $cantidad = Dinero::dividir($importe, $costo);
            if (Dinero::comparar($cantidad, Dinero::redondear($cantidad, 3)) !== 0
                || Dinero::comparar(Dinero::multiplicar($cantidad, $costo), $importe) !== 0
                || ($facturadas !== null && Dinero::comparar(Dinero::restar($facturadas[$i], str_replace(',', '.', $fila[4])), $cantidad) !== 0)) {
                return [];
            }
            $lineas[] = [
                'codigo' => $fila[1], 'codigo_barra' => $fila[2], 'descripcion' => trim($fila[3]),
                'cantidad' => $cantidad, 'costo' => $costo, 'importe' => $importe,
            ];
        }

        return $lineas;
    }

    /**
     * Fecha del ALBARÁN (su creación): la que usa el portal de Calleja para buscarlo por
     * año y mes. NO es la del pedido. El PDF trae antes «Pedido de Compras 00/6492/26 de
     * Fecha 23/09/2026», y tomar la primera fecha del texto daba el mes del pedido: un
     * albarán creado el 01/10 salía con mes 9 y el portal no lo encontraba.
     *
     * Orden: la fecha rotulada como de creación, emisión o del albarán → la primera fecha
     * que no sea la del pedido → la del pedido, solo si no hay otra.
     */
    private function fecha(string $texto, array &$debug): ?string
    {
        // Fecha real dd/mm/aaaa con día 01-31 y mes 01-12 (excluye trozos del código
        // como "36/00/9359", cuyo "mes" 00 no es válido).
        $fechaRe = '((?:0?[1-9]|[12]\d|3[01])[/\-.](?:0?[1-9]|1[0-2])[/\-.](?:\d{4}|\d{2}))';

        $rotulada = $this->buscar($texto, '#(?:fecha\s*(?:de\s*)?(?:creaci[oó]n|emisi[oó]n|albar[aá]n)|f\.\s*creaci[oó]n)\D{0,20}'.$fechaRe.'\b#iu', $debug, 'fecha_rotulada');
        if ($rotulada !== null) {
            return $rotulada;
        }

        $sinPedido = preg_replace('#Pedido\s+de\s+Compras?[^\n]*?de\s+Fecha\s*'.$fechaRe.'#iu', ' ', $texto) ?? $texto;
        $otra = $this->buscar($sinPedido, '#\b'.$fechaRe.'\b#', $debug, 'fecha');

        return $otra ?? $this->buscar($texto, '#\b'.$fechaRe.'\b#', $debug, 'fecha_pedido');
    }

    /**
     * Nombre comercial de la sala si aparece en el texto del PDF (ej. "SÚPER SELECTOS
     * SALA DE EJEMPLO NORTE"). Devuelve null si no está (lo habitual: el nombre va en el logo).
     */
    private function nombreSala(string $texto, array &$debug): ?string
    {
        $ok = preg_match('/(S[UÚ]PER\s+SELECTOS[\p{L}\s\.\-]{1,40})/iu', $texto, $m);
        $nombre = $ok ? trim(preg_replace('/\s+/', ' ', $m[1])) : null;
        $debug['regex']['nombre_sala'] = ['match' => $nombre];

        return $nombre;
    }

    /** Aplica una regex, registra en debug y devuelve el grupo 1 o null. */
    private function buscar(string $texto, string $regex, array &$debug, string $clave): ?string
    {
        $ok = preg_match($regex, $texto, $m);
        $debug['regex'][$clave] = ['patron' => $regex, 'match' => $ok ? ($m[1] ?? $m[0]) : null];

        return $ok ? trim($m[1] ?? $m[0]) : null;
    }

    /**
     * Busca el monto: primero la etiqueta "TOTAL ALBARAN" (inequívoca), si no está,
     * anclado a una palabra clave genérica (Total/Monto/…), si no, toma el mayor
     * número con formato de dinero. Registra todos los candidatos.
     */
    private function monto(string $texto, array &$debug): ?float
    {
        $numeroRe = '\d{1,3}(?:[.,]\d{3})*(?:[.,]\d{2})|\d+[.,]\d{2}';

        // 0) PRIORITARIO: "TOTAL ALBARAN"/"TOTAL ALBARÁN" (con o sin dos puntos, con
        //    o sin sufijo de moneda UD/USD) es la ÚNICA etiqueta que identifica sin
        //    ambigüedad el monto del albarán. El cuadro de totales del PDF de Calleja
        //    trae varias líneas "Total"-like (Base/IVA/R.E./Total) que NO son el monto
        //    del albarán; si esta etiqueta aparece, se usa y NO se compite con ellas.
        $reTotalAlbaran = '/TOTAL\s*ALBAR[AÁ]N\D{0,15}('.$numeroRe.')/iu';
        $debug['regex']['monto_total_albaran'] = ['patron' => $reTotalAlbaran, 'matches' => []];
        if (preg_match_all($reTotalAlbaran, $texto, $msTa)) {
            $valoresTa = [];
            foreach ($msTa[1] as $raw) {
                $val = $this->normalizarMonto($raw);
                $debug['regex']['monto_total_albaran']['matches'][] = ['raw' => $raw, 'val' => $val];
                if ($val !== null) {
                    $valoresTa[] = $val;
                }
            }
            if ($valoresTa !== []) {
                return max($valoresTa);
            }
        }

        // 1) Anclado a palabra clave.
        $reKw = '/(?:'.self::KEYWORDS_MONTO.')\D{0,20}('.$numeroRe.')/i';
        $debug['regex']['monto_keyword'] = ['patron' => $reKw, 'matches' => []];
        $anclados = [];
        if (preg_match_all($reKw, $texto, $ms)) {
            foreach ($ms[1] as $raw) {
                $val = $this->normalizarMonto($raw);
                $debug['regex']['monto_keyword']['matches'][] = ['raw' => $raw, 'val' => $val];
                if ($val !== null) {
                    $anclados[] = $val;
                }
            }
        }

        // 2) Todos los números con formato de dinero (fallback).
        $reAll = '/('.$numeroRe.')/';
        $todos = [];
        if (preg_match_all($reAll, $texto, $ma)) {
            foreach ($ma[1] as $raw) {
                $val = $this->normalizarMonto($raw);
                if ($val !== null) {
                    $todos[] = $val;
                    $debug['candidatos_monto'][] = ['raw' => $raw, 'val' => $val];
                }
            }
        }

        // Preferir el ancla (el mayor de los anclados), si no, el mayor candidato.
        if ($anclados !== []) {
            return max($anclados);
        }

        return $todos !== [] ? max($todos) : null;
    }

    /** Normaliza un número de dinero a float, detectando separador decimal. */
    private function normalizarMonto(string $s): ?float
    {
        $s = preg_replace('/[^\d.,]/', '', $s);
        if ($s === '') {
            return null;
        }
        $lastComma = strrpos($s, ',');
        $lastDot = strrpos($s, '.');

        if ($lastComma !== false && $lastDot !== false) {
            if ($lastComma > $lastDot) {
                $s = str_replace('.', '', $s);
                $s = str_replace(',', '.', $s);
            } else {
                $s = str_replace(',', '', $s);
            }
        } elseif ($lastComma !== false) {
            $s = (strlen($s) - $lastComma - 1) === 2 ? str_replace(',', '.', $s) : str_replace(',', '', $s);
        } elseif ($lastDot !== false) {
            if ((strlen($s) - $lastDot - 1) !== 2) {
                $s = str_replace('.', '', $s);
            }
        }

        return is_numeric($s) ? (float) $s : null;
    }
}
