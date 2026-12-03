<?php

namespace Tests\Feature\Rutas\ReglasPedidoSala;

use App\Enums\EstadoDte;
use App\Enums\EstadoPedidoSala;
use App\Enums\EstadoSalidaRuta;
use App\Models\PedidoSala;
use App\Models\PedidoSalaEnvio;
use App\Models\Producto;
use App\Models\SalidaRuta;
use App\Services\Rutas\PedidosFabrica;
use App\Services\Rutas\PedidosOficina;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\ConsultasConCandado;
use Tests\TestCase;

/**
 * Parte 1 del 30/11/2026: pruebas que fijan las reglas del pedido de sala, antes de juntarlas
 * en un solo módulo (partes 2 y 3). Lo marcado «parte 3 (P#)» es lo que Melqui dio vuelta el
 * 30/11/2026 y ya pide lo nuevo.
 *
 * Acá, la PC de pedidos (fábrica): marcar y borrar lo marcado, «Imprimir sin mandar» y quitar
 * de «Terminados», «Imprimir y mandar» y «Mandar» desde «Terminados», «No mandar…» y reabrir,
 * deshacer y corregir un envío, cada una en cada estado. Ya tenían su prueba y no se repiten:
 * mandar todo, en parte y «lo que falta va en otro envío», nunca de más, la versión vieja, el
 * doble toque, el envío de otro día o facturado, la caja vacía y la auditoría
 * (PedidosFabricaTest, ListoParaSalirTest, ParaMandarTest, CorregirEnvioTest). Datos inventados.
 */
class ReglasFabricaTest extends TestCase
{
    use ConsultasConCandado;
    use EscenarioPedidoSala;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->actingAs($this->fabrica);
    }

    /** @param  array<int, string>  $cantidades  [producto_id => cantidad] */
    private function porLinea(PedidoSala $pedido, array $cantidades): array
    {
        $porLinea = [];
        foreach ($cantidades as $producto => $cantidad) {
            $porLinea[$this->linea($pedido, Producto::findOrFail($producto))] = $cantidad;
        }

        return $porLinea;
    }

    /** @param  array<int, string>  $cantidades */
    private function marcar(PedidoSala $pedido, array $cantidades): TestResponse
    {
        return $this->patchJson(route('fabrica.pedidos.borrador', $pedido), ['cantidades' => $this->porLinea($pedido, $cantidades)]);
    }

    private function borrar(PedidoSala $pedido): TestResponse
    {
        return $this->patch(route('fabrica.pedidos.borrador.borrar', $pedido));
    }

    private function imprimirSinMandar(PedidoSala $pedido): TestResponse
    {
        return $this->patch(route('fabrica.pedidos.listo', $pedido), ['listo' => '1', 'papel' => '1', 'version' => $this->version($pedido)]);
    }

    private function quitar(PedidoSala $pedido): TestResponse
    {
        return $this->patch(route('fabrica.pedidos.listo', $pedido), ['listo' => '0']);
    }

    /** «Imprimir y mandar» desde la hoja. @param  array<int, string>  $cantidades */
    private function mandar(PedidoSala $pedido, array $cantidades, bool $sigue = false): TestResponse
    {
        return $this->post(route('fabrica.pedidos.mandar', $pedido), [
            'clave' => (string) Str::uuid(), 'version' => $this->version($pedido), 'cantidades' => $this->porLinea($pedido, $cantidades),
        ] + ($sigue ? ['sigue' => '1'] : []));
    }

    private function mandarCaja(PedidoSala $pedido): TestResponse
    {
        return $this->post(route('fabrica.pedidos.mandar-caja', $pedido), ['clave' => (string) Str::uuid(), 'version' => $this->version($pedido)]);
    }

    private function cerrar(PedidoSala $pedido): TestResponse
    {
        return $this->patch(route('fabrica.pedidos.cerrar', $pedido), ['version' => $this->version($pedido), 'motivo' => 'No hay producto']);
    }

    private function reabrir(PedidoSala $pedido): TestResponse
    {
        return $this->patch(route('fabrica.pedidos.reabrir', $pedido));
    }

    private function deshacer(PedidoSala $pedido, PedidoSalaEnvio $envio): TestResponse
    {
        return $this->patch(route('fabrica.pedidos.anular-envio', [$pedido, $envio]));
    }

    private function corregirEnvio(PedidoSala $pedido, PedidoSalaEnvio $envio): TestResponse
    {
        return $this->patch(route('fabrica.pedidos.corregir-envio', [$pedido, $envio]));
    }

    /** Un pedido nuevo en su propia sala, llevado al estado. */
    private function en(EstadoPedidoSala $estado, string $sala): PedidoSala
    {
        return $this->llevarA($this->pedido(sala: $this->nuevaSala($sala)), $estado);
    }

    /** El error de un pedido que ya no está por mandar: anulado o cerrado. */
    private function noPorMandar(EstadoPedidoSala $estado): string
    {
        return $estado === EstadoPedidoSala::Anulado ? PedidosFabrica::ANULADO : PedidosFabrica::CERRADO;
    }

    // ══════════════════════════════ quién

    /**
     * Todo lo de la fábrica es de quien tiene `fabrica.pedidos.mandar`: la PC de pedidos y el
     * administrador. El vendedor, el jefe de vendedores, Jefatura y Facturación: 403 en cada
     * botón, también con la URL a mano.
     */
    public function test_quien_hace_lo_de_la_fabrica_segun_el_rol(): void
    {
        $pedido = $this->llevarA($this->pedido(), EstadoPedidoSala::Parcial);
        $envio = PedidoSalaEnvio::sole();
        $rutas = [
            ['get', route('fabrica.pedidos.show', $pedido)], ['get', route('fabrica.pedidos.caja', $pedido)],
            ['patch', route('fabrica.pedidos.borrador', $pedido)], ['patch', route('fabrica.pedidos.borrador.borrar', $pedido)],
            ['patch', route('fabrica.pedidos.listo', $pedido)], ['post', route('fabrica.pedidos.mandar', $pedido)],
            ['post', route('fabrica.pedidos.mandar-caja', $pedido)], ['patch', route('fabrica.pedidos.cerrar', $pedido)],
            ['patch', route('fabrica.pedidos.reabrir', $pedido)], ['patch', route('fabrica.pedidos.anular-envio', [$pedido, $envio])],
            ['patch', route('fabrica.pedidos.corregir-envio', [$pedido, $envio])],
        ];
        foreach (['vendedor', 'jefe_vendedores', 'jefatura', 'facturacion'] as $rol) {
            $this->actingAs($this->usuario($rol, ficha: $rol !== 'facturacion'));
            foreach ($rutas as [$metodo, $url]) {
                $this->{$metodo}($url)->assertForbidden();
            }
        }
        $this->assertSame(EstadoPedidoSala::Parcial, $pedido->refresh()->estado);
        $this->assertTrue($envio->refresh()->estaVigente());

        // La PC de pedidos y el administrador recorren todos los botones.
        foreach (['fabrica' => $this->fabrica, 'administrador' => $this->usuario('administrador')] as $rol => $usuario) {
            $this->actingAs($usuario);
            $p = $this->pedido(sala: $this->nuevaSala('Sala de '.$rol));
            $estados = [];
            $this->marcar($p, [$this->canilla->id => '0'])->assertOk();
            $this->imprimirSinMandar($p)->assertSessionHasNoErrors();
            $estados[] = $p->refresh()->estado;
            $this->quitar($p)->assertSessionHasNoErrors();
            $this->borrar($p)->assertSessionHasNoErrors();
            $estados[] = $p->refresh()->estado;
            $this->mandar($p, [$this->galleta->id => '10'], sigue: true)->assertSessionHasNoErrors();
            $estados[] = $p->refresh()->estado;
            $this->corregirEnvio($p, $this->enviosDe($p)->sole())->assertSessionHasNoErrors();
            $estados[] = $p->refresh()->estado;
            $this->mandar($p, [$this->galleta->id => '10', $this->canilla->id => '5'])->assertSessionHasNoErrors();
            $estados[] = $p->refresh()->estado;
            $this->deshacer($p, $this->enviosDe($p)->whereNull('anulado_en')->sole())->assertSessionHasNoErrors();
            $this->cerrar($p)->assertSessionHasNoErrors();
            $estados[] = $p->refresh()->estado;
            $this->reabrir($p)->assertSessionHasNoErrors();
            $this->imprimirSinMandar($p)->assertSessionHasNoErrors();
            $this->mandarCaja($p)->assertSessionHasNoErrors();
            $estados[] = $p->refresh()->estado;

            $this->assertSame([
                EstadoPedidoSala::Listo, EstadoPedidoSala::Registrado, EstadoPedidoSala::Parcial, EstadoPedidoSala::Registrado,
                EstadoPedidoSala::Enviado, EstadoPedidoSala::NoSeTrae, EstadoPedidoSala::Enviado,
            ], $estados, $rol);
        }
    }

    // ══════════════════════════════ marcar y borrar lo marcado

    /** Lo marcado se guarda y se borra mientras el pedido está por mandar; si no, el aviso. */
    public function test_marcar_y_borrar_lo_marcado_segun_el_estado(): void
    {
        foreach (EstadoPedidoSala::cases() as $i => $estado) {
            $pedido = $this->en($estado, 'Sala Marcar '.$i);

            if ($estado->porMandar()) {
                $this->marcar($pedido, [$this->canilla->id => '3'])->assertOk()->assertJson(['guardado' => true]);
                $this->assertSame('3.0000', (string) $pedido->lineas()->whereKey($this->linea($pedido, $this->canilla))->value('va_borrador'), $estado->value);
                $this->borrar($pedido)->assertRedirect(route('fabrica.pedidos.show', $pedido))->assertSessionHas('status', 'Se borró lo marcado.');
                $this->assertSame(0, $pedido->lineas()->whereNotNull('va_borrador')->count(), $estado->value);
                $this->assertNull($pedido->refresh()->armando_desde);
            } else {
                $this->marcar($pedido, [$this->canilla->id => '3'])->assertUnprocessable()
                    ->assertJsonValidationErrors(['pedido' => $this->noPorMandar($estado)]);
                $this->borrar($pedido)->assertSessionHasErrors(['pedido' => $this->noPorMandar($estado)]);
            }

            // Borrar lo marcado saca la caja de «Terminados»; lo demás queda como estaba.
            $esperado = $estado === EstadoPedidoSala::Listo ? EstadoPedidoSala::Registrado : $estado;
            $this->assertSame($esperado, $pedido->refresh()->estado, $estado->value);
        }
    }

    // ══════════════════════════════ «Terminados»

    /**
     * «Imprimir sin mandar» deja la caja en «Terminados» (también el resto de uno mandado en
     * parte) y abre la orden; si ya estaba, lo dice. Cerrado o anulado: el aviso.
     */
    public function test_imprimir_sin_mandar_segun_el_estado(): void
    {
        foreach (EstadoPedidoSala::cases() as $i => $estado) {
            $pedido = $this->en($estado, 'Sala Papel '.$i);
            $sala = 'Sala Papel '.$i;

            $respuesta = $this->imprimirSinMandar($pedido);
            if ($estado->porMandar()) {
                $respuesta->assertSessionHasNoErrors()->assertRedirect(route('fabrica.pedidos.caja', $pedido))
                    ->assertSessionHas('status', 'El pedido de '.$sala.($estado === EstadoPedidoSala::Listo ? ' ya estaba' : ' quedó').' en «Terminados».');
                $this->assertSame(EstadoPedidoSala::Listo, $pedido->refresh()->estado, $estado->value);
                $this->assertSame($estado === EstadoPedidoSala::Parcial, $pedido->load('envios')->enParte(), $estado->value);

                continue;
            }
            $respuesta->assertSessionHasErrors(['pedido' => $this->noPorMandar($estado)]);
            $this->assertSame($estado, $pedido->refresh()->estado);
        }
    }

    /**
     * «Quitar de «Terminados»»: vuelve a pendiente, o a mandado en parte si es un resto. Si no
     * estaba, lo dice y no cambia nada. Cerrado o anulado: el aviso.
     */
    public function test_quitar_de_terminados_segun_el_estado(): void
    {
        foreach (EstadoPedidoSala::cases() as $i => $estado) {
            $pedido = $this->en($estado, 'Sala Quitar '.$i);
            $sala = 'Sala Quitar '.$i;

            $respuesta = $this->quitar($pedido);
            if ($estado->porMandar()) {
                $respuesta->assertSessionHasNoErrors()
                    ->assertSessionHas('status', 'El pedido de '.$sala.($estado === EstadoPedidoSala::Listo ? ' ya no está' : ' ya no estaba').' en «Terminados».');
                $esperado = $estado === EstadoPedidoSala::Listo ? EstadoPedidoSala::Registrado : $estado;
                $this->assertSame($esperado, $pedido->refresh()->estado, $estado->value);

                continue;
            }
            $respuesta->assertSessionHasErrors(['pedido' => $this->noPorMandar($estado)]);
            $this->assertSame($estado, $pedido->refresh()->estado);
        }

        $resto = $this->listoResto($this->pedido(sala: $this->nuevaSala('Sala Resto')));
        $this->quitar($resto)->assertSessionHasNoErrors();
        $this->assertSame(EstadoPedidoSala::Parcial, $resto->refresh()->estado);
    }

    // ══════════════════════════════ mandar

    /** «Imprimir y mandar»: pendiente, en parte o en «Terminados», sí; cerrado o anulado, el aviso. */
    public function test_imprimir_y_mandar_segun_el_estado(): void
    {
        foreach (EstadoPedidoSala::cases() as $i => $estado) {
            $pedido = $this->en($estado, 'Sala Mandar '.$i);
            $falta = $estado === EstadoPedidoSala::Parcial ? [$this->canilla->id => '5'] : [$this->galleta->id => '10', $this->canilla->id => '5'];
            $envios = PedidoSalaEnvio::count();

            $respuesta = $this->mandar($pedido, $falta);
            if ($estado->porMandar()) {
                $envio = PedidoSalaEnvio::query()->where('pedido_sala_id', $pedido->id)->orderByDesc('id')->firstOrFail();
                $respuesta->assertSessionHasNoErrors()->assertRedirect(route('fabrica.pedidos.imprimir', [$pedido, $envio]))
                    ->assertSessionHas('status', 'Salió el pedido de Sala Mandar '.$i.'.');
                $this->assertSame(EstadoPedidoSala::Enviado, $pedido->refresh()->estado, $estado->value);

                continue;
            }
            $respuesta->assertSessionHasErrors(['pedido' => $this->noPorMandar($estado)]);
            $this->assertSame($envios, PedidoSalaEnvio::count(), $estado->value);
            $this->assertSame($estado, $pedido->refresh()->estado);
        }
    }

    /**
     * «Mandar» desde «Terminados»: solo la caja que está ahí, también el resto de uno en parte.
     * Pendiente o en parte sin estar en «Terminados»: el aviso de que ya no está; cerrado o
     * anulado: el de siempre.
     */
    public function test_mandar_desde_terminados_segun_el_estado(): void
    {
        foreach (EstadoPedidoSala::cases() as $i => $estado) {
            $pedido = $this->en($estado, 'Sala Caja '.$i);
            $envios = PedidoSalaEnvio::count();

            $respuesta = $this->mandarCaja($pedido);
            if ($estado === EstadoPedidoSala::Listo) {
                $respuesta->assertSessionHasNoErrors()->assertRedirect(route('fabrica.pedidos.index', ['ver' => 'para-mandar']))
                    ->assertSessionHas('status', 'Salió el pedido de Sala Caja '.$i.'.');
                $this->assertSame(EstadoPedidoSala::Enviado, $pedido->refresh()->estado);

                continue;
            }
            $respuesta->assertSessionHasErrors(['pedido' => $estado->porMandar() ? PedidosFabrica::NO_ESTA_PARA_MANDAR : $this->noPorMandar($estado)]);
            $this->assertSame($envios, PedidoSalaEnvio::count(), $estado->value);
            $this->assertSame($estado, $pedido->refresh()->estado);
        }

        $resto = $this->listoResto($this->pedido(sala: $this->nuevaSala('Sala Resto')));
        $this->mandarCaja($resto)->assertSessionHasNoErrors()->assertSessionHas('status', 'Salió el pedido de Sala Resto.');
        $this->assertSame(EstadoPedidoSala::Enviado, $resto->refresh()->estado);
        $this->assertSame(2, $this->enviosDe($resto)->whereNull('anulado_en')->count());
    }

    // ══════════════════════════════ «No mandar…» y reabrir

    /**
     * «No mandar nada de este pedido» (sin envíos: «No se trae») y «No mandar lo que falta» (con
     * envíos: mandado con faltantes). Ya cerrado: «ya estaba resuelto», sin error. Lo que volvió
     * o anulado: el aviso.
     */
    public function test_no_mandar_segun_el_estado(): void
    {
        foreach (EstadoPedidoSala::cases() as $i => $estado) {
            $pedido = $this->en($estado, 'Sala Cerrar '.$i);
            $sala = 'Sala Cerrar '.$i;

            $respuesta = $this->cerrar($pedido);
            match ($estado) {
                EstadoPedidoSala::Registrado, EstadoPedidoSala::Listo => $respuesta->assertSessionHasNoErrors()
                    ->assertSessionHas('status', 'No se manda nada del pedido de '.$sala.'.'),
                EstadoPedidoSala::Parcial => $respuesta->assertSessionHasNoErrors()
                    ->assertSessionHas('status', 'Lo que falta del pedido de '.$sala.' no se manda.'),
                EstadoPedidoSala::Enviado, EstadoPedidoSala::NoSeTrae => $respuesta->assertSessionHasNoErrors()
                    ->assertSessionHas('status', 'Ese pedido ya estaba resuelto.'),
                EstadoPedidoSala::Anulado, EstadoPedidoSala::Volvio => $respuesta->assertSessionHasErrors(['pedido' => $this->noPorMandar($estado)]),
            };

            $esperado = match ($estado) {
                EstadoPedidoSala::Registrado, EstadoPedidoSala::Listo => EstadoPedidoSala::NoSeTrae,
                EstadoPedidoSala::Parcial => EstadoPedidoSala::Enviado,
                default => $estado,
            };
            $this->assertSame($esperado, $pedido->refresh()->estado, $estado->value);
        }

        $resto = $this->listoResto($this->pedido(sala: $this->nuevaSala('Sala Resto')));
        $this->cerrar($resto)->assertSessionHas('status', 'Lo que falta del pedido de Sala Resto no se manda.');
        $this->assertSame(EstadoPedidoSala::Enviado, $resto->refresh()->estado);
    }

    /**
     * Se reabre lo cerrado que todavía se puede mandar: «No se trae» (vuelve a pendiente) y lo
     * mandado con faltantes (vuelve a en parte). El mandado completo, lo que volvió y lo anulado:
     * 403. Lo que ya está por mandar: «ya estaba pendiente».
     */
    public function test_reabrir_segun_el_estado(): void
    {
        foreach (EstadoPedidoSala::cases() as $i => $estado) {
            $pedido = $this->en($estado, 'Sala Reabrir '.$i);

            $respuesta = $this->reabrir($pedido);
            match (true) {
                $estado->porMandar() => $respuesta->assertSessionHas('status', 'Ese pedido ya estaba pendiente.'),
                $estado === EstadoPedidoSala::NoSeTrae => $respuesta->assertSessionHas('status', 'El pedido de Sala Reabrir '.$i.' volvió a pendiente.'),
                default => $respuesta->assertForbidden(),
            };

            $esperado = $estado === EstadoPedidoSala::NoSeTrae ? EstadoPedidoSala::Registrado : $estado;
            $this->assertSame($esperado, $pedido->refresh()->estado, $estado->value);
        }

        // Mandado con faltantes («No mandar lo que falta»): vuelve a en parte.
        $conFaltante = $this->en(EstadoPedidoSala::Parcial, 'Sala Faltante');
        $this->cerrar($conFaltante)->assertSessionHasNoErrors();
        $this->reabrir($conFaltante)->assertSessionHas('status', 'El pedido de Sala Faltante volvió a pendiente.');
        $this->assertSame(EstadoPedidoSala::Parcial, $conFaltante->refresh()->estado);
    }

    /**
     * 02/12/2026: un «No se trae» no se reabre si la sala ya tiene otro pedido de ese día o de
     * ese viaje (ReglasPedidoSala::yaHayPedido()): quedarían dos. Se dice por qué en «Hechos»,
     * donde está el botón. Lo que volvió a la fábrica o tampoco se trae no cuenta.
     */
    public function test_reabrir_no_deja_dos_pedidos_de_la_sala(): void
    {
        $noSeTrae = $this->llevarA($this->pedido(), EstadoPedidoSala::NoSeTrae);
        $otro = $this->pedido(extra: ['sacado_por_id' => $this->otraPersona->id]);
        $hechos = route('fabrica.pedidos.index', ['ver' => 'hechos']);
        $aviso = '«Súper Ficticio Centro» ya tiene otro pedido del 30/11/2026, de Ana Ficticia: este no vuelve a pendiente. Si este es el que va, avisá a la oficina.';

        $this->from($hechos)->patch(route('fabrica.pedidos.reabrir', $noSeTrae))->assertRedirect($hechos)
            ->assertSessionHasErrors(['pedido' => $aviso]);
        $this->get($hechos)->assertOk()->assertSee($aviso);
        $this->assertSame(EstadoPedidoSala::NoSeTrae, $noSeTrae->refresh()->estado);

        foreach ([EstadoPedidoSala::Volvio, EstadoPedidoSala::NoSeTrae] as $estado) {
            $otro->update(['estado' => $estado]);
            $this->reabrir($noSeTrae)->assertSessionHasNoErrors()
                ->assertSessionHas('status', 'El pedido de Súper Ficticio Centro volvió a pendiente.');
            $this->assertSame(EstadoPedidoSala::Registrado, $noSeTrae->refresh()->estado, $estado->value);
            $noSeTrae->update(['estado' => EstadoPedidoSala::NoSeTrae]);
        }
    }

    /**
     * Lo mismo con el otro pedido en el mismo viaje y otro día (un viaje de varios días): frena
     * por el viaje, no por la fecha. La tienda nueva todavía sin sala no tiene con qué
     * compararse: se reabre como antes. Y si la oficina le cambió la sala mientras la fábrica
     * miraba, no se reabre a ciegas: se revisa de nuevo.
     */
    public function test_reabrir_un_no_se_trae_mira_el_viaje_y_la_sala_de_ahora(): void
    {
        $viaje = SalidaRuta::create(['ruta_id' => $this->ruta->id, 'fecha_inicio' => '2026-11-28', 'estado' => EstadoSalidaRuta::EnCurso]);
        $noSeTrae = $this->llevarA($this->pedido(extra: ['fecha' => '2026-11-28', 'salida_ruta_id' => $viaje->id]), EstadoPedidoSala::NoSeTrae);
        $this->pedido(extra: ['fecha' => '2026-11-29', 'salida_ruta_id' => $viaje->id]);

        $this->reabrir($noSeTrae)->assertSessionHasErrors(['pedido' => '«Súper Ficticio Centro» ya tiene otro pedido del 29/11/2026, de Carlos Inventado: este no vuelve a pendiente. Si este es el que va, avisá a la oficina.']);
        $this->assertSame(EstadoPedidoSala::NoSeTrae, $noSeTrae->refresh()->estado);

        // Tienda nueva sin sala, aunque ese día haya otros pedidos.
        $tienda = $this->llevarA($this->pedido(extra: ['cliente_sucursal_id' => null, 'ruta_id' => null, 'sala_nueva_nombre' => 'Tienda Nueva Inventada']), EstadoPedidoSala::NoSeTrae);
        $this->reabrir($tienda)->assertSessionHasNoErrors()->assertSessionHas('status', 'El pedido de Tienda Nueva Inventada (tienda nueva) volvió a pendiente.');
        $this->assertSame(EstadoPedidoSala::Registrado, $tienda->refresh()->estado);

        // La oficina lo pasó a otra sala después de que la fábrica lo vio.
        $visto = PedidoSala::findOrFail($this->llevarA($this->pedido(sala: $this->otraSala), EstadoPedidoSala::NoSeTrae)->id);
        PedidoSala::whereKey($visto->id)->update(['cliente_sucursal_id' => $this->nuevaSala('Sala Cambiada')->id]);
        try {
            app(PedidosFabrica::class)->reabrir($visto, $this->fabrica);
            $this->fail('Reabrió un «No se trae» comparando con la sala que ya no tiene.');
        } catch (ValidationException $e) {
            $this->assertSame([PedidosFabrica::CAMBIO], $e->errors()['pedido']);
        }
        $this->assertSame(EstadoPedidoSala::NoSeTrae, $visto->refresh()->estado);
    }

    /**
     * Los candados al reabrir (02/12/2026). Solo el «No se trae» bloquea antes su sala (sala →
     * pedido, como al sacar pedido y en la oficina), para que nadie saque otro a la vez. «Mandar
     * lo que faltó» no la bloquea: ese pedido se puede estar facturando, y «Facturar» bloquea el
     * pedido y después espera la sala (al crear el CCF que la nombra). Con la sala primero, cada
     * uno esperaría al otro y MySQL cortaría uno. Después, el orden de siempre: pedido → líneas →
     * envíos.
     */
    public function test_reabrir_solo_bloquea_la_sala_de_un_no_se_trae(): void
    {
        $noSeTrae = $this->llevarA($this->pedido(), EstadoPedidoSala::NoSeTrae);
        $conFaltante = $this->en(EstadoPedidoSala::Parcial, 'Sala Faltante');
        app(PedidosFabrica::class)->cerrar($conFaltante, $this->version($conFaltante), $this->fabrica, 'No hay producto');

        $pedidoLineasEnvios = ['pedidos_sala', 'pedido_sala_lineas', 'pedido_sala_envios'];
        $this->assertSame(['cliente_sucursales', ...$pedidoLineasEnvios], $this->candadosAlReabrir($noSeTrae));
        $this->assertSame($pedidoLineasEnvios, $this->candadosAlReabrir($conFaltante));

        // Si al tocar el botón no era «No se trae» y ya lo es, su sala no quedó bloqueada: no se
        // reabre a ciegas, se revisa de nuevo.
        $visto = PedidoSala::findOrFail($this->llevarA($this->pedido(sala: $this->nuevaSala('Sala Vista')), EstadoPedidoSala::NoSeTrae)->id);
        $visto->estado = EstadoPedidoSala::Enviado;
        try {
            app(PedidosFabrica::class)->reabrir($visto, $this->fabrica);
            $this->fail('Reabrió un «No se trae» sin bloquear su sala.');
        } catch (ValidationException $e) {
            $this->assertSame([PedidosFabrica::CAMBIO], $e->errors()['pedido']);
        }
        $this->assertSame(EstadoPedidoSala::NoSeTrae, $visto->refresh()->estado);
    }

    /**
     * Las tablas que bloquea «Volver a pendiente» / «Mandar lo que faltó», en orden.
     *
     * @return list<string>
     */
    private function candadosAlReabrir(PedidoSala $pedido): array
    {
        $consultas = $this->consultasEnTransaccion();
        $this->assertTrue(app(PedidosFabrica::class)->reabrir(PedidoSala::findOrFail($pedido->id), $this->fabrica));

        $tablas = [];
        foreach ($consultas as ['sql' => $sql]) {
            if (str_starts_with($sql, 'select') && $this->llevaCandado($sql) && preg_match('/from [`"]([a-z_]+)[`"]/', $sql, $m) === 1) {
                $tablas[] = $m[1];
            }
        }

        return array_values(array_unique($tablas));
    }

    // ══════════════════════════════ deshacer y corregir un envío

    /**
     * «Deshacer» el envío de hoy: lo que llevaba vuelve a quedar pendiente (también el de un resto
     * que estaba en «Terminados»: sale de ahí). El de un pedido que volvió ya está anulado: «ya
     * estaba deshecho» (lo dice así aunque haya salido y vuelto).
     */
    public function test_deshacer_un_envio_segun_el_estado(): void
    {
        $casos = [
            'parcial' => $this->en(EstadoPedidoSala::Parcial, 'Sala Deshacer 1'),
            'listo' => $this->listoResto($this->pedido(sala: $this->nuevaSala('Sala Deshacer 2'))),
            'enviado' => $this->en(EstadoPedidoSala::Enviado, 'Sala Deshacer 3'),
            'volvio' => $this->en(EstadoPedidoSala::Volvio, 'Sala Deshacer 4'),
        ];
        foreach ($casos as $caso => $pedido) {
            $envio = $this->enviosDe($pedido)->sole();
            $respuesta = $this->deshacer($pedido, $envio);

            if ($caso === 'volvio') {
                $respuesta->assertSessionHasNoErrors()->assertSessionHas('status', 'Ese envío ya estaba deshecho.');
                $this->assertSame(EstadoPedidoSala::Volvio, $pedido->refresh()->estado);

                continue;
            }
            $respuesta->assertSessionHasNoErrors()
                ->assertSessionHas('status', 'Envío 1 de '.$pedido->nombreSala().' deshecho. Lo que llevaba vuelve a quedar pendiente.');
            $this->assertSame(EstadoPedidoSala::Registrado, $pedido->refresh()->estado, $caso);
            $this->assertFalse($envio->refresh()->estaVigente());
        }
    }

    /**
     * «Corregir» el envío de hoy: lo anula y deja marcado lo que llevaba; si lo que faltaba iba en
     * otro envío, la casilla vuelve marcada. El de un pedido que volvió: solo abre el pedido
     * (que ya está resuelto) y no cambia nada.
     */
    public function test_corregir_un_envio_segun_el_estado(): void
    {
        $casos = [
            'parcial' => [$this->en(EstadoPedidoSala::Parcial, 'Sala Corregir 1'), true],
            'enviado' => [$this->en(EstadoPedidoSala::Enviado, 'Sala Corregir 2'), false],
        ];
        foreach ($casos as $caso => [$pedido, $sigue]) {
            $envio = $this->enviosDe($pedido)->sole();
            $this->corregirEnvio($pedido, $envio)->assertSessionHasNoErrors()->assertRedirect(route('fabrica.pedidos.show', $pedido))
                ->assertSessionHas('status', 'Envío 1 anulado para corregirlo. Cambiá lo que haga falta y tocá «Imprimir y mandar».');

            $pedido->refresh();
            $this->assertSame([EstadoPedidoSala::Registrado, $sigue], [$pedido->estado, $pedido->armando_sigue], $caso);
            $this->assertNotNull($pedido->armando_desde);
            $this->assertSame('10.0000', (string) $pedido->lineas()->whereKey($this->linea($pedido, $this->galleta))->value('va_borrador'));
            $this->assertFalse($envio->refresh()->estaVigente());
        }

        $volvio = $this->en(EstadoPedidoSala::Volvio, 'Sala Corregir 3');
        $this->corregirEnvio($volvio, $this->enviosDe($volvio)->sole())->assertRedirect(route('fabrica.pedidos.show', $volvio))->assertSessionMissing('status');
        $this->get(route('fabrica.pedidos.show', $volvio))->assertRedirect(route('fabrica.pedidos.index'))->assertSessionHas('status', 'Ese pedido ya está resuelto.');
        $this->assertSame(EstadoPedidoSala::Volvio, $volvio->refresh()->estado);
        $this->assertNull($volvio->armando_desde);
    }

    // ══════════════════════════════ P6

    /**
     * P6 (30/11/2026): lo que ya está en un CCF, aceptado o en borrador, no se toca; lo que todavía
     * no salió se sigue corrigiendo, desde la PC de pedidos y desde la oficina, con la misma regla.
     * La PC de pedidos sigue mandando lo que falta (también lo que la oficina subió), deshaciendo
     * otro envío de hoy y cerrando el pedido. (La oficina: ReglasOficinaTest.)
     */
    public function test_p6_lo_que_esta_en_un_ccf_no_se_toca_y_lo_demas_se_sigue_corrigiendo(): void
    {
        // parte 3 (P6): la oficina corrige lo que falta, como la fábrica.
        $pedido = $this->llevarA($this->pedido(), EstadoPedidoSala::Parcial);
        $facturado = PedidoSalaEnvio::sole();
        $this->facturarEnvio($facturado);
        $this->actingAs($this->oficina)->put(route('rutas.pedidos.corregir.guardar', $pedido), [
            'version' => $this->version($pedido), 'motivo' => 'La sala pidió más.', 'cantidades' => [$this->linea($pedido, $this->canilla) => '7'],
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->fabrica);

        $this->mandar($pedido, [$this->canilla->id => '2'], sigue: true)->assertSessionHasNoErrors();
        $segundo = $this->enviosDe($pedido)->where('numero', 2)->sole();
        $this->assertSame(EstadoPedidoSala::Parcial, $pedido->refresh()->estado);
        $this->deshacer($pedido, $segundo)->assertSessionHasNoErrors();
        $this->assertFalse($segundo->refresh()->estaVigente());

        $this->deshacer($pedido, $facturado)->assertSessionHasErrors(['envio' => PedidosFabrica::FACTURADO]);
        $this->corregirEnvio($pedido, $facturado)->assertSessionHasErrors(['envio' => PedidosFabrica::FACTURADO]);
        $this->assertTrue($facturado->refresh()->estaVigente());

        // En un CCF en borrador, tampoco.
        $this->mandar($pedido, [$this->canilla->id => '3'], sigue: true)->assertSessionHasNoErrors();
        $tercero = $this->enviosDe($pedido)->where('numero', 3)->sole();
        $this->facturarEnvio($tercero, EstadoDte::Borrador);
        $this->deshacer($pedido, $tercero)->assertSessionHasErrors(['envio' => PedidosFabrica::FACTURADO]);
        $this->assertTrue($tercero->refresh()->estaVigente());

        $this->cerrar($pedido)->assertSessionHas('status', 'Lo que falta del pedido de Súper Ficticio Centro no se manda.');
        $this->assertSame(EstadoPedidoSala::Enviado, $pedido->refresh()->estado);
        $this->assertSame('4.0000', $pedido->lineas()->whereKey($this->linea($pedido, $this->canilla))->sole()->pendiente());
        $this->reabrir($pedido)->assertSessionHasNoErrors();
        $this->assertSame(EstadoPedidoSala::Parcial, $pedido->refresh()->estado);
    }

    // ══════════════════════════════ el pedido web y la sala

    /** El pedido web en la fábrica: sale completo apenas tiene su factura; nada a medias. */
    public function test_el_pedido_web_no_se_marca_ni_se_cierra_ni_se_deshace(): void
    {
        $web = $this->pedidoWeb();

        $this->marcar($web, [$this->galleta->id => '1'])->assertUnprocessable()
            ->assertJsonValidationErrors(['pedido' => 'Los pedidos web se mandan completos, sin borrador.']);
        $this->imprimirSinMandar($web)->assertSessionHasErrors(['pedido' => 'Los pedidos web se mandan apenas tienen su factura.']);
        $this->cerrar($web)->assertSessionHasErrors(['pedido' => PedidosOficina::PEDIDO_WEB]);
        $this->mandar($web, [$this->galleta->id => '2'])->assertSessionHasErrors(['pedido' => 'Esperando factura. La caja no sale sin su factura aceptada.']);

        // Un envío ya hecho tampoco se deshace ni se corrige desde acá.
        $envio = $this->envioAMano($web, '2');
        $web->update(['estado' => EstadoPedidoSala::Enviado]);
        $this->deshacer($web, $envio)->assertSessionHasErrors(['pedido' => PedidosOficina::PEDIDO_WEB]);
        $this->corregirEnvio($web, $envio)->assertSessionHasErrors(['pedido' => PedidosOficina::PEDIDO_WEB]);
        $this->assertTrue($envio->refresh()->estaVigente());
    }

    /** La sala desactivada después de sacar el pedido no frena a la fábrica: se manda igual. */
    public function test_la_sala_desactivada_no_frena_a_la_fabrica(): void
    {
        $pedido = $this->pedido();
        $this->sala->update(['activo' => false]);

        $this->mandar($pedido, [$this->galleta->id => '10', $this->canilla->id => '5'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoPedidoSala::Enviado, $pedido->refresh()->estado);
    }
}
