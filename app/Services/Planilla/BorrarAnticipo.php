<?php

namespace App\Services\Planilla;

use App\Models\Planilla\PlanillaAnticipo;
use App\Models\Planilla\PlanillaConcepto;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Borrar un adelanto MAL ANOTADO, como si nunca se hubiera escrito.
 *
 * No es una forma de perdonarlo ni de anotar que lo devolvió: un adelanto se paga siempre
 * descontándolo en una planilla. Por eso solo se borra el que ningún descuento menciona, ni
 * en un borrador ni en una planilla anulada (al borrarlo, ese descuento quedaría sin decir
 * de qué era), y el que no salió por un pago de Gastos que sigue valiendo.
 *
 * Queda constancia de quién, por qué y de todo lo borrado.
 */
final class BorrarAnticipo
{
    /** Por qué no se puede borrar, en palabras. Null si se puede. */
    public function impedimento(PlanillaAnticipo $anticipo): ?string
    {
        $porEstado = $anticipo->conceptos->keyBy(fn (PlanillaConcepto $c) => $c->detalle->planilla->estado);

        return match (true) {
            $porEstado->has('confirmada') => 'No se puede borrar: ya se descontó en una planilla.',
            $porEstado->has('borrador') => 'No se puede borrar: está puesto en el borrador de «'
                .$porEstado['borrador']->detalle->planilla->nombreEnPalabras().'». Sacalo de ahí primero.',
            $porEstado->isNotEmpty() => 'No se puede borrar: lo menciona una planilla anulada.',
            $anticipo->pago_id !== null && ! $anticipo->pagoRevertido() => 'No se puede borrar: salió por el pago #'
                .$anticipo->pago_id.' de Gastos. Primero hay que revertir ese pago.',
            default => null,
        };
    }

    /**
     * Con el mismo permiso con que se anota.
     *
     * @param  array<string, mixed>  $datos
     */
    public function borrar(User $usuario, PlanillaAnticipo $anticipo, array $datos): void
    {
        abort_unless($usuario->activo && $usuario->can('planilla.gestionar'), 403);
        abort_unless($usuario->can('planilla.salarios'), 403);

        $motivo = Validator::make($datos, ['motivo' => ['bail', 'required', 'string', 'min:5', 'max:200']], [
            'motivo.required' => 'Escribí por qué se borra, en una línea corta.',
            'motivo.min' => 'Escribí por qué se borra, en una línea corta.',
        ])->validate()['motivo'];

        DB::transaction(function () use ($usuario, $anticipo, $motivo) {
            // Descontarlo toma este mismo candado antes de escribir ({@see PrepararPlanilla}): de
            // dos pestañas, la que llega segunda ve lo que hizo la primera. Los descuentos también
            // se leen con candado: en MySQL, sin él, se vería la foto de antes.
            $anticipo = PlanillaAnticipo::whereKey($anticipo->id)->lockForUpdate()->first();

            if ($anticipo === null) {
                throw ValidationException::withMessages(['borrar' => 'Ese adelanto ya estaba borrado.']);
            }

            $anticipo->setRelation('conceptos', $anticipo->conceptos()->lockForUpdate()->with('detalle.planilla')->get());

            if ($impedimento = $this->impedimento($anticipo)) {
                throw ValidationException::withMessages(['borrar' => $impedimento]);
            }

            $borrado = [
                'planilla_empleado_id' => $anticipo->planilla_empleado_id,
                'persona' => $anticipo->empleado->nombre,
                'fecha' => CarbonImmutable::parse($anticipo->fecha)->toDateString(),
                'referencia' => $anticipo->referencia,
                'descripcion' => $anticipo->descripcion,
                'pago_id' => $anticipo->pago_id,
                'registrado_por' => $anticipo->registrado_por,
                'registrado_el' => $anticipo->created_at->toDateTimeString(),
                'motivo' => $motivo,
            ];

            // En el texto, que es lo que se lee en Auditoría: el adelanto ya no está para ir a verlo.
            // Sin importe: la bitácora la ve quien no tiene `planilla.salarios`. El importe queda
            // en los eventos, donde ya van los totales de cada planilla confirmada.
            activity('planilla')->performedOn($anticipo)->causedBy($usuario)->withProperties($borrado)
                ->log('borró un adelanto de '.$borrado['persona'].' del '.$anticipo->fecha->format('d/m/Y').': '.$motivo);
            DB::table('gastos_eventos')->insert([
                'usuario_id' => $usuario->id,
                'accion' => 'planilla_adelanto_borrado',
                'datos' => json_encode(['planilla_anticipo_id' => $anticipo->id, 'importe' => $anticipo->importe, 'moneda' => $anticipo->moneda] + $borrado, JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            $anticipo->delete();
        }, 3);
    }
}
