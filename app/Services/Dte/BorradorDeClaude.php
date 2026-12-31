<?php

namespace App\Services\Dte;

use App\Enums\CondicionPago;
use App\Enums\EstadoDte;
use App\Enums\OrigenPedidoSala;
use App\Enums\TipoCliente;
use App\Enums\TipoDte;
use App\Exceptions\Dte\OrdenCompraRequeridaException;
use App\Exceptions\Dte\PuntoVentaPredeterminadoInvalidoException;
use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\Dte;
use App\Models\DteLinea;
use App\Models\OrdenCompraRecibida;
use App\Models\PedidoSala;
use App\Models\PedidoSalaEnvio;
use App\Models\Producto;
use App\Services\Ppq\OrdenCompraParser;
use App\Support\Dinero;
use App\Support\Dte\ComparacionOrdenCompra;
use App\Support\Dte\CondicionOperacion;
use App\Support\Dte\OrdenProductosOc;
use App\Support\Dte\ReglaOrdenCompra;
use App\Support\Dte\ResuelveEmisorUnico;
use App\Support\HoraNegocio;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Claude deja un crédito fiscal en BORRADOR con lo que el dueño le escribió desde el celular.
 * Lo revisa y lo emite una persona en la pantalla: acá nada genera, firma, transmite,
 * invalida, edita ni borra.
 *
 * O queda completo o no queda nada. Quién es el cliente, la sala y cada producto lo decide el
 * sistema con las palabras del dueño: si no queda uno solo, o algo no calza, no se crea nada
 * y se dice qué preguntar. El borrador lo arma {@see DteBorradorService}, igual que la
 * pantalla: el precio, el descuento, la condición y la retención salen de ahí.
 *
 * Los frenos contra facturar dos veces ({@see frenarSiYaHayOtro()}) no tienen atajo: quien
 * pide es un programa, y lo podría usar solo al reintentar. Esos casos van por la pantalla.
 *
 * ╔══════════════════════════════════════════════════════════════════════════════════╗
 * ║ LA BITÁCORA `claude` ES ESTADO OPERATIVO: NO SE DEPURA.                          ║
 * ║ Ahí está la huella con la que un pedido repetido devuelve el mismo borrador, y   ║
 * ║ la única señal de que lo dejó Claude (`created_by` queda vacío: no se inventa un ║
 * ║ usuario). Si se borra, el pedido se puede duplicar, el tope de borradores        ║
 * ║ abiertos deja de contar y el aviso de la ficha desaparece.                       ║
 * ║ Hoy nada depura `activity_log` (ni tarea programada ni `activitylog:clean`).     ║
 * ║ Quien agregue una limpieza tiene que excluir `log_name = 'claude'`.              ║
 * ╚══════════════════════════════════════════════════════════════════════════════════╝
 *
 * @phpstan-type Pregunta array{campo: string, pregunta: string, opciones: list<array{valor: string, texto: string}>}
 * @phpstan-type Respuesta array{estado: string, texto: string, enlace: ?string, preguntas: list<Pregunta>}
 * @phpstan-type Linea array{producto: Producto, cantidad: int, origen: string}
 */
class BorradorDeClaude
{
    public const BITACORA = 'claude';

    public const DEJADO = 'Claude dejó este borrador.';

    private const MAXIMO_OPCIONES = 6;

    /** Borradores de Claude sin emitir a la vez: si un correo o un PDF lo engañara, no pasa de acá. */
    private const MAXIMO_ABIERTOS = 5;

    /** Lo que se dice al pedir y no ayuda a encontrar nada: «pa la sala de Lourdes». */
    private const NO_CUENTAN = ['de', 'd', 'del', 'la', 'las', 'el', 'los', 'y', 'con', 'para', 'pa', 'sala'];

    /** De dónde salió el precio ({@see PrecioProductoResolver::resolverConOrigen()}). */
    private const ORIGENES = ['sucursal' => 'precio de la sala', 'cliente' => 'precio del cliente', 'general' => 'precio general'];

    public function __construct(
        private readonly DteBorradorService $borradores,
        private readonly PrecioProductoResolver $precios,
        private readonly ValidacionPreJsonService $validacion,
        private readonly CopiaDeAceptadoTardio $copias,
    ) {}

    /**
     * @param  array<string, mixed>  $pedido  ya validado por BorradorClaudeRequest
     * @return Respuesta
     */
    public function dejar(array $pedido): array
    {
        try {
            $preguntas = [];
            $venta = $this->preparar($pedido, $preguntas);

            return $preguntas !== []
                ? self::falta($preguntas)
                : DB::transaction(fn () => $this->crear($venta, (string) $pedido['mensaje']), 3);
        } catch (ValidationException $e) {
            return self::falta(self::preguntasDe($e->errors()), $e->redirectTo);
        } catch (OrdenCompraRequeridaException $e) {
            return self::falta([self::pregunta('orden_compra', $e->getMessage())]);
        } catch (Throwable $e) {
            report($e);

            return self::falta([self::pregunta('sistema',
                'El sistema tuvo un problema. No quedó nada guardado: probá en un rato y, si sigue, hacelo por la pantalla.')]);
        }
    }

    /**
     * Los errores de validación como preguntas, cada una en el campo del pedido que corresponde.
     *
     * @param  array<string, array<int, string>>  $errores
     * @return list<Pregunta>
     */
    public static function preguntasDe(array $errores): array
    {
        $preguntas = [];
        foreach ($errores as $clave => $mensajes) {
            $campo = match (true) {
                preg_match('/^productos\.\d+/', $clave, $m) === 1 => $m[0],
                $clave === 'productos' => 'productos.0',
                in_array($clave, ['cliente', 'sala', 'orden_compra', 'duplicado', 'fabrica', 'datos'], true) => $clave,
                default => 'sistema',
            };
            foreach ($mensajes as $mensaje) {
                $preguntas[] = self::pregunta($campo, $mensaje);
            }
        }

        return $preguntas;
    }

    /**
     * La respuesta de «no se creó nada», con todo lo que hay que preguntar o corregir.
     *
     * @param  list<Pregunta>  $preguntas
     * @return Respuesta
     */
    public static function falta(array $preguntas, ?string $enlace = null): array
    {
        $partes = array_map(fn (array $p, int $i) => ($i + 1).') '.$p['pregunta']
            .($p['opciones'] === [] ? '' : ' '.implode(' / ', array_column($p['opciones'], 'texto')).'.'), $preguntas, array_keys($preguntas));

        return ['estado' => 'falta', 'texto' => 'No lo hice todavía. '.implode(' ', $partes), 'enlace' => $enlace, 'preguntas' => $preguntas];
    }

    /**
     * @param  list<array{valor: string, texto: string}>  $opciones
     * @return Pregunta
     */
    public static function pregunta(string $campo, string $pregunta, array $opciones = []): array
    {
        return ['campo' => $campo, 'pregunta' => $pregunta, 'opciones' => $opciones];
    }

    /**
     * Busca al cliente, la sala y los productos con las palabras del dueño. Cada duda va a
     * `$preguntas`; si no queda ninguna, lo que devuelve alcanza para crear el borrador.
     *
     * @param  array<string, mixed>  $pedido
     * @param  list<Pregunta>  $preguntas
     * @return array{cliente: ?Cliente, sala: ?ClienteSucursal, orden: ?string, emisor: array{establecimiento_id: mixed, punto_venta_id: mixed}, lineas: array<int, Linea>}
     */
    private function preparar(array $pedido, array &$preguntas): array
    {
        $cliente = $this->cliente((string) $pedido['cliente'], $preguntas);
        $sala = $cliente === null ? null : $this->sala($cliente, trim((string) ($pedido['sala'] ?? '')), $preguntas);
        // Sin saber para quién es, ni el precio ni la orden se pueden revisar todavía.
        $paraQuien = $preguntas === [] ? $cliente : null;
        $lineas = $this->lineas(array_values($pedido['productos']), $paraQuien, $sala, $preguntas);
        $orden = trim((string) ($pedido['orden_compra'] ?? ''));
        // Donde la orden se exige es un número: con signos entre el mes, la sala, los dos ceros y
        // el pedido se busca y se guarda limpia. Lo que venga después no: «…990/1» sería otra orden.
        if ($paraQuien !== null && ReglaOrdenCompra::requerida($paraQuien, $sala) && preg_match('/^\W*(?:\d\W*){8}(?:00\W*)?\d+\W*$/u', $orden) === 1) {
            $orden = self::ordenLimpia($orden);
        }
        $orden = $orden === '' ? null : $orden;
        if ($paraQuien !== null) {
            $this->revisarOrden($orden, $paraQuien, $sala, $preguntas);
        }

        return ['cliente' => $cliente, 'sala' => $sala, 'orden' => $orden, 'emisor' => $this->emisor($preguntas), 'lineas' => $lineas];
    }

    /** @param  list<Pregunta>  $preguntas */
    private function cliente(string $dicho, array &$preguntas): ?Cliente
    {
        return $this->buscar('cliente', 'cliente', $dicho, Cliente::query()->orderBy('nombre')->orderBy('id')->get(),
            codigos: fn (Cliente $c) => [$c->num_documento, $c->nrc],
            nombres: fn (Cliente $c) => [$c->nombre, $c->nombre_comercial],
            impedimento: fn (Cliente $c) => match (true) {
                ! $c->activo => 'está inactivo en Clientes',
                $c->getAttribute('tipo_cliente') !== TipoCliente::Contribuyente => 'no es contribuyente: no lleva crédito fiscal',
                default => null,
            },
            opcion: self::nombreCliente(...),
            noHay: 'un cliente activo y contribuyente que se llame «'.$dicho.'».',
            cargar: 'Revisá el nombre o cargalo en Clientes. Si es el nombre de una sala, decime también de qué cliente es.',
            preguntas: $preguntas);
    }

    /** @param  list<Pregunta>  $preguntas */
    private function sala(Cliente $cliente, string $dicho, array &$preguntas): ?ClienteSucursal
    {
        $salas = ClienteSucursal::query()->where('cliente_id', $cliente->id)->orderBy('nombre')->orderBy('id')->get();
        $impedimento = fn (ClienteSucursal $s) => match (true) {
            ! $s->activo => 'está inactiva en la ficha del cliente',
            $s->permite_ccf === false => 'no permite crédito fiscal',
            default => null,
        };
        $opcion = fn (ClienteSucursal $s) => $s->nombre.(filled($s->codigo) ? ' ('.$s->codigo.')' : '');

        if ($dicho === '') {
            // Solo el cliente que no tiene salas se factura sin sala.
            if ($salas->contains('activo', true)) {
                $preguntas[] = self::cual('sala', '¿Para qué sala de '.$cliente->nombre.'?', 'sala',
                    $salas->filter(fn (ClienteSucursal $s) => $impedimento($s) === null), $opcion);
            }

            return null;
        }

        return $this->buscar('sala', 'sala', $dicho, $salas,
            codigos: fn (ClienteSucursal $s) => [$s->codigo],
            nombres: fn (ClienteSucursal $s) => [$s->nombre],
            impedimento: $impedimento,
            opcion: $opcion,
            noHay: 'una sala activa de '.$cliente->nombre.' que se llame «'.$dicho.'».',
            cargar: 'Revisá el nombre o cargala en la ficha del cliente.',
            preguntas: $preguntas);
    }

    /**
     * @param  list<array<string, mixed>>  $pedidos
     * @param  list<Pregunta>  $preguntas
     * @return array<int, Linea> por producto
     */
    private function lineas(array $pedidos, ?Cliente $cliente, ?ClienteSucursal $sala, array &$preguntas): array
    {
        $productos = Producto::query()->orderBy('nombre')->orderBy('id')->get();
        $lineas = [];
        foreach ($pedidos as $i => $pedido) {
            $dicho = (string) $pedido['producto'];
            $producto = $this->buscar('producto', 'productos.'.$i, $dicho, $productos,
                codigos: fn (Producto $p) => [$p->codigo, $p->codigo_barra],
                nombres: fn (Producto $p) => [$p->nombre],
                impedimento: fn (Producto $p) => $p->activo ? null : 'está inactivo en Productos',
                opcion: fn (Producto $p) => $p->nombre.' ('.$p->codigo.')',
                noHay: 'un producto activo que se llame «'.$dicho.'».',
                cargar: 'Revisá el nombre o cargalo en Productos.',
                preguntas: $preguntas);
            if ($producto === null) {
                continue;
            }
            if (isset($lineas[$producto->id])) {
                $preguntas[] = self::pregunta('productos.'.$i, '«'.$producto->nombre.'» viene dos veces. ¿Cuántos son en total?');

                continue;
            }
            $precio = $this->precios->resolverConOrigen($producto, $cliente?->id, $sala?->id);
            $lineas[$producto->id] = ['producto' => $producto, 'cantidad' => (int) $pedido['cantidad'], 'origen' => $precio['origen']];
            if ($cliente !== null && ($problema = self::problemaDePrecio($producto, $precio, $pedido['precio'] ?? null)) !== null) {
                $preguntas[] = self::pregunta('productos.'.$i, $problema);
            }
        }

        return $lineas;
    }

    /**
     * El precio lo pone siempre el sistema. El que se dijo solo se compara, con todos sus
     * decimales: 1.0375 se ve como 1.04 en el panel y no son el mismo.
     *
     * @param  array{precio: ?string, origen: string}  $precio
     */
    private static function problemaDePrecio(Producto $producto, array $precio, string|int|float|null $dicho): ?string
    {
        if ($precio['precio'] === null || ! is_numeric($precio['precio']) || Dinero::comparar($precio['precio'], '0') <= 0) {
            return '«'.$producto->nombre.'» no tiene precio para este cliente. Cargalo en Productos y volvé a pedirlo.';
        }
        if ($dicho === null || Dinero::comparar($dicho, $precio['precio']) === 0) {
            return null;
        }

        return 'Dijiste $'.Dinero::precio(Dinero::de($dicho)).' para «'.$producto->nombre.'» y en el sistema está a $'.Dinero::precio($precio['precio'])
            .' sin IVA ('.self::ORIGENES[$precio['origen']].'). ¿Va con el del sistema? Si cambió, cargalo primero en Productos.';
    }

    /**
     * La orden que falta (con las del correo de esa sala para elegir) o que no cuadra. Un
     * borrador de Claude no nace con ninguno de los avisos que la pantalla deja pasar.
     *
     * @param  list<Pregunta>  $preguntas
     */
    private function revisarOrden(?string $orden, Cliente $cliente, ?ClienteSucursal $sala, array &$preguntas): void
    {
        if ($orden === null && ReglaOrdenCompra::requerida($cliente, $sala)) {
            $delCorreo = $this->delCorreoSinFacturar($cliente, $sala)->take(self::MAXIMO_OPCIONES)
                ->map(fn (array $o) => ['valor' => $o['numero'], 'texto' => implode(' · ', array_filter([$o['numero'], $o['detalle']]))])->all();
            $preguntas[] = self::pregunta('orden_compra', $delCorreo === []
                ? '¿Qué orden de compra lleva? No hay ninguna del correo sin facturar para '.($sala === null ? 'este cliente' : 'esta sala').'.'
                : '¿Qué orden de compra lleva? Del correo hay sin facturar:', $delCorreo);
        }

        $dte = new Dte(['tipo_dte' => TipoDte::CreditoFiscal->value, 'estado' => EstadoDte::Borrador->value, 'numero_orden_compra' => $orden]);
        $dte->setRelation('cliente', $cliente)->setRelation('clienteSucursal', $sala);
        // Solo el número: sus productos se comparan con el borrador ya hecho ({@see avisoDeLaOrden()}).
        foreach (ReglaOrdenCompra::avisosDeForma($dte) as $aviso) {
            $preguntas[] = self::pregunta('orden_compra', $aviso.' Si está bien así, hacelo por la pantalla.');
        }
    }

    /**
     * @param  list<Pregunta>  $preguntas
     * @return array{establecimiento_id: mixed, punto_venta_id: mixed}
     */
    private function emisor(array &$preguntas): array
    {
        try {
            $emisor = ResuelveEmisorUnico::resolver(null, null);
            $problema = blank($emisor['establecimiento_id']) || blank($emisor['punto_venta_id'])
                ? 'No se sabe con qué punto de venta facturar: hay que dejar uno solo activo o elegir el predeterminado.' : null;
        } catch (PuntoVentaPredeterminadoInvalidoException $e) {
            $emisor = ['establecimiento_id' => null, 'punto_venta_id' => null];
            $problema = $e->getMessage();
        }
        if ($problema !== null) {
            $preguntas[] = self::pregunta('sistema', $problema);
        }

        return $emisor;
    }

    /**
     * El único que calza con lo que se dijo, o null y la pregunta. Primero lo exacto (la
     * referencia de una opción, un código o el nombre completo) y, si no hay, todas las
     * palabras dentro del nombre. Lo que se nombró y no se puede usar no deja lugar a uno
     * parecido: se dice por qué. Lo que solo se parece se ofrece y nunca se elige: «coco» no
     * es «Cocoa».
     *
     * @template T of Model
     *
     * @param  Collection<int, T>  $todos
     * @param  Closure(T): list<?string>  $codigos
     * @param  Closure(T): list<?string>  $nombres
     * @param  Closure(T): ?string  $impedimento  por qué no se puede usar; null si se puede
     * @param  Closure(T): string  $opcion
     * @param  list<Pregunta>  $preguntas
     * @return T|null
     */
    private function buscar(string $tipo, string $campo, string $dicho, Collection $todos, Closure $codigos, Closure $nombres, Closure $impedimento, Closure $opcion, string $noHay, string $cargar, array &$preguntas): ?Model
    {
        $dichas = [];
        if (preg_match('/^'.$tipo.':(\d+)$/', trim($dicho), $m) === 1) {
            $hallados = $todos->where('id', (int) $m[1]);
        } else {
            $codigo = self::codigo($dicho);
            $palabras = self::palabras($dicho);
            $dichas = array_diff($palabras, self::NO_CUENTAN);
            $hallados = $todos->filter(fn (Model $x) => ($codigo !== '' && in_array($codigo, array_map(self::codigo(...), $codigos($x)), true))
                || ($palabras !== [] && in_array($palabras, array_map(self::palabras(...), $nombres($x)), true)));
            if ($hallados->isEmpty()) {
                $hallados = $todos->filter(fn (Model $x) => self::contiene(self::palabras(implode(' ', $nombres($x))), $dichas, enteras: true));
            }
        }

        $sirven = $hallados->filter(fn (Model $x) => $impedimento($x) === null)->values();
        if ($sirven->count() === 1) {
            return $sirven->first();
        }

        $usables = $todos->filter(fn (Model $x) => $impedimento($x) === null);
        $comparte = fn (Model $x): int => self::cuantasComparte(self::palabras(implode(' ', $nombres($x))), $codigos($x), $dichas);
        $comparten = $usables->filter(fn (Model $x) => $comparte($x) > 0)->sortByDesc($comparte);
        $empiezan = $usables->filter(fn (Model $x) => self::contiene(self::palabras(implode(' ', $nombres($x))), $dichas, enteras: false));
        $preguntas[] = match (true) {
            $sirven->isNotEmpty() => self::cual($campo, '¿Cuál «'.$dicho.'»?', $tipo, $sirven, $opcion),
            $hallados->isNotEmpty() => self::pregunta($campo, '«'.$opcion($hallados->first()).'» '.$impedimento($hallados->first()).'.'),
            $empiezan->isNotEmpty() => self::cual($campo, '¿Cuál «'.$dicho.'»?', $tipo, $empiezan, $opcion),
            $comparten->isNotEmpty() => self::cual($campo, 'No encontré '.$noHay.' ¿Es alguna de estas opciones?', $tipo, $comparten, $opcion),
            default => self::pregunta($campo, 'No encontré '.$noHay.' '.$cargar),
        };

        return null;
    }

    /**
     * Una pregunta con opciones para elegir; el `valor` de la elegida vuelve en el mismo campo.
     *
     * @template T of Model
     *
     * @param  Collection<int, T>  $entre
     * @param  Closure(T): string  $opcion
     * @return Pregunta
     */
    private static function cual(string $campo, string $pregunta, string $tipo, Collection $entre, Closure $opcion): array
    {
        $sobran = $entre->count() > self::MAXIMO_OPCIONES ? ' Son '.$entre->count().'; acá van '.self::MAXIMO_OPCIONES
            .'. Si no es ninguna, decime el nombre más completo o el código.' : '';

        return self::pregunta($campo, $pregunta.$sobran, $entre->take(self::MAXIMO_OPCIONES)->values()
            ->map(fn (Model $x) => ['valor' => $tipo.':'.$x->getKey(), 'texto' => $opcion($x)])->all());
    }

    /** Un código sin espacios, guiones ni ceros a la izquierda: «0614-010101-101-1», «0960» o «960». */
    private static function codigo(?string $valor): string
    {
        return ltrim((string) preg_replace('/[\s-]+/', '', Str::lower((string) $valor)), '0');
    }

    /**
     * Las palabras de un nombre, sin tildes ni signos: «S.A.» es «sa» y «100g» es «100» y «g».
     *
     * @return list<string>
     */
    private static function palabras(?string $texto): array
    {
        $texto = (string) preg_replace('/\.(?!\d)|\'/', '', Str::lower(Str::ascii((string) $texto)));

        return preg_split('/[^a-z0-9]+|(?<=\d)(?=[a-z])|(?<=[a-z])(?=\d)/', $texto, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * ¿Está todo lo que se dijo en el nombre? Con la palabra entera, en singular o plural, o
     * solo con su comienzo. Un número tiene que ser el mismo: «100 g» no es «1000 g».
     *
     * @param  list<string>  $nombre
     * @param  array<int, string>  $dichas
     */
    private static function contiene(array $nombre, array $dichas, bool $enteras): bool
    {
        return $dichas !== [] && collect($dichas)->every(fn (string $d) => collect($nombre)->contains(fn (string $n) => $enteras || ctype_digit($d)
            ? array_intersect(self::formas($d), self::formas($n)) !== []
            : Str::startsWith($n, self::formas($d))));
    }

    /**
     * La palabra y su singular, si está en plural: «cocos» también es «coco», y «turrones», «turron».
     *
     * @return list<string>
     */
    private static function formas(string $palabra): array
    {
        return [$palabra, (string) preg_replace('/(?<=[a-z]{3})s$/', '', $palabra), (string) preg_replace('/(?<=[a-z]{3})es$/', '', $palabra)];
    }

    /**
     * Cuántas de las palabras que se dijeron tiene en el nombre o son su código. Un número que
     * no es el código, o una palabra de una o dos letras, no hacen parecido a nadie: con
     * «100 g» saldría medio catálogo.
     *
     * @param  list<string>  $nombre
     * @param  list<?string>  $codigos
     * @param  array<int, string>  $dichas
     */
    private static function cuantasComparte(array $nombre, array $codigos, array $dichas): int
    {
        $propios = array_filter(array_map(self::codigo(...), $codigos));

        return count(array_filter($dichas, fn (string $d) => in_array(self::codigo($d), $propios, true)
            || (strlen($d) > 2 && ! ctype_digit($d) && self::contiene($nombre, [$d], enteras: false))));
    }

    /**
     * @param  array{cliente: ?Cliente, sala: ?ClienteSucursal, orden: ?string, emisor: array{establecimiento_id: mixed, punto_venta_id: mixed}, lineas: array<int, Linea>}  $venta
     * @return Respuesta
     */
    private function crear(array $venta, string $mensaje): array
    {
        ['sala' => $sala, 'orden' => $orden, 'emisor' => $emisor, 'lineas' => $lineas] = $venta;
        // El candado va PRIMERO: en MySQL la primera lectura común fija la foto de la
        // transacción, y el que esperó no vería el borrador que el otro pedido recién dejó.
        $cliente = Cliente::query()->whereKey($venta['cliente']->id)->lockForUpdate()->firstOrFail();

        $cantidades = array_map(fn (array $l) => $l['cantidad'], $lineas);
        ksort($cantidades);
        $huella = hash('sha256', (string) json_encode([$cliente->id, $sala?->id, $orden, $cantidades]));
        if (($hecho = $this->yaHecho($huella)) !== null) {
            $enBorrador = $hecho->esEditable();

            return $this->listo('ya_estaba', [
                'Ese ya estaba hecho y '.($enBorrador ? 'sigue en borrador' : 'está '.Str::lower($hecho->getAttribute('estado')->label())).'.',
                // Otra vez los avisos: la primera respuesta se pudo perder en un corte.
                ...($enBorrador ? $hecho->marcaDeClaude?->getExtraProperty('avisos') ?? [] : []),
                ...$this->resumen($hecho),
                'Si es otra venta, hacela por la pantalla.',
                ...($enBorrador ? ['Si es esta, falta revisarlo y emitirlo.'] : []),
            ], $hecho);
        }
        $this->frenarSiYaHayOtro($cliente, $sala, $orden);
        $deHoy = $this->ccfDeLaSala($cliente, $sala)->cuentaComoFacturado()->whereDate('fecha_emision', HoraNegocio::fechaHoy())
            ->where('estado', '!=', EstadoDte::Borrador->value)->latest('id')->first();
        // Lo que ya salió de la fábrica frena; un pedido sin mandar puede ser otra venta: se avisa.
        $porMandar = $sala !== null && PedidoSala::query()->porMandar()->where('origen', OrigenPedidoSala::Sala->value)
            ->where('cliente_sucursal_id', $sala->id)->exists();
        // Con otra orden no frena, pero puede ser la misma venta con la orden mal dictada.
        $igual = $this->ccfDeLaSala($cliente, $sala)->where('estado', EstadoDte::Borrador->value)->with('lineas')->latest('id')->get()
            ->first(fn (Dte $d) => $d->lineas->pluck('cantidad', 'producto_id')->map(fn ($cantidad) => (int) $cantidad)->sortKeys()->all() === $cantidades);

        $dte = $this->borradores->crearBorrador([
            'tipo_dte' => TipoDte::CreditoFiscal->value,
            'cliente_id' => $cliente->id,
            'cliente_sucursal_id' => $sala?->id,
            'establecimiento_id' => $emisor['establecimiento_id'],
            'punto_venta_id' => $emisor['punto_venta_id'],
            'condicion_operacion' => CondicionOperacion::para($cliente, $sala),
            'numero_orden_compra' => $orden,
        ]);
        foreach (OrdenProductosOc::ordenar(collect($lineas), fn (array $l) => $l['producto']) as $linea) {
            $this->borradores->establecerCantidadProducto($dte, $linea['producto'], $linea['cantidad']);
        }
        $dte->refresh();

        // Lo que en la pantalla recién se sabe al generar: acá frena antes.
        if (($problemas = $this->validacion->problemasDeDatos($dte)) !== []) {
            $deSuFicha = array_key_last(array_filter($problemas, fn (string $p) => Str::contains($p, ['receptor', 'sala de entrega'])));
            // Los mensajes son los de la emisión: acá se leen en el celular, sin catálogos ni «receptor».
            $problemas = (array) preg_replace(['/ ?\(CAT-\d+\)/', '/\breceptor\b/'], ['', 'cliente'], $problemas);
            if ($deSuFicha !== null) {
                $problemas[$deSuFicha] .= ' Eso se carga en la ficha del cliente, en Clientes.';
            }
            self::frenar('datos', $problemas, $deSuFicha === null ? null : self::enlace('clientes.show', $cliente));
        }

        // Antes del resumen: al final, en el celular, se pierden. Quedan también en la bitácora,
        // para que los vea en la ficha quien lo emita.
        $avisos = array_values(array_filter([
            $igual === null ? null : 'Ojo: ya hay otro borrador para '.($sala === null ? 'este cliente' : 'esta sala').' con los mismos productos y cantidades, con la orden '.$igual->numero_orden_compra
                .'. Si es la misma venta, hay que eliminar el que sobra en la lista de Facturación y no emitir los dos.'.self::siEsAjeno($igual),
            $deHoy === null ? null : 'Ojo: hoy ya salió '.self::nombre($deHoy).' para '.($sala === null ? 'este cliente' : 'esta sala').'.',
            $porMandar ? 'Ojo: la sala tiene un pedido que la fábrica todavía no mandó; si es esta misma venta, facturalo cuando llegue y no emitas este.' : null,
            $this->avisoDeLaOrden($dte, $cliente, $sala),
        ]));

        $marca = activity(self::BITACORA)->performedOn($dte)->withProperties([
            'huella' => $huella,
            'mensaje' => $mensaje,
            'avisos' => $avisos,
            'orden_compra' => $orden,
            'productos' => array_values(array_map(fn (array $l) => ['producto_id' => $l['producto']->id, 'cantidad' => $l['cantidad']], $lineas)),
            'total' => $dte->total_pagar,
        ])->log(self::DEJADO);
        if ($marca === null) {
            throw new RuntimeException('La bitácora está apagada: sin ella no se reconoce un pedido repetido de Claude.');
        }

        return $this->listo('hecho', [
            'Ya está el borrador.',
            ...$avisos,
            ...$this->resumen($dte, array_map(fn (array $l) => $l['origen'], $lineas)),
            'Revisalo y emitilo vos.',
        ], $dte);
    }

    /**
     * Lo que no cuadra entre el borrador y las órdenes que se leyeron del correo: los productos
     * de esa orden (o su monto, si no se pudieron leer) o, si no está, que la sala tenga otra sin
     * facturar. Solo avisa: lo dictado puede estar bien y ser la orden la que cambió, la que
     * todavía no llegó o la que no se pudo leer. Al emitirlo, la pantalla sí lo pide confirmar.
     */
    private function avisoDeLaOrden(Dte $dte, Cliente $cliente, ?ClienteSucursal $sala): ?string
    {
        if (blank($dte->numero_orden_compra)) {
            return null;
        }
        if (($recibida = OrdenCompraRecibida::deCcf($dte)) !== null) {
            $comparacion = ReglaOrdenCompra::comparacion($dte);
            if ($comparacion !== null && $comparacion->estado !== ComparacionOrdenCompra::SIN_LEER) {
                return $comparacion->estado === ComparacionOrdenCompra::IGUAL ? null : 'Ojo: '.Str::lcfirst(implode(' ', $comparacion->avisos('borrador')));
            }

            return $recibida->total === null || self::cuadraElTotal((string) $recibida->total, $dte) ? null
                : 'Ojo: la orden que llegó por correo suma $'.number_format((float) $recibida->total, 2).' y este borrador $'.number_format((float) $dte->subtotal, 2)
                    .', los dos sin IVA y antes del descuento. Revisá los productos, las cantidades y los precios.';
        }

        // La misma con un cero de más o de menos; si no, la que más se parece y, si empatan, la más nueva.
        $pendientes = $this->delCorreoSinFacturar($cliente, $sala, $dte)
            ->sortBy(fn (array $o) => self::mismaOrden($dte->numero_orden_compra, $o['numero']) ? 0
                : levenshtein(self::ordenLimpia($dte->numero_orden_compra), $o['numero']));
        if ($pendientes->isEmpty()) {
            return null;
        }
        ['numero' => $numero, 'detalle' => $detalle] = $pendientes->first();

        return 'Ojo: la orden '.$dte->numero_orden_compra.' no está entre las que se pudieron leer del correo. De esta sala está sin facturar la '.$numero
            .($detalle === '' ? '' : ' ('.Str::lcfirst($detalle).')').($pendientes->count() === 1 ? '' : ' y '.($pendientes->count() - 1).' más').'. Si está mal dictada, hay que eliminar este borrador en la lista de Facturación y hacerlo de nuevo.';
    }

    /**
     * Las órdenes del correo de esa sala sin facturar, de la más nueva a la más vieja. La lista
     * de la pantalla compara el número exacto: acá tampoco va la que ya está en un CCF escrita
     * distinto, sin contar a `$salvo`, el borrador recién hecho.
     *
     * @return Collection<int, array{numero: string, detalle: string}>
     */
    private function delCorreoSinFacturar(Cliente $cliente, ?ClienteSucursal $sala, ?Dte $salvo = null): Collection
    {
        return collect($sala === null ? [] : OrdenCompraRecibida::pendientesPorSucursal()[$sala->id] ?? [])
            ->reject(fn (array $o) => ($usada = $this->ccfConLaOrden($cliente, $o['numero'])) !== null && ! $usada->is($salvo))->values();
    }

    /**
     * El total de la orden es la suma de sus renglones, sin IVA y antes del descuento general
     * ({@see OrdenCompraParser}): en el CCF eso es el subtotal. El CCF redondea cada renglón a
     * centavos y la orden puede venir sumada sin redondear: se perdona medio centavo por
     * renglón, siempre que no alcance para tapar una unidad del producto más barato.
     */
    private static function cuadraElTotal(string $total, Dte $dte): bool
    {
        $diferencia = ltrim(Dinero::restar($total, $dte->subtotal), '-');

        return Dinero::comparar($diferencia, Dinero::multiplicar('0.005', $dte->lineas->count())) <= 0
            && Dinero::comparar($diferencia, Dinero::dividir($dte->lineas->min('precio_unitario'), 2)) < 0;
    }

    /**
     * El documento que vale por este mismo pedido, hecho en las últimas 24 horas: el que dejó
     * Claude o, si lo rechazaron, la copia con la que se rehízo (y la copia de esa).
     */
    private function yaHecho(string $huella): ?Dte
    {
        $documentos = Dte::query()->ambienteOperativoActual()
            ->whereHas('marcaDeClaude', fn (Builder $m) => $m->where('properties->huella', $huella)->where('created_at', '>=', now()->subDay()))
            ->latest('id')->get();
        while ($documentos->isNotEmpty()) {
            if (($vale = $documentos->first(fn (Dte $d) => $d->sigueFacturado())) !== null) {
                return $vale;
            }
            // Una copia siempre es más nueva que su original: así termina seguro.
            $documentos = $documentos->flatMap(fn (Dte $d) => $this->copias->copiasDe($d)->where('id', '>', $d->id));
        }

        return null;
    }

    /**
     * Lo que frena un borrador nuevo porque puede ser la misma venta. Cada uno manda a donde
     * se resuelve, con el enlace.
     *
     * @throws ValidationException
     */
    private function frenarSiYaHayOtro(Cliente $cliente, ?ClienteSucursal $sala, ?string $orden): void
    {
        if (Dte::query()->ambienteOperativoActual()->where('estado', EstadoDte::Borrador->value)->has('marcaDeClaude')->count() >= self::MAXIMO_ABIERTOS) {
            self::frenar('sistema', 'Ya hay '.self::MAXIMO_ABIERTOS.' borradores de Claude sin emitir. Emití o eliminá alguno en Facturación y volvé a pedirlo.',
                self::enlace('facturacion.index', ['estado' => EstadoDte::Borrador->value]));
        }

        if ($orden !== null && ($usada = $this->ccfConLaOrden($cliente, $orden)) !== null) {
            $escrita = self::ordenLimpia($usada->numero_orden_compra) === self::ordenLimpia($orden) ? '' : ', escrita «'.$usada->numero_orden_compra.'»';
            self::frenar('orden_compra', 'La orden '.$orden.' ya está en '.self::nombre($usada).$escrita.'. '
                .($usada->esEditable() ? 'Revisalo antes de facturarla otra vez. Si es esta misma venta, corregilo con «Editar».'
                    : 'Si es otra entrega, lleva su propia orden: volvé a pedirlo con el número que viene en ella.')
                .($usada->esEditable() && $escrita !== '' ? ' La orden no se edita: si la de ese borrador está mal, eliminalo en la lista de Facturación y volvé a pedirlo.'.self::siEsAjeno($usada) : ''), self::ficha($usada));
        }

        // Dos órdenes distintas son dos ventas; sin las dos no se sabe.
        $abierto = $this->ccfDeLaSala($cliente, $sala)->where('estado', EstadoDte::Borrador->value)->latest('id')->get()
            ->first(fn (Dte $d) => $orden === null || blank($d->numero_orden_compra) || self::mismaOrden($d->numero_orden_compra, $orden));
        if ($abierto !== null) {
            self::frenar('duplicado', 'Ya hay un CCF en borrador para '.$cliente->nombre.($sala === null ? '' : ', sala '.$sala->nombre)
                .', por $'.number_format((float) $abierto->total_pagar, 2).'. Si es esta misma venta, corregilo con «Editar». Si es otra, emití ese primero o, si no va, eliminalo en la lista de Facturación.'
                .self::siEsAjeno($abierto), self::ficha($abierto));
        }

        // «Duplicar» guarda de cuál es copia, por si Hacienda acepta tarde el primero. Va antes que
        // la fábrica: un rechazado devuelve sus envíos a «por facturar» y la copia se los queda.
        $rechazado = $this->ccfDeLaSala($cliente, $sala)->where('estado', EstadoDte::Rechazado->value)->noArchivados()
            ->when($orden === null, fn (Builder $q) => $q->whereDate('fecha_emision', '>=', HoraNegocio::hoy()->subDays(7)->format('Y-m-d')))
            ->latest('id')->get()
            ->first(fn (Dte $d) => ($orden === null || self::mismaOrden($d->numero_orden_compra, $orden)) && $this->copias->copiasDe($d)->isEmpty());
        if ($rechazado !== null) {
            // Rehecho a mano o con «Facturar» no queda anotada una copia: no se afirma que falte.
            self::frenar('duplicado', 'Hacienda rechazó '.self::nombre($rechazado).' de '.($sala === null ? 'este cliente' : 'esta sala')
                .' y no hay una copia hecha con «Duplicar». Si falta rehacerlo, abrilo y tocá «Duplicar». Si ya se volvió a facturar, archivalo en esa misma ficha y volvé a pedirlo.', self::ficha($rechazado));
        }

        // «Facturar» enlaza los envíos con su CCF: uno suelto los dejaría listos para cobrarse otra vez.
        if ($sala !== null && PedidoSalaEnvio::query()->porFacturar()->whereHas('pedido', fn (Builder $p) => $p->vigentes()
            ->where('origen', OrigenPedidoSala::Sala->value)->where('cliente_sucursal_id', $sala->id))->exists()) {
            self::frenar('fabrica', 'La sala '.$sala->nombre.' tiene mercadería que salió de la fábrica y no se facturó. Se factura en «Llegó de pedidos», que ya deja el borrador.',
                self::enlace('facturacion.llego-de-fabrica'));
        }
    }

    /**
     * @param  string|array<int, string>  $mensaje
     *
     * @throws ValidationException
     */
    private static function frenar(string $campo, string|array $mensaje, ?string $enlace = null): never
    {
        $freno = ValidationException::withMessages([$campo => $mensaje]);

        throw $enlace === null ? $freno : $freno->redirectTo($enlace);
    }

    /**
     * Los CCF de ese cliente y esa sala que se ven en la lista de Facturación.
     *
     * @return Builder<Dte>
     */
    private function ccfDeLaSala(Cliente $cliente, ?ClienteSucursal $sala): Builder
    {
        return Dte::query()->ambienteOperativoActual()->where('tipo_dte', TipoDte::CreditoFiscal->value)
            ->where('cliente_id', $cliente->id)->where('cliente_sucursal_id', $sala?->id);
    }

    /**
     * El CCF que ya lleva esa orden, también en borrador. De dos formas: el número en
     * cualquier cliente; y la misma orden, escrita como sea, en el mismo cliente. La primera
     * no sirve si la orden lleva letras: «OC-77» se confundiría con la «77» de otro.
     */
    private function ccfConLaOrden(Cliente $cliente, string $orden): ?Dte
    {
        $numero = self::ordenLimpia($orden);
        if (ctype_digit($numero) && ($usada = OrdenCompraRecibida::ccfPorNumero([$numero])[$numero] ?? null) !== null) {
            return $usada;
        }
        $id = Dte::query()->where('tipo_dte', TipoDte::CreditoFiscal->value)->where('cliente_id', $cliente->id)->whereNotNull('numero_orden_compra')
            ->whereNotIn('estado', OrdenCompraRecibida::estadosQueNoFacturan())->latest('id')->pluck('numero_orden_compra', 'id')
            ->search(fn (string $usada) => self::mismaOrden($usada, $orden));

        return $id === false ? null : Dte::find($id);
    }

    /**
     * La misma orden de un mismo cliente: «OC-77», «oc 77», «#77» y «77» son una sola. También
     * «26120104000990» y «2612010400990»: entre los 8 dígitos del año, el mes y la sala y el
     * número del pedido van ceros de relleno, y al dictarla se pierde o se suma alguno.
     */
    private static function mismaOrden(?string $una, ?string $otra): bool
    {
        $pelada = fn (?string $orden) => preg_replace(['/^(oc|orden)(?=\d)/', '/^(?=\d{11,15}$)(\d{8})0+(?=\d)/'], ['', '$1'], self::ordenLimpia($orden));

        return $pelada($una) === $pelada($otra);
    }

    private static function ordenLimpia(?string $orden): string
    {
        return Str::lower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', (string) $orden));
    }

    /** Lo que se suma al mandar a eliminar un borrador que hizo otra persona. */
    private static function siEsAjeno(Dte $borrador): string
    {
        return $borrador->marcaDeClaude === null ? ' No lo dejó Claude: preguntá en la oficina antes de eliminarlo.' : '';
    }

    private static function nombre(Dte $dte): string
    {
        return $dte->esEditable() ? 'un CCF en borrador' : 'el CCF '.(filled($dte->numero_control) ? $dte->correlativoCorto() : '#'.$dte->id);
    }

    /**
     * @param  list<string>  $renglones  cada uno queda en uno solo, aunque un nombre traiga un salto de línea
     * @return array{estado: string, texto: string, enlace: string, preguntas: array{}}
     */
    private function listo(string $estado, array $renglones, Dte $dte): array
    {
        return ['estado' => $estado, 'texto' => implode("\n", array_map(Str::squish(...), $renglones)), 'enlace' => self::ficha($dte), 'preguntas' => []];
    }

    /**
     * Lo que quedó en el documento, leído del documento: un dato y un producto por renglón,
     * para que en el celular se note una cantidad mala.
     *
     * @param  array<int, string>  $origenes  de dónde salió el precio, por producto
     * @return list<string>
     */
    private function resumen(Dte $dte, array $origenes = []): array
    {
        /** @var Cliente $cliente */
        $cliente = $dte->cliente;
        /** @var ClienteSucursal|null $sala */
        $sala = $dte->clienteSucursal;
        /** @var Collection<int, DteLinea> $lineas */
        $lineas = $dte->lineas;

        return array_values(array_filter([
            'Cliente: '.self::nombreCliente($cliente),
            $sala === null ? null : 'Sala: '.$sala->nombre,
            filled($dte->numero_orden_compra) ? 'Orden: '.$dte->numero_orden_compra : null,
            'Condición: '.($dte->getAttribute('condicion_operacion') ?? CondicionPago::Contado)->label(),
            ...$lineas->map(fn (DteLinea $l) => '- '.(int) $l->cantidad.' × '.$l->descripcion.' a $'.Dinero::precio((string) $l->precio_unitario)
                .(isset($origenes[$l->producto_id]) ? ' ('.self::ORIGENES[$origenes[$l->producto_id]].')' : ''))->all(),
            'Los precios van sin IVA.',
            'Descuento: '.(float) $dte->descuento_porcentaje_aplicado.' %',
            'Retención: '.(Dinero::comparar($dte->iva_retenido, '0') > 0 ? '$'.number_format((float) $dte->iva_retenido, 2) : 'no lleva'),
            'Total a pagar, con IVA: $'.number_format((float) $dte->total_pagar, 2),
        ]));
    }

    private static function nombreCliente(Cliente $cliente): string
    {
        $datos = array_filter([
            filled($cliente->num_documento) ? ($cliente->getAttribute('tipo_documento')?->label() ?? 'NIT').' '.$cliente->num_documento : null,
            filled($cliente->nrc) ? 'NRC '.$cliente->nrc : null,
        ]);

        return $cliente->nombre.($datos === [] ? '' : ' ('.implode(', ', $datos).')');
    }

    private static function ficha(Dte $dte): string
    {
        return self::enlace('facturacion.show', $dte);
    }

    /** Por la dirección pública: el pedido entra por el nombre interno del servidor. */
    private static function enlace(string $ruta, mixed $de = []): string
    {
        return rtrim((string) config('app.url'), '/').route($ruta, $de, false);
    }
}
