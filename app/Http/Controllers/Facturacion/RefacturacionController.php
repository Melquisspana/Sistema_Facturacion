<?php

namespace App\Http\Controllers\Facturacion;

use App\Enums\EstadoDte;
use App\Http\Controllers\Controller;
use App\Models\Dte;
use App\Services\Dte\Refacturacion;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * «Refacturar», en la tarjeta «Revertir con nota de crédito» de la ficha de un CCF
 * ({@see Refacturacion}). Aparte de DteController, que ya es muy largo.
 *
 * Los errores vuelven a la ficha con la clave de su campo: `ccf_nuevo` (la elección del CCF
 * nuevo), `nc_existente` (la nota ya hecha), `motivo_refacturacion`, o `refacturar` para lo
 * que es del CCF viejo o de la nota que se arma. El motivo no se llama `motivo` porque la
 * misma ficha tiene otros tres campos con ese nombre (otra nota, invalidación y copia): su
 * error y lo escrito saldrían también debajo de ellos.
 */
class RefacturacionController extends Controller
{
    use AuthorizesRequests;

    /** Deja los dos borradores (o elige los que ya existían) y vuelve a la ficha del CCF viejo. */
    public function store(Request $request, Dte $dte, Refacturacion $refacturacion): RedirectResponse
    {
        $this->authorize('refacturar', $dte);

        try {
            $datos = $request->validate([
                'ccf_nuevo' => ['required', 'string', 'regex:/^(duplicar|[1-9][0-9]*)$/'],
                'nc_existente' => ['nullable', 'integer', 'min:1'],
                'motivo_refacturacion' => ['required', 'string', 'min:5', 'max:300'],
            ], [
                'ccf_nuevo.required' => 'Elegí el CCF nuevo: hacerlo ahora o uno de la lista.',
                'ccf_nuevo.regex' => 'Elegí uno de los CCF de la lista, o «Hacer el CCF nuevo ahora».',
                'nc_existente.integer' => 'Elegí la nota de crédito de la lista.',
                'nc_existente.min' => 'Elegí la nota de crédito de la lista.',
                'motivo_refacturacion.required' => 'Contá por qué se refactura: después nadie lo va a saber.',
                'motivo_refacturacion.min' => 'El motivo tiene que decir algo: después nadie sabrá por qué se refacturó.',
                'motivo_refacturacion.max' => 'El motivo admite hasta 300 caracteres.',
            ]);

            $hecho = $refacturacion->preparar(
                $dte,
                $datos['ccf_nuevo'] === Refacturacion::DUPLICAR ? Refacturacion::DUPLICAR : (int) $datos['ccf_nuevo'],
                $datos['motivo_refacturacion'],
                $request->user(),
                isset($datos['nc_existente']) ? (int) $datos['nc_existente'] : null,
            );
        } catch (ValidationException $e) {
            // Vuelve parado en «Refacturar»: sus errores se dibujan ahí, muy abajo en la ficha, y
            // sin el ancla parecía que no había pasado nada.
            return redirect()->to(route('facturacion.show', $dte).'#refacturar')->withErrors($e->errors())->withInput();
        }

        return redirect()->route('facturacion.show', $dte)->with('status', $this->mensaje($dte, $hecho, $refacturacion));
    }

    /** Reintenta pasar el albarán al CCF nuevo, si no pasó solo al aceptarse. */
    public function completar(Request $request, Dte $dte, Refacturacion $refacturacion): RedirectResponse
    {
        $this->authorize('refacturar', $dte);

        $motivo = $refacturacion->completar($dte, $request->user());

        return $motivo === null
            ? redirect()->route('facturacion.show', $dte)->with('status', $this->albaranPasado($dte, $refacturacion)
                ? 'Listo. El albarán pasó al CCF nuevo.'
                : 'Listo. La refacturación quedó completa: este CCF no tenía albarán en Cobros, así que no había nada que pasar.')
            : redirect()->route('facturacion.show', $dte)->withErrors(['refacturar' => $motivo]);
    }

    /** Al completarse, el CCF tenía un albarán y pasó al CCF nuevo (un cliente sin Cobros no tiene). */
    private function albaranPasado(Dte $ccf, Refacturacion $refacturacion): bool
    {
        return (bool) ($refacturacion->deDocumento($ccf->refresh())['albaran_pasado'] ?? false);
    }

    /**
     * Qué quedó y qué falta hacer, en palabras.
     *
     * @param  array{ccf_nuevo: Dte, nc: Dte, notas_previas: Collection<int, Dte>, ccf_creado: bool, nc_creada: bool, completar: ?string}  $hecho
     */
    private function mensaje(Dte $ccf, array $hecho, Refacturacion $refacturacion): string
    {
        $y = $hecho['ccf_nuevo'];
        $z = $hecho['nc'];
        // Nada, o el centavo que el redondeo del IVA no deja anular después de las parciales.
        $queda = $refacturacion->residuo($ccf, $hecho['notas_previas']->concat([$z]));
        $deja = 'que deja el CCF '.$ccf->correlativoCorto().' en $'.number_format((float) $queda, 2)
            .($hecho['notas_previas']->isEmpty() ? '' : ' junto con '.$refacturacion->nombres($hecho['notas_previas']).', que el cliente ya descontó');
        $monto = '$'.number_format((float) $z->total_pagar, 2);

        if ($hecho['ccf_creado'] && $hecho['nc_creada']) {
            return "Listo. Quedaron dos borradores: el CCF nuevo y la nota de crédito por {$monto} {$deja}. Emitilos desde su ficha.";
        }
        if ($hecho['nc_creada']) {
            return "Listo. Quedó el borrador de la nota de crédito por {$monto} {$deja}. Emitila desde su ficha"
                .($y->getAttribute('estado') === EstadoDte::Borrador ? ', y también el '.$refacturacion->nombre($y).'.' : '.');
        }
        if ($hecho['ccf_creado']) {
            return 'Listo. Quedó el borrador del CCF nuevo; la '.$refacturacion->nombre($z)." ya es la nota {$deja}. Emitilo desde su ficha.";
        }
        if ($y->getAttribute('estado') === EstadoDte::Borrador) {
            return 'Listo. Quedó anotado: el '.$refacturacion->nombre($y).' refactura al CCF '.$ccf->correlativoCorto()
                .' y la '.$refacturacion->nombre($z).' lo anula. Falta emitir el CCF nuevo desde su ficha.';
        }

        return 'Listo. Quedó anotado: el '.$refacturacion->nombre($y).' refactura al CCF '.$ccf->correlativoCorto()
            .' y la '.$refacturacion->nombre($z).' lo anula.'
            .match (true) {
                $hecho['completar'] !== null => ' '.$hecho['completar'],
                $this->albaranPasado($ccf, $refacturacion) => ' El albarán pasó al CCF nuevo.',
                default => ' Quedó completa. Este CCF no tenía albarán en Cobros: no había nada que pasar.',
            };
    }
}
