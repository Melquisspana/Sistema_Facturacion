<?php

namespace Tests\Feature\Ppq;

use App\Services\Ppq\AlbaranParser;
use Tests\TestCase;

class AlbaranParserTest extends TestCase
{
    private function parser(): AlbaranParser
    {
        return new AlbaranParser;
    }

    public function test_ac04_asocia_facturadas_en_orden_para_dos_productos(): void
    {
        $r = $this->parser()->desdeTexto(file_get_contents(base_path('tests/Fixtures/Ppq/ac04-dos-productos.txt')));
        $this->assertSame(['56789', '67890'], array_column($r['lineas'], 'codigo'));
        $this->assertSame(['2.00000000', '3.00000000'], array_column($r['lineas'], 'cantidad'));
        $this->assertSame(['2.10', '6.00'], array_column($r['lineas'], 'importe'));
        $this->assertSame(8.10, $r['monto']);
        $this->assertSame(9.15, $r['total']);
    }

    public function test_ac04_por_columnas_incluye_una_devolucion_total(): void
    {
        $r = $this->parser()->desdeTexto(file_get_contents(base_path('tests/Fixtures/Ppq/ac04-por-columnas.txt')));
        $this->assertSame(['56789', '67890'], array_column($r['lineas'], 'codigo'));
        $this->assertSame(['2.00000000', '3.00000000'], array_column($r['lineas'], 'cantidad'));
        $this->assertSame(['2.10', '6.00'], array_column($r['lineas'], 'importe'));
        $this->assertSame(8.10, $r['monto']);
        $this->assertSame(9.15, $r['total']);
    }

    public function test_ac04_rechaza_columnas_truncadas_cociente_inexacto_y_suma_distinta(): void
    {
        $texto = file_get_contents(base_path('tests/Fixtures/Ppq/ac04-por-columnas.txt'));
        foreach ([
            str_replace("67890\n", '', $texto),
            str_replace('2.0000', '7.0000', $texto),
            str_replace("3.000\n(-)", "4.000\n(-)", $texto),
            str_replace('8.10', '8.11', str_replace('9.15', '9.16', $texto)),
        ] as $invalido) {
            $this->assertSame([], $this->parser()->desdeTexto($invalido)['lineas']);
        }
    }

    public function test_cantidad_se_deriva_del_importe_y_costo_a_tres_decimales_sin_cantidades_impresas(): void
    {
        $texto = file_get_contents(base_path('tests/Fixtures/Ppq/ac04-ficticia.txt'));
        $texto = substr($texto, 0, strpos($texto, 'Recibido Por'));
        $r = $this->parser()->desdeTexto($texto);
        $this->assertSame('2.00000000', $r['lineas'][0]['cantidad']);
        $texto = str_replace('1.0500', '7.0000', $texto);
        $this->assertSame('0.30000000', $this->parser()->desdeTexto($texto)['lineas'][0]['cantidad']);
        $this->assertSame([], $this->parser()->desdeTexto(str_replace('7.0000', '3.0001', $texto))['lineas']);
    }

    public function test_ac04_rechaza_cuenta_inconsistente_y_pares_ausentes_extra_o_ilegibles(): void
    {
        $texto = file_get_contents(base_path('tests/Fixtures/Ppq/ac04-dos-productos.txt'));
        foreach ([
            file_get_contents(base_path('tests/Fixtures/Ppq/ac04-cuenta-inconsistente.txt')),
            str_replace('0.000 7.000', '', $texto),
            str_replace('0.000 7.000', "0.000 7.000\n0.000 9.000", $texto),
            str_replace('0.000 7.000', '0.000 ilegible', $texto),
            str_replace('0.000 7.000', "0.000 7.000\n0.000 ilegible", $texto),
            str_replace('0.000 7.000', '0.000 3.000', $texto),
        ] as $invalido) {
            $this->assertSame([], $this->parser()->desdeTexto($invalido)['lineas']);
        }
    }

    public function test_ac04_de_columnas_extrae_total_con_iva_y_referencia_sin_inventar_oc(): void
    {
        $r = $this->parser()->desdeTexto(file_get_contents(base_path('tests/Fixtures/Ppq/ac04-ficticia.txt')));
        $this->assertSame('AC04/0148/00/8427', $r['numero']);
        $this->assertSame('18/11/2026', $r['fecha']);
        $this->assertSame('0148', $r['sala']);
        $this->assertSame('DTE-03-M001P002-000000000004826', $r['numero_control_referenciado']);
        $this->assertSame(2.10, $r['monto']);
        $this->assertSame(2.37, $r['total']);
        $this->assertNull($r['oc']);
    }

    public function test_ac04_sin_total_legible_no_usa_el_precio_ni_la_base(): void
    {
        $texto = file_get_contents(base_path('tests/Fixtures/Ppq/ac04-ficticia.txt'));
        $r = $this->parser()->desdeTexto(str_replace('2.37', 'ilegible', $texto));
        $this->assertNull($r['monto']);
    }

    public function test_ac04_con_total_mal_formado_o_inconsistente_devuelve_null(): void
    {
        $texto = file_get_contents(base_path('tests/Fixtures/Ppq/ac04-ficticia.txt'));
        foreach (['1,234.567.89', '32.00'] as $total) {
            $this->assertNull($this->parser()->desdeTexto(str_replace('2.37', $total, $texto))['monto']);
        }
    }

    public function test_ac01_conserva_numero_fecha_oc_y_monto_sin_referencia_ac04(): void
    {
        $r = $this->parser()->desdeTexto("Albarán de Compras\nAC01/0148/00/9427\nFecha de creación: 17/11/2026\nOrden de compra: 26110148008765\nTOTAL ALBARAN 245.60 USD");
        $this->assertSame('AC01/0148/00/9427', $r['numero']);
        $this->assertSame('17/11/2026', $r['fecha']);
        $this->assertSame('26110148008765', $r['oc']);
        $this->assertSame(245.60, $r['monto']);
        $this->assertNull($r['numero_control_referenciado']);
    }

    public function test_extrae_monto_oc_y_numero_de_texto(): void
    {
        $texto = <<<'TXT'
        CALLEJA, S.A. DE C.V.
        ALBARAN  AC01/0939/00/9703
        Orden de compra: 260600232003816
        Producto X   10   2.50    25.00
        Producto Y    5   3.00    15.00
        TOTAL  $ 1,234.56
        TXT;

        $r = $this->parser()->desdeTexto($texto);

        $this->assertSame(1234.56, $r['monto']);                       // monto total normalizado
        $this->assertSame('260600232003816', $r['oc']);                // OC
        $this->assertStringContainsString('AC01/0939', (string) $r['numero']);
        $this->assertNotEmpty($r['debug']['candidatos_monto']);        // debug con candidatos
    }

    public function test_extrae_la_oc_de_la_referencia_del_pedido_de_compras(): void
    {
        // Forma real de los albaranes de Calleja (sep-2026): la OC va como «Ref.» del
        // pedido, en la línea siguiente, sin la palabra «orden».
        $texto = "DULCE DE EJEMPLO 1\nAlbarán de Compras\n".
            "Pedido de Compras 00/6492/26 de Fecha 23/09/2026 Ref. \n26090911006492\n".
            "AC01/0911/00/9488\nTOTAL ALBARAN 168.62";

        $this->assertSame('26090911006492', $this->parser()->desdeTexto($texto)['oc']);
    }

    public function test_la_oc_del_pedido_se_lee_con_11_a_15_digitos(): void
    {
        // El número del pedido va sin rellenar: una sala nueva empieza con 11 dígitos y
        // una con muchos pedidos ya va por 15.
        $texto = fn (string $oc) => "Albarán de Compras\nPedido de Compras 00/8/27 de Fecha 05/01/2027 Ref. \n{$oc}\n"
            ."AC01/0917/00/7\nTOTAL ALBARAN 168.62";

        foreach (['27010917008', '270109170081', '2701091700813', '27010917008136', '270109170081365'] as $oc) {
            $this->assertSame($oc, $this->parser()->desdeTexto($texto($oc))['oc']);
        }
        foreach (['2701091700', '2701091700813650'] as $oc) {
            $this->assertNull($this->parser()->desdeTexto($texto($oc))['oc'], $oc);
        }
    }

    public function test_monto_formato_europeo(): void
    {
        // 1.234,56 (punto miles, coma decimal)
        $r = $this->parser()->desdeTexto('Total a pagar: 1.234,56');
        $this->assertSame(1234.56, $r['monto']);
    }

    public function test_sin_monto_devuelve_null_y_preview(): void
    {
        $r = $this->parser()->desdeTexto('Documento sin importes legibles');
        $this->assertNull($r['monto']);
        $this->assertArrayHasKey('texto_preview', $r['debug']);
    }

    public function test_total_albaran_no_se_confunde_con_base_iva_re(): void
    {
        // Caso reportado: el cuadro de totales del albarán trae varias
        // líneas "Total"-like (Base/IVA/R.E./Total) ANTES de la etiqueta inequívoca
        // "TOTAL ALBARAN". El monto correcto es 138.87, no 123.99 (Base), 16.12 (IVA
        // o el "Total" del desglose) ni -1.24 (R.E.).
        $texto = <<<'TXT'
        CALLEJA, S.A. DE C.V.
        ALBARAN  AC01/932/00/9878
        Orden de compra: 260600232003816
        Base 123.99
        IVA 16.12
        R.E. -1.24
        Total 16.12 / -1.24
        TOTAL ALBARAN 138.87 USD
        TXT;

        $r = $this->parser()->desdeTexto($texto);

        $this->assertSame(138.87, $r['monto']);
        $this->assertNotNull($r['monto'], 'PPQ no debe mostrar "Albarán sin monto" cuando SÍ hay TOTAL ALBARAN.');
    }

    public function test_total_albaran_variantes_de_formato(): void
    {
        $casos = [
            'TOTAL ALBARAN 138.87 USD' => 138.87,
            'TOTAL ALBARÁN 138.87 USD' => 138.87,   // con acento
            "TOTAL ALBARAN:\n138.87" => 138.87,       // dos puntos + salto de línea
            'TOTAL ALBARAN     138.87 UD' => 138.87,  // espacios múltiples + "UD"
            'TOTAL ALBARAN     138.87 USD' => 138.87, // espacios múltiples + "USD"
        ];

        foreach ($casos as $texto => $esperado) {
            $r = $this->parser()->desdeTexto($texto);
            $this->assertSame($esperado, $r['monto'], "Falló con: {$texto}");
        }
    }
}
