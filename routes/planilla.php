<?php

use App\Http\Controllers\Planilla\PlanillaContratoController;
use App\Http\Controllers\Planilla\PlanillaController;
use App\Http\Controllers\Planilla\PlanillaFlujoController;
use App\Http\Controllers\Planilla\PlanillaIndemnizacionController;
use App\Http\Controllers\Planilla\PlanillaPagoController;
use App\Http\Controllers\Planilla\PlanillaRentaController;
use Illuminate\Support\Facades\Route;

/*
| Planilla de control y recibos — fase 3, EN CONSTRUCCIÓN.
|
| Qué hay hasta acá: el registro de personas —reutilizando las identidades que ya
| existen en Asistencia, Rutas y usuarios—, la apertura de un período y el formulario
| de preparación.
|
| Y el flujo completo: confirmar (que es lo único que crea obligaciones), pagos
| individuales, por lote y parciales, anticipos con control de saldo, reversiones
| trazables, impresos reales y documentos firmados.
|
| ───────────────────────────── Los candados ─────────────────────────────
|
|  - `modulo.planilla` : 404 con PLANILLA_ENABLED=false; 403 si el usuario está
|    desactivado; 503 con explicación si faltan las migraciones del módulo.
|  - `permission:planilla.ver` : entrada al área. Deja ver QUÉ planillas existen y en
|    qué estado, SIN un solo importe.
|  - `planilla.salarios` : los importes. Es el permiso confidencial y se exige en el
|    controlador, no solo en la ruta, porque recorta pantallas que también se abren
|    con permisos menores.
|  - `planilla.gestionar` : preparar y confirmar. Confirmar crea obligaciones.
|
| ISSS, AFP y renta se proponen solos para quien va con descuentos, y una persona los
| revisa. La indemnización sale de la baja. No calcula aporte patronal ni horas extra.
*/

/*
| Las fichas de Personal: alta, datos, módulos (acceso, Asistencia, Rutas), baja y
| reactivar. Funcionan con Planilla APAGADA (08/11/2026: «Personal siempre tiene que
| funcionar»), con los mismos permisos de la administración. Conservan su dirección y su
| nombre `planilla.empleados.*` para no romper enlaces ni formularios.
*/
Route::middleware(['auth', 'modulo.planilla:personal', 'permission:planilla.ver', 'permission:planilla.gestionar'])
    ->prefix('planilla')
    ->name('planilla.')
    ->group(function () {
        Route::get('empleados/nuevo', [PlanillaController::class, 'nuevoEmpleado'])->name('empleados.create');
        Route::post('empleados', [PlanillaController::class, 'guardarEmpleado'])->name('empleados.store');
        Route::post('empleados/{empleado}/datos', [PlanillaController::class, 'actualizarDatos'])->whereNumber('empleado')->name('empleados.datos');
        Route::post('empleados/{empleado}/modulos', [PlanillaController::class, 'completarModulos'])->whereNumber('empleado')->name('empleados.modulos');
        Route::post('empleados/{empleado}/baja', [PlanillaController::class, 'bajaEmpleado'])->whereNumber('empleado')->name('empleados.baja');
        Route::post('empleados/{empleado}/reactivar', [PlanillaController::class, 'reactivarEmpleado'])->whereNumber('empleado')->name('empleados.reactivar');
    });

Route::middleware(['auth', 'modulo.planilla', 'permission:planilla.ver'])
    ->prefix('planilla')
    ->name('planilla.')
    ->group(function () {
        $gestionar = 'permission:planilla.gestionar';
        // Pagar exige TAMBIÉN ver los importes, y no es una precaución de más: para
        // declarar que salió dinero hay que saber cuánto era. Antes esto quedaba
        // implícito —`AccesoGastos` lo rechazaba al final del recorrido— y el usuario
        // recibía un 403 sin entender cuál de los dos permisos le faltaba.
        $pagar = ['permission:planilla.pagar', 'permission:planilla.salarios'];
        $documentos = 'permission:planilla.documentos';

        Route::get('/', [PlanillaController::class, 'index'])->name('index');

        // El registro de personas está arriba, en Personal. La lista también vive ahí: la
        // dirección se queda para no romper enlaces guardados.
        Route::get('empleados', fn () => redirect()->route('personal.empleados', [], 301))->name('empleados');
        // El contrato lleva el sueldo: el controlador exige además `planilla.salarios`.
        Route::get('empleados/{empleado}/contrato', [PlanillaContratoController::class, 'edit'])->whereNumber('empleado')->middleware($gestionar)->name('empleados.contrato');
        Route::put('empleados/{empleado}/contrato', [PlanillaContratoController::class, 'update'])->whereNumber('empleado')->middleware($gestionar)->name('empleados.contrato.update');
        Route::get('empleados/{empleado}/contrato/pdf', [PlanillaContratoController::class, 'pdf'])->whereNumber('empleado')->middleware($gestionar)->name('empleados.contrato.pdf');
        Route::post('empleados/{empleado}/sueldo', [PlanillaController::class, 'cambiarSueldo'])->whereNumber('empleado')->middleware($gestionar)->name('empleados.sueldo');
        // Indemnización o prestación por renuncia de quien se fue: solo el cálculo. El pago se
        // genera por la revisión de abajo, como vacaciones. Lleva importes.
        Route::get('empleados/{empleado}/indemnizacion', [PlanillaIndemnizacionController::class, 'calcular'])
            ->whereNumber('empleado')->middleware([$gestionar, 'permission:planilla.salarios'])->name('empleados.indemnizacion');

        Route::get('abrir', [PlanillaController::class, 'create'])->middleware($gestionar)->name('create');
        // Revisar no guarda nada: muestra cuántas personas y cuánto antes de generar.
        Route::get('abrir/revisar', [PlanillaController::class, 'revisar'])->middleware($gestionar)->name('revisar');
        Route::post('abrir', [PlanillaController::class, 'store'])->middleware($gestionar)->name('store');
        // Vacaciones: de a una persona, con su botón. Cada pago pasa por la revisión de arriba.
        Route::get('vacaciones', [PlanillaController::class, 'vacaciones'])->middleware($gestionar)->name('vacaciones');

        // Anticipos y documentos ANTES de {planilla}: si no, entrarían por el binding
        // del modelo y darían 404. Mismo cuidado que en Gastos con informes.
        Route::get('anticipos', [PlanillaPagoController::class, 'anticipos'])->name('anticipos');
        // El comprobante IMPRIME un adelanto que ya existe: no registra dinero, así que
        // basta el permiso de importes. Registrarlo sigue exigiendo `planilla.gestionar`.
        Route::get('anticipos/{anticipo}/comprobante', [PlanillaFlujoController::class, 'adelanto'])
            ->whereNumber('anticipo')->name('anticipos.comprobante');
        Route::post('empleados/{empleado}/anticipos', [PlanillaPagoController::class, 'guardarAnticipo'])
            ->whereNumber('empleado')->middleware($gestionar)->name('anticipos.store');
        // Borrar uno mal anotado, con el mismo permiso con que se anota. Si otra pestaña ya lo
        // borró, se vuelve a la lista en vez de a una página que no existe.
        Route::delete('anticipos/{anticipo}', [PlanillaPagoController::class, 'borrarAnticipo'])
            ->whereNumber('anticipo')->middleware($gestionar)
            ->missing(fn () => redirect()->route('planilla.anticipos')->with('planilla.aviso', 'Ese adelanto ya estaba borrado.'))
            ->name('anticipos.destroy');

        // Renta antes del sistema, para el recálculo de junio y diciembre. Son sueldos.
        Route::get('renta-antes', [PlanillaRentaController::class, 'index'])
            ->middleware([$gestionar, 'permission:planilla.salarios'])->name('renta.index');
        Route::post('renta-antes', [PlanillaRentaController::class, 'store'])
            ->middleware([$gestionar, 'permission:planilla.salarios'])->name('renta.store');

        // Los documentos firmados se entregan SOLO por controlador autorizado.
        Route::get('documentos/{documento}', [PlanillaFlujoController::class, 'verDocumento'])
            ->whereNumber('documento')->middleware($documentos)->name('documentos.ver');

        // Pagos. `planilla.pagar` es permiso propio: declarar que salió dinero no es lo
        // mismo que preparar la planilla.
        Route::post('detalles/{detalle}/pagar', [PlanillaPagoController::class, 'pagarPersona'])
            ->whereNumber('detalle')->middleware($pagar)->name('pagar.persona');
        Route::post('terceros/{obligacion}/pagar', [PlanillaPagoController::class, 'pagarTercero'])
            ->whereNumber('obligacion')->middleware($pagar)->name('pagar.tercero');
        // Revertir usa el permiso que YA existe en Gastos para eso. No se inventa uno
        // nuevo: deshacer un pago declarado es la misma autoridad, venga de donde venga.
        // Se le suman los laborales por la misma razón que a pagar: el importe que se
        // deshace es un sueldo.
        Route::post('pagos/{pago}/revertir', [PlanillaPagoController::class, 'revertirPago'])
            ->whereNumber('pago')
            ->middleware(['permission:gastos.pagos.corregir', 'permission:planilla.pagar', 'permission:planilla.salarios'])
            ->name('pagar.revertir');

        Route::get('{planilla}/preparar', [PlanillaController::class, 'preparar'])
            ->whereNumber('planilla')->middleware($gestionar)->name('preparar');
        Route::put('{planilla}/preparar', [PlanillaController::class, 'guardar'])
            ->whereNumber('planilla')->middleware($gestionar)->name('guardar');
        // Lo que se va a generar, calculado por el servidor, antes de «Sí, generar».
        Route::get('{planilla}/confirmar', [PlanillaController::class, 'revisarBorrador'])
            ->whereNumber('planilla')->middleware($gestionar)->name('confirmar.revisar');
        // Solo la fecha de hoy, y solo en un borrador: el que se terminó tarde.
        Route::put('{planilla}/fecha-de-pago', [PlanillaController::class, 'pagarHoy'])
            ->whereNumber('planilla')->middleware($gestionar)->name('fecha-pago');

        // ── El flujo de una planilla ya preparada ─────────────────────────
        Route::get('{planilla}', [PlanillaFlujoController::class, 'show'])->whereNumber('planilla')->name('show');
        Route::get('{planilla}/impresos', [PlanillaFlujoController::class, 'impresos'])->whereNumber('planilla')->name('impresos');
        Route::get('{planilla}/pagos', [PlanillaPagoController::class, 'pagos'])->whereNumber('planilla')->name('pagos');

        // Confirmar CREA OBLIGACIONES. Anular las extingue con un AJUSTE INTERNO —una
        // corrección de importe, nunca una nota de crédito fiscal: acá no se le emite
        // un documento tributario a nadie— y exige motivo. Las dos son de
        // `planilla.gestionar`. Confirmar pide la huella de lo que se mostró.
        Route::post('{planilla}/confirmar', [PlanillaController::class, 'confirmar'])
            ->whereNumber('planilla')->middleware($gestionar)->name('confirmar');
        Route::post('{planilla}/anular', [PlanillaFlujoController::class, 'anular'])
            ->whereNumber('planilla')->middleware($gestionar)->name('anular');
        // Borrar deshace todo lo que creó, y solo vale para la última.
        Route::delete('{planilla}', [PlanillaFlujoController::class, 'borrar'])
            ->whereNumber('planilla')->middleware($gestionar)->name('destroy');
        Route::post('{planilla}/lote', [PlanillaPagoController::class, 'pagarLote'])
            ->whereNumber('planilla')->middleware($pagar)->name('pagar.lote');
        Route::post('{planilla}/documentos', [PlanillaFlujoController::class, 'subirDocumento'])
            ->whereNumber('planilla')->middleware($documentos)->name('documentos.store');
    });
