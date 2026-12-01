<?php

namespace Tests\Feature\Planilla;

use App\Models\Planilla\Planilla;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * «Generar» desde Preparar, como lo hace la persona: guarda lo escrito, ve la confirmación
 * con los totales que calculó el servidor y confirma ESOS (la huella de lo que vio).
 */
trait GeneraDesdePreparar
{
    /** @param  array<int, array<string, mixed>>  $lineas */
    private function generarDesdePreparar(User $quien, Planilla $borrador, array $lineas): TestResponse
    {
        $this->actingAs($quien)->put(route('planilla.guardar', $borrador), ['lineas' => $lineas])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('planilla.confirmar.revisar', $borrador));

        return $this->confirmarLoRevisado($quien, $borrador);
    }

    /** Abre la confirmación y aprieta «Sí, generar» con lo que mostró. */
    private function confirmarLoRevisado(User $quien, Planilla $borrador): TestResponse
    {
        $huella = $this->actingAs($quien)->get(route('planilla.confirmar.revisar', $borrador))->assertOk()->viewData('huella');

        return $this->actingAs($quien)->post(route('planilla.confirmar', $borrador), ['huella' => $huella]);
    }
}
