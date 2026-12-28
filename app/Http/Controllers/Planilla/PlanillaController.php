<?php

namespace App\Http\Controllers\Planilla;

use App\Enums\ModuloSistema;
use App\Enums\RolSistema;
use App\Http\Controllers\Controller;
use App\Models\Planilla\Planilla;
use App\Models\Planilla\PlanillaAnticipo;
use App\Models\Planilla\PlanillaEmpleado;
use App\Models\Planilla\PlanillaSueldo;
use App\Services\Gastos\Dinero;
use App\Services\Planilla\AltaEmpleado;
use App\Services\Planilla\BajaEmpleado;
use App\Services\Planilla\ConfirmarPlanilla;
use App\Services\Planilla\DatosEmpleado;
use App\Services\Planilla\GenerarPlanilla;
use App\Services\Planilla\IndemnizacionBaja;
use App\Services\Planilla\PeriodoPlanilla;
use App\Services\Planilla\PrepararPlanilla;
use App\Services\Planilla\QuincenaQueToca;
use App\Services\Planilla\RegistrarAnticipo;
use App\Services\Planilla\RegistrarEmpleado;
use App\Services\Planilla\SueldoHabitual;
use App\Services\Planilla\TotalesPlanilla;
use App\Services\Planilla\VacacionesAnuales;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Planilla de control y recibos.
 *
 * `planilla.ver` deja entrar y ver QUÉ planillas existen, su período y su estado.
 * Los IMPORTES exigen `planilla.salarios` y se recortan en cada pantalla: es el
 * permiso confidencial del módulo. Preparar y confirmar exigen `planilla.gestionar`.
 */
class PlanillaController extends Controller
{
    /** Lo que define qué planilla se genera. Viaja de la revisión a «Generar» tal cual. */
    private const DATOS_DEL_PERIODO = ['tipo_periodo', 'fecha', 'clase', 'moneda', 'fecha_pago', 'empleado'];

    public function index(Request $request, TotalesPlanilla $totales, VacacionesAnuales $vacaciones, QuincenaQueToca $queToca)
    {
        $verImportes = $request->user()->can('planilla.salarios');

        $planillas = Planilla::query()
            ->with('individual')
            ->withCount('detalles')
            ->orderByDesc('desde')
            ->orderByDesc('id')
            ->paginate(20);

        return view('planilla.index', [
            'planillas' => $planillas,
            'verImportes' => $verImportes,
            'totales' => $totales,
            // Solo cuántas personas, sin importes: lo ve todo el que entra a Planilla.
            'vacaciones' => $vacaciones->pendientes(CarbonImmutable::now()),
            // Lo que pide la revisión a la que lleva: hacer planillas y ver los importes.
            'toca' => $verImportes && $request->user()->can('planilla.gestionar') ? $queToca->buscar() : null,
        ]);
    }

    /** Elegir el período. Después se revisa y se genera. */
    public function create(Request $request, PeriodoPlanilla $periodos)
    {
        abort_unless($request->user()->can('planilla.gestionar'), 403);

        $tipo = in_array($request->query('tipo'), array_keys(Planilla::TIPOS_PERIODO), true)
            ? $request->query('tipo')
            : 'quincenal';

        return view('planilla.create', [
            'tipo' => $tipo,
            // Las vacaciones no son una planilla de varios: se pagan de a una en «Pagar vacaciones».
            // La indemnización tampoco: sale de la baja de la persona, en su ficha.
            'clases' => array_diff_key(Planilla::CLASES, [VacacionesAnuales::CLASE => true], array_flip(IndemnizacionBaja::CLASES)),
            'periodos' => $periodos->recientes($tipo, CarbonImmutable::now()),
            'hoy' => CarbonImmutable::now()->toDateString(),
        ]);
    }

    /**
     * «Pagar vacaciones»: quién las tiene por pagar, con su monto. Cada persona se paga
     * por separado, con su botón, y pasa por la misma revisión que una planilla.
     */
    public function vacaciones(Request $request, VacacionesAnuales $vacaciones)
    {
        abort_unless($request->user()->can('planilla.gestionar') && $request->user()->can('planilla.salarios'), 403);

        $hoy = CarbonImmutable::now();

        return view('planilla.vacaciones', [
            'filas' => $vacaciones->porPagar($hoy),
            'hoy' => $hoy->toDateString(),
            // No se paga un año que todavía no se trabajó; el que se cumple este mes, sí.
            'maxima' => $hoy->endOfMonth()->toDateString(),
            'moneda' => config('gastos.monedas')[0],
        ]);
    }

    /** La única confirmación antes de generar: qué se crea, para cuántas personas y por cuánto. */
    public function revisar(Request $request, GenerarPlanilla $generar, PrepararPlanilla $preparar, TotalesPlanilla $totales)
    {
        abort_unless($request->user()->can('planilla.gestionar'), 403);

        $datos = $request->only(self::DATOS_DEL_PERIODO);

        try {
            $revision = $generar->revisar($request->user(), $datos);
        } catch (ValidationException $e) {
            // A la tarjeta «la que toca» se entra sin pasar por el formulario, y ni Planillas ni
            // el Inicio muestran errores: el motivo se lee en «Generar una planilla». El pago de
            // una persona vuelve a la pantalla de donde salió.
            $tipo = $datos['tipo_periodo'] ?? null;

            throw blank($datos['empleado'] ?? null)
                ? $e->redirectTo(route('planilla.create', $tipo === 'quincenal' ? [] : ['tipo' => $tipo]))
                : $e;
        }

        if ($revision['existente'] !== null) {
            return redirect()->route('planilla.show', $revision['existente'])
                ->with('planilla.aviso', $generar->yaExiste($revision['existente']));
        }

        return view('planilla.generar', $revision + [
            'datos' => $datos,
            'totales' => $totales,
            'contraPagarHoy' => $preparar->motivoContraPagarHoy($revision['planilla']),
        ]);
    }

    public function store(Request $request, GenerarPlanilla $generar)
    {
        // «Cambiar algo antes» manda lo mismo que «Sí, generar», pero la deja en borrador.
        $cambiarAntes = $request->input('accion') === 'preparar';
        $planilla = $generar->generar($request->user(), $request->only(self::DATOS_DEL_PERIODO), $cambiarAntes);

        // El aguinaldo y la Quincena 25 se arman siempre en borrador: a la ficha, que es donde se imprime.
        if ($planilla->borrador() && $planilla->esAguinaldoOQuincena25()) {
            return redirect()->route('planilla.show', $planilla)->with('planilla.aviso', $planilla->clase === 'quincena25'
                // Sin anticipos: la ley no deja descontarle nada.
                ? 'La Quincena 25 quedó armada en borrador: todavía no se debe nada. Imprimila para revisarla.'
                    .' Para cambiar montos o generarla: «Cambiar montos o generar».'
                : 'El aguinaldo quedó armado en borrador: todavía no se debe nada. Imprimilo para revisarlo.'
                    .' Para cambiar montos, descontar un adelanto o generarlo: «Cambiar montos o generar».');
        }

        // Con algo que revisar no se confirmó: se termina en «Preparar».
        if ($planilla->borrador()) {
            return redirect()->route('planilla.preparar', $planilla)->with('planilla.aviso', $cambiarAntes
                ? $planilla->nombreEnPalabras().': quedó en borrador. Cambiá lo que haga falta y generala desde acá.'
                : ($planilla->esIndividual() ? 'El pago' : $planilla->nombreEnPalabras().': la planilla')
                .' quedó en borrador. Mirá los avisos de abajo, poné los descuentos o corregí los importes, y generá desde acá.');
        }

        if ($planilla->esIndividual()) {
            return $this->alRecibo($planilla);
        }

        return redirect()->route('planilla.impresos', $planilla)
            ->with('planilla.aviso', $planilla->nombreEnPalabras().': planilla generada. Imprimí la hoja y hacela firmar.');
    }

    /**
     * EL FORMULARIO DE PREPARACIÓN. Una fila por persona, con su salario del período,
     * sus otros ingresos y sus descuentos; los totales se recalculan mientras se
     * escribe, para que nadie confirme una cifra que no vio.
     */
    public function preparar(
        Request $request,
        Planilla $planilla,
        PrepararPlanilla $preparar,
        TotalesPlanilla $totales,
        PeriodoPlanilla $periodos,
        RegistrarAnticipo $anticipos,
    ) {
        abort_unless($request->user()->can('planilla.gestionar'), 403);
        abort_unless($request->user()->can('planilla.salarios'), 403);

        $planilla->load('detalles.conceptos', 'detalles.empleado');
        $aguinaldo = $planilla->esAguinaldoOQuincena25();

        $disponibles = PlanillaEmpleado::query()
            ->whereNotIn('id', $planilla->detalles->pluck('planilla_empleado_id'))
            // La indemnización es de quien ya se fue. En las demás, la misma regla con la
            // que se propone la planilla: quien se fue a mitad del período también.
            ->unless($planilla->esIndemnizacion(), fn ($q) => $preparar->entranEn($q, $planilla))
            // Un pago individual es de una sola persona: solo se ofrece la suya, si se quitó.
            ->when($planilla->esIndividual(), fn ($q) => $planilla->detalles->isEmpty() && $planilla->individual_de > 0
                ? $q->whereKey($planilla->individual_de)
                : $q->whereRaw('1 = 0'))
            ->orderBy('nombre')
            ->get();

        return view('planilla.preparar', [
            'planilla' => $planilla,
            'totales' => $totales,
            'resumen' => $totales->dePlanilla($planilla),
            'reparos' => $preparar->reparosParaConfirmar($planilla),
            'avisos' => $preparar->avisosParaConfirmar($planilla, true),
            'periodos' => $periodos,
            // Quien todavía no está en esta planilla, para poder agregarlo.
            'disponibles' => $disponibles,
            // El habitual vigente al inicio del período, para mostrarlo como referencia
            // bajo el campo y para proponerlo a quien se agregue a mano. Cambiar el
            // importe de la quincena NO lo toca.
            'habituales' => $this->habitualesDe($preparar, $planilla->detalles->pluck('empleado')->filter(), $planilla),
            'habitualesDisponibles' => $this->habitualesDe($preparar, $disponibles, $planilla),
            // Lo que se propone al agregar a alguien a mano: sus días, si entró o se fue a mitad.
            'propuestos' => $this->propuestosDe($preparar, $planilla->detalles->pluck('empleado')->filter()->merge($disponibles), $planilla),
            // Los anticipos con saldo de cada persona. Un descuento de anticipo tiene
            // que apuntar a UNO de estos: escribir la referencia no controla nada.
            'anticipos' => $this->anticiposDisponibles($anticipos, $preparar, $planilla, $disponibles),
            // Solo en el aguinaldo y la Quincena 25: lo de ley de quien está y de quien se puede
            // agregar, para mostrarlo bajo su monto y proponerlo al agregar (null si falta un
            // dato), y el nombre del concepto, que en el recibo dice «Aguinaldo 2026».
            'deLey' => $aguinaldo ? array_map(
                fn (?int $centavos) => $centavos === null ? null : Dinero::decimal($centavos),
                $preparar->aguinaldosDeLey($planilla, $planilla->detalles->pluck('empleado')->filter()->merge($disponibles)),
            ) : [],
            'conceptoAguinaldo' => $aguinaldo ? $preparar->conceptoDelAguinaldo($planilla) : null,
            // Solo en la Quincena 25: por qué no le toca a quien está o se puede agregar, para
            // decirlo en su fila y no recién al guardar.
            'sinQuincena25' => $preparar->sinQuincena25($planilla, $planilla->detalles->pluck('empleado')->filter()->merge($disponibles)),
        ]);
    }

    /**
     * Anticipos con saldo, por persona, para que el formulario pueda ofrecerlos.
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    /**
     * Importe habitual vigente al inicio del período, ya formateado, por persona. En la
     * planilla mensual, el sueldo del mes.
     *
     * @param  Collection<int, PlanillaEmpleado>  $empleados
     * @return array<int, string>
     */
    private function habitualesDe(PrepararPlanilla $preparar, $empleados, Planilla $planilla): array
    {
        $empleados = $empleados->filter()->unique('id')->values();

        return array_map(
            fn (int $centavos) => Dinero::decimal($centavos),
            $preparar->habitualesDelPeriodo($empleados, $planilla)
        );
    }

    /**
     * El salario y los días que se proponen a cada persona en esta planilla, ya formateados.
     *
     * @param  Collection<int, PlanillaEmpleado>  $empleados
     * @return array<int, array{salario: string, periodo_desde: string, periodo_hasta: string}>
     */
    private function propuestosDe(PrepararPlanilla $preparar, Collection $empleados, Planilla $planilla): array
    {
        return array_map(fn (array $p) => [
            'salario' => $p['centavos'] === null ? '' : Dinero::decimal($p['centavos']),
            'periodo_desde' => $p['desde'] ?? '',
            'periodo_hasta' => $p['hasta'] ?? '',
        ], $preparar->salariosPropuestos($empleados->unique('id')->values(), $planilla));
    }

    /**
     * Solo lo que el servidor deja descontar en esta planilla (misma moneda, pago
     * vigente): elegir otro se rechaza al guardar y se pierde lo escrito. Y los que ya están
     * puestos en ella, aunque otra planilla los haya descontado enteros: sin ellos se perdía el
     * enlace al guardar, y el aviso pedía anotar otra vez un adelanto que ya se descontó.
     */
    private function anticiposDisponibles(RegistrarAnticipo $anticipos, PrepararPlanilla $preparar, Planilla $planilla, Collection $disponibles): array
    {
        $salida = [];

        // Quien está activo y, además, quien ya está en la planilla o se puede agregar:
        // quien se fue a mitad del período también tiene que poder devolver su anticipo.
        $enEstaPlanilla = $planilla->detalles->pluck('planilla_empleado_id')->merge($disponibles->pluck('id'));
        $puestos = PlanillaAnticipo::whereHas('conceptos.detalle', fn ($d) => $d->where('planilla_id', $planilla->id))
            ->get()->groupBy('planilla_empleado_id');

        foreach (PlanillaEmpleado::where('activo', true)->orWhereIn('id', $enEstaPlanilla)->get() as $empleado) {
            $salida[$empleado->id] = $anticipos->disponibles($empleado)
                ->filter(fn ($a) => $preparar->motivoContraAnticipo($a, $empleado->id, $planilla->moneda) === null)
                ->concat($puestos->get($empleado->id, []))->unique('id')->sortBy('fecha')
                ->map(fn ($a) => [
                    'id' => $a->id,
                    'fecha' => CarbonImmutable::parse($a->fecha)->format('d/m'),
                    'etiqueta' => $a->fecha->format('d/m/Y').' · '.$a->moneda.' '.$a->importe
                        .' · quedan '.Dinero::mostrar($a->pendiente()),
                    'pendiente' => Dinero::decimal($a->pendiente()),
                ])->values()->all();
        }

        return $salida;
    }

    /**
     * «Generar» desde Preparar: guarda lo escrito y lleva a la confirmación, que muestra lo
     * que calcula el servidor. No confirma: el total que se pregunta no puede salir de una
     * suma del navegador. Lo escrito queda guardado aunque algo frene la confirmación,
     * para no perderlo al corregir.
     *
     * «Guardar sin generar» (`accion=guardar`, el botón del aguinaldo y la Quincena 25):
     * guarda y vuelve a la ficha, sin mirar reparos; la ficha los muestra. No da ningún poder
     * nuevo: esto ya guardaba sin confirmar.
     */
    public function guardar(Request $request, Planilla $planilla, PrepararPlanilla $preparar)
    {
        abort_unless($request->user()->can('planilla.salarios'), 403);

        $planilla = $preparar->guardarLineas($request->user(), $planilla, $request->input('lineas', []));

        if ($request->input('accion') === 'guardar') {
            return redirect()->route('planilla.show', $planilla)
                ->with('planilla.aviso', 'Cambios guardados. Sigue en borrador: todavía no se debe nada.');
        }

        // Lo que frena la confirmación se corrige acá mismo, como antes.
        if ($reparos = $preparar->reparosParaConfirmar($planilla->load('detalles.conceptos', 'detalles.empleado'))) {
            throw ValidationException::withMessages(['reparos' => $reparos]);
        }

        return redirect()->route('planilla.confirmar.revisar', $planilla);
    }

    /**
     * La confirmación de un borrador: personas y total calculados por el servidor con la
     * misma cuenta que confirma ({@see ConfirmarPlanilla::revisar()}). Mismo aspecto que la
     * revisión de «Generar» al abrir un período.
     */
    public function revisarBorrador(Request $request, Planilla $planilla, ConfirmarPlanilla $confirmar, PrepararPlanilla $preparar, TotalesPlanilla $totales)
    {
        abort_unless($request->user()->can('planilla.gestionar') && $request->user()->can('planilla.salarios'), 403);

        if (! $planilla->borrador()) {
            // Se generó desde otra pestaña: el aviso que venía para acá se lee en la ficha.
            $request->session()->reflash();

            return redirect()->route('planilla.show', $planilla);
        }

        $revision = $confirmar->revisar($request->user(), $planilla);

        return view('planilla.generar', $revision + [
            'totales' => $totales,
            // Lo que había que elegir ya se eligió en «Preparar»: queda en los avisos.
            'por_preparar' => false,
            'accion' => route('planilla.confirmar', $planilla),
            'ocultos' => ['huella' => $revision['huella']],
            'volver' => route('planilla.preparar', $planilla),
            'contraPagarHoy' => $preparar->motivoContraPagarHoy($planilla),
        ]);
    }

    /** «Poner la de hoy», en la confirmación de un borrador cuya fecha de pago ya pasó. */
    public function pagarHoy(Request $request, Planilla $planilla, PrepararPlanilla $preparar)
    {
        abort_unless($request->user()->can('planilla.salarios'), 403);

        $planilla = $preparar->pagarHoy($request->user(), $planilla);

        return redirect()->route('planilla.confirmar.revisar', $planilla)
            ->with('planilla.aviso', 'La fecha de pago quedó en '.CarbonImmutable::parse($planilla->fecha_pago)->format('d/m/Y').'.');
    }

    /** «Sí, generar»: confirma lo que se mostró, o nada si cambió entre medio. */
    public function confirmar(Request $request, Planilla $planilla, ConfirmarPlanilla $confirmar)
    {
        abort_unless($request->user()->can('planilla.salarios'), 403);

        $huella = $request->validate(
            ['huella' => ['required', 'string', 'size:64']],
            ['huella.*' => 'Antes de generar, revisá el total en la confirmación.'],
        )['huella'];

        $planilla = $confirmar->confirmar($request->user(), $planilla, $huella);

        if ($planilla->esIndividual()) {
            return $this->alRecibo($planilla);
        }

        return redirect()->route('planilla.impresos', $planilla)
            ->with('planilla.aviso', $planilla->nombreEnPalabras().': planilla generada. Imprimí la hoja y hacela firmar.');
    }

    /** Un pago de una persona sale directo a su recibo para firmar. */
    private function alRecibo(Planilla $planilla)
    {
        return redirect()->route('planilla.impresos', ['planilla' => $planilla, 'formato' => 'recibo'])
            ->with('planilla.aviso', $planilla->nombreDelPago().($planilla->clase === IndemnizacionBaja::CLASES['renuncia'] ? ' generada.' : ' generado.')
                .' Imprimí el recibo y hacelo firmar.');
    }

    // ── Registro de personas ──────────────────────────────────────────────
    // Es Personal, no Planilla: funciona con el módulo apagado (ver routes/planilla.php).
    // Lo que sí es de Planilla —el sueldo, el contrato, la indemnización— solo se ofrece
    // con el módulo encendido.

    public function nuevoEmpleado(Request $request, RegistrarEmpleado $registrar, AltaEmpleado $alta)
    {
        abort_unless($request->user()->activo && $request->user()->can('planilla.gestionar'), 403);

        return view('planilla.empleados-nuevo', [
            'candidatos' => $registrar->candidatos(),
            'coincidencias' => $alta->coincidencias((string) old('nombres', ''), (string) old('apellidos', '')),
            'roles' => RolSistema::opciones(),
            'conPlanilla' => ModuloSistema::Planilla->activo(),
        ]);
    }

    public function guardarEmpleado(Request $request, AltaEmpleado $alta)
    {
        $empleado = $alta->registrar($request->user(), $request->all());

        // Con descuentos lleva contrato: sus datos se piden una sola vez, en esa pantalla.
        // Quien no ve importes no puede abrirla: el contrato lleva el sueldo.
        $sigueConContrato = $empleado->con_descuentos_ley && ModuloSistema::Planilla->activo() && $request->user()->can('planilla.salarios');

        return redirect()
            ->route($sigueConContrato ? 'planilla.empleados.contrato' : 'personal.empleados.show', $sigueConContrato ? $empleado : 'p'.$empleado->id)
            ->with('planilla.aviso', $empleado->nombre.' quedó en Personal.');
    }

    /** El sueldo nunca cambia solo: lo cambia una persona, con fecha. */
    public function cambiarSueldo(Request $request, PlanillaEmpleado $empleado, SueldoHabitual $sueldos)
    {
        // Misma fecha que una fila que ya existe: se corrige esa fila, y se dice.
        $fecha = $request->input('vigente_desde');
        $corrige = is_string($fecha) && PlanillaSueldo::where('planilla_empleado_id', $empleado->id)->whereDate('vigente_desde', $fecha)->exists();

        $sueldos->registrarMensual($request->user(), $empleado, $request->only(['sueldo_mensual', 'vigente_desde', 'motivo', 'confirmar_bajo_minimo']));

        // Sin el importe: la bitácora la ve quien no tiene `planilla.salarios`.
        activity('empleado')->performedOn($empleado)->causedBy($request->user())->log('cambió el sueldo');

        // Si no había mínimo a esa fecha y se comparó con el primero, se dice.
        $aviso = $sueldos->minimoParaValidar($empleado, (string) $fecha)['aviso'];

        return back()->with('planilla.aviso', ($corrige
            ? 'Sueldo corregido: ya había uno vigente desde el '.CarbonImmutable::parse($fecha)->format('d/m/Y').' y se corrigió esa fila.'
            : 'Sueldo actualizado. Vale para las quincenas que empiecen desde esa fecha.')
            .($aviso === null ? '' : ' '.$aviso));
    }

    public function actualizarDatos(Request $request, PlanillaEmpleado $empleado, DatosEmpleado $datos)
    {
        $datos->actualizar($request->user(), $empleado, $request->only(['nombre', 'nombres', 'apellidos', 'documento_tipo', 'dui', 'cargo', 'alta_el', 'vacaciones_pagadas_hasta']));

        return back()->with('planilla.aviso', 'Datos guardados. También quedaron en Asistencia y Rutas.');
    }

    public function completarModulos(Request $request, PlanillaEmpleado $empleado, AltaEmpleado $alta)
    {
        $alta->completar($request->user(), $empleado, $request->only([
            'marca', 'sale_rutas', 'usa_sistema', 'user_id', 'asistencia_empleado_id', 'rol', 'email', 'password', 'password_confirmation',
        ]));

        return back()->with('planilla.aviso', 'Listo: se agregó lo que elegiste.');
    }

    public function bajaEmpleado(Request $request, PlanillaEmpleado $empleado, BajaEmpleado $bajas)
    {
        $motivo = $request->input('motivo_baja');
        $bajas->dar($request->user(), $empleado, (string) $request->input('fecha'), is_string($motivo) ? $motivo : null);
        $mensaje = 'Empleado dado de baja. Su historial se conserva.';
        if (is_string($motivo) && isset(IndemnizacionBaja::CLASES[$motivo]) && ModuloSistema::Planilla->activo()) {
            $mensaje .= ' La '.IndemnizacionBaja::nombre($motivo).' se calcula desde su ficha.';
        }
        $huellas = $empleado->asistencia?->huellas()->where('activo', true)->count() ?? 0;
        if ($huellas > 0) {
            $mensaje .= ' Conserva '.$huellas.' huella(s) vigente(s): quitalas si ya no las necesita.';
        }

        return back()->with('planilla.aviso', $mensaje);
    }

    public function reactivarEmpleado(Request $request, PlanillaEmpleado $empleado, BajaEmpleado $bajas)
    {
        // Antes de reactivar: con la indemnización ya pagada, volver a darle de baja no la
        // paga otra vez ({@see IndemnizacionBaja::generada()}), salvo con otra fecha de ingreso.
        $pagada = app(IndemnizacionBaja::class)->generada($empleado);
        $bajas->reactivar($request->user(), $empleado);
        $mensaje = 'Empleado reactivado. Las huellas vigentes se conservan.';

        $que = $pagada === null ? null : IndemnizacionBaja::nombre((string) IndemnizacionBaja::motivoDeClase($pagada->clase));

        if ($pagada?->borrador()) {
            // Sin confirmar no se pagó nada, pero quedó con el monto de esta baja.
            $mensaje .= ' Hay un borrador de '.$que.' de la baja del '.$pagada->desde->format('d/m/Y').': como la reactivaste, borralo.';
        } elseif ($pagada !== null) {
            $mensaje .= ' Ya se le pagó '.$que.' por la baja del '.$pagada->desde->format('d/m/Y').': si vuelve a trabajar, poné su nueva fecha de ingreso.';
        }

        return back()->with('planilla.aviso', $mensaje);
    }
}
