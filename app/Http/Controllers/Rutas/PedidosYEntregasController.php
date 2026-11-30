<?php

namespace App\Http\Controllers\Rutas;

use App\Http\Controllers\Controller;
use App\Services\Rutas\PedidosYEntregas;
use App\Support\HoraNegocio;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * «Pedidos y entregas» ({@see PedidosYEntregas}): la pantalla de solo mirar de la dueña. Lo que
 * se mira va en la URL para que «atrás» funcione: `?periodo=hoy|anterior|7dias` o un día suelto,
 * `?dia=AAAA-MM-DD` (las flechas). Un período desconocido es hoy; un día que no existe, futuro o
 * antes del límite de Rutas se ignora. Los favoritos de antes (`?periodo=ayer|semana`) llevan a
 * lo que los reemplazó. La ruta exige `rutas.pedidos-entregas.ver` (Jefatura y Administrador).
 */
class PedidosYEntregasController extends Controller
{
    public function index(Request $request, PedidosYEntregas $pedidosYEntregas): View|RedirectResponse
    {
        $periodo = $request->query('periodo');
        if (is_string($periodo) && isset(PedidosYEntregas::PERIODOS_VIEJOS[$periodo])) {
            return redirect()->route('rutas.pedidos-entregas', ['periodo' => PedidosYEntregas::PERIODOS_VIEJOS[$periodo]]);
        }
        $dia = $request->query('dia');

        return view('rutas.pedidos-entregas', $pedidosYEntregas->calcular(is_string($periodo) ? $periodo : 'hoy', is_string($dia) ? $dia : null) + [
            'actualizado' => HoraNegocio::ahora(),
        ]);
    }
}
