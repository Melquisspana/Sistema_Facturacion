<?php

namespace App\Services\Rutas;

use App\Enums\EstadoPedidoSala;
use App\Enums\ResultadoEntrega;
use App\Models\Dte;
use App\Models\PedidoSala;
use App\Models\SalidaRutaEntrega;
use App\Support\HoraNegocio;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * «Pedidos y entregas» (Melqui, 26/11/2026): lo que la dueña mira desde el celular, en la hora
 * del negocio. Desde el 30/11/2026: hoy, el día anterior (el último de trabajo: el lunes, el
 * sábado; el domingo no se trabaja), un día suelto al que se llega con las flechas, de a un
 * día de trabajo y nunca después de hoy ni antes de `rutas.entregas_desde`, o los últimos 7
 * días (de hace 6 días a hoy). No calcula nada propio: junta lo que ya sale en otros lados,
 * para que los números coincidan.
 *
 *  - Lo que sacaron los vendedores, lo que salió de la fábrica y lo que sigue en ella:
 *    {@see ResumenDiarioPedidos::contenido()}, el del correo diario. Van aparte y en el orden en
 *    que pasa el día (30/11/2026: «Salió hoy» iba dentro de la fábrica y contaba también lo
 *    sacado el sábado). Lo que salió y se había sacado otro día lo dice: «del sábado». La
 *    fábrica es lo de ahora, de cualquier día, con el atraso contado hasta hoy aunque se mire
 *    otro día.
 *  - Lo entregado: las mismas entregas del PDF del día ({@see DiaVendedor}: sin los
 *    facturados después de entregar), en la zona de la sala como la cuenta el tablero
 *    ({@see PropuestaRutas::zonaDe()}).
 *  - Lo vendido: {@see VentasRutas::delDia()}, día por día, como «Ventas del día» del correo.
 *    Si esa cuenta falla, se reporta y la pantalla lo dice; lo demás sale igual.
 *
 * Solo lee.
 */
class PedidosYEntregas
{
    public const PERIODOS = ['hoy', 'anterior', '7dias'];

    /** Los de antes (los favoritos los guardan): «Ayer» pasó a ser el día anterior y «Semana», los últimos 7 días. */
    public const PERIODOS_VIEJOS = ['ayer' => 'anterior', 'semana' => '7dias'];

    public function __construct(
        private readonly ResumenDiarioPedidos $resumen,
        private readonly VentasRutas $ventas,
        private readonly PropuestaRutas $propuesta,
        private readonly EntregasCcf $entregasCcf,
    ) {}

    /**
     * Primer y último día del período, en la hora del negocio. Lo que no es un período
     * conocido es hoy.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function dias(string $periodo): array
    {
        $hoy = HoraNegocio::hoy();

        return match ($periodo) {
            'anterior' => [HoraNegocio::diaDeTrabajoAnterior($hoy), HoraNegocio::diaDeTrabajoAnterior($hoy)],
            '7dias' => [$hoy->copy()->subDays(6), $hoy],
            default => [$hoy, $hoy->copy()],
        };
    }

    /**
     * El día suelto de `?dia=` (AAAA-MM-DD), en la hora del negocio. Null si no es un día que
     * existe, si es después de hoy o si es antes de `rutas.entregas_desde`: entonces se ignora.
     */
    public function diaSuelto(string $texto): ?Carbon
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $texto, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return $texto >= $this->entregasCcf->desde()->toDateString() && $texto <= HoraNegocio::fechaHoy()
            ? Carbon::parse($texto, HoraNegocio::zona())->startOfDay()
            : null;
    }

    /**
     * `periodo` es la pastilla elegida: la de hoy o la del día anterior si el día suelto es
     * uno de esos; null si es otro. `dia_anterior` y `dia_siguiente`, las flechas: solo con
     * un día, de a un día de trabajo, la de atrás no antes de `rutas.entregas_desde` y la de
     * adelante nunca después de hoy; null si no van.
     *
     * @return array{
     *     periodo: ?string, desde: Carbon, hasta: Carbon, dia_anterior: ?Carbon, dia_siguiente: ?Carbon,
     *     pedidos: array{total: int, por_estado: array<string, int>, lista: list<array{numero: int, sala: string, vendedor: ?string, estado: EstadoPedidoSala}>},
     *     salio: list<array{numero: int, sala: string, hora: string, del: ?string}>,
     *     fabrica: array{
     *         sin_empezar: list<array{numero: int, sala: string, fecha: string, atraso: int, resto: bool}>,
     *         armando: list<array{numero: int, sala: string, fecha: string, atraso: int, resto: bool}>,
     *         listos: list<array{numero: int, sala: string, fecha: string, atraso: int, resto: bool}>,
     *     },
     *     entregas: array{entregadas: int, no_se_pudo: int, zonas: list<array{nombre: string, entregadas: int, no_se_pudo: int, lista: list<array{sala: string, documento: ?string, tipo: string, quien: ?string, hora: string, entregado: bool}>}>},
     *     vendido: array{nacional: array{monto: float, facturas: int}, exportacion: array{monto: float, facturas: int}}|null,
     * }
     */
    public function calcular(string $periodo, ?string $dia = null): array
    {
        $periodo = in_array($periodo, self::PERIODOS, true) ? $periodo : 'hoy';
        $suelto = $dia !== null ? $this->diaSuelto($dia) : null;
        [$desde, $hasta] = $suelto !== null ? [$suelto, $suelto->copy()] : self::dias($periodo);
        $hoy = HoraNegocio::hoy();
        $unDia = $desde->isSameDay($hasta);
        if ($unDia) {
            $periodo = match (true) {
                $desde->isSameDay($hoy) => 'hoy',
                $desde->isSameDay(HoraNegocio::diaDeTrabajoAnterior($hoy)) => 'anterior',
                default => null,
            };
        }
        $anterior = $unDia ? HoraNegocio::diaDeTrabajoAnterior($desde) : null;
        $siguiente = $unDia && $desde->lt($hoy) ? HoraNegocio::diaDeTrabajoSiguiente($desde)->min($hoy) : null;
        // El correo lo pide en la hora de la base (app.timezone), de punta a punta de cada día.
        $contenido = $this->resumen->contenido(Carbon::parse($desde->toDateString())->startOfDay(), Carbon::parse($hasta->toDateString())->endOfDay());

        return [
            'periodo' => $periodo,
            'desde' => $desde,
            'hasta' => $hasta,
            'dia_anterior' => $anterior !== null && $anterior->toDateString() >= $this->entregasCcf->desde()->toDateString() ? $anterior : null,
            'dia_siguiente' => $siguiente,
            'pedidos' => $this->pedidos($contenido['salas']),
            'salio' => $this->salio($contenido['salas']),
            'fabrica' => $this->fabrica($contenido['salas']),
            'entregas' => $this->entregas($desde, $hasta),
            'vendido' => $this->vendido($desde, $hasta),
        ];
    }

    /** Los pedidos que entraron en el período (sin los anulados), con su estado de ahora. */
    private function pedidos(array $salas): array
    {
        $lista = [];
        foreach ($salas as $nombre => $sala) {
            foreach ($sala['llego'] as $pedido) {
                $lista[] = ['numero' => $pedido['numero'], 'sala' => $this->nombre($nombre), 'vendedor' => $pedido['vendedor']];
            }
        }
        $estados = PedidoSala::query()->whereKey(array_column($lista, 'numero'))->pluck('estado', 'id');
        $porEstado = [];
        // Cada estado, con su etiqueta: lo que volvió a la fábrica va en el suyo, no en nada por entregar.
        foreach (EstadoPedidoSala::cases() as $estado) {
            if ($estado !== EstadoPedidoSala::Anulado) {
                $porEstado[$estado->value] = 0;
            }
        }
        // Uno que se anuló mientras se armaba la pantalla ya no se cuenta.
        $lista = array_values(array_filter(
            array_map(fn (array $fila) => $fila + ['estado' => $estados[$fila['numero']] ?? null], $lista),
            fn (array $fila) => $fila['estado'] !== null && isset($porEstado[$fila['estado']->value]),
        ));
        foreach ($lista as $fila) {
            $porEstado[$fila['estado']->value]++;
        }

        return ['total' => count($lista), 'por_estado' => $porEstado, 'lista' => $lista];
    }

    /**
     * Lo que salió de la fábrica en el período, una vez por pedido, con la hora de su último
     * envío. `del`: si el pedido se sacó otro día que el de su envío, cuál («del sábado»; más
     * de una semana antes, «del 06/11»); null si es el mismo.
     */
    private function salio(array $salas): array
    {
        $salieron = [];
        foreach ($salas as $nombre => $sala) {
            foreach ($sala['salio'] as $envio) {
                $pedido = Carbon::createFromFormat('!d/m/Y', $envio['fecha']);
                $dias = (int) $pedido->diffInDays(Carbon::parse($envio['salio_el']));
                $salieron[$envio['pedido']] = ['numero' => $envio['pedido'], 'sala' => $this->nombre($nombre), 'hora' => $envio['hora'], 'del' => match (true) {
                    $dias === 0 => null,
                    $dias < 7 => 'del '.$pedido->locale('es')->dayName,
                    default => 'del '.$pedido->format('d/m'),
                }];
            }
        }
        ksort($salieron);

        return array_values($salieron);
    }

    /** Lo que está ahora en la fábrica, del más atrasado al más nuevo. */
    private function fabrica(array $salas): array
    {
        $hoy = Carbon::parse(HoraNegocio::fechaHoy());
        $quedo = ['sin_empezar' => [], 'armando' => [], 'listos' => []];
        foreach ($salas as $nombre => $sala) {
            $fila = fn (array $p) => [
                'numero' => $p['numero'],
                'sala' => $this->nombre($nombre),
                'fecha' => $p['fecha'],
                'atraso' => max(0, (int) Carbon::createFromFormat('!d/m/Y', $p['fecha'])->diffInDays($hoy)),
                'resto' => $p['resto'],
            ];
            foreach ($sala['listos'] as $pedido) {
                $quedo['listos'][] = $fila($pedido);
            }
            foreach ($sala['por_mandar'] as $pedido) {
                $quedo[$pedido['armando'] ? 'armando' : 'sin_empezar'][] = $fila($pedido);
            }
        }
        foreach ($quedo as &$grupo) {
            usort($grupo, fn (array $a, array $b) => [$b['atraso'], $a['numero']] <=> [$a['atraso'], $b['numero']]);
        }
        unset($grupo);

        return $quedo;
    }

    /** Lo entregado y lo que no se pudo en el período, por zona; «Sin zona» al final. */
    private function entregas(Carbon $desde, Carbon $hasta): array
    {
        $unDia = $desde->isSameDay($hasta);
        $entregas = SalidaRutaEntrega::query()->sinFacturadosDespues()
            ->whereIn('resultado', [ResultadoEntrega::Entregado->value, ResultadoEntrega::NoEntregado->value])
            ->whereDate('fecha_resultado', '>=', $desde->toDateString())
            ->whereDate('fecha_resultado', '<=', $hasta->toDateString())
            ->with(['sala:id,nombre,ruta_id,distrito_id,departamento_id', 'dte:id,numero_control,tipo_dte', ...SalidaRutaEntrega::PEDIDO_WEB, 'entregadoPor:id,nombre', 'registradoPor:id,name'])
            ->orderBy('fecha_resultado')->orderBy('id')
            ->get();

        $zonas = [];
        foreach ($entregas as $entrega) {
            $dte = $entrega->dte instanceof Dte ? $entrega->dte : null;
            // El pedido web no tiene sala: va en la zona de su pedido.
            $zona = $entrega->sala
                ? $this->propuesta->zonaDe($entrega->sala->ruta_id, $entrega->sala->distrito_id, $entrega->sala->departamento_id)
                : $this->propuesta->zonaDe($dte?->pedidoWeb?->pedidoSala?->ruta_id, null, null);
            $clave = $zona->id ?? 0;
            $zonas[$clave] ??= ['nombre' => $zona->nombre ?? 'Sin zona', 'entregadas' => 0, 'no_se_pudo' => 0, 'lista' => []];
            $entregado = $entrega->resultado === ResultadoEntrega::Entregado;
            $zonas[$clave][$entregado ? 'entregadas' : 'no_se_pudo']++;
            $zonas[$clave]['lista'][] = [
                'sala' => $entrega->nombreDestino(),
                'documento' => $dte?->numero_control,
                // El pedido web se entrega con su Factura; las salas, con el CCF.
                'tipo' => $dte?->tipo_dte === '01' ? 'Factura' : 'CCF',
                // Un «No se pudo» de antes, sin quién fue, es de quien lo anotó.
                'quien' => $entrega->entregadoPor->nombre ?? $entrega->registradoPor?->name,
                'hora' => HoraNegocio::aLocal($entrega->fecha_resultado)->format($unDia ? 'H:i' : 'd/m H:i'),
                'entregado' => $entregado,
            ];
        }
        uksort($zonas, fn (int $a, int $b) => [$a === 0, $zonas[$a]['nombre']] <=> [$b === 0, $zonas[$b]['nombre']]);

        return [
            'entregadas' => array_sum(array_column($zonas, 'entregadas')),
            'no_se_pudo' => array_sum(array_column($zonas, 'no_se_pudo')),
            'zonas' => array_values($zonas),
        ];
    }

    /** Lo vendido sin IVA, la suma de cada día del período. Null si la cuenta falla. */
    private function vendido(Carbon $desde, Carbon $hasta): ?array
    {
        $total = ['nacional' => ['monto' => 0.0, 'facturas' => 0], 'exportacion' => ['monto' => 0.0, 'facturas' => 0]];
        try {
            for ($dia = $desde->copy(); $dia->lte($hasta); $dia->addDay()) {
                foreach ($this->ventas->delDia($dia->toDateString()) as $canal => $cuenta) {
                    $total[$canal]['monto'] += $cuenta['monto'];
                    $total[$canal]['facturas'] += $cuenta['facturas'];
                }
            }
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return array_map(fn (array $c) => ['monto' => round($c['monto'], 2), 'facturas' => $c['facturas']], $total);
    }

    /** El nombre de la sala sin la marca « (web)» con que el correo distingue los pedidos de la tienda. */
    private function nombre(string $sala): string
    {
        return (string) preg_replace('/ \(web\)$/u', '', $sala);
    }
}
