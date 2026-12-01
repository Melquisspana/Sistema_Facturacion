<?php

namespace App\Services\Rutas;

use App\Enums\EstadoDte;
use App\Enums\EstadoPedidoSala;
use App\Enums\PermisoSistema;
use App\Enums\RolSistema;
use App\Models\ClienteSucursal;
use App\Models\Dte;
use App\Models\PedidoSala;
use App\Models\PedidoSalaEnvio;
use App\Models\PersonalRuta;
use App\Models\User;
use App\Policies\PedidoSalaEnvioPolicy;
use App\Policies\PedidoSalaPolicy;
use App\Support\HoraNegocio;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Las reglas de la vida de un pedido de sala, en un solo lugar (Melqui, 30/11/2026). Es la
 * parte 2: se juntaron acá sin cambiar nada de lo que se ve. Las pruebas de la parte 1
 * (tests/Feature/Rutas/ReglasPedidoSala) fijan cómo funciona y no se tocaron.
 *
 * DISEÑO. Funciones estáticas, sin estado y sin candados, que contestan preguntas. Casi todas
 * se responden con el pedido y lo que ya trae cargado (cada una dice qué); las que consultan
 * la base lo dicen. Así las usan igual el modelo, las policies, los servicios, los
 * controladores y las vistas que deciden botones. Los candados (`lockForUpdate`), el orden de
 * las validaciones y la auditoría siguen en cada servicio ({@see PedidosSala},
 * {@see PedidosOficina}, {@see PedidosFabrica}): llaman acá en el mismo lugar donde antes
 * tenían la regla escrita. Las preguntas:
 *
 *  1. En qué estado queda según sus envíos: {@see estadoSegunEnvios()}, {@see estadoSinListo()}
 *     y, para la huella de la versión, {@see estadoParaLaVersion()}.
 *  2. Si está por mandar o mandado en parte: {@see porMandar()} y {@see enParte()}; en una
 *     consulta, {@see soloPorMandar()} y {@see soloEnParte()}.
 *  3. Si la fábrica ya lo tocó: {@see fabricaEmpezo()}.
 *  4. Qué está facturado o en borrador: {@see facturacion()}.
 *  5. Si la sala ya tiene un pedido vigente: {@see yaHayPedidoParaVendedor()},
 *     {@see yaHayPedidoParaOficina()} y sus variantes.
 *  6. Si lo corrige o lo anula el vendedor, y por qué no: {@see vendedorPuedeCorregir()} (la
 *     policy `corregir`) y los avisos de cada pantalla.
 *  7. Si lo corrige o lo anula la oficina, y por qué no: {@see oficinaPuedeCorregir()} (la
 *     policy `corregirEnOficina`), {@see porQueNoCorrigeLaOficina()} y
 *     {@see porQueNoAnulaLaOficina()}; lo que frena a la fábrica por la facturación,
 *     {@see porQueNoDeshaceLaFabrica()}.
 *
 * Lo que usa sin repetirlo: qué estados están por mandar lo nombra
 * {@see EstadoPedidoSala::porMandar()}; que un envío cuente como facturado,
 * {@see PedidoSalaEnvio::estaFacturado()} (sobre `Dte::cuentaComoFacturado()`, que también usa
 * Facturación). Los nombres de siempre (`PedidoSala::estaPorMandar()`, `enParte()`,
 * `fabricaEmpezo()`, el scope `porMandar()` y `FacturarPedido::estado()`) quedan y llaman acá.
 * Los textos que ya tenían su constante la conservan donde estaba (`PedidosSala::EN_FABRICA`,
 * `PedidosOficina::FACTURADO`…): los nombran las pruebas.
 *
 * VARIANTES. Donde hoy dos lugares no dicen lo mismo, se conserva así y cada una lleva su
 * nombre; la parte 3 las une:
 *  - P4: «No mandar lo que falta» de la fábrica cierra con el faltante ({@see estadoSegunEnvios()}
 *    con `cerrar`); la oficina, bajando cada producto a lo mandado, lo borra ({@see PedidosOficina}).
 *  - P5: la oficina que cambia solo la sala de una caja en «Terminados» la deja ahí ({@see PedidosOficina}).
 *  - P6: con un envío facturado, la oficina no toca nada ({@see porQueNoCorrigeLaOficina()});
 *    la fábrica solo deja de tocar ese envío ({@see porQueNoDeshaceLaFabrica()}).
 *  - P7: «ya hay pedido»: al vendedor lo frena «No se trae» y no lo que volvió a la fábrica
 *    ({@see yaHayPedidoParaVendedor()}); a la oficina, a la tienda nueva repetida y al enlazar,
 *    también lo que volvió.
 *  - P8: la oficina corrige el pedido web y le pone sala ({@see oficinaPuedeCorregir()}).
 *  - La insignia «Pedido sacado» del buscador mira solo el día, no el viaje ({@see salasConPedidoDeHoy()}).
 *  - El paso del pedido no mira los envíos ({@see fabricaEmpezoSinMirarEnvios()}).
 *  - Los avisos al vendedor dicen cosas distintas en «Tus pedidos de hoy», al abrir el pedido y
 *    al abrir la sala ({@see porQueNoCorrigeElVendedor()}, {@see porQueNoAbreElVendedor()} y
 *    {@see porQueNoAbreLaSala()}).
 */
final class ReglasPedidoSala
{
    // ══════════════════════════════ 1. el estado según los envíos

    /**
     * La regla única de estado. Con algún envío vigente: «Mandado» si no falta nada o si se
     * cierra; si no, «Mandado en parte». Sin envíos vigentes: «No se trae» si se cierra; si
     * no, «Pendiente». Con `envios` y `lineas.envioLineasVigentes` cargados.
     */
    public static function estadoSegunEnvios(PedidoSala $pedido, bool $cerrar = false): EstadoPedidoSala
    {
        return self::segunEnvios($pedido, $cerrar, mirarLoQueFalta: true);
    }

    /** El estado sin «Terminados»: el listo vuelve al que dicen sus envíos; los demás quedan igual. */
    public static function estadoSinListo(PedidoSala $pedido): EstadoPedidoSala
    {
        return $pedido->estado === EstadoPedidoSala::Listo ? self::estadoSegunEnvios($pedido) : $pedido->estado;
    }

    /**
     * El estado que entra en la huella ({@see PedidoSala::versionProduccion()}): el listo cuenta
     * como el que tenía antes de entrar a «Terminados» (24/11/2026), pendiente sin envíos y en
     * parte con envíos. A diferencia de {@see estadoSinListo()}, no mira lo que falta: la
     * huella se calcula solo con los envíos y las líneas que vinieron cargados.
     */
    public static function estadoParaLaVersion(PedidoSala $pedido): EstadoPedidoSala
    {
        return $pedido->estado === EstadoPedidoSala::Listo ? self::segunEnvios($pedido, cerrar: false, mirarLoQueFalta: false) : $pedido->estado;
    }

    /** Sin `$mirarLoQueFalta`, con envíos vigentes y sin cerrar siempre queda en parte. */
    private static function segunEnvios(PedidoSala $pedido, bool $cerrar, bool $mirarLoQueFalta): EstadoPedidoSala
    {
        if ($pedido->envios->whereNull('anulado_en')->isEmpty()) {
            return $cerrar ? EstadoPedidoSala::NoSeTrae : EstadoPedidoSala::Registrado;
        }

        return $cerrar || ($mirarLoQueFalta && ! $pedido->faltaAlgo()) ? EstadoPedidoSala::Enviado : EstadoPedidoSala::Parcial;
    }

    // ══════════════════════════════ 2. por mandar y en parte

    /** ¿Le falta salir de la fábrica? Pendiente, mandado en parte o en «Terminados». */
    public static function porMandar(PedidoSala $pedido): bool
    {
        return $pedido->estado->porMandar();
    }

    /**
     * Lo mismo, en una consulta.
     *
     * @param  Builder<PedidoSala>  $q
     * @return Builder<PedidoSala>
     */
    public static function soloPorMandar(Builder $q): Builder
    {
        return $q->whereIn('estado', EstadoPedidoSala::valoresPorMandar());
    }

    /**
     * ¿Salió algo y lo que falta va en otro envío? «Mandado en parte», también cuando ese resto
     * ya está en «Terminados» (24/11/2026). Usa los envíos cargados si vinieron.
     */
    public static function enParte(PedidoSala $pedido): bool
    {
        return $pedido->estado === EstadoPedidoSala::Parcial
            || ($pedido->estado === EstadoPedidoSala::Listo && $pedido->envios->whereNull('anulado_en')->isNotEmpty());
    }

    /**
     * Lo mismo, en una consulta («Llegó de pedidos»: espera el resto). Al parcial también le
     * pide un envío vigente: siempre lo tiene.
     *
     * @param  Builder<PedidoSala>  $q
     * @return Builder<PedidoSala>
     */
    public static function soloEnParte(Builder $q): Builder
    {
        return $q->whereIn('estado', [EstadoPedidoSala::Parcial->value, EstadoPedidoSala::Listo->value])
            ->whereHas('envios', fn (Builder $e) => $e->whereNull('anulado_en'));
    }

    // ══════════════════════════════ 3. la fábrica empezó

    /**
     * ¿La fábrica ya lo tocó? Un estado suyo (en parte, en «Terminados», mandado, «No se trae»
     * o que volvió), el armado empezado o algún envío, aunque esté anulado. Anulado no es un
     * estado de la fábrica: cuenta solo si se armó o tuvo envíos.
     *
     * Los envíos se leen de `envios_exists` (withExists) o de la relación, si vinieron. Con
     * `$conCandado`, siempre de la base y con candado compartido: dentro de la transacción ve
     * lo último confirmado aunque la vista de lectura ya se haya abierto (el freno del vendedor
     * al guardar o anular, {@see PedidosSala}).
     */
    public static function fabricaEmpezo(PedidoSala $pedido, bool $conCandado = false): bool
    {
        return self::fabricaEmpezoSinMirarEnvios($pedido)
            || ($conCandado ? $pedido->envios()->sharedLock()->exists() : $pedido->tieneEnvios());
    }

    /**
     * Lo mismo sin mirar los envíos: solo el estado y el armado. Lo usa el paso del pedido
     * ({@see PasoPedido}): un pendiente con un envío ya deshecho sigue «Sacado». La parte 3 las
     * une (el paso del pedido).
     */
    public static function fabricaEmpezoSinMirarEnvios(PedidoSala $pedido): bool
    {
        return ! in_array($pedido->estado, [EstadoPedidoSala::Registrado, EstadoPedidoSala::Anulado], true)
            || $pedido->armando_desde !== null;
    }

    // ══════════════════════════════ 4. facturado o en borrador

    /**
     * Cómo va la facturación del pedido, con `envios.dte` ya cargados (sin consultas): los
     * envíos vigentes por facturar, el CCF en borrador y los CCF ya hechos. Un envío está
     * facturado según {@see PedidoSalaEnvio::estaFacturado()}; el borrador cuenta: ya tiene dueño.
     *
     * @return array{por_facturar: Collection<int, PedidoSalaEnvio>, borrador: ?Dte, facturados: Collection<int, Dte>}
     */
    public static function facturacion(PedidoSala $pedido): array
    {
        $vigentes = $pedido->envios->whereNull('anulado_en');
        $dtes = $vigentes->filter(fn (PedidoSalaEnvio $e) => $e->estaFacturado())
            ->map(fn (PedidoSalaEnvio $e) => $e->dte)->unique('id')->sortBy('id')->values();

        return [
            'por_facturar' => $vigentes->reject(fn (PedidoSalaEnvio $e) => $e->estaFacturado())->values(),
            'borrador' => $dtes->first(fn (Dte $d) => $d->estado === EstadoDte::Borrador),
            'facturados' => $dtes->reject(fn (Dte $d) => $d->estado === EstadoDte::Borrador)->values(),
        ];
    }

    // ══════════════════════════════ 5. ya hay pedido de esa sala

    /**
     * El pedido vigente que frena que el vendedor saque otro en la sala: el de hoy, lo haya
     * sacado quien sea (dos vendedores en la misma sala mandarían dos pedidos a la fábrica), o
     * el del viaje del vendedor que todavía suma pedidos. Con quién lo sacó. Consulta la base.
     *
     * Lo que volvió a la fábrica no frena: quedó cerrado sin entregarse y, si la sala lo
     * quiere, se saca otro (27/11/2026); «No se trae», sí. A la oficina sí la frena lo que
     * volvió ({@see yaHayPedidoParaOficina()}): la parte 3 las une (P7).
     */
    public static function yaHayPedidoParaVendedor(ClienteSucursal $sala, User $usuario): ?PedidoSala
    {
        $persona = PedidosSala::persona($usuario);
        $viajes = app(Viajes::class);
        $viaje = $persona ? $viajes->abierto($persona) : null;
        $viajeId = $viaje !== null && $viajes->sigueSumando($viaje) ? $viaje->id : null;

        return self::vigentes(cuentaLoQueVolvio: false)->where('cliente_sucursal_id', $sala->id)
            ->where(fn (Builder $q) => $q->whereDate('fecha', HoraNegocio::fechaHoy())
                ->when($viajeId, fn (Builder $q) => $q->orWhere('salida_ruta_id', $viajeId)))
            ->with('sacadoPor:id,nombre,user_id')->latest('id')->first();
    }

    /**
     * La insignia «Pedido sacado» del buscador: de estas salas, las que ya tienen un pedido
     * vigente de hoy, sin contar lo que volvió ([sala_id => posición], para `has()`). Consulta
     * la base. Solo mira el día, no el viaje como {@see yaHayPedidoParaVendedor()}: la parte 3
     * las une (la insignia del buscador).
     *
     * @param  iterable<int>  $salaIds
     * @return Collection<int, int>
     */
    public static function salasConPedidoDeHoy(iterable $salaIds): Collection
    {
        return self::vigentes(cuentaLoQueVolvio: false)->whereIn('cliente_sucursal_id', $salaIds)
            ->whereDate('fecha', HoraNegocio::fechaHoy())->pluck('cliente_sucursal_id')->flip();
    }

    /**
     * El pedido vigente que ya tiene la sala que la oficina le pone a otro: de ese mismo día o
     * de su mismo viaje, sin contar el propio. Con quién lo sacó. Consulta la base. Lo que
     * volvió a la fábrica también frena: la parte 3 las une (P7).
     */
    public static function yaHayPedidoParaOficina(PedidoSala $pedido, ClienteSucursal $sala): ?PedidoSala
    {
        return self::vigentes(cuentaLoQueVolvio: true)->where('cliente_sucursal_id', $sala->id)->whereKeyNot($pedido->id)
            ->where(fn (Builder $q) => $q->whereDate('fecha', $pedido->fecha)
                ->when($pedido->salida_ruta_id, fn (Builder $q, $viaje) => $q->orWhere('salida_ruta_id', $viaje)))
            ->with('sacadoPor:id,nombre')->first();
    }

    /**
     * ¿Quien saca el pedido ya sacó hoy el de esa tienda nueva? El doble toque: vigente,
     * todavía sin sala y con el mismo nombre ({@see PedidosSala::nombreTienda()}). Consulta la
     * base. Lo que volvió a la fábrica también cuenta: la parte 3 las une (P7).
     */
    public static function yaHayTiendaNuevaDelVendedor(PersonalRuta $persona, string $nombre): bool
    {
        return self::vigentes(cuentaLoQueVolvio: true)->where('origen', 'sala')->whereNull('cliente_sucursal_id')->where('sacado_por_id', $persona->id)
            ->whereDate('fecha', HoraNegocio::fechaHoy())->pluck('sala_nueva_nombre')
            ->contains(fn (?string $n) => PedidosSala::nombreTienda($n) === PedidosSala::nombreTienda($nombre));
    }

    /**
     * ¿La sala ya tiene otro pedido vigente en el viaje de este? Al enlazar los demás pedidos
     * de una tienda nueva ({@see PedidosSala::enlazarTiendaNueva()}): serían dos pedidos de la
     * sala en el mismo viaje. Sin viaje, no. Consulta la base. Lo que volvió también cuenta,
     * como para la oficina (P7).
     */
    public static function yaHayPedidoEnElViaje(PedidoSala $pedido, ClienteSucursal $sala): bool
    {
        return $pedido->salida_ruta_id !== null && self::vigentes(cuentaLoQueVolvio: true)->where('cliente_sucursal_id', $sala->id)
            ->where('salida_ruta_id', $pedido->salida_ruta_id)->whereKeyNot($pedido->id)->exists();
    }

    /**
     * Los pedidos vigentes (todo menos anulado), con o sin lo que volvió a la fábrica.
     *
     * @return Builder<PedidoSala>
     */
    private static function vigentes(bool $cuentaLoQueVolvio): Builder
    {
        return PedidoSala::vigentes()->when(! $cuentaLoQueVolvio, fn (Builder $q) => $q->where('estado', '!=', EstadoPedidoSala::Volvio->value));
    }

    // ══════════════════════════════ 6. el vendedor

    /**
     * ¿Lo corrige o lo anula el vendedor? Es la policy `corregir` ({@see PedidoSalaPolicy}):
     * mientras siga pendiente, la fábrica no lo haya tocado y su viaje no esté cerrado, solo
     * quien lo sacó (puede sacar pedidos y es su ficha de Rutas activa) y mientras no haya
     * sacado el pedido de otra sala (Melqui, 10/11/2026). Después lo corrige la oficina. Ningún
     * permiso pasa por encima de «lo sacó él». Consulta la base.
     */
    public static function vendedorPuedeCorregir(User $usuario, PedidoSala $pedido): bool
    {
        return $pedido->estaRegistrado()
            && ! self::fabricaEmpezo($pedido)
            && ! ($pedido->salida?->estado->esTerminal() ?? false)
            && $usuario->can('create', PedidoSala::class)
            && self::loSaco($usuario, $pedido)
            && ! self::sacoElSiguiente($pedido);
    }

    /** ¿El usuario es quien sacó el pedido? Su ficha de Rutas activa. Consulta la base. */
    public static function loSaco(User $usuario, PedidoSala $pedido): bool
    {
        return $pedido->sacado_por_id !== null && PersonalRuta::query()
            ->whereKey($pedido->sacado_por_id)->where('user_id', $usuario->id)->where('activo', true)->exists();
    }

    /**
     * ¿Quien lo sacó ya sacó el pedido de otra sala después? Desde ahí el pedido es de la
     * oficina: el vendedor ya no lo corrige ni lo anula (Melqui, 10/11/2026). El siguiente
     * anulado no cuenta. Consulta la base.
     */
    public static function sacoElSiguiente(PedidoSala $pedido): bool
    {
        return $pedido->sacado_por_id !== null && PedidoSala::vigentes()
            ->where('sacado_por_id', $pedido->sacado_por_id)->where('id', '>', $pedido->id)->exists();
    }

    /**
     * Por qué quien lo sacó ya no lo corrige, para decírselo en «Tus pedidos de hoy». Null si
     * no hay un motivo que decir (anulado, o todavía se corrige). Distinto de los avisos al
     * abrir ({@see porQueNoAbreElVendedor()}): la parte 3 las une (los mensajes del vendedor).
     */
    public static function porQueNoCorrigeElVendedor(PedidoSala $pedido): ?string
    {
        return match (true) {
            ! $pedido->estaVigente() => null,
            $pedido->estado === EstadoPedidoSala::Volvio => 'Volvió a la fábrica: si la sala lo quiere, sacá otro pedido.',
            // En «Terminados» (28/11/2026): la caja está terminada allá, todavía no salió.
            $pedido->estado === EstadoPedidoSala::Listo => 'Terminado en la fábrica, espera que lo traigan: si cambió algo, avisá a la oficina.',
            self::fabricaEmpezo($pedido) => 'Ya está en despacho: si cambió algo, avisá a la oficina.',
            self::sacoElSiguiente($pedido) => 'Ya sacaste otro pedido: este lo corrige la oficina.',
            default => null,
        };
    }

    /**
     * Al abrir su pedido para corregirlo (con una pantalla vieja o volviendo de un error al
     * guardar): el aviso en vez del 403, o null y decide la policy. Solo si es suyo y vigente.
     * Acá lo que volvió o está en «Terminados» dice «en despacho», no como en la lista
     * ({@see porQueNoCorrigeElVendedor()}): la parte 3 las une (los mensajes del vendedor).
     */
    public static function porQueNoAbreElVendedor(User $usuario, PedidoSala $pedido): ?string
    {
        if (! $pedido->estaVigente() || ! self::loSaco($usuario, $pedido)) {
            return null;
        }

        return match (true) {
            self::fabricaEmpezo($pedido) => self::enDespacho($pedido->nombreSala()),
            // Ya sacó el de la sala siguiente: desde ahí lo corrige la oficina.
            self::sacoElSiguiente($pedido) => 'Ya sacaste el pedido de otra sala: este lo corrige la oficina.',
            default => null,
        };
    }

    /**
     * La sala ya tiene su pedido ({@see yaHayPedidoParaVendedor()}) y quien la abre no lo puede
     * corregir: el aviso para volver a la búsqueda. Sin «Ya sacaste otro…» ni «Terminado»: la
     * parte 3 las une (los mensajes del vendedor).
     */
    public static function porQueNoAbreLaSala(PedidoSala $sacado, ClienteSucursal $sala): string
    {
        return self::fabricaEmpezo($sacado) ? self::enDespacho($sala->nombre) : 'El pedido de «'.$sala->nombre.'» ya está sacado.';
    }

    private static function enDespacho(string $sala): string
    {
        return 'El pedido de «'.$sala.'» ya está en despacho. Si cambió algo, avisá a la oficina.';
    }

    // ══════════════════════════════ 7. la oficina

    /**
     * ¿Lo corrige (la sala y lo que falta mandar) o lo anula la oficina, con motivo (Melqui,
     * 13/11/2026)? Es la policy `corregirEnOficina` ({@see PedidoSalaPolicy}): quien ve los
     * pedidos y la oficina (`rutas.ver`) y además factura (`dte.gestionar`) o saca pedidos sin
     * ser Jefatura: Facturación, el jefe de vendedores y el administrador. No Jefatura: desde
     * el 26/11/2026 saca sus pedidos, pero los de la oficina no los corrige ni los anula.
     * Tampoco el vendedor ni la PC de pedidos: desde el 28/11/2026 el vendedor tiene
     * `rutas.pedidos.ver` para «Clientes», pero no la oficina. Mientras esté vigente y no haya
     * vuelto a la fábrica (27/11/2026: queda cerrado así y, si la sala lo quiere, se saca otro).
     * Lo facturado y lo ya mandado lo dicen {@see porQueNoCorrigeLaOficina()} y
     * {@see porQueNoAnulaLaOficina()}, con un mensaje claro en vez de un 403. El pedido web
     * también: la parte 3 lo cambia (P8).
     */
    public static function oficinaPuedeCorregir(User $usuario, PedidoSala $pedido): bool
    {
        return $usuario->can('view', $pedido)
            && $usuario->can(PermisoSistema::RutasVer->value)
            && ($usuario->can(PermisoSistema::DteGestionar->value)
                || ($usuario->can(PermisoSistema::RutasPedidosRegistrar->value) && ! $usuario->hasRole(RolSistema::Jefatura->value)))
            && $pedido->estaVigente()
            && $pedido->estado !== EstadoPedidoSala::Volvio;
    }

    /**
     * Por qué la oficina no lo corrige, o null: ya se facturó (un CCF de alguno de sus envíos
     * vigentes: va por nota de crédito) o tiene un CCF en borrador. Con `envios.dte` cargados.
     * Frena todo el pedido, también lo que falta mandar; a la fábrica solo la frena el envío
     * facturado ({@see porQueNoDeshaceLaFabrica()}): la parte 3 las une (P6).
     */
    public static function porQueNoCorrigeLaOficina(PedidoSala $pedido): ?string
    {
        $facturacion = self::facturacion($pedido);

        return match (true) {
            $facturacion['facturados']->isNotEmpty() => PedidosOficina::FACTURADO,
            $facturacion['borrador'] !== null => PedidosOficina::EN_BORRADOR,
            default => null,
        };
    }

    /**
     * Por qué la oficina no lo anula, o null: lo de {@see porQueNoCorrigeLaOficina()} o que ya
     * salió algo (con envíos vigentes se corrige lo que falta). Con `envios.dte` cargados.
     */
    public static function porQueNoAnulaLaOficina(PedidoSala $pedido): ?string
    {
        return self::porQueNoCorrigeLaOficina($pedido)
            ?? ($pedido->envios->whereNull('anulado_en')->isNotEmpty() ? PedidosOficina::CON_ENVIO : null);
    }

    /**
     * Lo que frena a la fábrica por la facturación al deshacer o corregir un envío, o null: ya
     * está en un CCF que cuenta, también en borrador; que avise a la oficina. Solo ese envío:
     * lo demás del pedido lo sigue mandando, cerrando y deshaciendo, mientras la oficina ya no
     * toca nada ({@see porQueNoCorrigeLaOficina()}): la parte 3 las une (P6). Los demás
     * límites del envío (del día, vigente…) los pone {@see PedidoSalaEnvioPolicy}.
     */
    public static function porQueNoDeshaceLaFabrica(PedidoSalaEnvio $envio): ?string
    {
        return $envio->estaFacturado() ? PedidosFabrica::FACTURADO : null;
    }
}
