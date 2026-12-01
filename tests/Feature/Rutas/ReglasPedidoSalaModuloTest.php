<?php

namespace Tests\Feature\Rutas;

use App\Enums\EstadoDte;
use App\Enums\EstadoPedidoSala;
use App\Enums\EstadoSalidaRuta;
use App\Models\Dte;
use App\Models\PedidoSala;
use App\Models\PedidoSalaEnvio;
use App\Models\PedidoSalaEnvioLinea;
use App\Models\PedidoSalaLinea;
use App\Models\SalidaRuta;
use App\Services\Rutas\PedidosFabrica;
use App\Services\Rutas\PedidosOficina;
use App\Services\Rutas\ReglasPedidoSala;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Rutas\ReglasPedidoSala\EscenarioPedidoSala;
use Tests\TestCase;

/**
 * El módulo de las reglas del pedido de sala ({@see ReglasPedidoSala}, parte 2 del 30/11/2026),
 * por su interfaz. Lo que se responde con lo que el pedido trae cargado se prueba con modelos
 * en memoria, sin base; lo que consulta la base, con el escenario de la parte 1. Las pantallas
 * y los servicios que lo usan tienen sus pruebas (tests/Feature/Rutas/ReglasPedidoSala y las
 * de cada módulo). Datos inventados.
 */
class ReglasPedidoSalaModuloTest extends TestCase
{
    use EscenarioPedidoSala;
    use RefreshDatabase;

    private const DESPACHO = 'El pedido de «Súper Ficticio Centro» ya está en despacho. Si cambió algo, avisá a la oficina.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
    }

    // ══════════════════════════════ en memoria

    /**
     * Un pedido sin guardar, con sus envíos y líneas como si vinieran cargados.
     *
     * @param  list<PedidoSalaEnvio>  $envios
     * @param  list<PedidoSalaLinea>  $lineas
     * @param  array<string, mixed>  $extra
     */
    private function enMemoria(EstadoPedidoSala $estado, array $envios = [], array $lineas = [], array $extra = []): PedidoSala
    {
        $pedido = (new PedidoSala)->forceFill(['estado' => $estado] + $extra);
        $pedido->setRelation('envios', new EloquentCollection($envios));
        $pedido->setRelation('lineas', new EloquentCollection($lineas));

        return $pedido;
    }

    /** Un envío sin guardar; con `$ccf`, en un CCF de ese estado. */
    private function envio(bool $vigente = true, ?EstadoDte $ccf = null, int $id = 1): PedidoSalaEnvio
    {
        $dte = $ccf === null ? null : (new Dte)->forceFill(['id' => $id, 'estado' => $ccf->value]);
        $envio = (new PedidoSalaEnvio)->forceFill(['id' => $id, 'anulado_en' => $vigente ? null : now(), 'dte_id' => $dte?->id]);

        return $envio->setRelation('dte', $dte);
    }

    /** Una línea sin guardar: lo pedido y lo que ya salió en envíos vigentes. */
    private function lineaEnMemoria(string $pedido, string $salio = '0'): PedidoSalaLinea
    {
        $linea = new PedidoSalaLinea(['cantidad' => $pedido]);

        return $linea->setRelation('envioLineasVigentes', new EloquentCollection($salio === '0' ? [] : [new PedidoSalaEnvioLinea(['cantidad' => $salio])]));
    }

    public function test_el_estado_segun_los_envios(): void
    {
        $falta = [$this->lineaEnMemoria('10', '4')];
        $completo = [$this->lineaEnMemoria('10', '10')];

        $this->assertSame(EstadoPedidoSala::Registrado, ReglasPedidoSala::estadoSegunEnvios($this->enMemoria(EstadoPedidoSala::Listo)));
        $this->assertSame(EstadoPedidoSala::NoSeTrae, ReglasPedidoSala::estadoSegunEnvios($this->enMemoria(EstadoPedidoSala::Registrado), cerrar: true));
        // Un envío deshecho no cuenta.
        $this->assertSame(EstadoPedidoSala::Registrado, ReglasPedidoSala::estadoSegunEnvios($this->enMemoria(EstadoPedidoSala::Parcial, [$this->envio(vigente: false)], $falta)));
        $this->assertSame(EstadoPedidoSala::Parcial, ReglasPedidoSala::estadoSegunEnvios($this->enMemoria(EstadoPedidoSala::Registrado, [$this->envio()], $falta)));
        $this->assertSame(EstadoPedidoSala::Enviado, ReglasPedidoSala::estadoSegunEnvios($this->enMemoria(EstadoPedidoSala::Registrado, [$this->envio()], $completo)));
        // Cerrar con algo que falta: mandado, con su faltante.
        $this->assertSame(EstadoPedidoSala::Enviado, ReglasPedidoSala::estadoSegunEnvios($this->enMemoria(EstadoPedidoSala::Parcial, [$this->envio()], $falta), cerrar: true));
    }

    public function test_el_estado_sin_terminados_y_el_de_la_version(): void
    {
        $falta = [$this->lineaEnMemoria('10', '4')];
        $completo = [$this->lineaEnMemoria('10', '10')];
        $casos = [
            'sin envíos' => [$this->enMemoria(EstadoPedidoSala::Listo), EstadoPedidoSala::Registrado, EstadoPedidoSala::Registrado],
            'en parte' => [$this->enMemoria(EstadoPedidoSala::Listo, [$this->envio()], $falta), EstadoPedidoSala::Parcial, EstadoPedidoSala::Parcial],
            // La versión no mira lo que falta: el que tenía antes de «Terminados».
            'sin nada que falte' => [$this->enMemoria(EstadoPedidoSala::Listo, [$this->envio()], $completo), EstadoPedidoSala::Enviado, EstadoPedidoSala::Parcial],
        ];
        foreach ($casos as $caso => [$pedido, $sinListo, $version]) {
            $this->assertSame($sinListo, ReglasPedidoSala::estadoSinListo($pedido), $caso);
            $this->assertSame($version, ReglasPedidoSala::estadoParaLaVersion($pedido), $caso);
        }

        // Lo que no está en «Terminados» queda como está.
        foreach (EstadoPedidoSala::cases() as $estado) {
            if ($estado !== EstadoPedidoSala::Listo) {
                $pedido = $this->enMemoria($estado, [$this->envio()], $completo);
                $this->assertSame([$estado, $estado], [ReglasPedidoSala::estadoSinListo($pedido), ReglasPedidoSala::estadoParaLaVersion($pedido)], $estado->value);
            }
        }
    }

    public function test_por_mandar_y_en_parte(): void
    {
        foreach (EstadoPedidoSala::cases() as $estado) {
            $esperado = in_array($estado, [EstadoPedidoSala::Registrado, EstadoPedidoSala::Parcial, EstadoPedidoSala::Listo], true);
            $this->assertSame($esperado, ReglasPedidoSala::porMandar($this->enMemoria($estado)), $estado->value);
        }

        $this->assertTrue(ReglasPedidoSala::enParte($this->enMemoria(EstadoPedidoSala::Parcial)));
        // El resto en «Terminados», solo si salió algo.
        $this->assertTrue(ReglasPedidoSala::enParte($this->enMemoria(EstadoPedidoSala::Listo, [$this->envio()])));
        $this->assertFalse(ReglasPedidoSala::enParte($this->enMemoria(EstadoPedidoSala::Listo)));
        $this->assertFalse(ReglasPedidoSala::enParte($this->enMemoria(EstadoPedidoSala::Listo, [$this->envio(vigente: false)])));
        $this->assertFalse(ReglasPedidoSala::enParte($this->enMemoria(EstadoPedidoSala::Enviado, [$this->envio()])));
    }

    public function test_la_fabrica_empezo(): void
    {
        $this->assertFalse(ReglasPedidoSala::fabricaEmpezo($this->enMemoria(EstadoPedidoSala::Registrado)));
        $this->assertTrue(ReglasPedidoSala::fabricaEmpezo($this->enMemoria(EstadoPedidoSala::Registrado, extra: ['armando_desde' => now()])));
        // Un envío, aunque se haya deshecho.
        $this->assertTrue(ReglasPedidoSala::fabricaEmpezo($this->enMemoria(EstadoPedidoSala::Registrado, [$this->envio(vigente: false)])));
        foreach ([EstadoPedidoSala::Parcial, EstadoPedidoSala::Listo, EstadoPedidoSala::Enviado, EstadoPedidoSala::NoSeTrae, EstadoPedidoSala::Volvio] as $estado) {
            $this->assertTrue(ReglasPedidoSala::fabricaEmpezo($this->enMemoria($estado)), $estado->value);
        }
        // Anulado no es un estado de la fábrica: solo cuenta si se armó o tuvo envíos.
        $this->assertFalse(ReglasPedidoSala::fabricaEmpezo($this->enMemoria(EstadoPedidoSala::Anulado)));
        $this->assertTrue(ReglasPedidoSala::fabricaEmpezo($this->enMemoria(EstadoPedidoSala::Anulado, [$this->envio(vigente: false)])));
        // `withExists('envios')` manda sobre la relación.
        $this->assertTrue(ReglasPedidoSala::fabricaEmpezo($this->enMemoria(EstadoPedidoSala::Registrado, extra: ['envios_exists' => true])));

        // El paso del pedido no mira los envíos.
        $this->assertFalse(ReglasPedidoSala::fabricaEmpezoSinMirarEnvios($this->enMemoria(EstadoPedidoSala::Registrado, [$this->envio(vigente: false)])));
        $this->assertTrue(ReglasPedidoSala::fabricaEmpezoSinMirarEnvios($this->enMemoria(EstadoPedidoSala::Registrado, extra: ['armando_desde' => now()])));

        // Con candado lee la base: el envío deshecho de un pedido guardado cuenta.
        $pedido = $this->pedido();
        $this->assertFalse(ReglasPedidoSala::fabricaEmpezo($pedido, conCandado: true));
        $this->envioAMano($pedido, '1')->update(['anulado_en' => now()]);
        $this->assertTrue(ReglasPedidoSala::fabricaEmpezo(PedidoSala::findOrFail($pedido->id), conCandado: true));
    }

    public function test_la_facturacion_del_pedido(): void
    {
        $facturacion = ReglasPedidoSala::facturacion($this->enMemoria(EstadoPedidoSala::Enviado, [
            $this->envio(id: 1),
            $this->envio(ccf: EstadoDte::Borrador, id: 2),
            $this->envio(ccf: EstadoDte::Aceptado, id: 3),
            // Invalidado: vuelve a quedar por facturar.
            $this->envio(ccf: EstadoDte::Invalidado, id: 4),
            // Deshecho: no cuenta.
            $this->envio(vigente: false, ccf: EstadoDte::Aceptado, id: 5),
        ]));

        $this->assertSame([1, 4], $facturacion['por_facturar']->pluck('id')->all());
        $this->assertSame(2, $facturacion['borrador']?->id);
        $this->assertSame([3], $facturacion['facturados']->pluck('id')->all());
    }

    /** P6: a la oficina la frena cualquier CCF del pedido; a la fábrica, solo el del envío. */
    public function test_por_que_no_corrige_ni_anula_la_oficina_y_no_deshace_la_fabrica(): void
    {
        $casos = [
            'sin nada' => [$this->enMemoria(EstadoPedidoSala::Registrado), null, null],
            'con un envío' => [$this->enMemoria(EstadoPedidoSala::Parcial, [$this->envio()]), null, PedidosOficina::CON_ENVIO],
            'en borrador' => [$this->enMemoria(EstadoPedidoSala::Parcial, [$this->envio(ccf: EstadoDte::Borrador)]), PedidosOficina::EN_BORRADOR, PedidosOficina::EN_BORRADOR],
            'facturado' => [$this->enMemoria(EstadoPedidoSala::Parcial, [$this->envio(ccf: EstadoDte::Borrador, id: 1), $this->envio(ccf: EstadoDte::Aceptado, id: 2)]),
                PedidosOficina::FACTURADO, PedidosOficina::FACTURADO],
            'invalidado' => [$this->enMemoria(EstadoPedidoSala::Enviado, [$this->envio(ccf: EstadoDte::Invalidado)]), null, PedidosOficina::CON_ENVIO],
        ];
        foreach ($casos as $caso => [$pedido, $corregir, $anular]) {
            $this->assertSame($corregir, ReglasPedidoSala::porQueNoCorrigeLaOficina($pedido), $caso);
            $this->assertSame($anular, ReglasPedidoSala::porQueNoAnulaLaOficina($pedido), $caso);
        }

        $this->assertSame(PedidosFabrica::FACTURADO, ReglasPedidoSala::porQueNoDeshaceLaFabrica($this->envio(ccf: EstadoDte::Aceptado)));
        $this->assertSame(PedidosFabrica::FACTURADO, ReglasPedidoSala::porQueNoDeshaceLaFabrica($this->envio(ccf: EstadoDte::Borrador)));
        $this->assertNull(ReglasPedidoSala::porQueNoDeshaceLaFabrica($this->envio(ccf: EstadoDte::Invalidado)));
        $this->assertNull(ReglasPedidoSala::porQueNoDeshaceLaFabrica($this->envio()));
    }

    /** «Tus pedidos de hoy»: por qué ya no lo corrige quien lo sacó. */
    public function test_por_que_no_corrige_el_vendedor_en_la_lista(): void
    {
        $motivo = fn (EstadoPedidoSala $estado, array $extra = []) => ReglasPedidoSala::porQueNoCorrigeElVendedor($this->enMemoria($estado, extra: $extra));

        $this->assertNull($motivo(EstadoPedidoSala::Registrado));
        $this->assertNull($motivo(EstadoPedidoSala::Anulado));
        $this->assertSame('Volvió a la fábrica: si la sala lo quiere, sacá otro pedido.', $motivo(EstadoPedidoSala::Volvio));
        $this->assertSame('Terminado en la fábrica, espera que lo traigan: si cambió algo, avisá a la oficina.', $motivo(EstadoPedidoSala::Listo));
        $this->assertSame('Ya está en despacho: si cambió algo, avisá a la oficina.', $motivo(EstadoPedidoSala::Parcial));
        $this->assertSame('Ya está en despacho: si cambió algo, avisá a la oficina.', $motivo(EstadoPedidoSala::Registrado, ['armando_desde' => now()]));
    }

    // ══════════════════════════════ con la base

    public function test_solo_por_mandar_y_solo_en_parte_dicen_lo_mismo_que_con_el_pedido_cargado(): void
    {
        foreach (EstadoPedidoSala::cases() as $i => $estado) {
            $this->llevarA($this->pedido(sala: $this->nuevaSala('Sala Consulta '.$i)), $estado);
        }
        $resto = $this->listoResto($this->pedido(sala: $this->nuevaSala('Sala Resto')));
        $cargados = PedidoSala::query()->with('envios')->get();

        $porMandar = ReglasPedidoSala::soloPorMandar(PedidoSala::query())->pluck('id')->all();
        $this->assertCount(4, $porMandar);
        $this->assertEqualsCanonicalizing($cargados->filter(fn (PedidoSala $p) => ReglasPedidoSala::porMandar($p))->modelKeys(), $porMandar);
        $this->assertEqualsCanonicalizing($porMandar, PedidoSala::query()->porMandar()->pluck('id')->all());

        $enParte = ReglasPedidoSala::soloEnParte(PedidoSala::query())->pluck('id')->all();
        $this->assertContains($resto->id, $enParte);
        $this->assertCount(2, $enParte);
        $this->assertEqualsCanonicalizing($cargados->filter(fn (PedidoSala $p) => ReglasPedidoSala::enParte($p))->modelKeys(), $enParte);
    }

    /** P7: lo que volvió a la fábrica no frena al vendedor y sí a la oficina; «No se trae», a los dos. */
    public function test_ya_hay_pedido_para_el_vendedor_y_para_la_oficina(): void
    {
        $pedido = $this->pedido();
        $otro = $this->pedido(sala: $this->otraSala);
        $this->assertSame($pedido->id, ReglasPedidoSala::yaHayPedidoParaVendedor($this->sala, $this->companero)?->id);
        $this->assertSame($pedido->id, ReglasPedidoSala::yaHayPedidoParaOficina($otro, $this->sala)?->id);
        $this->assertNull(ReglasPedidoSala::yaHayPedidoParaOficina($pedido, $this->sala), 'el propio no cuenta');

        $this->llevarA($pedido, EstadoPedidoSala::Volvio);
        $this->assertNull(ReglasPedidoSala::yaHayPedidoParaVendedor($this->sala, $this->companero));
        $this->assertFalse(ReglasPedidoSala::salasConPedidoDeHoy([$this->sala->id])->has($this->sala->id));
        $this->assertSame($pedido->id, ReglasPedidoSala::yaHayPedidoParaOficina($otro, $this->sala)?->id);

        $noSeTrae = $this->llevarA($this->pedido(sala: $this->nuevaSala('Sala No Se Trae')), EstadoPedidoSala::NoSeTrae);
        $this->assertSame($noSeTrae->id, ReglasPedidoSala::yaHayPedidoParaVendedor($noSeTrae->sala, $this->companero)?->id);
        $this->assertTrue(ReglasPedidoSala::salasConPedidoDeHoy([$noSeTrae->cliente_sucursal_id])->has($noSeTrae->cliente_sucursal_id));

        // Anulado, para nadie.
        $anulado = $this->llevarA($this->pedido(sala: $this->nuevaSala('Sala Anulada')), EstadoPedidoSala::Anulado);
        $this->assertNull(ReglasPedidoSala::yaHayPedidoParaVendedor($anulado->sala, $this->companero));
        $this->assertNull(ReglasPedidoSala::yaHayPedidoParaOficina($otro, $anulado->sala));
    }

    /**
     * Otro día: al vendedor lo frena el pedido del viaje que todavía suma; a otro vendedor no, y
     * la insignia del buscador solo mira el día.
     */
    public function test_ya_hay_pedido_de_otro_dia_en_el_viaje_que_sigue_sumando(): void
    {
        $this->actingAs($this->vendedor)->post(route('rutas.sacar-pedido.store', $this->sala), [
            'cantidades' => [$this->galleta->id => '10'],
        ])->assertSessionHasNoErrors();
        $ayer = PedidoSala::query()->sole();
        $this->travelTo('2026-12-01 09:00:00');

        $this->assertSame($ayer->id, ReglasPedidoSala::yaHayPedidoParaVendedor($this->sala, $this->vendedor)?->id);
        $this->assertNull(ReglasPedidoSala::yaHayPedidoParaVendedor($this->sala, $this->companero));
        $this->assertFalse(ReglasPedidoSala::salasConPedidoDeHoy([$this->sala->id])->has($this->sala->id));
    }

    public function test_la_tienda_nueva_repetida_y_otro_pedido_en_el_mismo_viaje(): void
    {
        $viaje = SalidaRuta::create(['ruta_id' => $this->ruta->id, 'fecha_inicio' => self::HOY, 'estado' => EstadoSalidaRuta::Finalizada]);
        $tienda = $this->pedido(extra: ['cliente_sucursal_id' => null, 'ruta_id' => null, 'sala_nueva_nombre' => 'Tienda Ñandú', 'salida_ruta_id' => $viaje->id]);

        // El mismo nombre sin tildes, mayúsculas ni espacios de más; solo quien la sacó.
        $this->assertTrue(ReglasPedidoSala::yaHayTiendaNuevaDelVendedor($this->persona, '  tienda   ñandu '));
        $this->assertFalse(ReglasPedidoSala::yaHayTiendaNuevaDelVendedor($this->otraPersona, 'Tienda Ñandú'));
        $this->assertFalse(ReglasPedidoSala::yaHayTiendaNuevaDelVendedor($this->persona, 'Otra Tienda'));

        // Enlazarla a una sala que ya tiene pedido en ese viaje: dos de la sala en el mismo viaje.
        $this->assertFalse(ReglasPedidoSala::yaHayPedidoEnElViaje($tienda, $this->otraSala));
        $this->pedido(sala: $this->otraSala, extra: ['salida_ruta_id' => $viaje->id]);
        $this->assertTrue(ReglasPedidoSala::yaHayPedidoEnElViaje($tienda, $this->otraSala));
        $this->assertFalse(ReglasPedidoSala::yaHayPedidoEnElViaje($this->pedido(extra: ['cliente_sucursal_id' => null, 'sala_nueva_nombre' => 'Sin Viaje']), $this->otraSala));
    }

    public function test_el_vendedor_corrige_lo_suyo_y_los_avisos_al_abrir(): void
    {
        $pedido = $this->pedido();
        $this->assertTrue(ReglasPedidoSala::loSaco($this->vendedor, $pedido));
        $this->assertTrue(ReglasPedidoSala::vendedorPuedeCorregir($this->vendedor, $pedido));
        $this->assertNull(ReglasPedidoSala::porQueNoAbreElVendedor($this->vendedor, $pedido));
        $this->assertFalse(ReglasPedidoSala::loSaco($this->companero, $pedido));
        $this->assertFalse(ReglasPedidoSala::vendedorPuedeCorregir($this->companero, $pedido));

        // Ya sacó el de otra sala: desde ahí lo corrige la oficina.
        $this->pedido(sala: $this->otraSala);
        $this->assertTrue(ReglasPedidoSala::sacoElSiguiente($pedido));
        $this->assertFalse(ReglasPedidoSala::vendedorPuedeCorregir($this->vendedor, $pedido));
        $this->assertSame('Ya sacaste el pedido de otra sala: este lo corrige la oficina.', ReglasPedidoSala::porQueNoAbreElVendedor($this->vendedor, $pedido));
        $this->assertSame('Ya sacaste otro pedido: este lo corrige la oficina.', ReglasPedidoSala::porQueNoCorrigeElVendedor($pedido));
        $this->assertSame('El pedido de «Súper Ficticio Centro» ya está sacado.', ReglasPedidoSala::porQueNoAbreLaSala($pedido, $this->sala));

        // La fábrica empezó: «en despacho» al abrir el pedido y la sala; a otro, nada (decide la policy).
        $this->llevarA($pedido, EstadoPedidoSala::Parcial);
        $this->assertSame(self::DESPACHO, ReglasPedidoSala::porQueNoAbreElVendedor($this->vendedor, $pedido));
        $this->assertSame(self::DESPACHO, ReglasPedidoSala::porQueNoAbreLaSala($pedido, $this->sala));
        $this->assertNull(ReglasPedidoSala::porQueNoAbreElVendedor($this->companero, $pedido));
    }

    /** Facturación, el jefe de vendedores y el administrador; P8: también el pedido web. */
    public function test_la_oficina_corrige_segun_el_rol_y_el_estado(): void
    {
        $pedido = $this->pedido();
        foreach (self::ROLES as $rol) {
            $usuario = $rol === 'facturacion' ? $this->oficina : $this->usuario($rol);
            $this->assertSame(in_array($rol, ['facturacion', 'jefe_vendedores', 'administrador'], true), ReglasPedidoSala::oficinaPuedeCorregir($usuario, $pedido), $rol);
        }

        $volvio = $this->llevarA($this->pedido(sala: $this->otraSala), EstadoPedidoSala::Volvio);
        $anulado = $this->llevarA($this->pedido(sala: $this->nuevaSala('Sala Anulada')), EstadoPedidoSala::Anulado);
        $this->assertFalse(ReglasPedidoSala::oficinaPuedeCorregir($this->oficina, $volvio));
        $this->assertFalse(ReglasPedidoSala::oficinaPuedeCorregir($this->oficina, $anulado));
        $this->assertTrue(ReglasPedidoSala::oficinaPuedeCorregir($this->oficina, $this->pedidoWeb()));
    }
}
