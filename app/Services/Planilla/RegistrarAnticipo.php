<?php

namespace App\Services\Planilla;

use App\Models\Gastos\Pago;
use App\Models\Planilla\PlanillaAnticipo;
use App\Models\Planilla\PlanillaEmpleado;
use App\Models\User;
use App\Services\Gastos\AccesoGastos;
use App\Services\Gastos\Dinero;
use App\Support\HoraNegocio;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Anticipos: dinero que ya se le entregó a alguien y que se recupera por planilla.
 *
 * ═══════ Por qué no alcanza con escribir la referencia ═══════
 *
 * Un descuento que dice «anticipo, recibo 148» no impide nada. En la quincena siguiente
 * alguien escribe otra vez «recibo 148» y el mismo dinero se recupera dos veces, sin
 * que ningún control salte: los dos descuentos son válidos por separado.
 *
 * Con el anticipo como fila, cada recuperación se APLICA contra él y lo que queda es
 * una resta comprobable. Descontar de más se rechaza con la cifra exacta que queda.
 *
 * ═══════ Y se enlaza con el pago real cuando lo hay ═══════
 *
 * Si el anticipo salió por Gastos —hay un pago registrado—, se enlaza. Ese vínculo es
 * único: el mismo pago no puede quedar registrado como dos anticipos distintos, que es
 * la otra forma de duplicar. Cuando el dinero se entregó fuera del sistema, el vínculo
 * queda vacío y la referencia lo describe; el control sigue siendo el importe.
 */
final class RegistrarAnticipo
{
    public function __construct(private AccesoGastos $acceso) {}

    /** @param  array<string, mixed>  $datos */
    public function registrar(User $usuario, PlanillaEmpleado $empleado, array $datos): PlanillaAnticipo
    {
        abort_unless($usuario->activo && $usuario->can('planilla.gestionar'), 403);
        abort_unless($usuario->can('planilla.salarios'), 403);

        // `gt:0` no necesita `numeric`: el formato ya exige cifras, y con cifras Laravel
        // compara como número. `bail` deja un solo aviso cuando el importe está mal escrito. El
        // formato deja pasar el signo: a un negativo lo frena `gt:0`, que dice qué está mal.
        $datos = Validator::make($datos, [
            'clave' => ['nullable', 'uuid'],
            // El adelanto se anota cuando ya se entregó: hasta hoy, en la zona del negocio.
            'fecha' => ['bail', 'required', 'date_format:Y-m-d', 'before_or_equal:'.HoraNegocio::fechaHoy()],
            'importe' => ['bail', 'required', 'regex:/^-?\d{1,9}(?:\.\d{1,2})?$/D', 'gt:0'],
            'moneda' => ['required', Rule::in(config('gastos.monedas'))],
            'pago_id' => ['nullable', 'integer', Rule::exists('gastos_pagos', 'id')],
            'referencia' => ['nullable', 'string', 'max:180'],
            'descripcion' => ['nullable', 'string', 'max:250'],
        ], [
            'fecha.before_or_equal' => 'La fecha no puede ser futura: anotá el adelanto el día que lo entregás.',
            'importe.regex' => 'Escribí el adelanto con hasta dos decimales, sin comas.',
            'importe.gt' => 'El adelanto tiene que ser mayor que cero.',
        ])->validate();

        $clave = $datos['clave'] ?? (string) Str::uuid();
        $fila = [
            'planilla_empleado_id' => $empleado->id,
            'fecha' => $datos['fecha'],
            'importe' => Dinero::decimal(Dinero::centavos($datos['importe'])),
            'moneda' => $datos['moneda'],
            'pago_id' => $datos['pago_id'] ?? null,
            'referencia' => $datos['referencia'] ?? null,
            'descripcion' => $datos['descripcion'] ?? null,
        ];

        $registrar = fn () => DB::transaction(function () use ($usuario, $empleado, $datos, $clave, $fila) {
            if ($existente = PlanillaAnticipo::where('clave', $clave)->first()) {
                // La misma clave con los mismos datos es un doble clic. Con otros, es una página ya
                // usada (una pestaña duplicada, «atrás» en algunos navegadores): darlo por
                // registrado perdería este anticipo.
                if ($existente->fill($fila)->isDirty()) {
                    throw ValidationException::withMessages([
                        'clave' => 'Ese formulario ya se había usado para otro adelanto: no se registró nada nuevo. Revisalo y guardalo otra vez.',
                    ]);
                }

                return $existente;
            }

            if (filled($datos['pago_id'] ?? null)) {
                $pago = Pago::whereKey($datos['pago_id'])->lockForUpdate()->firstOrFail();

                // Primero, si quien registra alcanza ese pago entero (un gasto personal
                // exige `gastos.personales`). Antes que cualquier otro aviso: esos dicen
                // si está revertido, a quién no se le hizo o cuánto salió.
                if (! $this->acceso->pagoCompleto($usuario, $pago)) {
                    throw ValidationException::withMessages([
                        'pago_id' => 'Ese pago no está entre los que podés enlazar.',
                    ]);
                }

                if ($pago->revertido_at !== null) {
                    throw ValidationException::withMessages([
                        'pago_id' => 'Ese pago está revertido: no representa dinero entregado.',
                    ]);
                }

                // Solo un pago a esta persona, como los que ofrece la pantalla
                // ({@see pagosCandidatos()}): si no, se le descontaría del sueldo dinero
                // que se le entregó a otro. El aviso no dice a quién se le pagó: puede ser
                // un gasto que quien registra el anticipo no tiene por qué ver.
                if (! $this->esPagoDe($pago, $empleado)) {
                    throw ValidationException::withMessages([
                        'pago_id' => 'Ese pago no se le hizo a '.$empleado->nombre.': no puede ser su adelanto.',
                    ]);
                }

                if ($this->pagosDePlanilla()->where('a.pago_id', $pago->id)->exists()) {
                    throw ValidationException::withMessages([
                        'pago_id' => 'Ese pago es de una planilla, lo que se le pagó por su trabajo: no puede ser un adelanto.',
                    ]);
                }

                // Se recupera lo que salió en ese pago, o una parte: un cero de más al
                // escribirlo se le descontaría del sueldo.
                if (Dinero::centavos($datos['importe']) > Dinero::centavos((string) $pago->importe)) {
                    throw ValidationException::withMessages([
                        'importe' => 'El adelanto no puede ser mayor que el pago con el que se entregó ('.$pago->moneda.' '.$pago->importe.').',
                    ]);
                }

                if (PlanillaAnticipo::where('pago_id', $pago->id)->exists()) {
                    throw ValidationException::withMessages([
                        'pago_id' => 'Ese pago ya está anotado como adelanto. Un mismo pago no se descuenta dos veces.',
                    ]);
                }
            }

            return PlanillaAnticipo::create($fila + ['clave' => $clave, 'registrado_por' => $usuario->id]);
        });

        try {
            return $registrar();
        } catch (UniqueConstraintViolationException) {
            // Dos envíos a la vez del mismo formulario (o dos que enlazan el mismo pago): ninguno
            // vio al otro y el índice único frenó a este. El otro ya quedó guardado, así que al
            // mirar de nuevo se responde lo mismo que a un doble clic.
            return $registrar();
        }
    }

    /**
     * Anticipos de una persona que todavía tienen algo por recuperar.
     *
     * @return Collection<int, PlanillaAnticipo>
     */
    public function disponibles(PlanillaEmpleado $empleado): Collection
    {
        return PlanillaAnticipo::where('planilla_empleado_id', $empleado->id)
            ->orderBy('fecha')
            ->get()
            ->filter(fn (PlanillaAnticipo $a) => $a->pendiente() > 0)
            ->values();
    }

    /**
     * Pagos de Gastos que podrían ser el anticipo de esta persona: los que se le
     * hicieron a ella, siguen vigentes, no son de una planilla y todavía no están
     * registrados como anticipo. Y solo los que `$usuario` alcanza enteros: un pago
     * personal no le llega a quien no tiene `gastos.personales`.
     *
     * La identidad es el NOMBRE, porque es lo que `gastos_pagos` guarda. No se fuerza
     * el enlace: si no aparece, el anticipo se registra igual sin pago.
     *
     * @return Collection<int, Pago>
     */
    public function pagosCandidatos(User $usuario, PlanillaEmpleado $empleado): Collection
    {
        $yaUsados = PlanillaAnticipo::whereNotNull('pago_id')->pluck('pago_id');

        return Pago::where('beneficiario', $empleado->nombre)
            ->whereNull('revertido_at')
            ->whereNotIn('id', $yaUsados)
            ->whereNotIn('id', $this->pagosDePlanilla())
            ->orderByDesc('fecha')
            ->limit(25)
            ->get()
            // La consulta compara según la base: en MySQL «jose lopez» encuentra a
            // «José López». Se deja solo lo que registrar() acepta, para que la pantalla
            // no ofrezca un pago que al guardar se rechaza.
            ->filter(fn (Pago $pago) => $this->esPagoDe($pago, $empleado) && $this->acceso->pagoCompleto($usuario, $pago))
            ->values();
    }

    /** El nombre exacto, sin fusionar por parecido, como al registrar un pago en Gastos. */
    private function esPagoDe(Pago $pago, PlanillaEmpleado $empleado): bool
    {
        return $pago->beneficiario === $empleado->nombre;
    }

    /**
     * Pagos que saldan lo que una planilla le debía a una persona (su quincena, sus
     * vacaciones…): son lo que cobró por trabajar, no un adelanto. Como anticipo, la
     * planilla siguiente le descontaría lo que ya se había ganado.
     */
    private function pagosDePlanilla(): Builder
    {
        return DB::table('gastos_pago_aplicaciones as a')
            ->join('gastos_cuotas as c', 'c.id', '=', 'a.cuota_id')
            ->join('planilla_detalles as d', 'd.gasto_id', '=', 'c.gasto_id')
            ->select('a.pago_id');
    }
}
