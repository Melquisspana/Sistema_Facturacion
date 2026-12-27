<?php

namespace App\Http\Controllers;

use App\Enums\AmbienteHacienda;
use App\Enums\EstadoDte;
use App\Enums\ModuloSistema;
use App\Enums\TipoDte;
use App\Models\Dte;
use App\Models\Exportacion;
use App\Services\Alertas\Avisador;
use App\Services\Cobros\BandejaCobros;
use App\Services\Dte\DteTransmisionService;
use App\Services\Planilla\QuincenaQueToca;
use App\Services\Rutas\AvisoRutas;
use App\Services\Rutas\EntregasCcf;
use App\Services\Sistema\DiagnosticoSistemaService;
use App\Support\HoraNegocio;
use App\Support\WorkerHeartbeat;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Throwable;

/**
 * Panel de inicio: resumen operativo con datos que YA existen (nada de llamadas
 * a Hacienda, nada de firma/autenticación). Todas las consultas son conteos o
 * sumas simples con índices existentes; las que se repiten entre secciones se
 * calculan una sola vez por request. Los conteos agregados (tarjetas) se
 * cachean 60s por usuario para que recargar la página no vuelva a pegarle a la
 * BD en cada click. Respeta los mismos roles/permisos que el sidebar
 * (layouts/navigation.blade.php): no se muestra ninguna acción que el usuario
 * no pueda ejecutar.
 */
class DashboardController extends Controller
{
    /**
     * Documentos que se listan en "Documentos reales de producción".
     *
     * Doce documentos mantienen acotado el resumen tanto en tabla como en tarjetas.
     * El recorte se hace en la consulta; el listado completo vive en Facturación.
     */
    private const DOCUMENTOS_RECIENTES = 12;

    /** Minutos que «Por cobrar» y «Por entregar» guardan su cuenta ({@see tarjeta()}). */
    private const MINUTOS_TARJETAS = 5;

    public function index(Request $request, DteTransmisionService $transmision, DiagnosticoSistemaService $diagnosticoService): View
    {
        $usuario = $request->user();
        $esAdmin = (bool) $usuario->hasRole('administrador');
        // Quien emite (admin/facturación) recibe el aviso cuando el sistema falla.
        $esGestorDte = (bool) $usuario->can('dte.emitir');
        // Tarjetas operativas (compras pendientes, listas recientes): cualquier lector.
        $veOperativos = (bool) $usuario->can('documentos-recibidos.ver');
        $veFacturacion = (bool) $usuario->can('viewAny', Dte::class);

        // Lo técnico (cola, trabajos fallidos, estado técnico y diagnóstico completo) es
        // solo de quien administra el sistema (13/11/2026): a los demás no se les
        // calcula lo que no se les muestra.
        $jobsFallidos = $esAdmin ? (int) DB::table('failed_jobs')->count() : 0;
        $jobsPendientes = $esAdmin ? (int) DB::table('jobs')->count() : 0;

        $stats = Cache::remember(
            "dashboard.stats.{$usuario->id}",
            60,
            fn () => $this->calcularStats($veFacturacion, $veOperativos, $jobsFallidos)
        );

        $actividad = $veFacturacion ? $this->actividadReciente($usuario->abreDocumentosComoPdf()) : collect();

        $estadoTecnico = null;
        if ($esAdmin) {
            $estadoTecnico = $this->estadoTecnico($transmision->estadoOperativo(), WorkerHeartbeat::estado(), $jobsPendientes, $jobsFallidos);
        }

        // Diagnóstico real (BD, worker, backup, firmador, transmisión, correlativos
        // P002, storage, migraciones). Nunca hace red: ver DiagnosticoSistemaService.
        // Solo para quien emite: Administrador lo ve entero; Facturación, solo el aviso
        // cuando algo es crítico. Jefatura, Contabilidad y el resto no lo ven.
        $diagnostico = $esGestorDte ? $diagnosticoService->evaluar() : null;
        $estadoGeneral = match ($diagnostico['nivel'] ?? null) {
            'critico' => 'critico',
            'advertencia' => 'advertencia',
            default => 'ok',
        };

        return view('dashboard', [
            'saludo' => $this->saludo(),
            'stats' => $stats,
            'actividad' => $actividad,
            'estadoTecnico' => $estadoTecnico,
            'estadoGeneral' => $estadoGeneral,
            'textoEstadoGeneral' => $this->textoEstadoGeneral($estadoGeneral),
            'motivoEstadoGeneral' => $diagnostico ? $this->motivoEstadoGeneral($diagnostico) : null,
            'diagnostico' => $esAdmin ? $diagnostico : null,
            'esAdmin' => $esAdmin,
            'esGestorDte' => $esGestorDte,
            'veOperativos' => $veOperativos,
            'veFacturacion' => $veFacturacion,
            // Rutas que ya toca visitar, guardado 5 minutos (AvisoRutas::MINUTOS). Vacío sin
            // permiso o sin el módulo: nunca rompe el panel.
            'avisoRutas' => app(AvisoRutas::class)->para($usuario),
            // Los números de «Facturas por cobrar» y «Por entregar», con el permiso de cada
            // pantalla (el mismo de sus rutas). Null: no la puede abrir y no se calcula.
            'porCobrar' => $usuario->can('ppq.ver')
                ? $this->tarjeta('por_cobrar', 'Por cobrar', fn () => app(BandejaCobros::class)->porCobrar())
                : null,
            'porEntregar' => $usuario->canAny(['rutas.ver', 'rutas.entregas.registrar'])
                ? $this->tarjeta('por_entregar', 'Por entregar', fn () => $this->porEntregar())
                : null,
            // Los avisos que siguen abiertos, con el permiso de Salud del sistema (hoy, solo el
            // Administrador). Sin permiso no se leen.
            'avisosAbiertos' => $usuario->can('sistema.salud') ? $this->avisosAbiertos() : null,
            // Desde dos días de trabajo antes del pago y hasta que se genera, solo para quien
            // puede hacer la planilla y ver los importes. Sin permiso no se calcula.
            'planillaQueToca' => $usuario->can('planilla.gestionar') && $usuario->can('planilla.salarios') && ModuloSistema::Planilla->activo()
                ? $this->planillaQueToca()
                : null,
        ]);
    }

    /**
     * La planilla que hay que hacer ya, o null. No se guarda en caché: generada, se quita en
     * el acto. Si falla (o Planilla no está instalada), el Inicio carga igual sin la tarjeta.
     *
     * @return array<string, mixed>|null
     */
    private function planillaQueToca(): ?array
    {
        try {
            $toca = app(QuincenaQueToca::class)->buscar();

            return $toca !== null && $toca['avisar'] ? $toca : null;
        } catch (Throwable $e) {
            Log::warning('No se pudo calcular la planilla que toca del Inicio.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /** Si la caché falla, el Inicio carga igual sin la caja; la falla queda en el registro. */
    private function avisosAbiertos(): ?array
    {
        try {
            return app(Avisador::class)->abiertos();
        } catch (Throwable $e) {
            Log::warning('Inicio: no se pudieron leer los avisos abiertos', ['error' => $e::class]);

            return null;
        }
    }

    /**
     * Una tarjeta con número. La cuenta es la misma para todos los que pueden abrir su
     * pantalla (el permiso se mira antes de llamar acá), así que se guarda una sola vez por
     * tarjeta durante {@see self::MINUTOS_TARJETAS} minutos, con la hora en que se hizo: el
     * Inicio lo abre todo el mundo y estas cuentas filtran en PHP. Si falla, el Inicio carga
     * igual, la tarjeta dice que no se pudo, queda en el registro como el aviso de rutas y la
     * falla no se guarda.
     *
     * @param  Closure(): array<string, mixed>  $calcular
     * @return array<string, mixed> lo calculado con `hora` y `de_cache`, o `['error' => true]`
     */
    private function tarjeta(string $clave, string $titulo, Closure $calcular): array
    {
        try {
            $recien = false;
            $dato = Cache::remember("inicio.{$clave}", self::MINUTOS_TARJETAS * 60, function () use ($calcular, &$recien) {
                $recien = true;

                return $calcular() + ['hora' => HoraNegocio::ahora()->format('H:i')];
            });

            return $dato + ['de_cache' => ! $recien];
        } catch (Throwable $e) {
            Log::warning("No se pudo calcular «{$titulo}» del Inicio.", ['error' => $e->getMessage()]);

            return ['error' => true];
        }
    }

    /**
     * Lo que falta entregar: la lista de la pantalla «Por entregar» con los pedidos web con
     * ruta ({@see EntregasCcf::porEntregarConWeb()}), contada.
     *
     * @return array{total: int, web: int}
     */
    private function porEntregar(): array
    {
        $lista = app(EntregasCcf::class)->porEntregarConWeb();

        return [
            'total' => $lista->count(),
            'web' => $lista->filter(fn (Dte $d) => $d->pedidoWeb !== null)->count(),
        ];
    }

    /**
     * Motivo visible del estado crítico: "1 problema crítico: Backup del día". Sin
     * esto, el badge solo decía "Atención inmediata" y el operador tenía que adivinar
     * cuál de los 10 checks disparó la alerta. Solo nombres de checks (sin secretos);
     * null cuando no hay críticos (el detalle fino vive en el bloque Diagnóstico).
     *
     * @param  array{nivel: string, checks: array<int, array{clave: string, label: string, nivel: string, detalle: string}>}  $diagnostico
     */
    private function motivoEstadoGeneral(array $diagnostico): ?string
    {
        $criticos = array_values(array_filter($diagnostico['checks'], fn ($c) => $c['nivel'] === 'critico'));
        if ($criticos === []) {
            return null;
        }

        $n = count($criticos);
        $labels = implode(', ', array_map(fn ($c) => $c['label'], $criticos));

        return $n === 1
            ? '1 problema crítico: '.$labels
            : $n.' problemas críticos: '.$labels;
    }

    /**
     * Texto del badge de estado general. "Atención inmediata" queda reservado para
     * crítico real (backup vencido, jobs fallidos, etc.). Para "advertencia" se
     * distingue el entorno: en un servidor de producción real (APP_ENV=production)
     * una advertencia sí merece revisión ("Advertencia operativa"); en desarrollo/
     * local, advertencias como transmisión deshabilitada o dry-run activo son el
     * estado ESPERADO durante la preparación, no un problema ("Entorno seguro de
     * desarrollo") — evita que el equipo se acostumbre a ignorar una alerta roja.
     */
    private function textoEstadoGeneral(string $estado): string
    {
        return match ($estado) {
            'critico' => 'Atención inmediata',
            'advertencia' => config('app.env') === 'production' ? 'Advertencia operativa' : 'Entorno seguro de desarrollo',
            default => 'Todo en orden',
        };
    }

    private function saludo(): string
    {
        return match (true) {
            now()->hour < 12 => 'Buenos días',
            now()->hour < 19 => 'Buenas tardes',
            default => 'Buenas noches',
        };
    }

    /**
     * Tarjetas principales. Cacheadas 60s por usuario (ver index()): son conteos
     * livianos, pero no hay razón para repetirlos en cada recarga rápida.
     *
     * "DTE aceptados (mes)" y "Ventas del mes" son cifras de NEGOCIO: siempre cuentan
     * ambiente PRODUCCIÓN ('01') con estado Aceptado, sin importar el ambiente activo
     * de ESTA instalación (config('dte.ambiente')). Un administrador viendo el panel
     * desde una instalación en modo pruebas/APITEST nunca debe ver esos números
     * inflados con documentos de prueba, ni tampoco perder de vista un documento real
     * de producción solo porque la instalación local está en '00'.
     * `listas_recientes` no es DTE (Exportacion no tiene concepto de ambiente MH), así que no aplica filtrarla.
     *
     * @return array<string, mixed>
     */
    private function calcularStats(bool $veFacturacion, bool $veOperativos, int $jobsFallidos): array
    {
        $inicioMes = now()->startOfMonth()->toDateString();
        $hoy = now()->toDateString();
        $manana = now()->addDay()->toDateString();
        $ambienteProduccion = AmbienteHacienda::Produccion->value;

        $dteAceptadosMes = $ventasMes = $ventasHoy = null;
        if ($veFacturacion) {
            $dteAceptadosMes = Dte::where('estado', EstadoDte::Aceptado->value)
                ->where('ambiente', $ambienteProduccion)
                ->where('fecha_emision', '>=', $inicioMes)->count();

            // Ventas del mes y, en la MISMA consulta, lo vendido hoy (mismo filtro, solo
            // las filas de hoy): el dato nuevo no suma ninguna consulta.
            $ventas = Dte::where('estado', EstadoDte::Aceptado->value)
                ->where('ambiente', $ambienteProduccion)
                ->whereIn('tipo_dte', [TipoDte::Factura->value, TipoDte::CreditoFiscal->value, TipoDte::FacturaExportacion->value])
                ->where('fecha_emision', '>=', $inicioMes)
                ->selectRaw('COALESCE(SUM(total_pagar), 0) AS mes, COALESCE(SUM(CASE WHEN fecha_emision >= ? AND fecha_emision < ? THEN total_pagar ELSE 0 END), 0) AS hoy', [$hoy, $manana])
                ->toBase()
                ->first();
            $ventasMes = (float) ($ventas->mes ?? 0);
            $ventasHoy = (float) ($ventas->hoy ?? 0);
        }

        return [
            'dte_aceptados_mes' => $dteAceptadosMes,
            'ventas_mes' => $ventasMes,
            'ventas_hoy' => $ventasHoy,
            'listas_recientes' => $veOperativos
                ? Exportacion::where('created_at', '>=', $inicioMes)
                    ->where('archivada', false)
                    ->count()
                : null,
            'jobs_fallidos' => $jobsFallidos,
        ];
    }

    /**
     * Documentos REALES de producción: ambiente '01' (fijo, no el ambiente activo de
     * esta instalación) y estado Aceptado (fijo, no enviado/rechazado/generado/
     * firmado). Nunca deben aparecer ni sumar acá documentos APITEST, rechazados,
     * borradores, ni documentos aceptados todavía no confirmados por Hacienda.
     *
     * Precarga cliente Y sala/sucursal (`cliente_sucursal_id` debe ir en el SELECT o la
     * relación no resuelve): la tabla muestra el nombre fiscal con la sala debajo, igual
     * que el listado de Facturación y el PDF. Son 3 consultas fijas (documentos +
     * clientes + sucursales), sin N+1 por fila.
     *
     * Se traen solo los {@see self::DOCUMENTOS_RECIENTES} más recientes: el dashboard es
     * un resumen, no el listado completo.
     */
    private function actividadReciente(bool $soloProcesados): Collection
    {
        return Dte::query()
            ->where('ambiente', AmbienteHacienda::Produccion->value)
            ->where('estado', EstadoDte::Aceptado->value)
            // Jefatura abre cada uno como PDF: solo lo que Hacienda procesó de verdad (DtePolicy::view).
            ->when($soloProcesados, fn ($q) => $q->procesadoPorHacienda())
            ->with(['cliente:id,nombre', 'clienteSucursal:id,nombre'])
            ->orderByDesc('fecha_emision')
            ->orderByDesc('id')
            ->limit(self::DOCUMENTOS_RECIENTES)
            ->get(['id', 'tipo_dte', 'estado', 'numero_control', 'cliente_id', 'cliente_sucursal_id', 'total_pagar', 'fecha_emision']);
    }

    /**
     * Estado técnico compacto. Todo config()/cache: NADA de red (ni a Hacienda ni
     * al firmador) para que el dashboard nunca se quede esperando un servicio
     * externo. El firmador se reporta como "habilitado/mock/apagado" por
     * configuración, no con un ping en vivo (ese chequeo real ya existe, pero es
     * un health-check de red pensado para el checklist de preparación de
     * producción, no para cargar en cada visita al dashboard).
     *
     * @param  array<string, mixed>|null  $modo
     * @param  array<string, mixed>  $worker
     * @return array<string, mixed>
     */
    private function estadoTecnico(?array $modo, array $worker, int $jobsPendientes, int $jobsFallidos): array
    {
        return [
            'ambiente' => AmbienteHacienda::tryFrom((string) config('dte.ambiente'))?->label() ?? (string) config('dte.ambiente'),
            'punto_venta_predeterminado' => config('dte.punto_venta_predeterminado') ?: 'automático (único punto activo)',
            'dry_run' => (bool) config('dte.transmision.dry_run'),
            'worker_estado' => $worker['estado'],
            'worker_hace' => $worker['hace'],
            'jobs_pendientes' => $jobsPendientes,
            'jobs_fallidos' => $jobsFallidos,
            'firma_mock' => (bool) config('dte.firma.mock'),
            'modo' => $modo,
        ];
    }
}
