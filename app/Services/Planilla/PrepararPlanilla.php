<?php

namespace App\Services\Planilla;

use App\Models\Gastos\Cuota;
use App\Models\Planilla\Planilla;
use App\Models\Planilla\PlanillaAnticipo;
use App\Models\Planilla\PlanillaConcepto;
use App\Models\Planilla\PlanillaDetalle;
use App\Models\Planilla\PlanillaEmpleado;
use App\Models\User;
use App\Services\Gastos\Dinero;
use App\Services\Gastos\SaldosGastos;
use App\Support\HoraNegocio;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Preparar la planilla de un período: elegir a quién entra, con qué salario, qué
 * otros ingresos y qué descuentos.
 *
 * MIENTRAS ES BORRADOR NO DEBE NADA. No existe ninguna obligación, no hay nada que
 * pagar y cambiar un importe no tiene consecuencias. Eso es deliberado: una planilla
 * se arma a lo largo de varios días, con correcciones, y hasta que alguien la
 * confirma no puede haber deuda con nadie. La confirmación es un acto aparte.
 *
 * ISSS, AFP Y RENTA SE PROPONEN SOLOS para quien va con descuentos de ley, en la
 * quincena y la mensual normales: {@see DescuentosLey} los calcula y una persona los revisa o los
 * corrige. Aguinaldo, Quincena 25 y vacaciones tienen su propia planilla
 * ({@see PrestacionAnual}), y la indemnización la suya, desde la baja
 * ({@see IndemnizacionBaja}); las horas extra no se calculan. En la
 * última quincena de junio y de diciembre la renta sale del recálculo del año.
 *
 * UNA PLANILLA POR PERÍODO. Lo garantiza el índice único
 * `(tipo_periodo, periodo, clase, individual_de)` en la base, no una comprobación previa.
 * `individual_de` es 0 en las planillas de varios; en vacaciones e indemnización, que se
 * pagan de a una persona, es esa persona, y por eso puede haber varios pagos en el mismo mes.
 */
final class PrepararPlanilla
{
    /**
     * Las fichas que tomó {@see bloquearPersona()} al abrir: null si fueron todas.
     *
     * @var array<int, int>|null
     */
    private ?array $fichasBloqueadas = null;

    public function __construct(
        private PeriodoPlanilla $periodos,
        private TotalesPlanilla $totales,
        private SueldoHabitual $sueldos,
        private DescuentosLey $descuentos,
        private PrestacionAnual $prestaciones,
        private AcumuladoRenta $acumulados,
        private SaldosGastos $saldos,
        private RegistrarAnticipo $anticipos,
    ) {}

    /**
     * Abre el borrador de un período. Si ya existe, lo devuelve: pedir dos veces «la
     * quincena de septiembre» tiene que llevar a la misma planilla, no a un duplicado.
     *
     * @param  array<string, mixed>  $datos
     */
    public function abrir(User $usuario, array $datos): Planilla
    {
        $this->autorizar($usuario);

        $datos = Validator::make($datos, [
            'tipo_periodo' => ['required', Rule::in(array_keys(Planilla::TIPOS_PERIODO))],
            'fecha' => ['required', 'date_format:Y-m-d'],
            'clase' => ['required', Rule::in(array_keys(Planilla::CLASES))],
            'moneda' => ['required', Rule::in(config('gastos.monedas'))],
            'fecha_pago' => ['nullable', 'date_format:Y-m-d'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            // Solo en vacaciones e indemnización, que se pagan de a una persona.
            'empleado' => ['nullable', 'integer', Rule::exists('planilla_empleados', 'id')],
        ], [
            'fecha_pago.date_format' => 'La fecha de pago no es una fecha válida.',
            'empleado.integer' => 'No se encontró a esa persona en planilla.',
            'empleado.exists' => 'No se encontró a esa persona en planilla.',
        ])->validate();

        // Aguinaldo y Quincena 25 no pagan tiempo de un período: su fecha es la de pago.
        if ($this->prestaciones->es($datos['clase'])) {
            $this->prestaciones->exigirFechaDePago($datos['clase'], $datos['fecha_pago'] ?? null);
            $datos['tipo_periodo'] = 'mensual';
            $datos['fecha'] = $datos['fecha_pago'];
        }

        $vacaciones = $datos['clase'] === VacacionesAnuales::CLASE;
        if ($vacaciones && blank($datos['empleado'] ?? null)) {
            throw ValidationException::withMessages(['empleado' => 'Las vacaciones se pagan de a una persona: elegila en «Pagar vacaciones».']);
        }

        $indemnizacion = IndemnizacionBaja::es($datos['clase']);
        $alta = null;
        if ($indemnizacion) {
            $baja = blank($datos['empleado'] ?? null) ? null : PlanillaEmpleado::whereKey((int) $datos['empleado'])->value('baja_el');

            if ($baja === null) {
                throw ValidationException::withMessages(['empleado' => 'La indemnización se paga desde la baja de la persona: calculala en su ficha de Personal.']);
            }

            // Va en el día de la baja: un solo pago por baja ({@see IndemnizacionBaja::generada()}).
            $datos['fecha'] = CarbonImmutable::parse((string) $baja)->toDateString();
            $alta = PlanillaEmpleado::whereKey((int) $datos['empleado'])->first()?->alta_el?->toDateString();
        }

        // `individual_de` entra en la clave única: 0 en las planillas de varios.
        $individual = $vacaciones || $indemnizacion ? (int) $datos['empleado'] : 0;

        $periodo = $this->periodos->para($datos['tipo_periodo'], CarbonImmutable::parse($datos['fecha']));

        // La clave técnica y las fechas son el día de la baja: así va después de la última
        // quincena que cobró, en la lista y al borrar. Con el día, y no el mes, una
        // recontratación que se va el mismo mes que la relación anterior no choca con su
        // pago en la clave única: las dos bajas no pueden caer el mismo día. Anulado le
        // queda «2026-10-31-A123», que cabe en los 20 caracteres.
        if ($indemnizacion) {
            $periodo['periodo'] = $periodo['desde'] = $periodo['hasta'] = $datos['fecha'];
        }

        return $this->conCandados(function () use ($usuario, $datos, $periodo, $individual, $alta) {
            // Ver {@see bloquearPersona()}. Si quien llama ya abrió una transacción, tiene que
            // bloquear antes que nada; acá se repite sin costo para quien llama directo.
            $persona = $this->bloquearPersona($datos);

            // Un pago individual sin su persona bloqueada no pasaría por sus comprobaciones.
            if ($individual > 0 && $persona === null) {
                throw ValidationException::withMessages(['empleado' => 'No se encontró a esa persona en planilla.']);
            }

            $existente = Planilla::where('tipo_periodo', $datos['tipo_periodo'])
                ->where('periodo', $periodo['periodo'])
                // La de la misma baja, sea despido o renuncia: se genera una sola vez.
                ->when(IndemnizacionBaja::es($datos['clase']),
                    fn ($q) => $q->whereIn('clase', IndemnizacionBaja::CLASES),
                    fn ($q) => $q->where('clase', $datos['clase']))
                // De esta relación laboral, como {@see IndemnizacionBaja::generada()}: el pago
                // de antes de una recontratación no es el de esta baja.
                ->when($alta !== null, fn ($q) => $q->whereDate('desde', '>=', $alta))
                ->where('individual_de', $individual)
                // Una anulada no ocupa el lugar: se puede hacer de nuevo. Un pago individual
                // dejó libre la clave única al anularse ({@see AnularPlanilla}); una quincena
                // o una mensual la deja ahora, al volver a hacerse ({@see liberarAnuladas()}).
                ->where('estado', '!=', 'anulada')
                ->first();

            if ($existente === null && $persona !== null && IndemnizacionBaja::es($datos['clase'])) {
                $this->exigirIndemnizacion($persona, $datos['clase'], CarbonImmutable::parse($datos['fecha_pago']), $datos['fecha']);
            } elseif ($existente === null && $persona !== null) {
                $this->exigirVacacionesPorPagar($persona, CarbonImmutable::parse($datos['fecha_pago']));
            }

            if ($existente !== null) {
                // Volver a abrir una quincena que ya existe la devuelve con lo que se
                // haya escrito. Pero si todavía está VACÍA se siembra igual: es el caso
                // de un borrador creado antes de que existiera la carga automática, y
                // dejarlo en blanco obligaría a escribir a mano justo lo que este
                // cambio venía a evitar. `precargarActivos` no toca una planilla que ya
                // tenga líneas.
                $this->precargarActivos($usuario, $existente);

                return $existente;
            }

            if ($individual === 0) {
                $this->liberarAnuladas($usuario, $datos['tipo_periodo'], $datos['clase'], $periodo);
            }

            try {
                $planilla = Planilla::create([
                    'clave' => (string) Str::uuid(),
                    'tipo_periodo' => $datos['tipo_periodo'],
                    'periodo' => $periodo['periodo'],
                    'clase' => $datos['clase'],
                    'individual_de' => $individual,
                    'desde' => $periodo['desde'],
                    'hasta' => $periodo['hasta'],
                    // Quien llama al servicio sin pasar por HTTP puede mandar '' (la regla
                    // `nullable` lo acepta); MySQL estricto no guarda '' en una fecha.
                    'fecha_pago' => blank($datos['fecha_pago'] ?? null) ? null : $datos['fecha_pago'],
                    'moneda' => $datos['moneda'],
                    'estado' => 'borrador',
                    'observaciones' => $datos['observaciones'] ?? null,
                    'registrado_por' => $usuario->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                // Otra pantalla la generó en el mismo instante: el índice único la frenó.
                throw ValidationException::withMessages(['periodo' => ($individual > 0 ? (IndemnizacionBaja::es($datos['clase']) ? 'Ese pago de indemnización' : 'Ese pago de vacaciones') : 'Esa planilla')
                    .' se acaba de generar desde otra pantalla. Buscalo en la lista de Planillas antes de intentarlo de nuevo.']);
            }

            $this->precargarActivos($usuario, $planilla);

            return $planilla;
        });
    }

    /**
     * EL ORDEN DE LOS CANDADOS DE PLANILLA. Uno solo, en todos los caminos que escriben una
     * planilla (generar, abrir, guardar líneas, confirmar y anular):
     *
     *   1. quien anula, en anular (como en los pagos de Gastos);
     *   2. las fichas de TODAS las personas de la planilla, en una sola sentencia y por
     *      id ascendente ({@see bloquearFichas()}; el aguinaldo, todas las fichas);
     *   3. la planilla;
     *   4. lo demás: anticipos, pagos, gastos y cuotas.
     *
     * Nunca una ficha después de la planilla: guardar una línea escribe un detalle que
     * apunta a la ficha, y confirmar las bloquea antes; en distinto orden, dos pedidos
     * podían quedar esperándose. Si con la planilla ya tomada aparece una persona que no
     * estaba en el conjunto, se suelta todo y se empieza de nuevo ({@see conCandados()}).
     *
     * @param  array<int, int|string>  $ids
     */
    public function bloquearFichas(array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids !== []) {
            PlanillaEmpleado::whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    /**
     * Corre `$trabajo` en una transacción con tres intentos ante un interbloqueo, como los
     * pagos, y vuelve a empezar (hasta tres veces) si cambiaron las personas de la planilla
     * mientras se tomaban los candados ({@see PersonasCambiaron}). Dentro de otra
     * transacción no reintenta: soltar candados solo lo puede hacer la de afuera.
     *
     * `$personas`, si viene, dice a quiénes bloquear y se vuelve a llamar ANTES de cada
     * intento, fuera de la transacción: si cambiaron las personas, el intento siguiente
     * tiene que bloquear el conjunto nuevo, no repetir el viejo. Lo que devuelve le llega a
     * `$trabajo` como argumento.
     *
     * @template T
     *
     * @param  \Closure(mixed): T  $trabajo
     * @param  (\Closure(): list<int>)|null  $personas
     * @return T
     */
    public function conCandados(\Closure $trabajo, ?\Closure $personas = null): mixed
    {
        if (DB::transactionLevel() > 0) {
            $conjunto = $personas ? $personas() : null;

            return DB::transaction(fn () => $trabajo($conjunto));
        }

        for ($intento = 1; ; $intento++) {
            $conjunto = $personas ? $personas() : null;

            try {
                return DB::transaction(fn () => $trabajo($conjunto), 3);
            } catch (PersonasCambiaron $e) {
                if ($intento >= 3) {
                    throw ValidationException::withMessages(['planilla' => 'Cambiaron las personas de la planilla mientras se guardaba. Intentá de nuevo.']);
                }
            }
        }
    }

    /**
     * Bloquea las fichas de quienes van a estar en la planilla que se abre, antes que la
     * planilla ({@see bloquearFichas()}): la persona de un pago individual (vacaciones,
     * indemnización), todas en el aguinaldo, y en las demás quienes se le van a proponer.
     * Devuelve la persona del pago individual.
     *
     * Dos pagos de la misma persona a la vez (dos pestañas, dos meses) se esperan: el
     * segundo ve el primero y no paga dos veces el mismo año. En MySQL (REPEATABLE READ)
     * la foto de lo que lee la transacción se toma en su primera lectura común, así que
     * este bloqueo tiene que ser LO PRIMERO de la transacción de afuera: por eso
     * {@see GenerarPlanilla} lo llama antes de abrir. En una planilla de varios, saber a
     * quiénes bloquear exige leerlos antes; lo que decide dinero al confirmar se lee con
     * candado ({@see pagadoEnElMes()}).
     *
     * @param  array<string, mixed>  $datos
     */
    public function bloquearPersona(array $datos): ?PlanillaEmpleado
    {
        $clase = $this->texto($datos, 'clase');

        if ($clase === 'aguinaldo') {
            $this->bloquearPersonasDelAguinaldo();
            $this->fichasBloqueadas = null;

            return null;
        }
        // El mismo entero que acepta la regla `integer` de {@see abrir()}: «+5» o « 5» también
        // son la persona 5, y tienen que bloquearla y pasar por sus comprobaciones.
        $id = is_scalar($datos['empleado'] ?? null)
            ? filter_var($datos['empleado'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;

        if ($clase === VacacionesAnuales::CLASE || IndemnizacionBaja::es($clase)) {
            $this->fichasBloqueadas = $id === false ? [] : [$id];

            return $id === false ? null : PlanillaEmpleado::whereKey($id)->lockForUpdate()->first();
        }

        $this->fichasBloqueadas = $this->candidatos($datos);
        $this->bloquearFichas($this->fichasBloqueadas);

        return null;
    }

    /**
     * Quiénes se le van a proponer a una planilla de varios, con los datos sin validar
     * todavía: si no forman un período, nadie (lo frena la validación de {@see abrir()}).
     *
     * @param  array<string, mixed>  $datos
     * @return array<int, int>
     */
    private function candidatos(array $datos): array
    {
        $clase = $this->texto($datos, 'clase');
        $tipo = $this->texto($datos, 'tipo_periodo');
        $fecha = $this->texto($datos, $this->prestaciones->es($clase) ? 'fecha_pago' : 'fecha');

        if (! array_key_exists($clase, Planilla::CLASES) || ! array_key_exists($tipo, Planilla::TIPOS_PERIODO)
            || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $fecha) !== 1 || ! checkdate((int) substr($fecha, 5, 2), (int) substr($fecha, 8, 2), (int) substr($fecha, 0, 4))) {
            return [];
        }

        $periodo = $this->periodos->para($this->prestaciones->es($clase) ? 'mensual' : $tipo, CarbonImmutable::parse($fecha));
        $planilla = (new Planilla)->forceFill(['clase' => $clase, 'tipo_periodo' => $tipo, 'desde' => $periodo['desde'], 'hasta' => $periodo['hasta']]);

        return $this->entranEn(PlanillaEmpleado::query(), $planilla)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Un dato sin validar, como texto. Una lista en su lugar no es ninguno: la rechaza después
     * la validación de {@see abrir()}.
     *
     * @param  array<string, mixed>  $datos
     */
    private function texto(array $datos, string $campo): string
    {
        return is_scalar($datos[$campo] ?? null) ? (string) $datos[$campo] : '';
    }

    /**
     * El aguinaldo es de todas las personas a la vez y una vez por año, pero su planilla
     * es del MES en que se paga: dos aguinaldos en meses distintos no chocan en la clave
     * única. Para que dos generaciones —o una generación y una confirmación— no se pisen,
     * las dos toman el candado de las fichas, que es el mismo mecanismo de vacaciones e
     * indemnización con su persona. La segunda espera, y cuando entra ya ve a quién le
     * pagó la primera ({@see PrestacionAnual::calcular()}, `repetido`).
     *
     * Todas las fichas, y siempre por id: en el mismo orden dos pedidos no pueden quedar
     * esperándose entre sí. Como en {@see bloquearPersona()}, va antes de leer nada.
     */
    public function bloquearPersonasDelAguinaldo(): void
    {
        PlanillaEmpleado::query()->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /**
     * Deja libre el lugar de una quincena o una mensual anulada, para volver a hacerla.
     *
     * La anulada se queda como está —motivo, líneas, deudas extinguidas, pagos revertidos
     * y papeles firmados— y solo cambia su clave técnica a «2026-11-Q1-A{id}», como un
     * pago individual al anularse. En pantalla sigue siendo «2026-11-Q1»
     * ({@see Planilla::periodo()}).
     *
     * Solo lo frena una deuda de una anulada de ese período que siga VIVA en Gastos: con un
     * pago vigente o con saldo pendiente, porque alguien revirtió el ajuste que la dejó en
     * cero al anularla. Hacerla de nuevo dejaría dos deudas con la misma persona por la
     * misma quincena, y se le podría pagar dos veces. Un pago revertido no frena.
     *
     * @param  array{periodo: string, desde: string, hasta: string, etiqueta: string}  $periodo
     */
    private function liberarAnuladas(User $usuario, string $tipo, string $clase, array $periodo): void
    {
        // También las que ya dejaron el lugar. Primero SIN candado: casi nunca hay una, y en
        // MySQL un candado sobre filas que no existen toma un hueco del índice que dos
        // generaciones a la vez comparten; al insertar, cada una espera a la otra y MySQL
        // corta una (bloqueo mutuo) con un error 500 en vez del mensaje de {@see abrir()}.
        $ids = Planilla::where('tipo_periodo', $tipo)
            ->where(fn ($q) => $q->where('periodo', $periodo['periodo'])->orWhere('periodo', 'like', $periodo['periodo'].'-A%'))
            ->where('clase', $clase)
            ->where('individual_de', 0)
            ->where('estado', 'anulada')
            ->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        // Por id: bloquea solo esas filas. Releídas con el candado, por si otra pantalla
        // acaba de dejar libre o de borrar alguna.
        $anuladas = Planilla::whereKey($ids)->where('estado', 'anulada')->lockForUpdate()->get();

        $gastos = DB::table('planilla_detalles')->whereIn('planilla_id', $anuladas->modelKeys())->whereNotNull('gasto_id')->pluck('gasto_id')
            ->merge(DB::table('planilla_obligaciones_terceros')->whereIn('planilla_id', $anuladas->modelKeys())->whereNotNull('gasto_id')->pluck('gasto_id'));

        $conPagos = $pendientes = [];
        foreach (Cuota::whereIn('gasto_id', $gastos)->with('gasto:id,beneficiario')->get() as $cuota) {
            if ($this->saldos->aplicado($cuota->id) > 0) {
                $conPagos[] = $cuota->gasto->beneficiario;
            } elseif ($this->saldos->pendienteCuota($cuota) > 0) {
                $pendientes[] = $cuota->gasto->beneficiario;
            }
        }

        $quienes = function (array $nombres): string {
            $nombres = collect($nombres)->unique()->sort()->values();

            return $nombres->take(5)->implode(', ').($nombres->count() > 5 ? ' y otros' : '');
        };

        $cual = 'la planilla «'.$anuladas->first()?->nombreConAnio().'»';

        // Un pago a una anulada supone que se revirtió el ajuste de la anulación: al
        // revertir el pago, la deuda vuelve a quedar pendiente. Por eso se piden los dos pasos.
        if ($conPagos !== []) {
            throw ValidationException::withMessages([
                'periodo' => 'No se puede volver a hacer: '.$cual.' anulada tiene pagos sin revertir ('.$quienes($conPagos).'). '
                    .'Revertí primero esos pagos, cada uno con su motivo, y en Gastos dejá esas deudas otra vez en cero con un ajuste, '
                    .'como quedaron al anularla. Después volvé a generarla.',
            ]);
        }

        if ($pendientes !== []) {
            throw ValidationException::withMessages([
                'periodo' => 'No se puede volver a hacer: '.$cual.' anulada tiene deudas pendientes en Gastos ('.$quienes($pendientes).'), '
                    .'porque se revirtió el ajuste que las dejó en cero al anularla. '
                    .'Dejalas otra vez en cero con un ajuste, con su motivo, y después volvé a generarla.',
            ]);
        }

        // Solo una ocupa el lugar en la clave única; las de antes ya lo dejaron.
        $ocupa = $anuladas->first(fn (Planilla $p) => $p->getRawOriginal('periodo') === $periodo['periodo']);

        if ($ocupa === null) {
            return;
        }

        $ocupa->update(['periodo' => $periodo['periodo'].'-A'.$ocupa->id]);

        // Sin importes: la bitácora la ve quien no tiene `planilla.salarios`.
        activity('planilla')->performedOn($ocupa)->causedBy($usuario)
            ->withProperties(['periodo' => $periodo['periodo']])
            ->log('dejó libre su período para volver a hacerla');
    }

    /** Que la persona de un pago de vacaciones de verdad las tenga por pagar en esa fecha. */
    private function exigirVacacionesPorPagar(PlanillaEmpleado $empleado, CarbonImmutable $pago): void
    {
        // Lo mismo que el `max` del campo. Un pago con fecha de un mes que no llegó dejaría
        // un pago «del futuro» que frena borrar las quincenas de por medio. Con este tope
        // tampoco se puede pagar un año sin trabajar: el año que paga una fecha termina, a
        // más tardar, el fin de su mes, y el que se cumple este mes sí se paga.
        if ($pago > CarbonImmutable::now()->endOfMonth()) {
            throw ValidationException::withMessages([
                'fecha_pago' => 'La fecha de pago no puede ser de un mes que todavía no llegó.',
            ]);
        }

        $baja = $empleado->baja_el === null ? null : CarbonImmutable::parse((string) $empleado->baja_el)->toDateString();
        $motivo = ! $empleado->activo || ($baja !== null && $baja < $pago->startOfMonth()->toDateString())
            ? 'no está activa en planilla'
            : $this->prestaciones->calcular(VacacionesAnuales::CLASE, $empleado, null, $pago)['fuera'];

        if ($motivo !== null) {
            throw ValidationException::withMessages(['empleado' => $empleado->nombre.' no tiene vacaciones por pagar: '.$motivo.'.']);
        }
    }

    /**
     * Que a la persona de verdad le corresponda ESE pago por su baja, con la persona ya
     * bloqueada: dada de baja, con el motivo de la clase, sin otro pago vigente de la misma
     * baja y con todo lo que hace falta para calcularlo.
     */
    private function exigirIndemnizacion(PlanillaEmpleado $empleado, string $clase, CarbonImmutable $pago, string $baja): void
    {
        // Lo mismo que en vacaciones: un pago «del futuro» frenaría borrar las quincenas.
        if ($pago > CarbonImmutable::now()->endOfMonth()) {
            throw ValidationException::withMessages(['fecha_pago' => 'La fecha de pago no puede ser de un mes que todavía no llegó.']);
        }

        // La baja se leyó antes del bloqueo: si cambió a la vez, que no pase de largo.
        if ($empleado->baja_el === null || CarbonImmutable::parse((string) $empleado->baja_el)->toDateString() !== $baja) {
            throw ValidationException::withMessages(['empleado' => 'La baja de '.$empleado->nombre.' cambió mientras tanto. Volvé a calcularla desde su ficha.']);
        }

        if ($pago->toDateString() < $baja) {
            throw ValidationException::withMessages(['fecha_pago' => 'La fecha de pago no puede ser anterior a la baja ('.CarbonImmutable::parse($baja)->format('d/m/Y').').']);
        }

        $calculo = $this->prestaciones->calcular($clase, $empleado, null, $pago);

        if ($calculo['fuera'] !== null || $calculo['falta'] !== null) {
            throw ValidationException::withMessages(['empleado' => $empleado->nombre.': '
                .($calculo['fuera'] ?? 'falta '.$calculo['falta'].' para calcularlo').'.']);
        }
    }

    /**
     * Deja la quincena lista para REVISAR: las personas activas ya puestas, cada una
     * con el importe habitual que estaba vigente cuando empezó el período.
     *
     * Es el corazón de la simplificación. Antes, abrir una quincena daba una hoja en
     * blanco y había que volver a escribir a las mismas personas y sus mismos importes,
     * quince días tras quince días. Ahora lo normal es abrir, mirar y confirmar;
     * escribir es la excepción.
     *
     * ── Qué se trae y qué NO ──
     *
     * Se trae la persona y su importe habitual vigente. ISSS, AFP y renta los agrega
     * {@see guardarLineas()}, que es por donde pasa toda línea.
     *
     * Los extras y los demás descuentos **arrancan vacíos** en cada quincena, y es
     * deliberado: un extra que se copia solo termina pagándose dos veces, porque nadie
     * revisa lo que ya estaba ahí. Los anticipos tampoco se descuentan solos: se
     * muestran con su saldo para que se elija cuánto.
     *
     * ── Quién entra ──
     *
     * Quien estuvo activo algún día del período ({@see entranEn()}). Quien causó baja el
     * 05 entra en la quincena del 1 al 15, que es la última que trabajó, con esos 5 días, y
     * no aparece en la siguiente. Las líneas guardadas son una foto: esto solo decide qué
     * se PROPONE al abrir.
     *
     * ── Idempotencia ──
     *
     * Solo actúa sobre una planilla en borrador y sin líneas. Reabrir la misma quincena
     * devuelve la que ya existía, con lo que se haya escrito, y no siembra nada encima.
     */
    private function precargarActivos(User $usuario, Planilla $planilla): void
    {
        if (! $planilla->borrador() || PlanillaDetalle::where('planilla_id', $planilla->id)->exists()) {
            return;
        }

        $empleados = PlanillaEmpleado::query()
            // La indemnización es de quien ya se fue: no se mira si sigue activa.
            ->unless($planilla->esIndemnizacion(), fn ($q) => $this->entranEn($q, $planilla))
            // Un pago individual (vacaciones, indemnización) es solo de su persona.
            ->when($planilla->individual_de > 0, fn ($q) => $q->whereKey($planilla->individual_de))
            ->orderBy('nombre')
            ->get();

        if ($empleados->isEmpty()) {
            return;
        }

        // Alguien que no estaba cuando se tomaron las fichas: su ficha quedaría después de la
        // planilla. Se empieza de nuevo ({@see bloquearFichas()}).
        if ($this->fichasBloqueadas !== null && array_diff($empleados->modelKeys(), $this->fichasBloqueadas) !== []) {
            throw new PersonasCambiaron;
        }

        if ($this->prestaciones->es($planilla->clase)) {
            $this->guardarLineas($usuario, $planilla, $this->lineasDePrestacion($planilla, $empleados));

            return;
        }

        $propuestos = $this->salariosPropuestos($empleados, $planilla);

        $lineas = $empleados->map(fn (PlanillaEmpleado $e) => [
            'planilla_empleado_id' => $e->id,
            // Sin habitual registrado se propone 0.00 y la pantalla lo marca como algo
            // que falta. No se inventa un importe: que aparezca en blanco y cante es
            // mejor que un número que nadie escribió.
            'salario' => Dinero::decimal($propuestos[$e->id]['centavos'] ?? 0),
            // Quien entró o se fue a mitad: el recibo dice qué días se le pagan.
            'periodo_desde' => $propuestos[$e->id]['desde'],
            'periodo_hasta' => $propuestos[$e->id]['hasta'],
            'conceptos' => [],
        ])->all();

        $this->guardarLineas($usuario, $planilla, $lineas);
    }

    /**
     * El salario que se propone a cada persona en esta planilla: al abrirla y al agregar a
     * alguien a mano. El habitual del período, o solo los días trabajados de quien entró o
     * se fue a mitad ({@see diasTrabajados()}): sueldo mensual ÷ 30 × días, al centavo, la
     * mitad hacia arriba. `centavos` null: nadie dijo cuánto gana.
     *
     * @param  Collection<int, PlanillaEmpleado>  $empleados
     * @return array<int, array{centavos: ?int, desde: ?string, hasta: ?string}>
     */
    public function salariosPropuestos(Collection $empleados, Planilla $planilla): array
    {
        $habituales = $this->habitualesDelPeriodo($empleados, $planilla);
        $propuestos = [];

        foreach ($empleados as $empleado) {
            $dias = $this->diasTrabajados($empleado, $planilla);

            if ($dias === null) {
                $propuestos[$empleado->id] = ['centavos' => $habituales[$empleado->id] ?? null, 'desde' => null, 'hasta' => null];

                continue;
            }

            // El sueldo del primer día que trabajó: quien entró a mitad lo tiene desde ese día.
            $mensual = $this->sueldos->mensualesEn(collect([$empleado]), $dias['desde'])[$empleado->id] ?? null;

            $propuestos[$empleado->id] = [
                'centavos' => $mensual === null ? null : intdiv(2 * $mensual * $dias['dias'] + 30, 60),
                'desde' => $dias['desde'],
                'hasta' => $dias['hasta'],
            ];
        }

        return $propuestos;
    }

    /**
     * El sueldo de siempre para este período, por persona: el importe por pago vigente al
     * empezar, y en la planilla mensual normal el sueldo del mes entero (Melqui, 12/11/2026).
     *
     * @param  Collection<int, PlanillaEmpleado>  $empleados
     * @return array<int, int> empleado_id => centavos
     */
    public function habitualesDelPeriodo(Collection $empleados, Planilla $planilla): array
    {
        return $this->descuentos->pagosDelMes($planilla) === 1
            ? $this->sueldos->mensualesEn($empleados, $planilla->desde->toDateString())
            : $this->sueldos->vigentesEn($empleados, $planilla->desde->toDateString());
    }

    /**
     * Los días que trabajó en el período quien entró o se fue a mitad, o null si no entró
     * ni se fue dentro de él. El día de ingreso y el de la baja cuentan como trabajados
     * (Melqui, 12/11/2026).
     *
     * Son los días reales del calendario: el 31 cuenta como un día más y febrero cuenta los
     * suyos, sin pasar el 28 a 30. «Se les pagan los días que trabajan, independientemente
     * de cuántos días tenga el mes» (Melqui, 12/11/2026). Quien trabajó el período entero
     * no pasa por acá: cobra el habitual de siempre, sin contar días.
     *
     * Solo en una planilla normal quincenal o mensual: las demás no pagan días.
     *
     * @return array{desde: string, hasta: string, dias: int, entro: ?CarbonImmutable, se_fue: ?CarbonImmutable}|null
     */
    public function diasTrabajados(PlanillaEmpleado $empleado, Planilla $planilla): ?array
    {
        if ($planilla->clase !== 'regular' || ! in_array($planilla->tipo_periodo, ['quincenal', 'mensual'], true)) {
            return null;
        }

        $desde = CarbonImmutable::parse($planilla->desde->toDateString());
        $hasta = CarbonImmutable::parse($planilla->hasta->toDateString());
        $alta = $empleado->alta_el === null ? null : CarbonImmutable::parse($empleado->alta_el->toDateString());
        $baja = $empleado->baja_el === null ? null : CarbonImmutable::parse((string) $empleado->baja_el)->startOfDay();

        $entro = $alta !== null && $alta > $desde && $alta <= $hasta ? $alta : null;
        $seFue = $baja !== null && $baja >= $desde && $baja < $hasta ? $baja : null;

        if ($entro === null && $seFue === null) {
            return null;
        }

        $inicio = $entro ?? $desde;
        $fin = $seFue ?? $hasta;

        return [
            'desde' => $inicio->toDateString(),
            'hasta' => $fin->toDateString(),
            'dias' => (int) $inicio->diffInDays($fin) + 1,
            'entro' => $entro,
            'se_fue' => $seFue,
        ];
    }

    /**
     * A quién se le puede proponer esta planilla.
     *
     * Quien está activo y no se fue antes de que empezara el período, como siempre. Y en
     * una planilla que paga TIEMPO (una quincena, una mensual), también quien fue dado de
     * baja con fecha dentro del período o después: la baja apaga a la persona en el acto,
     * pero esos días los trabajó, y sin esto su última quincena no quedaba en ninguna
     * planilla. Se le proponen solo esos días ({@see salariosPropuestos()}). Quien entra
     * después de que termine el período no está en él.
     *
     * Aguinaldo, Quincena 25 y vacaciones no pagan tiempo de un período: siguen siendo de
     * quien está activo. Lo de quien se fue va en su indemnización.
     *
     * @param  Builder<PlanillaEmpleado>  $consulta
     * @return Builder<PlanillaEmpleado>
     */
    public function entranEn(Builder $consulta, Planilla $planilla): Builder
    {
        $pagaTiempo = ! $this->prestaciones->es($planilla->clase);

        return $consulta->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('activo', true)
                ->where(fn ($q) => $q->whereNull('baja_el')->orWhereDate('baja_el', '>=', $planilla->desde)))
            ->when($pagaTiempo, fn ($q) => $q->orWhere(fn ($q) => $q->where('activo', false)
                ->whereDate('baja_el', '>=', $planilla->desde))))
            ->when($pagaTiempo, fn ($q) => $q->where(fn ($q) => $q->whereNull('alta_el')
                ->orWhereDate('alta_el', '<=', $planilla->hasta)));
    }

    /**
     * Una línea por persona, con el monto como ingreso: así se corrige a mano y sale en el
     * recibo como cualquier otro. El salario va en cero porque esto no paga tiempo. A quien
     * le falta un dato se le deja la línea vacía, y {@see reparosParaConfirmar()} lo frena.
     *
     * @param  Collection<int, PlanillaEmpleado>  $empleados
     * @return array<int, array<string, mixed>>
     */
    private function lineasDePrestacion(Planilla $planilla, Collection $empleados): array
    {
        $pago = $this->fechaDePago($planilla);
        $mensuales = $this->sueldos->mensualesEn($empleados, $pago->toDateString());
        $lineas = [];

        foreach ($empleados as $empleado) {
            $calculo = $this->prestaciones->calcular($planilla->clase, $empleado, $mensuales[$empleado->id] ?? null, $pago, $planilla->id);

            if ($calculo['fuera'] !== null) {
                continue;
            }

            $lineas[] = [
                'planilla_empleado_id' => $empleado->id,
                'salario' => '0.00',
                'conceptos' => $calculo['falta'] !== null ? [] : [[
                    'tipo' => 'ingreso',
                    'concepto' => $calculo['concepto'] ?? $this->prestaciones->concepto($planilla->clase, $pago),
                    'importe' => Dinero::decimal($calculo['centavos']),
                ]],
                // Las vacaciones de un aniversario de otro mes dicen cuándo fue.
                'observaciones' => $calculo['nota'] ?? null,
            ];
        }

        return $lineas;
    }

    private function fechaDePago(Planilla $planilla): CarbonImmutable
    {
        return CarbonImmutable::parse(($planilla->fecha_pago ?? $planilla->hasta)->toDateString());
    }

    /**
     * Pone la fecha de hoy como fecha de pago de un borrador que se terminó tarde. La pide una
     * persona, nunca sola: puede ser que de verdad se haya pagado ese día. No toca ningún importe.
     */
    public function pagarHoy(User $usuario, Planilla $planilla): Planilla
    {
        $this->autorizar($usuario);

        return DB::transaction(function () use ($usuario, $planilla) {
            $planilla = Planilla::whereKey($planilla->id)->lockForUpdate()->firstOrFail();
            $this->exigirBorrador($planilla);

            $hoy = HoraNegocio::hoy();
            $antes = blank($planilla->fecha_pago) ? null : CarbonImmutable::parse($planilla->fecha_pago);

            // Un doble toque manda el pedido dos veces: el segundo ya no cambia nada ni se anota.
            if ($antes?->toDateString() === $hoy->toDateString()) {
                return $planilla;
            }

            if ($motivo = $this->motivoContraPagarHoy($planilla)) {
                throw ValidationException::withMessages(['fecha_pago' => $motivo]);
            }

            $planilla->update(['fecha_pago' => $hoy->toDateString()]);

            activity('planilla')->performedOn($planilla)->causedBy($usuario)
                ->log('cambió la fecha de pago del '.($antes?->format('d/m/Y') ?? '—').' al '.$hoy->format('d/m/Y'));

            return $planilla;
        });
    }

    /**
     * Por qué esta planilla no puede pasar a pagarse hoy, si no puede. La usa también la
     * pantalla, para no ofrecer lo que después se rechaza.
     *
     * En una quincena o una mensual la fecha de pago solo va en el papel. Las prestaciones se
     * calcularon para el mes de esa fecha (el año de servicio, lo ya cotizado), y las vacaciones
     * con el sueldo de ese día. Al aguinaldo y la Quincena 25 el monto se lo comparan los avisos
     * ({@see avisosDePrestacion()}).
     */
    public function motivoContraPagarHoy(Planilla $planilla): ?string
    {
        if (! $this->prestaciones->es($planilla->clase)) {
            return null;
        }

        $hoy = HoraNegocio::fechaHoy();
        $pago = $this->fechaDePago($planilla);

        // Primero esto: si hoy ya no se puede pagar, borrarla para hacerla de nuevo no sirve.
        try {
            $this->prestaciones->exigirFechaDePago($planilla->clase, $hoy, $pago);
        } catch (ValidationException $e) {
            return $e->getMessage();
        }

        // La que se está revisando sin guardar se calcula de nuevo con la fecha que se le ponga.
        if ($planilla->wasRecentlyCreated) {
            return null;
        }

        if ($pago->format('Y-m') !== substr($hoy, 0, 7)) {
            return 'Este borrador es de un pago de otro mes: para pagarlo hoy, borralo y hacelo de nuevo.';
        }

        if ($planilla->esVacaciones()) {
            $personas = PlanillaEmpleado::whereKey($planilla->detalles()->pluck('planilla_empleado_id'))->get();

            if ($this->sueldos->mensualesEn($personas, $pago->toDateString()) !== $this->sueldos->mensualesEn($personas, $hoy)) {
                return 'Las vacaciones se pagan con el sueldo del día de pago, y cambió después del '.$pago->format('d/m/Y')
                    .': para pagarlas hoy, borralas y hacelas de nuevo.';
            }
        }

        return null;
    }

    /**
     * Lo de ley del aguinaldo o la Quincena 25 de cada persona, con lo de hoy: la misma
     * cuenta con que se arma ({@see lineasDePrestacion()}). Null si le falta un dato; en el
     * aguinaldo, también si no le toca. A quien la ley deja afuera de la Quincena 25 le toca
     * 0.00: {@see reparosParaConfirmar()} dice por qué.
     *
     * @param  Collection<int, PlanillaEmpleado>  $empleados
     * @return array<int, ?int> empleado_id => centavos
     */
    public function aguinaldosDeLey(Planilla $planilla, Collection $empleados): array
    {
        $pago = $this->fechaDePago($planilla);
        $mensuales = $this->sueldos->mensualesEn($empleados, $pago->toDateString());
        $deLey = [];

        foreach ($empleados as $empleado) {
            $calculo = $this->prestaciones->calcular($planilla->clase, $empleado, $mensuales[$empleado->id] ?? null, $pago, $planilla->id);
            $leToca = $calculo['fuera'] === null || $planilla->clase === 'quincena25';
            $deLey[$empleado->id] = $calculo['falta'] === null && $leToca ? $calculo['centavos'] : null;
        }

        return $deLey;
    }

    /**
     * El nombre con que sale en el recibo, «Aguinaldo 2026» o «Quincena 25 2027»: lo pone el
     * servidor, no la pantalla.
     */
    public function conceptoDelAguinaldo(Planilla $planilla): string
    {
        return $this->prestaciones->concepto($planilla->clase, $this->fechaDePago($planilla));
    }

    /**
     * Las líneas de un aguinaldo o una Quincena 25 como las guarda el servidor, mande lo que
     * mande la pantalla.
     *
     * Sin salario ni período: no pagan tiempo ({@see lineasDePrestacion()}) y el total es
     * salario más ingresos. Quitar a alguien y volver a agregarlo ponía su sueldo de siempre
     * en el campo escondido, y se pagaba sueldo más aguinaldo. Va un solo monto por persona,
     * con el nombre del recibo: si la empresa le da más, se sube ese.
     *
     * En el aguinaldo los descuentos no se tocan. La Quincena 25 no lleva ninguno, y no se le
     * pone monto a quien la ley deja afuera ({@see exigirQueLeToque()}).
     *
     * @param  array<int, array<string, mixed>>  $lineas  ya validadas
     * @return array<int, array<string, mixed>>
     */
    private function lineasDelAguinaldo(Planilla $planilla, array $lineas): array
    {
        $concepto = $this->conceptoDelAguinaldo($planilla);
        $q25 = $planilla->clase === 'quincena25';

        foreach ($lineas as $i => $linea) {
            $conceptos = $linea['conceptos'] ?? [];
            // Un concepto sin importe no se guarda ({@see guardarLineas()}): no es un monto.
            $conImporte = fn (array $c) => trim((string) ($c['importe'] ?? '')) !== '';
            $montos = array_filter($conceptos, fn (array $c) => $c['tipo'] === 'ingreso' && $conImporte($c));

            if (count($montos) > 1) {
                throw ValidationException::withMessages([
                    'lineas' => $q25
                        ? 'En la Quincena 25 va un solo monto por persona. Si la empresa le da más, subí ese monto.'
                        : 'En un aguinaldo va un solo monto por persona. Si la empresa le da más, subí el monto del aguinaldo.',
                ]);
            }

            // Se paga «de forma íntegra y sin ningún descuento», y es inembargable (DL 499
            // Arts. 1 y 4; Instructivo 01/2026 del MTPS, 4.1).
            if ($q25 && array_filter($conceptos, fn (array $c) => $c['tipo'] === 'descuento' && $conImporte($c)) !== []) {
                throw ValidationException::withMessages([
                    'lineas' => 'La Quincena 25 se paga entera: la ley no deja descontarle nada, ni adelantos ni préstamos.'
                        .' El adelanto se descuenta en la quincena que sigue.',
                ]);
            }

            $lineas[$i] = array_merge($linea, [
                'salario' => '0.00',
                'periodo_desde' => null,
                'periodo_hasta' => null,
                'conceptos' => array_map(fn (array $c) => $c['tipo'] === 'ingreso' ? array_merge($c, ['concepto' => $concepto]) : $c, $conceptos),
            ]);
        }

        if ($q25) {
            $this->exigirQueLeToque($planilla, $lineas);
        }

        return $lineas;
    }

    /**
     * Que no se le ponga un monto de Quincena 25 a quien no le toca ({@see sinQuincena25()}).
     * El papel diría «Quincena 25», sin ISSS, AFP ni renta, y para esa persona sería un bono
     * que sí los paga (Melqui: que lo frene). En cero se puede guardar, y
     * {@see reparosParaConfirmar()} dice por qué no se genera.
     *
     * @param  array<int, array<string, mixed>>  $lineas  ya validadas
     */
    private function exigirQueLeToque(Planilla $planilla, array $lineas): void
    {
        $conMonto = array_filter($lineas, fn (array $linea) => collect($linea['conceptos'] ?? [])
            ->contains(fn (array $c) => $c['tipo'] === 'ingreso' && trim((string) ($c['importe'] ?? '')) !== '' && Dinero::centavos((string) $c['importe']) > 0));

        if ($conMonto === []) {
            return;
        }

        $empleados = PlanillaEmpleado::whereKey(array_column($conMonto, 'planilla_empleado_id'))->orderBy('nombre')->get();
        $sinQuincena25 = $this->sinQuincena25($planilla, $empleados);
        $errores = [];

        foreach ($empleados as $empleado) {
            if (isset($sinQuincena25[$empleado->id])) {
                $errores[] = $empleado->nombre.': '.$sinQuincena25[$empleado->id];
            }
        }

        if ($errores !== []) {
            throw ValidationException::withMessages(['lineas' => $errores]);
        }
    }

    /**
     * Por qué no le toca la Quincena 25 a cada persona a quien no le toca, para frenarla y
     * decirlo en su fila. Vacío fuera de la Quincena 25.
     *
     * - Quien no entra en la planilla ({@see entranEn()}): se fue, y lo suyo va en su
     *   liquidación (Instructivo 01/2026, 4.12 b). Pasa si se dio de baja con el borrador
     *   ya armado, o si alguien la manda a mano.
     * - Quien la ley deja afuera: gana más de $1,500 al mes el día del pago o entró después
     *   del corte (DL 499 Art. 2; Instructivo 01/2026, 4.10 a).
     *
     * @param  Collection<int, PlanillaEmpleado>  $empleados
     * @return array<int, string> empleado_id => «no le toca la Quincena 25 (…). Quitala; …»
     */
    public function sinQuincena25(Planilla $planilla, Collection $empleados): array
    {
        if ($planilla->clase !== 'quincena25' || $empleados->isEmpty()) {
            return [];
        }

        $pago = $this->fechaDePago($planilla);
        $mensuales = $this->sueldos->mensualesEn($empleados, $pago->toDateString());
        $entran = $this->entranEn(PlanillaEmpleado::whereKey($empleados->pluck('id')->all()), $planilla)->pluck('id')->all();
        $motivos = [];

        foreach ($empleados as $empleado) {
            if (! in_array($empleado->id, $entran)) {
                $motivos[$empleado->id] = ($empleado->baja_el === null ? 'está de baja' : 'tiene baja el '.CarbonImmutable::parse((string) $empleado->baja_el)->format('d/m/Y'))
                    .': lo que le toque de la Quincena 25 va en su liquidación. Quitala.';

                continue;
            }

            $fuera = $this->prestaciones->calcular($planilla->clase, $empleado, $mensuales[$empleado->id] ?? null, $pago, $planilla->id)['fuera'];

            if ($fuera !== null) {
                $motivos[$empleado->id] = 'no le toca la Quincena 25 ('.$fuera.'). Quitala; si le querés dar algo, va como extra en una quincena normal.';
            }
        }

        return $motivos;
    }

    /**
     * Guarda las líneas del borrador. Reemplaza lo que había: el formulario manda
     * SIEMPRE la planilla completa, así que quitar a alguien es no mandarlo.
     *
     * @param  array<int, array<string, mixed>>  $lineas
     */
    public function guardarLineas(User $usuario, Planilla $planilla, array $lineas): Planilla
    {
        $this->autorizar($usuario);
        $this->exigirBorrador($planilla);

        $lineas = $this->validar($lineas);

        // Un pago individual es de UNA persona, y es la suya: tampoco se agrega otra a mano.
        if ($planilla->esIndividual()) {
            $ids = array_map('intval', array_column($lineas, 'planilla_empleado_id'));

            if (count($ids) > 1 || ($planilla->individual_de > 0 && $ids !== [] && $ids !== [(int) $planilla->individual_de])) {
                throw ValidationException::withMessages([
                    'lineas' => $planilla->esVacaciones()
                        ? 'Un pago de vacaciones es de una sola persona. Para pagarle a otra, usá «Pagar vacaciones».'
                        : 'Un pago de indemnización es de una sola persona. El de otra se calcula desde su ficha.',
                ]);
            }

            // En vacaciones esas fechas son el año de servicio, y en la indemnización el
            // tiempo de servicio. Las escribe solo el sistema al confirmar
            // ({@see ConfirmarPlanilla}): nunca el formulario.
            $lineas = array_map(fn (array $l) => array_merge($l, ['periodo_desde' => null, 'periodo_hasta' => null]), $lineas);
        }

        if ($planilla->esAguinaldoOQuincena25()) {
            $lineas = $this->lineasDelAguinaldo($planilla, $lineas);
        }

        // Las personas que quedan y las que se van, leídas antes de la transacción (y otra vez
        // antes de cada reintento): adentro, lo primero tienen que ser sus candados.
        $quienes = fn (): array => array_merge(
            array_map('intval', array_column($lineas, 'planilla_empleado_id')),
            PlanillaDetalle::where('planilla_id', $planilla->id)->pluck('planilla_empleado_id')->map(fn ($id) => (int) $id)->all(),
        );

        return $this->conCandados(function (array $personas) use ($usuario, $planilla, $lineas) {
            // Primero las fichas y después la planilla, el mismo orden que al generarla y al
            // confirmarla ({@see bloquearFichas()}). Escribir cada línea espera la ficha de su
            // persona; con la planilla tomada antes, guardar y confirmar a la vez podían
            // quedar esperándose entre sí. Todo lo que cambia líneas pasa por acá.
            if ($planilla->clase === 'aguinaldo') {
                $this->bloquearPersonasDelAguinaldo();
            } else {
                $this->bloquearFichas($personas);
            }

            $planilla = Planilla::whereKey($planilla->id)->lockForUpdate()->firstOrFail();
            // Otra vez, ya bloqueada: si se confirmó entre la primera mirada y el bloqueo,
            // borrar sus líneas se llevaría las de una planilla con deuda y anticipos aplicados.
            $this->exigirBorrador($planilla);

            if ($planilla->clase !== 'aguinaldo'
                && array_diff(PlanillaDetalle::where('planilla_id', $planilla->id)->pluck('planilla_empleado_id')->all(), $personas) !== []) {
                throw new PersonasCambiaron;
            }
            $this->comprobarAnticipos($planilla, $lineas);
            $previos = $this->conceptosDeLeyGuardados($planilla);

            // Se rehace el borrador entero. Es seguro porque un borrador no tiene
            // obligaciones colgando: no hay ningún pago que pudiera quedar huérfano.
            PlanillaDetalle::where('planilla_id', $planilla->id)->delete();

            foreach ($lineas as $linea) {
                $empleado = PlanillaEmpleado::whereKey($linea['planilla_empleado_id'])->firstOrFail();
                $linea['conceptos'] = $this->conDescuentosDeLey($usuario, $planilla, $empleado, $linea, $previos[$empleado->id] ?? []);

                $totales = $this->totales->linea($linea['salario'], $linea['conceptos'] ?? []);

                $detalle = PlanillaDetalle::create([
                    'planilla_id' => $planilla->id,
                    'planilla_empleado_id' => $empleado->id,
                    // Fotografía: el recibo de este período no puede cambiar después.
                    'nombre_snapshot' => $empleado->nombre,
                    // El DUI también es foto: un documento firmado no puede cambiar
                    // porque alguien corrija la ficha tres meses después.
                    'dui_snapshot' => $empleado->dui,
                    'documento_tipo_snapshot' => $empleado->documento_tipo,
                    'cargo_snapshot' => $empleado->cargo,
                    'salario' => Dinero::decimal(Dinero::centavos($linea['salario'])),
                    // Período particular de quien entró o salió a mitad. Solo se guarda
                    // e imprime: el importe NO se calcula con estas fechas.
                    'periodo_desde' => $linea['periodo_desde'] ?? null,
                    'periodo_hasta' => $linea['periodo_hasta'] ?? null,
                    'total_ingresos' => Dinero::decimal($totales['total_ingresos']),
                    'descuentos' => Dinero::decimal($totales['descuentos']),
                    'a_pagar' => Dinero::decimal($totales['a_pagar']),
                    'observaciones' => $linea['observaciones'] ?? null,
                ]);

                foreach (array_values($linea['conceptos'] ?? []) as $orden => $concepto) {
                    if ($this->sinImporte($concepto)) {
                        continue;
                    }

                    PlanillaConcepto::create([
                        'planilla_detalle_id' => $detalle->id,
                        'tipo' => $concepto['tipo'],
                        'ley' => $concepto['ley'] ?? null,
                        'concepto' => trim($concepto['concepto']),
                        'importe' => Dinero::decimal(Dinero::centavos($concepto['importe'])),
                        'importe_calculado' => $concepto['importe_calculado'] ?? null,
                        // El destino solo significa algo en un descuento, y NO se rellena
                        // por defecto: queda NULL hasta que alguien elija cuál de los tres
                        // casos es. Adivinar «anticipo» era justamente lo ambiguo.
                        'destino' => $concepto['tipo'] === 'descuento'
                            ? (filled($concepto['destino'] ?? null) ? $concepto['destino'] : null)
                            : null,
                        'tercero' => $concepto['tipo'] === 'descuento' && ($concepto['destino'] ?? null) === 'tercero'
                            ? (trim((string) ($concepto['tercero'] ?? '')) ?: null)
                            : null,
                        // Qué anticipo era. La referencia escrita es descriptiva; lo que
                        // CONTROLA que no se recupere dos veces es el vínculo de abajo.
                        'referencia' => $concepto['tipo'] === 'descuento' && ($concepto['destino'] ?? null) === 'anticipo'
                            ? (trim((string) ($concepto['referencia'] ?? '')) ?: null)
                            : null,
                        // El anticipo CONCRETO que este descuento recupera. Sin él no hay
                        // forma de saber cuánto queda, y el mismo dinero se descontaría en
                        // la quincena siguiente sin que nada lo impidiera.
                        'planilla_anticipo_id' => $concepto['tipo'] === 'descuento' && ($concepto['destino'] ?? null) === 'anticipo'
                            ? ($concepto['planilla_anticipo_id'] ?? null) ?: null
                            : null,
                        'orden' => $orden,
                    ]);
                }
            }

            $planilla->touch();

            return $planilla->fresh();
        }, $quienes);
    }

    /**
     * ¿Renglón que no se guarda? Sin importe, o un adelanto en 0: es decir «esta vez no». Guardado,
     * saldría como un descuento que no hubo, apagaría el aviso y no dejaría borrar el adelanto.
     *
     * @param  array<string, mixed>  $concepto  ya validado
     */
    private function sinImporte(array $concepto): bool
    {
        $importe = trim((string) ($concepto['importe'] ?? ''));

        return $importe === ''
            || ($concepto['tipo'] === 'descuento' && ($concepto['destino'] ?? null) === 'anticipo' && Dinero::centavos($importe) === 0);
    }

    /**
     * Los conceptos de la línea, con ISSS, AFP y renta puestos por el servidor.
     *
     * El importe que manda el formulario no se cree: se compara con lo último que propuso
     * el sistema. Si es igual, nadie lo tocó y se reemplaza por la propuesta nueva, que
     * pudo cambiar con el salario. Si es distinto, alguien lo corrigió: se respeta y queda
     * constancia. Por eso sale de lo guardado y no de una marca que mande el navegador.
     *
     * Quien va sin descuentos no lleva ninguno, aunque el formulario los mande.
     *
     * @param  array<string, mixed>  $linea
     * @param  array<string, PlanillaConcepto>  $previos
     * @return array<int, array<string, mixed>>
     */
    private function conDescuentosDeLey(User $usuario, Planilla $planilla, PlanillaEmpleado $empleado, array $linea, array $previos): array
    {
        $conceptos = collect($linea['conceptos'] ?? []);
        $otros = $conceptos->reject(fn (array $c) => filled($c['ley'] ?? null))->values()->all();

        if (! $empleado->con_descuentos_ley || ! $this->descuentos->aplicaA($planilla)) {
            return $otros;
        }

        $base = $this->descuentos->baseDeLinea(Dinero::centavos($linea['salario']), $otros)['base'];
        $fecha = $planilla->desde->toDateString();
        $calculo = $this->descuentos->calcular($base, $fecha, $this->pagadoEnElMes($planilla, $empleado));

        // Sin parámetros vigentes no se pone nada: {@see reparosParaConfirmar()} lo frena.
        if ($calculo === null) {
            return $otros;
        }

        $entrantes = $conceptos->filter(fn (array $c) => filled($c['ley'] ?? null))->keyBy('ley');
        $deLey = [];

        foreach ($calculo['conceptos'] as $clave => $propuesta) {
            if ($clave === 'renta') {
                // ISSS y AFP ya quedaron arriba, con su corrección a mano si la hubo: la renta
                // es sobre lo que de verdad se descuenta.
                $gravado = $base - array_sum(array_map(fn (array $c) => Dinero::centavos($c['importe']), $deLey));
                $propuesta['centavos'] = $this->rentaDeLinea($planilla, $empleado, $gravado, $fecha) ?? $propuesta['centavos'];
            }

            $importe = $propuesta['centavos'];
            $escrito = trim((string) ($entrantes->get($clave)['importe'] ?? ''));

            if ($escrito !== '') {
                $previo = $previos[$clave] ?? null;
                $referencia = $previo?->importe_calculado !== null
                    ? Dinero::centavos((string) $previo->importe_calculado)
                    : $propuesta['centavos'];
                $escrito = Dinero::centavos($escrito);

                if ($escrito !== $referencia) {
                    $importe = $escrito;

                    if ($previo === null || Dinero::centavos((string) $previo->importe) !== $escrito) {
                        // Sin importes: la bitácora la ve quien no tiene `planilla.salarios`.
                        activity('planilla')->performedOn($planilla)->causedBy($usuario)
                            ->withProperties(['concepto' => $propuesta['concepto'], 'planilla_empleado_id' => $empleado->id])
                            ->log('corrigió a mano un descuento de ley');
                    }
                }
            }

            $deLey[] = [
                'tipo' => 'descuento',
                'ley' => $clave,
                'concepto' => $propuesta['concepto'],
                'importe' => Dinero::decimal($importe),
                'importe_calculado' => Dinero::decimal($propuesta['centavos']),
                'destino' => 'tercero',
                'tercero' => $propuesta['tercero'],
            ];
        }

        return array_merge($deLey, $otros);
    }

    /**
     * Lo ya pagado a esta persona en el mismo mes que esta planilla, para que el ISSS no
     * pase del tope mensual ({@see DescuentosLey::calcular()}): las planillas confirmadas
     * en que llevó descuentos de ley, sin esta. El mes de una quincena o una mensual es el
     * de sus fechas; el de un pago individual (vacaciones), el de su fecha de pago.
     *
     * `$bloquear`, al confirmar: lecturas con candado compartido, que en MySQL ven lo último
     * confirmado aunque la transacción ya haya leído antes (al generar en un paso).
     *
     * @return array{pagos: int, previos: array<int, array{base: int, pagos: int}>, cotizado: array<string, int>}
     */
    private function pagadoEnElMes(Planilla $planilla, PlanillaEmpleado $empleado, bool $bloquear = false): array
    {
        $mes = $this->mesDe($planilla);
        $inicio = $mes->startOfMonth()->toDateString();
        $fin = $mes->endOfMonth()->toDateString();
        $previos = [];
        $cotizado = [];

        $filas = DB::table('planilla_detalles as d')
            ->join('planillas as p', 'p.id', '=', 'd.planilla_id')
            ->where('d.planilla_empleado_id', $empleado->id)
            ->where('p.id', '!=', $planilla->id)
            ->where('p.estado', 'confirmada')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->whereDate('p.desde', '>=', $inicio)->whereDate('p.desde', '<=', $fin))
                ->orWhere(fn ($q) => $q->whereDate('p.fecha_pago', '>=', $inicio)->whereDate('p.fecha_pago', '<=', $fin)))
            ->when($bloquear, fn ($q) => $q->sharedLock())
            ->get(['d.id', 'd.salario', 'p.tipo_periodo', 'p.clase', 'p.desde', 'p.fecha_pago']);

        $conceptos = DB::table('planilla_conceptos')
            ->whereIn('planilla_detalle_id', $filas->pluck('id'))
            ->when($bloquear, fn ($q) => $q->sharedLock())
            ->get(['planilla_detalle_id', 'tipo', 'ley', 'concepto', 'importe'])
            ->groupBy('planilla_detalle_id');

        foreach ($filas as $fila) {
            $deLinea = collect($conceptos->get($fila->id, []))->map(fn ($c) => (array) $c);
            $deLey = $deLinea->whereNotNull('ley');
            $otra = (new Planilla)->forceFill(['tipo_periodo' => $fila->tipo_periodo, 'clase' => $fila->clase, 'desde' => $fila->desde, 'fecha_pago' => $fila->fecha_pago]);

            if ($deLey->isEmpty() || $this->mesDe($otra)->format('Y-m') !== $mes->format('Y-m')) {
                continue;
            }

            $previos[] = [
                'base' => $this->descuentos->baseDeLinea(Dinero::centavos((string) $fila->salario), $deLinea->all())['base'],
                'pagos' => $this->descuentos->pagosDelMes($otra),
            ];

            foreach ($deLey as $concepto) {
                $cotizado[$concepto['ley']] = ($cotizado[$concepto['ley']] ?? 0) + Dinero::centavos((string) $concepto['importe']);
            }
        }

        return ['pagos' => $this->descuentos->pagosDelMes($planilla), 'previos' => $previos, 'cotizado' => $cotizado];
    }

    /**
     * ISSS, AFP y renta que el sistema propondría HOY para una línea guardada, por ley, con
     * lo ya pagado en el mes a esta hora. Vacío si la línea no lleva descuentos de ley. La
     * misma cuenta que {@see conDescuentosDeLey()}: la renta usa el ISSS y la AFP que quedan
     * en la línea, corregidos a mano o no.
     *
     * @return array<string, int> ley => centavos
     */
    private function deLeyAhora(Planilla $planilla, PlanillaDetalle $detalle, bool $bloquear): array
    {
        $empleado = $detalle->empleado;

        if (! $empleado instanceof PlanillaEmpleado || ! $empleado->con_descuentos_ley || ! $this->descuentos->aplicaA($planilla)) {
            return [];
        }

        $guardados = $detalle->conceptos->whereNotNull('ley')->keyBy('ley');
        $otros = $detalle->conceptos->whereNull('ley')
            ->map(fn (PlanillaConcepto $c) => ['tipo' => $c->tipo, 'concepto' => $c->concepto, 'importe' => (string) $c->importe])->values()->all();
        $base = $this->descuentos->baseDeLinea(Dinero::centavos((string) $detalle->salario), $otros)['base'];
        $fecha = $planilla->desde->toDateString();
        $calculo = $this->descuentos->calcular($base, $fecha, $this->pagadoEnElMes($planilla, $empleado, $bloquear));

        if ($calculo === null) {
            return [];
        }

        $ahora = [];
        $quedan = 0;

        foreach ($calculo['conceptos'] as $clave => $propuesta) {
            $centavos = $propuesta['centavos'];

            if ($clave === 'renta') {
                $centavos = $this->rentaDeLinea($planilla, $empleado, $base - $quedan, $fecha) ?? $centavos;
            } else {
                $guardado = $guardados->get($clave);
                $quedan += $guardado?->corregidoAMano() ? Dinero::centavos((string) $guardado->importe) : $centavos;
            }

            $ahora[$clave] = $centavos;
        }

        return $ahora;
    }

    /**
     * Al confirmar, con las personas ya bloqueadas: pone al día el ISSS, la AFP y la renta
     * que propuso el sistema y nadie tocó, por si desde que se guardó el borrador se
     * confirmó o se anuló otro pago del mismo mes (el tope del ISSS es por mes). Lo
     * corregido a mano no se toca: si su propuesta cambió, {@see reparosParaConfirmar()}
     * frena para revisarlo.
     */
    public function actualizarDescuentosDeLey(User $usuario, Planilla $planilla): void
    {
        foreach ($planilla->detalles as $detalle) {
            $ahora = $this->deLeyAhora($planilla, $detalle, true);
            $cambio = false;

            foreach ($detalle->conceptos->whereNotNull('ley') as $concepto) {
                $calculado = Dinero::centavos((string) ($concepto->importe_calculado ?? $concepto->importe));

                if ($concepto->corregidoAMano() || ! isset($ahora[$concepto->ley]) || $ahora[$concepto->ley] === $calculado) {
                    continue;
                }

                $concepto->update(['importe' => Dinero::decimal($ahora[$concepto->ley]), 'importe_calculado' => Dinero::decimal($ahora[$concepto->ley])]);
                $cambio = true;
            }

            if ($cambio) {
                $totales = $this->totales->deDetalle($detalle->load('conceptos'));
                $detalle->update([
                    'total_ingresos' => Dinero::decimal($totales['total_ingresos']),
                    'descuentos' => Dinero::decimal($totales['descuentos']),
                    'a_pagar' => Dinero::decimal($totales['a_pagar']),
                ]);

                // Sin importes: la bitácora la ve quien no tiene `planilla.salarios`.
                activity('planilla')->performedOn($planilla)->causedBy($usuario)
                    ->withProperties(['planilla_empleado_id' => $detalle->planilla_empleado_id])
                    ->log('puso al día al confirmar un descuento de ley por lo ya cotizado en el mes');
            }
        }
    }

    private function mesDe(Planilla $planilla): CarbonImmutable
    {
        $fecha = $planilla->esIndividual() && $planilla->fecha_pago !== null ? $planilla->fecha_pago : $planilla->desde;

        return CarbonImmutable::parse($fecha->toDateString());
    }

    /**
     * La renta de esta línea sobre lo gravado (lo que cotiza menos el ISSS y la AFP que de
     * verdad se descuentan, corregidos a mano o no): la del recálculo en junio y diciembre;
     * si no, la de la tabla del pago. La misma regla en la quincena, la mensual y el
     * recálculo. Null solo si no hay parámetros para la fecha.
     *
     * @param  int  $gravado  lo gravado de esta línea: base menos ISSS y AFP
     * @param  string  $fecha  la de los parámetros de ley: el inicio del período
     */
    private function rentaDeLinea(Planilla $planilla, PlanillaEmpleado $empleado, int $gravado, string $fecha): ?int
    {
        return $this->rentaRecalculada($planilla, $empleado, $gravado)['centavos']
            ?? $this->descuentos->rentaDelPago($gravado, $fecha, $this->descuentos->pagosDelMes($planilla))['centavos']
            ?? null;
    }

    /**
     * La renta de esta línea por el recálculo de junio o diciembre. Null si esta planilla
     * no lo lleva o si falta lo acumulado: entonces queda la renta de la quincena y
     * {@see reparosParaConfirmar()} frena la planilla.
     *
     * @param  int  $gravado  lo gravado de esta línea: base menos ISSS y AFP
     * @return array{centavos: int, segun_tabla: int, avisos: array<int, string>}|null
     */
    private function rentaRecalculada(Planilla $planilla, PlanillaEmpleado $empleado, int $gravado): ?array
    {
        if (! $this->descuentos->esRecalculo($planilla)) {
            return null;
        }

        $acumulado = $this->acumulados->paraRecalculo($empleado, $planilla);

        if (! $acumulado['listo']) {
            return null;
        }

        return $this->descuentos->recalcularRenta($acumulado['gravado'] + $gravado, $acumulado['renta'], $planilla->hasta->toDateString());
    }

    /** Lo gravado de una línea ya guardada: lo que cotiza menos el ISSS y la AFP que quedaron. */
    private function gravadoDe(PlanillaDetalle $detalle, int $base): int
    {
        return $base - $detalle->conceptos->whereIn('ley', ['isss', 'afp'])->sum(fn ($c) => Dinero::centavos((string) $c->importe));
    }

    /** @return array<int, array<string, PlanillaConcepto>> empleado_id => ley => concepto */
    private function conceptosDeLeyGuardados(Planilla $planilla): array
    {
        return PlanillaConcepto::whereNotNull('ley')
            ->whereHas('detalle', fn ($q) => $q->where('planilla_id', $planilla->id))
            ->with('detalle:id,planilla_empleado_id')
            ->get()
            ->groupBy(fn (PlanillaConcepto $c) => $c->detalle->planilla_empleado_id)
            ->map(fn ($conceptos) => $conceptos->keyBy('ley')->all())
            ->all();
    }

    /**
     * Quién de esta planilla ya está en otra no anulada con fechas cruzadas.
     *
     * @return Collection<int, object>
     */
    private function cruces(Planilla $planilla): Collection
    {
        // El aguinaldo no paga tiempo: que caiga en el mes de una quincena no es un cruce.
        if ($this->prestaciones->es($planilla->clase)) {
            return collect();
        }

        return DB::table('planilla_detalles as d')
            ->join('planillas as p', 'p.id', '=', 'd.planilla_id')
            ->whereIn('d.planilla_empleado_id', $planilla->detalles->pluck('planilla_empleado_id'))
            ->where('p.id', '!=', $planilla->id)
            ->where('p.estado', '!=', 'anulada')
            ->whereNotIn('p.clase', PrestacionAnual::CLASES)
            ->whereDate('p.desde', '<=', $planilla->hasta->toDateString())
            ->whereDate('p.hasta', '>=', $planilla->desde->toDateString())
            ->get(['d.nombre_snapshot', 'p.tipo_periodo', 'p.desde', 'p.clase'])
            // La otra, en palabras como el título: «Segunda quincena de diciembre · Fuera de calendario».
            ->each(function (object $cruce): void {
                $cruce->planilla = $this->periodos->para($cruce->tipo_periodo, CarbonImmutable::parse($cruce->desde))['nombre']
                    .($cruce->clase === 'extraordinaria' ? ' · '.Planilla::CLASES[$cruce->clase] : '');
            });
    }

    /**
     * Lo que conviene mirar antes de confirmar, sin que lo frene.
     *
     * @return array<int, string>
     */
    public function avisosParaConfirmar(Planilla $planilla, bool $verImportes): array
    {
        $avisos = $this->pendientesDeRevisar($planilla, $verImportes);
        $regular = $planilla->clase === 'regular';

        // Informativo: los días ya están puestos en la línea, y no frena la planilla.
        foreach ($planilla->detalles as $detalle) {
            $dias = $detalle->empleado === null ? null : $this->diasTrabajados($detalle->empleado, $planilla);

            if ($dias !== null) {
                $avisos[] = $detalle->nombre_snapshot.': '.implode(' y ', array_filter([
                    $dias['entro'] === null ? null : 'entró el '.$dias['entro']->format('d/m/Y'),
                    $dias['se_fue'] === null ? null : 'tiene baja el '.$dias['se_fue']->format('d/m/Y'),
                ])).': se pagan '.$dias['dias'].($dias['dias'] === 1 ? ' día.' : ' días.');
            }
        }

        foreach ($this->cruces($planilla) as $cruce) {
            if (! $regular || $cruce->clase !== 'regular') {
                $avisos[] = $cruce->nombre_snapshot.' ya está en la planilla «'.$cruce->planilla.'» de esas mismas fechas.';
            }
        }

        if ($this->prestaciones->es($planilla->clase)) {
            return array_merge($avisos, $this->avisosDePrestacion($planilla, $verImportes));
        }

        if (! $this->descuentos->aplicaA($planilla)) {
            return $avisos;
        }

        foreach ($planilla->detalles as $detalle) {
            if (! $detalle->empleado?->con_descuentos_ley) {
                continue;
            }

            foreach ($detalle->conceptos->filter->corregidoAMano() as $concepto) {
                $avisos[] = $detalle->nombre_snapshot.': '.$concepto->concepto.' corregido a mano'
                    .($verImportes ? ' (propuesta '.$concepto->importe_calculado.', queda '.$concepto->importe.').' : '.');
            }

            $base = $this->descuentos->baseDeLinea(Dinero::centavos((string) $detalle->salario), $detalle->conceptos->toArray());

            // En el recálculo, los avisos de renta son los del recálculo: los del tramo
            // quincenal hablarían de una cuenta que no se usó.
            $gravado = $this->gravadoDe($detalle, $base['base']);

            if ($this->descuentos->esRecalculo($planilla)) {
                $recalculo = $this->rentaRecalculada($planilla, $detalle->empleado, $gravado);
                $deRenta = $recalculo === null ? [] : array_merge(
                    ['La renta de '.($planilla->tipo_periodo === 'mensual' ? 'este mes' : 'esta quincena').' sale del recálculo de '.($planilla->hasta->month === 6 ? 'junio' : 'diciembre').' (Decreto 10).'],
                    $recalculo['avisos'],
                );
            } else {
                $deRenta = $this->descuentos->rentaDelPago($gravado, $planilla->desde->toDateString(), $this->descuentos->pagosDelMes($planilla))['avisos'] ?? [];
            }

            foreach (array_merge($base['avisos'], $deRenta) as $aviso) {
                $avisos[] = $detalle->nombre_snapshot.': '.$aviso;
            }
        }

        return $avisos;
    }

    /**
     * Lo que pide pasar por «Preparar» antes de confirmar, persona por persona. Con algo
     * de esto, {@see GenerarPlanilla} no confirma en un paso: deja el borrador.
     *
     * UN ANTICIPO CON SALDO. Generar pone a cada quien con su sueldo y sin descuentos, y el
     * anticipo solo se descuenta eligiéndolo en la línea. Sin este freno, quien tenía un
     * anticipo cobraba la quincena entera y el anticipo quedaba «por recuperar» para
     * siempre. Cuenta solo lo que esta planilla puede descontar: de esa persona, en su
     * moneda y de un pago vigente ({@see motivoContraAnticipo()}).
     *
     * Una baja o un ingreso dentro del período ya no frenan: se proponen los días
     * trabajados ({@see salariosPropuestos()}) y solo se avisa ({@see avisosParaConfirmar()}).
     *
     * @return array<int, string>
     */
    public function pendientesDeRevisar(Planilla $planilla, bool $verImportes): array
    {
        // Solo mientras se puede corregir: en una planilla ya confirmada no queda nada por
        // revisar. Y nunca en la Quincena 25: la ley no deja descontarle nada, y el anticipo
        // queda para la quincena que sigue ({@see lineasDelAguinaldo()}).
        if (! $planilla->borrador() || $planilla->clase === 'quincena25') {
            return [];
        }

        $pendientes = [];

        foreach ($planilla->detalles as $detalle) {
            $empleado = $detalle->empleado;

            if ($empleado === null) {
                continue;
            }

            // Del que ya está puesto en la línea no queda nada que avisar; de los demás, sí.
            $faltan = $this->anticipos->disponibles($empleado)
                ->whereNotIn('id', $detalle->conceptos->where('destino', 'anticipo')->pluck('planilla_anticipo_id'))
                ->filter(fn (PlanillaAnticipo $a) => $this->motivoContraAnticipo($a, (int) $empleado->id, $planilla->moneda) === null);

            if ($faltan->isNotEmpty()) {
                // El importe solo lo ve quien ve importes.
                $pendientes[] = $detalle->nombre_snapshot.': tiene '.($faltan->count() === 1 ? 'un adelanto' : $faltan->count().' adelantos').' por descontar'
                    .($verImportes ? ' de '.$planilla->moneda.' '.Dinero::mostrar($faltan->sum(fn (PlanillaAnticipo $a) => $a->pendiente())) : '').'.';
            }
        }

        return $pendientes;
    }

    /** @return array<int, string> */
    private function avisosDePrestacion(Planilla $planilla, bool $verImportes): array
    {
        $avisos = [];
        $pago = $this->fechaDePago($planilla);
        $activos = PlanillaEmpleado::where('activo', true)->orderBy('nombre')->get();
        $mensuales = $this->sueldos->mensualesEn($activos, $pago->toDateString());
        $aguinaldo = $planilla->esAguinaldoOQuincena25();
        $q25 = $planilla->clase === 'quincena25';
        // Lo de ley de quien está, para decir a quién se le cambió el monto. A quien no le toca
        // la Quincena 25 no se le compara: no es que la empresa le dé más, y el reparo lo dice.
        $deLey = $aguinaldo ? array_diff_key(
            $this->aguinaldosDeLey($planilla, $planilla->detalles->pluck('empleado')->filter()),
            $this->sinQuincena25($planilla, $planilla->detalles->pluck('empleado')->filter()),
        ) : [];

        foreach ($planilla->detalles->keyBy('planilla_empleado_id') as $empleadoId => $detalle) {
            $nombre = $detalle->nombre_snapshot;
            $ingresos = $detalle->conceptos->where('tipo', 'ingreso')->sum(fn ($c) => Dinero::centavos((string) $c->importe));
            $renta = $this->prestaciones->avisoDeRenta($planilla->clase, $ingresos, $pago);

            if ($renta !== null) {
                $avisos[] = $nombre.': '.$renta;
            }

            // Solo avisa, no frena: la empresa puede dar más que lo de ley, y la cuenta de ley
            // todavía está por confirmar con la contadora. Menos suele ser un error al escribir
            // o un sueldo que cambió después de armarlo. Sin monto de ley no se compara: lo que
            // falta o quién ya cobró lo dicen los reparos.
            $ley = $deLey[$empleadoId] ?? null;

            if ($ley !== null && $ingresos > $ley) {
                $avisos[] = $nombre.': '.($verImportes
                    ? 'se le dan '.Dinero::mostrar($ingresos).' y lo de ley son '.Dinero::mostrar($ley).' ('.Dinero::mostrar($ingresos - $ley).' más).'
                    : ($q25 ? 'su Quincena 25 no es la de ley.' : 'su aguinaldo no es el de ley.'));
            } elseif ($ley !== null && $ingresos < $ley) {
                $avisos[] = $nombre.': '.($verImportes
                    ? 'se le dan '.Dinero::mostrar($ingresos).', MENOS que lo de ley ('.Dinero::mostrar($ley).'). Revisalo antes de generar.'
                    : 'se le da MENOS que lo de ley. Revisalo antes de generar.');
            }
        }

        // Un pago individual es de su persona: quién más queda fuera no viene al caso.
        $otros = $planilla->individual_de > 0 ? collect() : $activos->whereNotIn('id', $planilla->detalles->pluck('planilla_empleado_id'));

        foreach ($otros as $empleado) {
            $calculo = $this->prestaciones->calcular($planilla->clase, $empleado, $mensuales[$empleado->id] ?? null, $pago, $planilla->id);
            $motivo = $calculo['fuera'];

            // En vacaciones, que ya haya cobrado o no cumpla el año es lo normal: no se avisa.
            if ($motivo !== null && ($calculo['avisar'] ?? true)) {
                // El motivo puede decir cuánto gana: solo lo ve quien ve importes.
                $avisos[] = $empleado->nombre.' queda fuera'.($verImportes ? ': '.$motivo : '').'.';
            } elseif ($motivo === null && $aguinaldo) {
                // Se quitó por error, o entró a Personal con el borrador ya armado: no se agrega sola.
                $avisos[] = $empleado->nombre.': está activa y no está en '.($q25 ? 'esta Quincena 25' : 'este aguinaldo').'. Si le toca, agregala.';
            }
        }

        return $avisos;
    }

    /**
     * Qué impide confirmar esta planilla, si algo lo impide. Se muestra mientras
     * todavía es un borrador, que es cuando sale barato arreglarlo.
     *
     * @return array<int, string>
     */
    public function reparosParaConfirmar(Planilla $planilla): array
    {
        $reparos = [];

        if ($planilla->detalles->isEmpty()) {
            $reparos[] = 'La planilla no tiene ni una persona.';
        }

        if ($planilla->esIndividual() && $planilla->detalles->count() > 1) {
            $reparos[] = 'Un pago '.($planilla->esVacaciones() ? 'de vacaciones' : 'de indemnización')
                .' es de una sola persona, y este tiene '.$planilla->detalles->count().'.';
        }

        foreach ($this->cruces($planilla) as $cruce) {
            // Una extraordinaria existe para pagar fuera de calendario: eso se avisa. Dos
            // regulares con las mismas fechas son la misma persona cobrando dos veces.
            if ($planilla->clase === 'regular' && $cruce->clase === 'regular') {
                $reparos[] = $cruce->nombre_snapshot.': ya está en la planilla «'.$cruce->planilla.'» con fechas que se cruzan con esta.';
            }
        }

        $calculaLey = $this->descuentos->aplicaA($planilla);
        $hayTasas = $this->descuentos->hayVigentes($planilla->desde->toDateString());

        if ($calculaLey && ! $hayTasas && $planilla->detalles->contains(fn ($d) => $d->empleado?->con_descuentos_ley)) {
            $reparos[] = 'No hay tasas de ISSS, AFP y renta vigentes al '.$planilla->desde->format('d/m/Y').'. Hay que cargarlas en la configuración antes de confirmar.';
        }

        if ($this->prestaciones->es($planilla->clase)) {
            $pago = $this->fechaDePago($planilla);
            $mensuales = $this->sueldos->mensualesEn($planilla->detalles->pluck('empleado')->filter(), $pago->toDateString());
            $sinQuincena25 = $this->sinQuincena25($planilla, $planilla->detalles->pluck('empleado')->filter());

            foreach ($planilla->detalles as $detalle) {
                $calculo = $this->prestaciones->calcular($planilla->clase, $detalle->empleado, $mensuales[$detalle->planilla_empleado_id] ?? null, $pago, $planilla->id);

                if ($calculo['falta'] !== null) {
                    $reparos[] = $detalle->nombre_snapshot.': falta '.$calculo['falta'].' para calcularlo.';
                }

                // Agregado a mano a un segundo aguinaldo del mismo año: sería pagarlo dos veces.
                if ($planilla->clase === 'aguinaldo' && ($calculo['repetido'] ?? false)) {
                    $reparos[] = $detalle->nombre_snapshot.': '.$calculo['fuera'].'.';
                }

                // Quincena 25 de quien no le toca: la ley la deja afuera (agregada a mano, o le
                // subieron el sueldo después de armarla) o se dio de baja con el borrador armado.
                if (isset($sinQuincena25[$detalle->planilla_empleado_id])) {
                    $reparos[] = $detalle->nombre_snapshot.': '.$sinQuincena25[$detalle->planilla_empleado_id];
                }

                // Vacaciones de alguien agregado a mano que no las tiene por cobrar: es el
                // mismo año de servicio pagado dos veces, o uno que todavía no se cumplió.
                if ($planilla->clase === VacacionesAnuales::CLASE && $calculo['fuera'] !== null) {
                    $reparos[] = $detalle->nombre_snapshot.': no le tocan vacaciones en esta planilla ('.$calculo['fuera'].').';
                }

                // Lo mismo en la indemnización: otra baja, otro motivo o una ya generada.
                if ($planilla->esIndemnizacion() && $calculo['fuera'] !== null) {
                    $reparos[] = $detalle->nombre_snapshot.': no corresponde este pago ('.$calculo['fuera'].').';
                }

                // Un borrador de una baja que después se corrigió llevaría el monto de la fecha
                // vieja con el recibo de la nueva.
                $baja = $detalle->empleado?->baja_el;
                if ($planilla->esIndemnizacion() && ($baja === null || CarbonImmutable::parse((string) $baja)->toDateString() !== $planilla->desde->toDateString())) {
                    $reparos[] = 'La baja cambió desde que se generó este borrador: borralo y calculalo de nuevo.';
                }
            }
        }

        foreach ($planilla->detalles as $detalle) {
            $linea = $this->totales->deDetalle($detalle);

            if ($calculaLey && $hayTasas && $detalle->empleado?->con_descuentos_ley) {
                foreach (['isss' => 'ISSS', 'afp' => 'AFP'] as $clave => $nombre) {
                    $concepto = $detalle->conceptos->firstWhere('ley', $clave);
                    // En cero solo si el sistema propuso cero: el mes ya llegó al tope.
                    $propuestoCero = $concepto?->importe_calculado !== null && Dinero::centavos((string) $concepto->importe_calculado) === 0;

                    if ($concepto === null || (Dinero::centavos((string) $concepto->importe) <= 0 && ! $propuestoCero)) {
                        $reparos[] = $detalle->nombre_snapshot.': falta el importe de '.$nombre.'.';
                    }
                }

                if ($this->descuentos->esRecalculo($planilla)) {
                    $falta = $this->acumulados->paraRecalculo($detalle->empleado, $planilla)['falta'];

                    if ($falta !== null) {
                        $reparos[] = $detalle->nombre_snapshot.': '.$falta.'.';
                    }
                }

                // Corregido a mano con una propuesta que ya no es la de ahora: otro pago del
                // mes se confirmó o se anuló después. Lo decide una persona, no el sistema.
                $ahora = $this->deLeyAhora($planilla, $detalle, false);

                foreach ($detalle->conceptos->filter->corregidoAMano() as $concepto) {
                    if (isset($ahora[$concepto->ley]) && $ahora[$concepto->ley] !== Dinero::centavos((string) $concepto->importe_calculado)) {
                        $reparos[] = $detalle->nombre_snapshot.': '.(['isss' => 'el ISSS', 'afp' => 'la AFP'][$concepto->ley] ?? 'la renta')
                            .' se corrigió a mano a '.$concepto->importe.', y con lo ya cotizado en el mes ahora se propone '
                            .Dinero::decimal($ahora[$concepto->ley]).'. Revisalo.';
                    }
                }
            }

            // Quien entró o se fue dentro del período después de guardar la línea: el importe
            // guardado puede ser el de la quincena entera. Se revisa; no se pisa en silencio.
            $dias = $detalle->empleado === null ? null : $this->diasTrabajados($detalle->empleado, $planilla);

            if ($dias !== null && ($detalle->periodo_desde?->toDateString() !== $dias['desde'] || $detalle->periodo_hasta?->toDateString() !== $dias['hasta'])) {
                $corresponde = $this->salariosPropuestos(collect([$detalle->empleado]), $planilla)[$detalle->planilla_empleado_id]['centavos'];

                $reparos[] = $detalle->nombre_snapshot.': '.implode(' y ', array_filter([
                    $dias['entro'] === null ? null : 'entró el '.$dias['entro']->format('d/m/Y'),
                    $dias['se_fue'] === null ? null : 'tiene baja el '.$dias['se_fue']->format('d/m/Y'),
                ])).' y su línea no lo tiene en cuenta: le corresponden '.$dias['dias'].($dias['dias'] === 1 ? ' día' : ' días')
                    .($corresponde === null ? '' : ' ('.Dinero::decimal($corresponde).')').'. Revisá su importe y sus fechas.';
            }

            if ($linea['a_pagar'] < 0) {
                $reparos[] = $detalle->nombre_snapshot.': los descuentos superan al total de ingresos.';
            }

            if ($linea['total_ingresos'] <= 0) {
                $reparos[] = $detalle->nombre_snapshot.': el total de ingresos es cero.';
            }

            foreach ($detalle->conceptos as $concepto) {
                if (! $concepto->esDescuento()) {
                    continue;
                }

                // Guardar ya no lo deja ({@see lineasDelAguinaldo()}): un borrador de antes sí.
                if ($planilla->clase === 'quincena25') {
                    $reparos[] = $detalle->nombre_snapshot.': lleva el descuento «'.$concepto->concepto
                        .'», y la Quincena 25 se paga entera. Quitalo: la ley no deja descontarle nada.';

                    continue;
                }

                if (blank($concepto->destino)) {
                    $reparos[] = $detalle->nombre_snapshot.': falta decir qué es el descuento «'
                        .$concepto->concepto.'»: un adelanto ya pagado, algo que se le entrega a un tercero, u otro.';

                    continue;
                }

                if ($concepto->destino === 'tercero' && blank($concepto->tercero)) {
                    $reparos[] = $detalle->nombre_snapshot.': el descuento «'.$concepto->concepto
                        .'» se entrega a alguien más, pero no dice a quién.';
                }

                if ($concepto->destino === 'anticipo') {
                    // Escribir la referencia no basta: sin el vínculo, el mismo anticipo
                    // se puede descontar otra vez la quincena que viene y nada lo impide.
                    if ($concepto->planilla_anticipo_id === null) {
                        $reparos[] = $detalle->nombre_snapshot.': el descuento «'.$concepto->concepto
                            .'» dice ser un adelanto pero no está vinculado a ninguno. Registrá el adelanto y elegilo, '
                            .'para que se controle cuánto queda por recuperar.';

                        continue;
                    }

                    // El mismo adelanto puede estar en dos renglones: cuenta la suma, y se dice una vez.
                    $renglones = $detalle->conceptos->filter(fn (PlanillaConcepto $c) => $c->esDescuento() && $c->destino === 'anticipo'
                        && (int) $c->planilla_anticipo_id === (int) $concepto->planilla_anticipo_id);

                    if (! $renglones->first()->is($concepto)) {
                        continue;
                    }

                    $anticipo = $concepto->anticipo;

                    // Se vuelve a mirar al confirmar: el pago pudo revertirse con el borrador guardado.
                    if ($motivo = $this->motivoContraAnticipo($anticipo, (int) $detalle->planilla_empleado_id, $planilla->moneda)) {
                        $reparos[] = $detalle->nombre_snapshot.': '.$motivo;

                        continue;
                    }

                    $recupera = $renglones->sum(fn (PlanillaConcepto $c) => Dinero::centavos((string) $c->importe));
                    // Lo ya aplicado por ESTOS conceptos no cuenta como pendiente ajeno.
                    $disponible = $anticipo->pendiente() + $renglones->sum(fn (PlanillaConcepto $c) => $this->yaAplicado($c->id));

                    if ($recupera > $disponible) {
                        $del = 'del adelanto del '.$anticipo->fecha->format('d/m/Y').' quedan '.Dinero::decimal($disponible);

                        $reparos[] = $detalle->nombre_snapshot.': '.($renglones->count() === 1
                            ? $del.' por recuperar, y este descuento intenta recuperar '.Dinero::decimal($recupera).'.'
                            : $del.' por descontar, y está en '.$renglones->count().' renglones que suman '.Dinero::decimal($recupera).'. Quitá uno o bajá el monto.');
                    }
                }
            }
        }

        return $reparos;
    }

    /**
     * @param  array<int, array<string, mixed>>  $lineas
     * @return array<int, array<string, mixed>>
     */
    private function validar(array $lineas): array
    {
        $lineas = array_values($lineas);
        // El signo va aparte, y primero: «-5.00» está bien escrito, pero es menos que cero.
        $monto = ['not_regex:/^\s*-/', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'];

        $datos = Validator::make(['lineas' => $lineas], [
            'lineas' => ['present', 'array', 'max:500'],
            'lineas.*.planilla_empleado_id' => ['required', 'integer', Rule::exists('planilla_empleados', 'id')],
            'lineas.*.salario' => ['bail', 'required', ...$monto],
            // Período particular: se guarda e imprime, no calcula nada. `after_or_equal`
            // impide el disparate de «trabajó del 15 al 8», que en el papel firmado
            // sería imposible de explicar.
            'lineas.*.periodo_desde' => ['nullable', 'date_format:Y-m-d'],
            'lineas.*.periodo_hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:lineas.*.periodo_desde'],
            'lineas.*.observaciones' => ['nullable', 'string', 'max:500'],
            'lineas.*.conceptos' => ['nullable', 'array', 'max:30'],
            'lineas.*.conceptos.*.tipo' => ['required', Rule::in(array_keys(PlanillaConcepto::TIPOS))],
            'lineas.*.conceptos.*.ley' => ['nullable', Rule::in(['isss', 'afp', 'renta'])],
            'lineas.*.conceptos.*.concepto' => ['required', 'string', 'max:150'],
            'lineas.*.conceptos.*.importe' => ['bail', 'nullable', ...$monto],
            'lineas.*.conceptos.*.destino' => ['nullable', Rule::in(array_keys(PlanillaConcepto::DESTINOS))],
            'lineas.*.conceptos.*.tercero' => ['nullable', 'string', 'max:180'],
            'lineas.*.conceptos.*.referencia' => ['nullable', 'string', 'max:180'],
            'lineas.*.conceptos.*.planilla_anticipo_id' => ['nullable', 'integer', Rule::exists('planilla_anticipos', 'id')],
        ], [
            'lineas.*.salario.required' => ':attribute está vacío. Escribí cuánto se le paga.',
            'lineas.*.conceptos.*.concepto.required' => 'Escribí de qué es el ingreso o el descuento.',
            'lineas.*.conceptos.*.planilla_anticipo_id.exists' => 'Ese adelanto ya no está, lo borraron desde otra pantalla. Quitá ese descuento.',
            'not_regex' => ':attribute no puede ser menor que cero.',
            'regex' => ':attribute no se entiende. Escribilo solo con números y hasta dos decimales, como 12.50.',
        ], $this->montosEnPalabras($lineas))->validate();

        // La misma persona no puede entrar dos veces en la misma planilla. Lo impide
        // además el índice único; acá se avisa con un mensaje que se entiende.
        $ids = array_column($datos['lineas'], 'planilla_empleado_id');
        if (count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages([
                'lineas' => 'Hay una persona repetida en la planilla. Cada quien entra una sola vez.',
            ]);
        }

        return $datos['lineas'];
    }

    /**
     * Cómo se nombra cada monto en los avisos, con la persona delante: «Juana Prueba: el
     * descuento «Uniforme»» en vez de «lineas.1.conceptos.1.importe».
     *
     * @param  array<int, mixed>  $lineas  sin validar
     * @return array<string, string>
     */
    private function montosEnPalabras(array $lineas): array
    {
        $quien = fn ($linea): int => is_numeric($id = data_get($linea, 'planilla_empleado_id')) ? (int) $id : 0;
        $nombres = PlanillaEmpleado::whereKey(array_map($quien, $lineas))->pluck('nombre', 'id');
        $montos = [];

        foreach ($lineas as $i => $linea) {
            $de = $nombres->get($quien($linea), 'Una persona');
            $montos["lineas.$i.salario"] = $de.': el pago del período';

            foreach ((array) data_get($linea, 'conceptos') as $j => $concepto) {
                $descuento = data_get($concepto, 'tipo') === 'descuento';
                $nombre = data_get($concepto, 'concepto');
                $montos["lineas.$i.conceptos.$j.importe"] = $de.': '.(is_string($nombre) && $nombre !== ''
                    ? ($descuento ? 'el descuento' : 'el monto de').' «'.$nombre.'»'
                    : ($descuento ? 'un descuento sin nombre' : 'un extra sin nombre'));
            }
        }

        return $montos;
    }

    private function exigirBorrador(Planilla $planilla): void
    {
        if (! $planilla->borrador()) {
            throw ValidationException::withMessages([
                'estado' => 'Esta planilla ya está '.mb_strtolower(Planilla::ESTADOS[$planilla->estado])
                    .' y no se edita. Para corregirla hay que anularla y explicar por qué.',
            ]);
        }
    }

    /**
     * Que cada anticipo que se descuenta pueda descontarse en ESTA línea. Que exista no
     * alcanza: el de otra persona, uno en otra moneda o uno cuyo pago se revirtió
     * recuperarían dinero que esta persona nunca recibió.
     *
     * Con candado, el mismo que toma {@see BorrarAnticipo}: uno mal anotado no se puede
     * borrar mientras acá se lo pone en una planilla. Por id ascendente, después de las
     * fichas y la planilla ({@see bloquearFichas()}).
     *
     * El que ya estaba en este borrador se guarda igual si después se revirtió su pago:
     * rechazarlo hacía perder todo lo demás que se escribió. No se descuenta: lo frena
     * {@see reparosParaConfirmar()}, también al confirmar.
     *
     * @param  array<int, array<string, mixed>>  $lineas  ya validadas
     */
    private function comprobarAnticipos(Planilla $planilla, array $lineas): void
    {
        $descuentaAnticipo = fn (array $concepto): bool => $concepto['tipo'] === 'descuento' && ($concepto['destino'] ?? null) === 'anticipo'
            && filled($concepto['planilla_anticipo_id'] ?? null) && ! $this->sinImporte($concepto);

        $ids = collect($lineas)->flatMap(fn (array $l) => $l['conceptos'] ?? [])->filter($descuentaAnticipo)->pluck('planilla_anticipo_id');
        $anticipos = $ids->isEmpty() ? collect() : PlanillaAnticipo::whereKey($ids->unique()->values()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $yaPuestos = PlanillaConcepto::whereIn('planilla_detalle_id', PlanillaDetalle::where('planilla_id', $planilla->id)->select('id'))
            ->whereNotNull('planilla_anticipo_id')->pluck('planilla_anticipo_id');

        foreach ($lineas as $linea) {
            foreach (array_filter($linea['conceptos'] ?? [], $descuentaAnticipo) as $concepto) {
                $anticipo = $anticipos->get($concepto['planilla_anticipo_id']);

                if ($anticipo !== null && $yaPuestos->contains($anticipo->id) && (int) $anticipo->planilla_empleado_id === (int) $linea['planilla_empleado_id']) {
                    continue;
                }

                $motivo = $anticipo === null
                    ? 'ese adelanto ya no está, lo borraron desde otra pantalla. Quitá ese descuento.'
                    : $this->motivoContraAnticipo($anticipo, (int) $linea['planilla_empleado_id'], $planilla->moneda);

                if ($motivo !== null) {
                    // Con el nombre delante, como en los reparos: con veinte personas hay
                    // que saber qué línea corregir.
                    $nombre = PlanillaEmpleado::whereKey($linea['planilla_empleado_id'])->value('nombre');

                    throw ValidationException::withMessages(['lineas' => $nombre.': '.$motivo]);
                }
            }
        }
    }

    /**
     * Por qué este anticipo no se puede descontar a esta persona en esta moneda, si no se
     * puede. La usa también la pantalla, para no ofrecer lo que después se rechaza.
     */
    public function motivoContraAnticipo(PlanillaAnticipo $anticipo, int $empleadoId, string $moneda): ?string
    {
        $del = 'El adelanto del '.$anticipo->fecha->format('d/m/Y');

        if ((int) $anticipo->planilla_empleado_id !== $empleadoId) {
            return $del.' es de otra persona: solo se le descuenta a quien lo recibió.';
        }

        if ($anticipo->moneda !== $moneda) {
            return $del.' está en '.$anticipo->moneda.' y esta planilla en '.$moneda.': no se recupera en otra moneda.';
        }

        if ($anticipo->pagoRevertido()) {
            return $del.' viene de un pago revertido: ese dinero no se entregó y no hay nada que recuperar. Quitá ese descuento.';
        }

        return null;
    }

    /** Lo que este mismo concepto ya tenía aplicado, para no contarlo como ajeno. */
    private function yaAplicado(int $conceptoId): int
    {
        $aplicado = DB::table('planilla_anticipo_aplicaciones')
            ->where('planilla_concepto_id', $conceptoId)
            ->value('importe');

        return $aplicado === null ? 0 : Dinero::centavos((string) $aplicado);
    }

    private function autorizar(User $usuario): void
    {
        abort_unless($usuario->activo && $usuario->can('planilla.gestionar'), 403);
    }
}
