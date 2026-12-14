<?php

namespace App\Services\Rutas;

use App\Ajustes\Correo\ConfiguracionCorreoRuntime;
use App\Enums\EstadoPedidoSala;
use App\Enums\OrigenPedidoSala;
use App\Facades\Ajustes;
use App\Mail\Pedidos\ResumenDiarioPedidosCorreo;
use App\Models\PedidoSala;
use App\Models\PedidoSalaEnvio;
use App\Models\PedidoSalaEnvioLinea;
use App\Models\PedidoSalaLinea;
use App\Support\Correo\CandadoCorreoReal;
use App\Support\HoraNegocio;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Throwable;

/**
 * El correo diario de pedidos (a qué hora: ver CUÁNDO; a quién va: ver A QUIÉN; lleva dinero). En tres partes, en este orden
 * (Melqui, 25/11/2026): «Llegó de los vendedores» (los pedidos que entraron desde el correo
 * anterior), «Salió de la fábrica» (lo que se mandó, con lo que faltó y por qué) y «Quedó
 * allá» (primero «Terminados, esperan que los traigan», lo que la fábrica dejó en
 * «Terminados» (28/11/2026) y todavía no salió; después «Armando» y al final «Sin empezar»,
 * cada uno con su día); al final, lo vendido. Desde el 30/11/2026, un renglón corto por
 * pedido, sin N.º ni productos ({@see renglones()}). El PDF adjunto «Pedidos del …» lleva
 * el mismo resumen y después la hoja de cada envío, con todo su detalle.
 * Si no hubo nada en una parte, lo dice en una frase («Hoy no salió ningún pedido»).
 *
 * ES EL CIERRE DEL DÍA (11/11/2026): lleva además lo vendido HOY en una línea (el total y
 * cuántas facturas, con la cuenta de la pantalla de Ventas; ni cada CCF ni el mes) y, en un
 * solo PDF adjunto, «Vendedores del …» (30/11/2026), el día de cada vendedor con movimiento,
 * con la misma hoja de «Terminar el día» y lo que lleve marcado a esa hora. Solo van esos dos
 * PDF ({@see adjunto()}). Es una foto de esa hora y el correo lo dice: lo
 * facturado o marcado después no entra en ningún correo. Si falla la cuenta de ventas, la hoja
 * de alguien o un PDF, se reporta y el correo sale igual diciendo qué faltó. Lleva dinero: va
 * solo a la lista de Configuración › Rutas.
 *
 * LO DE LA FÁBRICA, DESDE EL CORREO ANTERIOR. Cubre desde el instante hasta el que llegó
 * el último resumen (`hasta` en su auditoría) hasta ahora, no solo el día: lo que la fábrica hace después
 * del correo sale en el siguiente (lo del sábado de tarde, en el del lunes). Sin un resumen anterior, desde el inicio del
 * día. Los dos extremos entran: algo del mismo segundo del corte puede salir en los dos
 * correos, pero nunca en ninguno.
 *
 * A QUIÉN. El ajuste `pedidos.correo_resumen_diario` (Configuración › Rutas, dato
 * personal). Vacío: no se manda y queda en el log.
 *
 * CUÁNDO (Melqui, 30/11/2026): de lunes a viernes a las 18:00 ({@see HORA}), el sábado a las
 * 13:00 ({@see HORA_SABADO}) y el domingo no sale: no se trabaja ({@see horaDel()}).
 *
 * UNA VEZ POR DÍA, DESDE SU HORA. Antes de la hora de ese día no sale, y el domingo tampoco:
 * una corrida a mano de la mañana no le quita el día al de la tarde. La auditoría («mandó el resumen diario de
 * pedidos», con la fecha) es la marca que dura: sobrevive a un `cache:clear` del despliegue.
 * `Cache::add` con la fecha en la clave cubre dos corridas a la vez. Si el envío falla, la
 * marca de la caché se suelta y no se audita, así que se puede volver a correr a mano.
 *
 * A MANO (`--forzar`). Sale ya, a cualquier hora y aunque el del día ya haya salido, con lo
 * mismo que traería el siguiente, también el domingo. Queda auditado aparte y no cuenta como el del día:
 * ni lo frena ni corre el período del siguiente.
 *
 * FUERA DE PRODUCCIÓN NO SALE: pasa por {@see CandadoCorreoReal}, como los demás correos,
 * y queda como simulado.
 *
 * Solo lee: no cambia pedidos, entregas ni documentos.
 */
class ResumenDiarioPedidos
{
    public const AUDITORIA = 'mandó el resumen diario de pedidos';

    public const AUDITORIA_A_MANO = 'mandó a mano el resumen de pedidos';

    /** La hora (de El Salvador) a la que sale de lunes a viernes; la usa también el planificador. */
    public const HORA = '18:00';

    /** La del sábado (Melqui, 30/11/2026). El domingo no se trabaja y no sale. */
    public const HORA_SABADO = '13:00';

    public function __construct(
        private PedidosFabrica $fabrica,
        private CandadoCorreoReal $candado,
        private VentasRutas $ventas,
        private DiaVendedor $dia,
    ) {}

    /**
     * Una hora «HH:MM» como se dice: «las 6 de la tarde», «las 10:15 de la mañana». Sin
     * argumento, la del envío de todos los días ({@see HORA}): los textos la toman de acá.
     */
    public static function horaDicha(string $hora = self::HORA): string
    {
        [$h, $m] = array_map('intval', explode(':', $hora));
        $doce = $h % 12 ?: 12;

        return ($doce === 1 ? 'la ' : 'las ').$doce.($m > 0 ? ':'.sprintf('%02d', $m) : '')
            .' de la '.($h < 12 ? 'mañana' : ($h < 19 ? 'tarde' : 'noche'));
    }

    /** La hora «HH:MM» a la que sale ese día ({@see HORA} o {@see HORA_SABADO}); null el domingo, que no sale. */
    public static function horaDel(CarbonInterface $dia): ?string
    {
        return match (true) {
            $dia->isSunday() => null,
            $dia->isSaturday() => self::HORA_SABADO,
            default => self::HORA,
        };
    }

    /** Cuándo llega, como se dice: «de lunes a viernes a las 6 de la tarde y el sábado a la 1». */
    public static function cuandoSale(): string
    {
        return 'de lunes a viernes a '.self::horaDicha().' y el sábado a '.Str::replaceLast(' de la tarde', '', self::horaDicha(self::HORA_SABADO));
    }

    /**
     * El nombre con que llega cada PDF (Melqui, 30/11/2026: solo dos, con nombres claros):
     * «Pedidos del 09-11-2026.pdf» y «Vendedores del 09-11-2026.pdf». `$fecha` es la del correo
     * (dd/mm/aaaa); el cuerpo los nombra igual.
     */
    public static function adjunto(string $que, string $fecha): string
    {
        return $que.' del '.str_replace('/', '-', $fecha).'.pdf';
    }

    /** @return list<string> */
    public function destinatarios(): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', (string) Ajustes::texto('pedidos.correo_resumen_diario', ''))),
            fn (string $c) => filter_var($c, FILTER_VALIDATE_EMAIL) !== false,
        ));
    }

    /**
     * Manda el resumen del día de negocio de hoy. Con `$forzar` (a mano) sale aunque sea
     * temprano o ya haya salido, sin contar como el del día.
     *
     * @return 'sin_destinatarios'|'domingo'|'temprano'|'ya_enviado'|'enviado'|'simulado'|'fallido'
     */
    public function enviar(bool $forzar = false): string
    {
        $fecha = HoraNegocio::fechaHoy();
        $hora = self::horaDel(HoraNegocio::ahora());
        $destinatarios = $this->destinatarios();

        if ($destinatarios === []) {
            Log::info('Pedidos: resumen diario NO enviado, falta el correo en Configuración › Rutas', ['fecha' => $fecha]);

            return 'sin_destinatarios';
        }

        if (! $forzar && $hora === null) {
            return 'domingo';
        }

        if (! $forzar && HoraNegocio::ahora()->format('H:i') < $hora) {
            return 'temprano';
        }

        if (! $forzar && $this->yaEnviado($fecha)) {
            return 'ya_enviado';
        }

        // Se arma ANTES de tomar la marca: si la consulta falla, no queda tomada.
        $hasta = now()->startOfSecond();
        $contenido = $this->contenido($this->desdeElAnterior() ?? Carbon::parse($fecha), $hasta)
            + ['ventas' => $this->vendido($fecha)];
        // Solo dos PDF, en este orden y con nombres claros ({@see adjunto()}).
        $pdf = [];
        $contenido['fabrica_pdf_fallo'] = false;
        if ($contenido['salas'] !== []) {
            try {
                $pdf[self::adjunto('Pedidos', $contenido['fecha'])] = app(PdfFabricaDiario::class)->binario($contenido);
            } catch (Throwable $e) {
                // No registrar el mensaje del render: podría contener datos del pedido.
                report(new \RuntimeException('No se pudo adjuntar el PDF de la fábrica ('.get_class($e).')'));
                $contenido['fabrica_pdf_fallo'] = true;
            }
        }
        [$contenido['vendedores'], $vendedores] = $this->pdfDeVendedores($fecha, self::adjunto('Vendedores', $contenido['fecha']));
        $pdf += $vendedores;
        // Es una foto: lo vendido y lo marcado después no entra. El de todos los días es de
        // su hora; el que se manda a mano, de la hora en que sale.
        $contenido['hasta_las'] = self::horaDicha($forzar ? HoraNegocio::ahora()->format('H:i') : $hora);

        $clave = 'pedidos.correo_resumen_diario.'.$fecha;
        if (! $forzar && ! Cache::add($clave, true, now()->addDays(2))) {
            return 'ya_enviado';
        }

        if ($this->candado->debeSimular()) {
            Log::info('Pedidos: resumen diario SIMULADO', ['fecha' => $fecha, 'motivo' => $this->candado->motivo()]);
            $this->auditar($fecha, 'simulado', count($destinatarios), $hasta, $forzar, count($pdf));

            return 'simulado';
        }

        try {
            // El servidor de correo guardado en Configuración, no el del arranque del proceso.
            app(ConfiguracionCorreoRuntime::class)->aplicar();
            Mail::to($destinatarios)->send(new ResumenDiarioPedidosCorreo($contenido, $pdf));
        } catch (Throwable $e) {
            // Puede haber salido igual; se suelta la marca para poder reintentarlo a mano.
            if (! $forzar) {
                Cache::forget($clave);
            }
            Log::warning('Pedidos: resumen diario FALLIDO', ['fecha' => $fecha, 'error' => mb_substr($e->getMessage(), 0, 500)]);

            return 'fallido';
        }

        $this->auditar($fecha, 'enviado', count($destinatarios), $hasta, $forzar, count($pdf));

        return 'enviado';
    }

    /**
     * Lo que pasó entre `$desde` y `$hasta` (en la hora de la base, app.timezone), agrupado
     * por sala y ordenado por su nombre, en las tres partes del correo:
     *  - `llego`: los pedidos vigentes que entraron al sistema en el período (también los de
     *    la tienda web, con su nombre), con quién los sacó y sus productos.
     *  - `salio` y `deshecho`: los envíos del período y los que un correo anterior dio por
     *    salidos y se deshicieron; `cerrados`: lo que faltó o no se mandó, y por qué, y lo que
     *    volvió a la fábrica (`volvio`, 27/11/2026: sus envíos no se cuentan como deshechos).
     *  - `listos` (terminados en «Terminados», que esperan que los traigan) y `por_mandar` (con `armando` si la fábrica ya lo
     *    empezó): lo que quedó, de cualquier día, con su fecha y `resto` si ya salió una parte.
     *
     * `fecha` es siempre el día del pedido (dd/mm/aaaa).
     *
     * @return array{fecha: string, salio_algo: bool, envios_ids: list<int>, salas: array<string, array{
     *     llego: list<array{numero: int, fecha: string, vendedor: ?string, cajitas: int, productos: list<array{nombre: string, cantidad: string}>}>,
     *     salio: list<array{numero: int, pedido: int, fecha: string, salio_el: string, cajitas: int, hora: string, productos: list<array{nombre: string, cantidad: string, linea: int}>}>,
     *     deshecho: list<array{numero: int, pedido: int, fecha: string, salio_el: string, cajitas: int, hora: string, productos: list<array{nombre: string, cantidad: string, linea: int}>}>,
     *     cerrados: list<array{numero: int, fecha: string, nada: bool, volvio: bool, motivo: ?string, productos: list<array{nombre: string, cantidad: string, motivo: ?string}>}>,
     *     listos: list<array{numero: int, fecha: string, atraso: int, resto: bool, productos: list<array{nombre: string, cantidad: string}>}>,
     *     por_mandar: list<array{numero: int, fecha: string, atraso: int, resto: bool, armando: bool, productos: list<array{nombre: string, cantidad: string}>}>,
     * }>}
     */
    public function contenido(Carbon $desde, Carbon $hasta): array
    {
        $salas = [];
        $sala = function (PedidoSala $pedido) use (&$salas): string {
            $nombre = $pedido->nombreSala().($pedido->origen === OrigenPedidoSala::Web ? ' (web)' : '');
            $salas[$nombre] ??= ['llego' => [], 'salio' => [], 'deshecho' => [], 'cerrados' => [], 'listos' => [], 'por_mandar' => []];

            return $nombre;
        };
        $hoy = Carbon::parse($hasta->toDateString());
        $producto = fn (PedidoSalaLinea $l, string $cantidad) => ['nombre' => (string) $l->producto?->nombre, 'cantidad' => PedidoSalaLinea::legible($cantidad)];
        // Un pedido de la tienda se cuenta en cajitas, igual en «Llegó» y en «Salió»; 0 si no es
        // de la tienda o no trae el detalle (entonces se cuentan sus productos).
        $cajitas = fn (PedidoSala $p) => $p->origen === OrigenPedidoSala::Web
            ? (int) collect($p->pedidoWeb?->cajitas_detalle ?? [])->sum(fn ($c) => $c['cantidad'] ?? 1) : 0;
        // La hora sola si es del día del correo; si no (después del correo anterior), con la fecha.
        // `fecha`, el día del pedido, y `salio_el`, el del envío: si no son el mismo, el pedido
        // se sacó otro día («Pedidos y entregas» lo dice, 30/11/2026).
        $envio = function (PedidoSalaEnvio $envio) use ($hoy, $cajitas): array {
            $local = HoraNegocio::aLocal($envio->created_at);

            return [
                'numero' => $envio->numero,
                'pedido' => $envio->pedido_sala_id,
                'fecha' => $envio->pedido->fecha->format('d/m/Y'),
                'salio_el' => $local->toDateString(),
                'cajitas' => $cajitas($envio->pedido),
                'hora' => $local->format($local->isSameDay($hoy) ? 'H:i' : 'd/m H:i'),
                // `linea`: la línea del pedido, para contar cada producto una vez aunque salga en
                // dos envíos. No el nombre: dos presentaciones pueden llamarse igual.
                'productos' => $envio->lineas->map(fn ($l) => [
                    'nombre' => (string) $l->linea?->producto?->nombre,
                    'cantidad' => PedidoSalaLinea::legible((string) $l->cantidad),
                    'linea' => $l->pedido_sala_linea_id,
                ])->values()->all(),
            ];
        };
        // Los productos, en el orden de la hoja del cliente.
        $relaciones = ['pedido.sala:id,nombre', 'pedido.pedidoWeb', 'lineas' => PedidoSalaEnvioLinea::enOrdenDeLaHoja(...), 'lineas.linea.producto:id,codigo_barra,nombre'];

        // 1. Lo que llegó: el pedido que entró al sistema entre los dos correos. Uno que el
        // vendedor ya anuló no se nombra.
        $llegaron = PedidoSala::query()->vigentes()->whereBetween('created_at', [$desde, $hasta])
            ->with(['sala:id,nombre', 'pedidoWeb', 'sacadoPor:id,nombre', 'lineas' => PedidoSalaLinea::enOrdenDeLaHoja(...), 'lineas.producto:id,codigo_barra,nombre'])
            ->orderBy('id')->get();
        foreach ($llegaron as $pedido) {
            $salas[$sala($pedido)]['llego'][] = [
                'numero' => $pedido->id,
                'fecha' => $pedido->fecha->format('d/m/Y'),
                'vendedor' => $pedido->sacadoPor?->nombre,
                'cajitas' => $cajitas($pedido),
                'productos' => $pedido->lineas->map(fn ($l) => $producto($l, (string) $l->cantidad))->values()->all(),
            ];
        }

        // 2. Lo que salió.
        $envios = PedidoSalaEnvio::query()->vigentes()->whereBetween('created_at', [$desde, $hasta])
            ->with($relaciones)->orderBy('id')->get();
        foreach ($envios as $e) {
            $salas[$sala($e->pedido)]['salio'][] = $envio($e);
        }

        // Un envío que un correo anterior dio por salido y se deshizo después. Uno que salió y
        // se deshizo entre los dos correos no se nombra: nunca se informó. El de un pedido que
        // volvió a la fábrica tampoco: el pedido sale abajo, con su motivo.
        $deshechos = PedidoSalaEnvio::query()->whereBetween('anulado_en', [$desde, $hasta])->where('created_at', '<', $desde)
            ->whereHas('pedido', fn ($p) => $p->where('estado', '!=', EstadoPedidoSala::Volvio->value))
            ->with($relaciones)->orderBy('id')->get();
        foreach ($deshechos as $e) {
            $salas[$sala($e->pedido)]['deshecho'][] = $envio($e);
        }

        // Lo que faltó, lo que no se mandó y lo que volvió a la fábrica: los pedidos que se
        // CERRARON en el período, según la auditoría del cierre, aunque su envío haya salido
        // otro día («Lo que falta no se trae» no crea envío). No se usa `updated_at`: agregar
        // la OC después lo movería. Un pedido que se reabrió y sigue por mandar sale en lo que quedó.
        $cerrados = PedidoSala::query()
            ->whereIn('id', Activity::query()
                ->where('log_name', 'pedido_sala')
                ->where('subject_type', (new PedidoSala)->getMorphClass())
                ->whereIn('description', [PedidosFabrica::AUDITORIA_PARTE, PedidosFabrica::AUDITORIA_NO_SE_TRAE, PedidosFabrica::AUDITORIA_LO_QUE_FALTA, PedidosFabrica::AUDITORIA_VOLVIO])
                ->whereBetween('created_at', [$desde, $hasta])
                ->select('subject_id'))
            ->whereIn('estado', [EstadoPedidoSala::Enviado->value, EstadoPedidoSala::NoSeTrae->value, EstadoPedidoSala::Volvio->value])
            ->with(['sala:id,nombre', 'pedidoWeb', 'lineas' => PedidoSalaLinea::enOrdenDeLaHoja(...), 'lineas.producto:id,codigo_barra,nombre', 'lineas.envioLineasVigentes'])
            ->orderBy('id')
            ->get();

        // Por qué no se mandó, si se cerró con «No mandar…» (13/11/2026): uno por pedido. El
        // de cada producto que faltó es el que marcaron al mandar.
        $motivos = $this->fabrica->motivosDeCierre($cerrados->modelKeys());
        foreach ($cerrados as $pedido) {
            $nada = $pedido->estado === EstadoPedidoSala::NoSeTrae;
            // Lo que volvió se nombra con su motivo, sin productos: no faltó nada ni queda nada por mandar.
            $volvio = $pedido->estado === EstadoPedidoSala::Volvio;
            $productos = match (true) {
                $volvio => collect(),
                $nada => $pedido->lineas->map(fn ($l) => $producto($l, (string) $l->cantidad) + ['motivo' => null]),
                default => $pedido->lineas->filter->tienePendiente()->map(fn ($l) => $producto($l, $l->pendiente()) + ['motivo' => $l->motivo_no_enviado]),
            };
            if (! $nada && ! $volvio && $productos->isEmpty()) {
                continue;
            }
            $salas[$sala($pedido)]['cerrados'][] = [
                'numero' => $pedido->id,
                'fecha' => $pedido->fecha->format('d/m/Y'),
                'nada' => $nada,
                'volvio' => $volvio,
                'motivo' => $motivos[$pedido->id] ?? null,
                'productos' => $productos->values()->all(),
            ];
        }

        // 3. Lo que quedó allá, de cualquier día. La caja terminada (en «Terminados») lleva lo
        // que va en ella; lo demás, lo que falta mandar y si ya lo están armando.
        foreach ($this->fabrica->porMandar()->with('pedidoWeb')->get() as $pedido) {
            $quedo = [
                'numero' => $pedido->id,
                'fecha' => $pedido->fecha->format('d/m/Y'),
                'atraso' => (int) $pedido->fecha->copy()->startOfDay()->diffInDays($hoy),
                'resto' => $pedido->enParte(),
            ];
            if ($pedido->estado === EstadoPedidoSala::Listo) {
                $salas[$sala($pedido)]['listos'][] = $quedo + [
                    'productos' => $pedido->lineas->filter(fn ($l) => bccomp($l->vaEnLaCaja(), '0', 4) === 1)
                        ->map(fn ($l) => $producto($l, $l->vaEnLaCaja()))->values()->all(),
                ];

                continue;
            }
            $salas[$sala($pedido)]['por_mandar'][] = $quedo + [
                'armando' => $pedido->armando_desde !== null,
                'productos' => $pedido->lineas->filter->tienePendiente()->map(fn ($l) => $producto($l, $l->pendiente()))->values()->all(),
            ];
        }

        ksort($salas, SORT_NATURAL | SORT_FLAG_CASE);

        return [
            'fecha' => $hoy->format('d/m/Y'),
            'salio_algo' => $envios->isNotEmpty(),
            'envios_ids' => $envios->modelKeys(),
            'salas' => $salas,
        ];
    }

    /**
     * Las tres partes de {@see contenido()} como se leen en el correo y en el resumen del PDF
     * (Melqui, 30/11/2026: «no tiene que tener correlativo cada pedido»): un renglón por pedido,
     * en el orden de las salas, sin N.º ni productos.
     *  - `llego`: la sala y quién lo sacó.
     *  - `salio`: la sala, la hora (las dos, si salió en dos envíos) y `avisos`, en frases cortas
     *    que empiezan en minúscula: lo que faltó y por qué («faltaron 2 productos: no había»), lo
     *    que no se mandó, lo que volvió a la fábrica y el envío deshecho.
     *  - `quedo`: por grupo («Terminados, esperan que los traigan», «Armando», «Sin empezar»), la
     *    sala y su día; `resto` si ya salió una parte.
     * `dia` es «de hoy», «de ayer» o «del 06/11». En «Quedó allá» va siempre; en las otras dos,
     * solo si la sala tiene ahí pedidos de días distintos, que es lo único que los distingue.
     * Sin escapar: lo escrito por alguien (sala, vendedor, motivo) lo escapa cada vista.
     *
     * @param  array{fecha: string, salas: array<string, array<string, list<array<string, mixed>>>>}  $contenido
     * @return array{
     *     llego: list<array{sala: string, fecha: string, dia: ?string, vendedor: ?string}>,
     *     salio: list<array{sala: string, fecha: string, dia: ?string, hora: ?string, avisos: list<string>}>,
     *     quedo: array<string, list<array{sala: string, fecha: string, dia: string, resto: bool}>>,
     * }
     */
    public static function renglones(array $contenido): array
    {
        $hoy = Carbon::createFromFormat('!d/m/Y', $contenido['fecha']);
        $dia = function (string $fecha) use ($hoy): string {
            $atraso = (int) Carbon::createFromFormat('!d/m/Y', $fecha)->diffInDays($hoy);

            return match ($atraso) {
                0 => 'de hoy',
                1 => 'de ayer',
                default => 'del '.substr($fecha, 0, 5),
            };
        };
        $distinguir = fn (array $filas): array => array_map(
            fn (array $f) => ['dia' => count(array_unique(array_column($filas, 'fecha'))) > 1 ? $dia($f['fecha']) : null] + $f,
            $filas,
        );
        $motivo = fn (?string $texto): string => rtrim((string) $texto, '. ');
        $conMotivo = fn (string $frase, ?string $texto): string => $frase.(filled($texto) ? ' ('.$motivo($texto).')' : '');

        $renglones = ['llego' => [], 'salio' => [], 'quedo' => ['Terminados, esperan que los traigan' => [], 'Armando' => [], 'Sin empezar' => []]];
        foreach ($contenido['salas'] as $nombre => $d) {
            $sala = (string) preg_replace('/ \(web\)$/u', '', $nombre);

            foreach ($distinguir(array_map(fn (array $p) => ['sala' => $sala, 'fecha' => $p['fecha'], 'vendedor' => $p['vendedor']], $d['llego'])) as $fila) {
                $renglones['llego'][] = $fila;
            }

            // Lo que salió, lo que se cerró y lo que se deshizo, juntos por pedido.
            $pedidos = [];
            $pedido = function (int $id, string $fecha) use (&$pedidos, $sala): void {
                $pedidos[$id] ??= ['sala' => $sala, 'fecha' => $fecha, 'horas' => [], 'avisos' => [], 'deshechos' => 0];
            };
            foreach ($d['salio'] as $envio) {
                $pedido($envio['pedido'], $envio['fecha']);
                $pedidos[$envio['pedido']]['horas'][] = $envio['hora'];
            }
            foreach ($d['cerrados'] as $c) {
                $pedido($c['numero'], $c['fecha']);
                if ($c['volvio'] ?? false) {
                    $pedidos[$c['numero']]['avisos'][] = $conMotivo('volvió a la fábrica', $c['motivo']);

                    continue;
                }
                if ($c['nada']) {
                    $pedidos[$c['numero']]['avisos'][] = $conMotivo('no se mandó', $c['motivo']);

                    continue;
                }
                $cuantos = count($c['productos']);
                $porque = collect($c['productos'])->pluck('motivo')->filter(fn ($m) => filled($m))->map($motivo)->unique()->values();
                $pedidos[$c['numero']]['avisos'][] = ($cuantos === 1 ? 'faltó 1 producto' : 'faltaron '.$cuantos.' productos')
                    .($porque->isNotEmpty() ? ': '.$porque->join(', ', ' y ') : '');
                if (filled($c['motivo'])) {
                    $pedidos[$c['numero']]['avisos'][] = 'lo que faltó ya no va: '.$motivo($c['motivo']);
                }
            }
            foreach ($d['deshecho'] as $envio) {
                $pedido($envio['pedido'], $envio['fecha']);
                $pedidos[$envio['pedido']]['deshechos']++;
            }
            foreach ($distinguir(array_values($pedidos)) as $p) {
                $renglones['salio'][] = [
                    'sala' => $p['sala'], 'fecha' => $p['fecha'], 'dia' => $p['dia'],
                    'hora' => $p['horas'] !== [] ? collect($p['horas'])->join(', ', ' y ') : null,
                    'avisos' => [...$p['avisos'], ...match ($p['deshechos']) {
                        0 => [],
                        1 => ['se deshizo el envío que había salido en el correo anterior'],
                        default => ['se deshicieron '.$p['deshechos'].' envíos que habían salido en el correo anterior'],
                    }],
                ];
            }

            // Lo que quedó: primero lo terminado, que está allá esperando que lo traigan
            // («Terminados», 28/11/2026: no salió), después lo que están armando y al final lo
            // que nadie tocó.
            $quedaron = [
                'Terminados, esperan que los traigan' => $d['listos'],
                'Armando' => array_filter($d['por_mandar'], fn (array $p) => $p['armando']),
                'Sin empezar' => array_filter($d['por_mandar'], fn (array $p) => ! $p['armando']),
            ];
            foreach ($quedaron as $grupo => $filas) {
                foreach ($filas as $p) {
                    $renglones['quedo'][$grupo][] = ['sala' => $sala, 'fecha' => $p['fecha'], 'dia' => $dia($p['fecha']), 'resto' => $p['resto']];
                }
            }
        }
        $renglones['quedo'] = array_filter($renglones['quedo']);

        return $renglones;
    }

    /**
     * Lo vendido en el día, con la cuenta de la pantalla de Ventas ({@see VentasRutas::delDia()}).
     * Null si la cuenta falla: el correo sale igual y lo dice.
     *
     * @return array{nacional: array{monto: float, facturas: int}, exportacion: array{monto: float, facturas: int}}|null
     */
    private function vendido(string $fecha): ?array
    {
        try {
            return $this->ventas->delDia($fecha);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * El día de cada vendedor con movimiento, todos en un solo PDF (`$archivo`, «Vendedores del
     * día»), cada uno desde una página nueva, en orden de nombre y con la misma hoja de
     * «Terminar el día» ({@see DiaVendedor::hoja()}), con lo que lleve marcado hasta ahora. Las
     * hojas se arman de a una: si la de alguien falla, se reporta, el correo lo nombra y siguen
     * los demás. Si falla el PDF entero, el correo sale sin él y lo dice, como con el de los
     * pedidos. Devuelve los nombres para el cuerpo (null si no se pudo ni buscar quién tuvo
     * movimiento) y el PDF, nombre de archivo => contenido (vacío si no hubo nadie o si falló).
     *
     * @return array{0: array{adjuntos: list<string>, fallaron: list<string>, resumenes: list<array>, cuentas_fallaron: list<string>, pdf_fallo: bool}|null, 1: array<string, string>}
     */
    private function pdfDeVendedores(string $fecha, string $archivo): array
    {
        try {
            $personas = $this->dia->personasConMovimiento($fecha);
        } catch (Throwable $e) {
            report($e);

            return [null, []];
        }

        $nombres = ['adjuntos' => [], 'fallaron' => [], 'resumenes' => [], 'cuentas_fallaron' => [], 'pdf_fallo' => false];
        $hojas = [];
        foreach ($personas as $persona) {
            $resumen = null;
            try {
                $resumen = $this->dia->resumen($persona, $persona->user, $fecha);
                $nombres['resumenes'][] = ['nombre' => $persona->nombre, 'entregas' => $resumen['entregadas']->count(),
                    'no_se_pudo' => $resumen['no_entregadas']->count(), 'cobrado' => $resumen['cobrado'],
                    'quedan' => $resumen['quedan']['monto'], 'portal' => $resumen['portal']['monto']];
            } catch (Throwable $e) {
                report($e);
                $nombres['cuentas_fallaron'][] = $persona->nombre;
            }
            try {
                $hojas[] = $this->dia->hoja($persona, $persona->user, $fecha, $resumen);
                $nombres['adjuntos'][] = $persona->nombre;
            } catch (Throwable $e) {
                report($e);
                $nombres['fallaron'][] = $persona->nombre;
            }
        }
        if ($hojas === []) {
            return [$nombres, []];
        }

        try {
            return [$nombres, [$archivo => $this->dia->pdfJunto($hojas, 'Vendedores del '.Carbon::parse($fecha)->format('d/m/Y'))]];
        } catch (Throwable $e) {
            // Como el de los pedidos: sin el mensaje del render, que podría llevar datos.
            report(new \RuntimeException('No se pudo adjuntar el PDF de los vendedores ('.get_class($e).')'));
            $nombres['pdf_fallo'] = true;

            return [$nombres, []];
        }
    }

    /** Hasta dónde llegó el último resumen, en la hora de la base; null si nunca salió uno. */
    private function desdeElAnterior(): ?Carbon
    {
        $anterior = Activity::query()
            ->where('log_name', 'pedido_sala')
            ->where('description', self::AUDITORIA)
            ->latest('id')
            ->first();
        $hasta = $anterior?->properties['hasta'] ?? null;

        return $hasta ? Carbon::parse($hasta) : $anterior?->created_at;
    }

    private function yaEnviado(string $fecha): bool
    {
        return Activity::query()
            ->where('log_name', 'pedido_sala')
            ->where('description', self::AUDITORIA)
            ->where('properties->fecha', $fecha)
            ->exists();
    }

    /**
     * Sin los correos, sin montos y sin nombres de vendedores: la auditoría la lee más gente.
     * De los PDF, solo cuántos fueron.
     */
    private function auditar(string $fecha, string $estado, int $destinatarios, Carbon $hasta, bool $aMano, int $adjuntos): void
    {
        activity('pedido_sala')
            ->withProperties(['fecha' => $fecha, 'estado' => $estado, 'destinatarios' => $destinatarios, 'hasta' => $hasta->format('Y-m-d H:i:s'), 'adjuntos' => $adjuntos])
            ->log($aMano ? self::AUDITORIA_A_MANO : self::AUDITORIA);
    }
}
