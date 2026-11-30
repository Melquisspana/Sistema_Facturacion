<?php

namespace Tests\Feature\Rutas\ReglasPedidoSala;

use App\Enums\EstadoDte;
use App\Enums\EstadoPedidoSala;
use App\Enums\EstadoPedidoWeb;
use App\Enums\OrigenPedidoSala;
use App\Enums\TipoDte;
use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\Dte;
use App\Models\Empresa;
use App\Models\Establecimiento;
use App\Models\PedidoSala;
use App\Models\PedidoSalaEnvio;
use App\Models\PedidoSalaLinea;
use App\Models\PedidoWeb;
use App\Models\PersonalRuta;
use App\Models\Producto;
use App\Models\PuntoVenta;
use App\Models\Ruta;
use App\Models\UnidadMedida;
use App\Models\User;
use App\Services\Rutas\PedidosFabrica;
use App\Services\Rutas\PedidosOficina;
use App\Support\HoraNegocio;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Parte 1 del 30/11/2026: el escenario común de las pruebas que fijan las reglas de HOY del
 * pedido de sala (ReglasVendedorTest, ReglasOficinaTest, ReglasFabricaTest y
 * ReglasFacturarYVolvioTest). Un lunes, una zona, salas de clientes contribuyentes, dos
 * productos con precio, quien vende, la PC de pedidos y la oficina. Cada estado se arma por el
 * camino real (los servicios de la fábrica y de la oficina), no escribiendo la columna.
 * Todos los datos son inventados.
 */
trait EscenarioPedidoSala
{
    /** Los seis roles que tocan un pedido de sala. */
    protected const ROLES = ['vendedor', 'jefe_vendedores', 'jefatura', 'facturacion', 'fabrica', 'administrador'];

    /** Lunes: «hoy» de todas las pruebas. */
    protected const HOY = '2026-11-30';

    protected User $vendedor;

    protected PersonalRuta $persona;

    protected User $companero;

    protected PersonalRuta $otraPersona;

    protected User $fabrica;

    protected User $oficina;

    protected Ruta $ruta;

    protected ClienteSucursal $sala;

    protected ClienteSucursal $otraSala;

    protected Producto $galleta;

    protected Producto $canilla;

    protected PuntoVenta $puntoVenta;

    private int $codigoSala = 9000;

    private int $usuarios = 0;

    protected function prepararEscenario(): void
    {
        $this->travelTo(self::HOY.' 09:00:00');
        config()->set('planta.enabled', false);

        $this->vendedor = User::factory()->create(['activo' => true, 'name' => 'Carlos Inventado'])->assignRole('vendedor');
        $this->persona = PersonalRuta::create(['nombre' => 'Carlos Inventado', 'user_id' => $this->vendedor->id]);
        $this->companero = User::factory()->create(['activo' => true, 'name' => 'Ana Ficticia'])->assignRole('vendedor');
        $this->otraPersona = PersonalRuta::create(['nombre' => 'Ana Ficticia', 'user_id' => $this->companero->id]);
        $this->fabrica = User::factory()->create(['activo' => true, 'name' => 'Pedidos Inventada'])->assignRole('fabrica');
        $this->oficina = User::factory()->create(['activo' => true, 'name' => 'Oficina Inventada'])->assignRole('facturacion');

        $this->ruta = Ruta::create(['nombre' => 'Zona Inventada']);
        $this->sala = $this->nuevaSala('Súper Ficticio Centro');
        $this->otraSala = $this->nuevaSala('Tienda Inventada Norte');

        UnidadMedida::create(['codigo' => '59', 'nombre' => 'Unidad', 'abreviatura' => 'u', 'activo' => true]);
        $this->galleta = Producto::factory()->create(['nombre' => 'Galleta de prueba', 'codigo' => 'G01', 'precio_unitario' => 1.25]);
        $this->canilla = Producto::factory()->create(['nombre' => 'Canilla de prueba', 'codigo' => 'C01', 'precio_unitario' => 2.00]);

        // El emisor, para «Facturar» y para los CCF que se crean a mano.
        $empresa = Empresa::create(['razon_social' => 'Empresa Inventada', 'ambiente' => '00', 'activo' => true]);
        $establecimiento = Establecimiento::create(['empresa_id' => $empresa->id, 'codigo' => 'M001', 'nombre' => 'Casa Inventada', 'activo' => true]);
        $this->puntoVenta = PuntoVenta::create(['establecimiento_id' => $establecimiento->id, 'codigo' => 'P001', 'nombre' => 'Caja Inventada', 'activo' => true]);
    }

    /**
     * Una sala de un cliente contribuyente que no pide OC, en la zona.
     *
     * @param  array<string, mixed>  $extra
     */
    protected function nuevaSala(string $nombre, array $extra = []): ClienteSucursal
    {
        $this->codigoSala++;
        /** @var ClienteSucursal $sala */
        $sala = Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de '.$nombre, 'requiere_orden_compra' => false])
            ->sucursales()->create($extra + ['nombre' => $nombre, 'codigo' => (string) $this->codigoSala, 'ruta_id' => $this->ruta->id]);

        return $sala;
    }

    /**
     * Los envíos de un pedido, también los deshechos.
     *
     * @return Builder<PedidoSalaEnvio>
     */
    protected function enviosDe(PedidoSala $pedido): Builder
    {
        return PedidoSalaEnvio::query()->where('pedido_sala_id', $pedido->id);
    }

    /** Un envío hecho a mano, sin pasar por la PC de pedidos (para el pedido web). */
    protected function envioAMano(PedidoSala $pedido, string $cantidad): PedidoSalaEnvio
    {
        /** @var PedidoSalaEnvio $envio */
        $envio = $pedido->envios()->create(['numero' => 1, 'clave' => (string) Str::uuid(), 'fecha' => self::HOY, 'registrado_por' => $this->fabrica->id]);
        $envio->lineas()->create(['pedido_sala_linea_id' => $this->linea($pedido, $this->galleta), 'cantidad' => $cantidad]);

        return $envio;
    }

    /** Un usuario activo del rol; con `$ficha`, también su ficha de Rutas (para sacar pedidos). */
    protected function usuario(string $rol, bool $ficha = false): User
    {
        $nombre = 'Persona Inventada '.(++$this->usuarios);
        $usuario = User::factory()->create(['activo' => true, 'name' => $nombre])->assignRole($rol);
        if ($ficha) {
            PersonalRuta::create(['nombre' => $nombre, 'user_id' => $usuario->id]);
        }

        return $usuario;
    }

    /**
     * Un pedido pendiente, como lo deja «Sacar pedido», sin pasar por la pantalla.
     *
     * @param  array<int, string>  $cantidades  [producto_id => cantidad]; por defecto 10 galletas y 5 canillas
     * @param  array<string, mixed>  $extra
     */
    protected function pedido(array $cantidades = [], ?ClienteSucursal $sala = null, array $extra = []): PedidoSala
    {
        $pedido = PedidoSala::create($extra + [
            'cliente_sucursal_id' => ($sala ?? $this->sala)->id, 'ruta_id' => $this->ruta->id,
            'sacado_por_id' => $this->persona->id, 'registrado_por' => $this->vendedor->id,
            'fecha' => HoraNegocio::fechaHoy(), 'estado' => EstadoPedidoSala::Registrado,
        ]);
        foreach ($cantidades ?: [$this->galleta->id => '10', $this->canilla->id => '5'] as $producto => $cantidad) {
            $pedido->lineas()->create(['producto_id' => $producto, 'cantidad' => $cantidad]);
        }

        return $pedido;
    }

    /** Un pedido web pagado y facturado por la tienda, con entrega por ruta: sin sala ni vendedor. */
    protected function pedidoWeb(string $cantidad = '2'): PedidoSala
    {
        $pedido = PedidoSala::create([
            'origen' => OrigenPedidoSala::Web, 'ruta_id' => $this->ruta->id,
            'fecha' => HoraNegocio::fechaHoy(), 'estado' => EstadoPedidoSala::Registrado,
        ]);
        $pedido->lineas()->create(['producto_id' => $this->galleta->id, 'cantidad' => $cantidad]);
        $n = PedidoWeb::count() + 1;
        PedidoWeb::create([
            'pedido_sala_id' => $pedido->id, 'web_id' => $n, 'codigo' => 'WEB-INVENTADO-'.$n, 'idioma' => 'es',
            'pagado_en' => now(), 'total_centavos' => 2500, 'moneda' => 'USD', 'cliente_nombre' => 'Compradora Inventada',
            'cliente_correo' => 'inventada@example.test', 'cliente_telefono' => '7000-0000', 'direccion' => 'Calle Inventada',
            'entrega_tipo' => 'ruta', 'pasarela' => 'prueba', 'estado' => EstadoPedidoWeb::Facturado, 'informado_preparando_en' => now(),
            'lineas' => [], 'cajitas_detalle' => [['cantidad' => 1]],
        ]);

        return $pedido;
    }

    protected function linea(PedidoSala $pedido, Producto $producto): int
    {
        return (int) $pedido->lineas()->where('producto_id', $producto->id)->value('id');
    }

    /** La versión que trae la hoja de la fábrica y el formulario de la oficina, recién abiertos. */
    protected function version(PedidoSala $pedido): string
    {
        return PedidoSala::query()->with(app(PedidosFabrica::class)->relaciones())->findOrFail($pedido->id)->versionProduccion();
    }

    /**
     * La PC de pedidos manda, por el servicio (la pantalla tiene sus propias pruebas).
     *
     * @param  array<int, string>  $cantidades  [producto_id => cantidad]
     */
    protected function mandarConServicio(PedidoSala $pedido, array $cantidades, bool $sigue): PedidoSalaEnvio
    {
        $porLinea = [];
        foreach ($cantidades as $producto => $cantidad) {
            $porLinea[$this->linea($pedido, Producto::findOrFail($producto))] = $cantidad;
        }

        return app(PedidosFabrica::class)->mandar($pedido, [
            'clave' => (string) Str::uuid(), 'version' => $this->version($pedido), 'cantidades' => $porLinea, 'sigue' => $sigue,
        ], $this->fabrica);
    }

    /** Todo lo que falta de cada línea. */
    protected function mandarTodo(PedidoSala $pedido): PedidoSalaEnvio
    {
        $cantidades = [];
        foreach (PedidoSalaLinea::query()->where('pedido_sala_id', $pedido->id)->with('envioLineasVigentes')->orderBy('id')->get() as $linea) {
            if ($linea->tienePendiente()) {
                $cantidades[$linea->producto_id] = $linea->pendiente();
            }
        }

        return $this->mandarConServicio($pedido, $cantidades, sigue: false);
    }

    /**
     * Lleva un pedido recién sacado (10 galletas y 5 canillas, sin tocar) al estado pedido, por el
     * camino de cada día:
     *  - parcial: salieron las 10 galletas y las canillas van en otro envío;
     *  - listo: «Imprimir sin mandar», sin ningún envío;
     *  - enviado: salió todo;
     *  - no_se_trae: «No mandar nada de este pedido»;
     *  - anulado: lo anuló la oficina;
     *  - volvio: salió todo y la oficina marcó «Volvió a la fábrica».
     */
    protected function llevarA(PedidoSala $pedido, EstadoPedidoSala $estado): PedidoSala
    {
        $fabrica = app(PedidosFabrica::class);
        match ($estado) {
            EstadoPedidoSala::Registrado => null,
            EstadoPedidoSala::Parcial => $this->mandarConServicio($pedido, [$this->galleta->id => '10'], sigue: true),
            EstadoPedidoSala::Listo => $fabrica->marcarListo($pedido, true, $this->fabrica, $this->version($pedido), papel: true),
            EstadoPedidoSala::Enviado => $this->mandarTodo($pedido),
            EstadoPedidoSala::NoSeTrae => $fabrica->cerrar($pedido, $this->version($pedido), $this->fabrica, 'No hay producto'),
            EstadoPedidoSala::Anulado => app(PedidosOficina::class)->anular($pedido, $this->version($pedido), 'La sala no pidió nada.', $this->oficina),
            EstadoPedidoSala::Volvio => [$this->mandarTodo($pedido), $fabrica->volvioALaFabrica($pedido, 'La sala no lo recibió', $this->oficina)],
        };
        $pedido->refresh();
        $this->assertSame($estado, $pedido->estado, 'el escenario no quedó en '.$estado->value);

        return $pedido;
    }

    /** El resto de un pedido mandado en parte, ya en «Terminados»: listo, con un envío vigente. */
    protected function listoResto(PedidoSala $pedido): PedidoSala
    {
        $this->llevarA($pedido, EstadoPedidoSala::Parcial);
        app(PedidosFabrica::class)->marcarListo($pedido, true, $this->fabrica, $this->version($pedido), papel: true);
        $this->assertSame(EstadoPedidoSala::Listo, $pedido->refresh()->estado);

        return $pedido;
    }

    /** El envío ya en un CCF (aceptado, en borrador…), creado a mano: como lo deja «Facturar». */
    protected function facturarEnvio(PedidoSalaEnvio $envio, EstadoDte $estado = EstadoDte::Aceptado): Dte
    {
        $sala = ClienteSucursal::find(PedidoSala::query()->whereKey($envio->pedido_sala_id)->value('cliente_sucursal_id'));
        $dte = (new Dte)->forceFill([
            'tipo_dte' => TipoDte::CreditoFiscal->value, 'ambiente' => '00', 'estado' => $estado->value,
            'establecimiento_id' => $this->puntoVenta->establecimiento_id, 'punto_venta_id' => $this->puntoVenta->id,
            'cliente_id' => $sala?->cliente_id, 'cliente_sucursal_id' => $sala?->id,
            'fecha_emision' => self::HOY, 'hora_emision' => '08:00:00',
        ]);
        $dte->save();
        $envio->update(['dte_id' => $dte->id]);

        return $dte;
    }
}
