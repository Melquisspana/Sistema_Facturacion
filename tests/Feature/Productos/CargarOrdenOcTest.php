<?php

namespace Tests\Feature\Productos;

use App\Models\Producto;
use App\Models\UnidadMedida;
use App\Support\Dte\OrdenProductosOc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * `productos:cargar-orden-oc`: carga la posición en la orden de compra desde un CSV privado.
 * Por defecto solo muestra; con --aplicar llena solo los productos sin número. Todos los
 * nombres y códigos son inventados (rango 200…).
 */
class CargarOrdenOcTest extends TestCase
{
    use RefreshDatabase;

    private const ENCABEZADO = 'posicion,codigo_barra,nombre';

    /** El archivo de la orden de compra: [posicion, codigo_barra, nombre]. */
    private const ARCHIVO = [
        ['1', '2000000002019', 'Turrón de prueba'],
        ['2', '2000000002095', 'Cocada de prueba'],
        ['3', '2000000002026', 'Pastel de prueba'],
        ['4', '2000000002170', 'Merengue de prueba'],
        ['5', '2000000002057', 'Alfajor de prueba'],
        ['6', '2000000002187', 'Dulce que no existe'],
        ['7', '', 'Melcocha de prueba'],
    ];

    private string $archivo;

    /** @var array<string, Producto> */
    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        UnidadMedida::create(['codigo' => '59', 'nombre' => 'Unidad', 'abreviatura' => 'u', 'activo' => true]);
        $this->archivo = tempnam(sys_get_temp_dir(), 'orden-oc');

        // Calza por código, sin número: se carga.
        $this->p['codigo'] = $this->producto('Turrón de prueba', '2000000002019');
        // Sin código de barras: calza por nombre.
        $this->p['nombre'] = $this->producto('COCADA DE PRUEBA', null);
        // Ya tiene el número del archivo.
        $this->p['igual'] = $this->producto('Pastel de prueba', '2000000002026', 3);
        // Tiene OTRO número puesto a mano: no se toca nunca.
        $this->p['mano'] = $this->producto('Merengue de prueba', '2000000002170', 50);
        // Archivado: también se carga.
        $this->p['archivado'] = $this->producto('Alfajor de prueba', '2000000002057');
        $this->p['archivado']->delete();
        // Producto base con el mismo nombre que un ítem (otro código): toma su lugar.
        $this->p['homonimo'] = $this->producto('turron de prueba', '2000000002200');
        // Fuera de la lista.
        $this->p['fuera'] = $this->producto('Producto fuera de la lista', '2000000002194');
    }

    protected function tearDown(): void
    {
        @unlink($this->archivo);

        parent::tearDown();
    }

    private function producto(string $nombre, ?string $barra, ?int $posicion = null): Producto
    {
        return Producto::factory()->create(['nombre' => $nombre, 'codigo_barra' => $barra, 'posicion_oc' => $posicion]);
    }

    /** @return array{0: int, 1: string} código de salida y salida */
    private function correr(array $filas = self::ARCHIVO, bool $aplicar = false, string $encabezado = self::ENCABEZADO): array
    {
        $lineas = array_map(fn (array $f) => implode(',', $f), $filas);

        return $this->correrTexto(implode("\n", array_merge([$encabezado], $lineas)), $aplicar);
    }

    /** @return array{0: int, 1: string} código de salida y salida */
    private function correrTexto(string $contenido, bool $aplicar = false): array
    {
        file_put_contents($this->archivo, $contenido);

        $codigo = Artisan::call('productos:cargar-orden-oc', ['archivo' => $this->archivo] + ($aplicar ? ['--aplicar' => true] : []));

        return [$codigo, Artisan::output()];
    }

    /** @return array<string, ?int> */
    private function posiciones(): array
    {
        return array_map(fn (Producto $p) => Producto::withTrashed()->findOrFail($p->id)->posicion_oc, $this->p);
    }

    private const SIN_CAMBIOS = [
        'codigo' => null, 'nombre' => null, 'igual' => 3, 'mano' => 50, 'archivado' => null, 'homonimo' => null, 'fuera' => null,
    ];

    public function test_sin_aplicar_muestra_lo_que_haria_y_no_escribe(): void
    {
        [$codigo, $salida] = $this->correr();

        $this->assertSame(0, $codigo);
        $this->assertSame(self::SIN_CAMBIOS, $this->posiciones());
        $this->assertStringContainsString('Producto '.$this->p['codigo']->id.': se cargaría la posición 1.', $salida);
        $this->assertStringContainsString('Producto '.$this->p['nombre']->id.': se cargaría la posición 2.', $salida);
        $this->assertStringContainsString('Producto '.$this->p['igual']->id.': ya tiene la posición 3.', $salida);
        $this->assertStringContainsString('Producto '.$this->p['mano']->id.': tiene la posición 50 puesta a mano; el archivo dice 4. No se toca.', $salida);
        $this->assertStringContainsString('Producto '.$this->p['archivado']->id.' (archivado): se cargaría la posición 5.', $salida);
        $this->assertStringContainsString('Fila 7: no calza con ningún producto.', $salida);
        $this->assertStringContainsString('Fila 8: no calza con ningún producto.', $salida);
        $this->assertStringContainsString('No se escribió nada.', $salida);
        $this->assertStringNotContainsString('Producto '.$this->p['fuera']->id.':', $salida);
        // Solo difiere el puesto a mano (50 en la base, 4 en el archivo).
        $this->assertStringEndsWith('Diferencias de orden entre el archivo y la base: 1', trim($salida));
    }

    public function test_con_aplicar_llena_solo_los_vacios_y_no_pisa_lo_puesto_a_mano(): void
    {
        [$codigo, $salida] = $this->correr(aplicar: true);

        $this->assertSame([
            'codigo' => 1, 'nombre' => 2, 'igual' => 3, 'mano' => 50, 'archivado' => 5, 'homonimo' => 1, 'fuera' => null,
        ], $this->posiciones());
        $this->assertStringContainsString('Producto '.$this->p['codigo']->id.': cargada la posición 1.', $salida);

        // Queda en la bitácora del producto.
        $actividad = Activity::where('subject_type', Producto::class)->where('subject_id', $this->p['archivado']->id)
            ->where('description', 'actualizó el producto')->sole();
        $this->assertSame(5, $actividad->properties['attributes']['posicion_oc']);

        // Lo puesto a mano difiere del archivo: termina con error para que se revise.
        $this->assertSame(1, $codigo);
        $this->assertStringEndsWith('Diferencias de orden entre el archivo y la base: 1', trim($salida));
    }

    public function test_una_segunda_corrida_no_cambia_nada(): void
    {
        $this->correr(aplicar: true);
        $despues = $this->posiciones();
        $actividades = Activity::count();

        [, $salida] = $this->correr(aplicar: true);

        $this->assertSame($despues, $this->posiciones());
        $this->assertSame($actividades, Activity::count());
        $this->assertStringNotContainsString('cargada la posición', $salida);
        $this->assertStringContainsString('Producto '.$this->p['codigo']->id.': ya tiene la posición 1.', $salida);
    }

    public function test_no_vuelve_a_llenar_un_numero_que_se_quito_a_mano(): void
    {
        $this->correr(aplicar: true);
        // En la ficha le quitan el número para sacarlo de la orden de compra.
        $id = $this->p['codigo']->id;
        Producto::findOrFail($id)->update(['posicion_oc' => null]);
        $aviso = 'Producto '.$id.': se le quitó la posición a mano; el archivo dice 1. No se toca.';

        [, $salida] = $this->correr();
        $this->assertStringContainsString($aviso, $salida);
        $this->assertStringNotContainsString('Producto '.$id.': se cargaría', $salida);

        [$codigo, $salida] = $this->correr(aplicar: true);
        $this->assertNull(Producto::findOrFail($id)->posicion_oc);
        $this->assertStringContainsString($aviso, $salida);
        // El archivo y la base no coinciden en ese ni en el puesto a mano: se revisa.
        $this->assertSame(1, $codigo);
        $this->assertStringEndsWith('Diferencias de orden entre el archivo y la base: 2', trim($salida));
    }

    public function test_los_numeros_de_fila_son_los_de_la_hoja(): void
    {
        // Un título arriba del encabezado y una fila vacía en medio, como los deja Excel.
        $hoja = fn (string $ultima) => implode("\n", ['Orden de compra,,', self::ENCABEZADO, '1,2000000002019,Turrón de prueba', ',,', $ultima]);

        [$codigo, $salida] = $this->correrTexto($hoja('0,2000000002095,Cocada de prueba'), aplicar: true);
        $this->assertSame(1, $codigo);
        $this->assertStringContainsString('Fila 5: la posición tiene que ser un número entero de 1 a 999.', $salida);
        $this->assertSame(self::SIN_CAMBIOS, $this->posiciones());

        [, $salida] = $this->correrTexto($hoja('6,2000000002187,Dulce que no existe'));
        $this->assertStringContainsString('Fila 5: no calza con ningún producto.', $salida);
        $this->assertStringNotContainsString('Fila 4:', $salida);
    }

    public function test_sin_diferencias_con_aplicar_termina_bien(): void
    {
        $this->p['mano']->update(['posicion_oc' => 4]);

        [$codigo, $salida] = $this->correr(aplicar: true);

        $this->assertSame(0, $codigo);
        $this->assertStringEndsWith('Diferencias de orden entre el archivo y la base: 0', trim($salida));
    }

    public function test_un_archivo_mal_formado_no_escribe_nada(): void
    {
        $casos = [
            'encabezado' => [self::ARCHIVO, 'orden,codigo,descripcion'],
            'posición 0' => [[['0', '2000000002019', 'Turrón de prueba']], self::ENCABEZADO],
            'posición 1000' => [[['1000', '2000000002019', 'Turrón de prueba']], self::ENCABEZADO],
            'posición con texto' => [[['uno', '2000000002019', 'Turrón de prueba']], self::ENCABEZADO],
            'posición con decimales' => [[['1.5', '2000000002019', 'Turrón de prueba']], self::ENCABEZADO],
            'sin nombre' => [[['1', '2000000002019', '']], self::ENCABEZADO],
            'código repetido' => [[['1', '2000000002019', 'Turrón de prueba'], ['2', '2000000002019', 'Cocada de prueba']], self::ENCABEZADO],
            'sin filas' => [[], self::ENCABEZADO],
        ];

        foreach ($casos as $caso => [$filas, $encabezado]) {
            // Una fila buena junto a la mala: tampoco se escribe.
            $filas = $caso === 'encabezado' || $caso === 'sin filas' ? $filas : array_merge([['3', '2000000002095', 'Cocada de prueba']], $filas);
            [$codigo, $salida] = $this->correr($filas, aplicar: true, encabezado: $encabezado);

            $this->assertSame(1, $codigo, $caso);
            $this->assertSame(self::SIN_CAMBIOS, $this->posiciones(), $caso);
            $this->assertStringContainsString('No se escribió nada', $salida, $caso);
        }
    }

    public function test_la_salida_no_trae_nombres_ni_codigos(): void
    {
        foreach ([false, true] as $aplicar) {
            [, $salida] = $this->correr(aplicar: $aplicar);

            foreach (self::ARCHIVO as [, $barra, $nombre]) {
                if ($barra !== '') {
                    $this->assertStringNotContainsString($barra, $salida);
                }
                $this->assertStringNotContainsStringIgnoringCase(explode(' ', $nombre)[0], $salida);
            }
            $this->assertStringNotContainsString('2000000002194', $salida);
            $this->assertStringNotContainsString('2000000002200', $salida);
        }

        // Tampoco cuando el archivo tiene errores.
        [, $salida] = $this->correr([['1', '2000000002019', 'Turrón de prueba'], ['0', '2000000002019', 'Turrón de prueba']]);
        $this->assertStringNotContainsString('2000000002019', $salida);
        $this->assertStringNotContainsStringIgnoringCase('Turrón', $salida);
    }

    public function test_el_orden_del_archivo_y_el_de_la_base_cargada_coinciden(): void
    {
        $this->p['mano']->update(['posicion_oc' => 4]);
        // Un producto sin código y fuera de la lista, para el desempate por nombre.
        $this->producto('Barquillo sin código', null);

        [$codigo, $salida] = $this->correr(aplicar: true);
        $this->assertSame(0, $codigo, $salida);

        $mapasArchivo = OrdenProductosOc::mapasDe(array_map(
            fn (array $f) => ['posicion' => $f[0], 'codigo_barra' => $f[1], 'nombre' => $f[2]],
            self::ARCHIVO,
        ));
        $productos = Producto::withTrashed()->get();
        // Además de los productos, líneas de documentos con su código y otro nombre, o solo el nombre.
        $pares = $productos->map(fn (Producto $p) => [$p->codigo_barra, $p->nombre])
            ->push(['2000000002019', 'Turrón con otro nombre'], [null, 'Cocada de prueba'], ['2000000002057', null]);

        foreach ($pares as [$barra, $nombre]) {
            $this->assertSame(
                OrdenProductosOc::rankEn($mapasArchivo, $barra, $nombre),
                OrdenProductosOc::rank($barra, $nombre),
                "No coincide para «{$nombre}».",
            );
        }

        $orden = fn (callable $rank) => $productos
            ->sortBy(fn (Producto $p) => [$rank($p->codigo_barra, $p->nombre), mb_strtoupper($p->nombre)])
            ->pluck('id')->all();
        $this->assertSame(
            $orden(fn ($b, $n) => OrdenProductosOc::rankEn($mapasArchivo, $b, $n)),
            $orden(fn ($b, $n) => OrdenProductosOc::rank($b, $n)),
        );
    }
}
