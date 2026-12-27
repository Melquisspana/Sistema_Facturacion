<?php

use App\Ajustes\Integraciones\ConfiguracionGmail;
use App\Enums\ModuloSistema;
use App\Facades\Ajustes;
use App\Services\Planilla\RecordatorioPlanilla;
use App\Services\Rutas\ResumenDiarioPedidos;
use App\Support\HoraNegocio;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
| Contingencia: no trabaja con el interruptor apagado.
|
| EL CANDADO LLEVA MINUTOS. `withoutOverlapping()` a secas dura 1440 (un día) y en
| producción la caché es la base: si el programador muere a mitad de la tarea
| (despliegue, reinicio, corte de luz), el candado queda puesto y la tarea no vuelve a
| correr hasta el día siguiente, sin avisar. Pasó en el simulacro del 17/11/2026.
|
| Reconexión, 15 minutos: una corrida es el login (8 s como mucho) y, por cada
| contingencia con el aviso pendiente, una consulta por documento, la firma y el envío.
| Con 101 documentos tardó 4 s; con Hacienda lenta, unos pocos minutos. Es además lo que
| dura el candado propio del comando (900 s).
|
| Lotes, 10 minutos: una corrida es un envío por cada 100 documentos y una consulta por
| lote abierto, de 8 s como mucho cada uno, y corta en la primera falla de conexión.
| Normalmente tarda menos de un segundo; con Hacienda lenta, 2 o 3 minutos.
|
| Si una corrida durara más que su candado, la siguiente no duplica nada: el aviso y cada
| lote bloquean su fila y vuelven a mirar el estado antes de enviar.
*/
Schedule::command('dte:contingencia-reconexion')
    ->cron('*/'.max(1, min(15, (int) config('dte.contingencia.reconexion_minutos', 15))).' * * * *')
    ->when(fn () => (bool) config('dte.contingencia.enabled', false))
    ->withoutOverlapping(15);

Schedule::command('dte:contingencia-lotes')
    ->everyFiveMinutes()
    ->when(fn () => (bool) config('dte.contingencia.enabled', false))
    ->withoutOverlapping(10);

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Backups automáticos básicos (locales). Solo se ejecutan si una tarea programada
| corre `php artisan schedule:run` cada minuto. Sin subida a nube todavía.
*/
Schedule::command('backup:clean')->daily()->at('01:00');
Schedule::command('backup:run')->daily()->at('01:30');

/*
| Respaldo DIARIO verificado de la base (mysqldump + SHA-256 + `respaldo_ejecuciones`).
| En Windows lo lanza la tarea «DTE Backup Diario» a las 02:00; en Linux con Docker no
| existe esa tarea y lo corre el planificador.
|
| Se REGISTRA solo con BACKUP_DIARIO_PROGRAMADO=true (apagado por defecto), y no con
| `when()` como las demás: así `schedule:list` dice la verdad en cada servidor —en
| Windows no aparece, porque ahí no lo corre el planificador— y encender el
| planificador en Windows no duplica el volcado de la tarea de las 02:00.
*/
if (config('backup_diario.programado')) {
    Schedule::command('backup:mysql-diario --origen=automatico')
        ->dailyAt('02:00')
        ->withoutOverlapping(60)
        ->appendOutputTo(storage_path('logs/backup-diario.log'));
}

/*
| Albaranes de Calleja desde Gmail. SOLO LECTURA de Gmail; escribe únicamente en
| `ppq_albaranes`. No toca DTE, correlativos, conciliación ni los lotes de PPQ.
|
| `--aplicar` es obligatorio acá: sin él la corrida sería un dry-run que no guarda nada.
| Es idempotente (identidad número + OC), así que repetirla no duplica.
|
| Cada 5 minutos: el requisito es detectar los albaranes casi apenas llegan. La ventana va
| de la marca de progreso hasta hoy. Si el servidor estuvo apagado varios días, se ensancha
| sola hasta ponerse al día.
|
| `--solape=1` (en vez del 3 por defecto) por el costo a esta frecuencia:
| `albaranesDeFecha()` baja y parsea el PDF de CADA correo de la ventana antes de que el
| Command pueda saltarse los ya sincronizados, así que cada corrida repite ese trabajo sobre
| todo el solape. Con 1 día alcanza: la marca de progreso ya protege contra pérdida (el
| solape amplio hacía falta cuando el ancla salía de la fecha parseada del PDF, y ya no).
|
| El lock se acota a 10 minutos: con corridas cada 5, el lock de 24 h por defecto podría
| frenar la sincronización un día entero si un proceso muere de forma abrupta.
|
| PRIMERA corrida: conviene hacerla a mano con `--desde` para fijar la marca sobre el
| backlog real. Si la primera es esta, la marca se establece sobre los últimos días y el
| correo anterior queda fuera del barrido incremental (el comando lo avisa por salida).
|
| La salida se guarda: los avisos que importan (ventana truncada, salas desconocidas,
| albaranes dados de baja) solo sirven si alguien puede leerlos después.
*/
Schedule::command('ppq:sincronizar-albaranes --aplicar --solape=1')
    ->everyFiveMinutes()
    // INTERRUPTOR. Igual que en Compras: `when()` se evalúa cuando el planificador decide
    // si corre, no al registrar la tarea, así que la definición SIEMPRE existe —se puede
    // inspeccionar con `schedule:list` y probar— pero no ejecuta nada hasta que se
    // enciende en .env. Apagado por defecto.
    //
    // Sin esto, esta tarea era la ÚNICA de las cuatro sin llave propia: el día que el
    // servidor registrara `schedule:run`, PPQ habría empezado a consultar Gmail cada
    // cinco minutos y a escribir en `ppq_albaranes` sin que nadie lo decidiera. Instalar
    // el planificador no puede encender un módulo de rebote.
    //
    // El comando comprueba la MISMA llave cuando recibe `--aplicar`, así que una
    // invocación accidental por fuera del planificador tampoco consulta el correo.
    //
    // Las llaves de este archivo se leen por Ajustes::boolSinBase(): lo guardado en
    // Configuración › Módulos manda sobre el .env, y si la base no responde se cae al .env.
    ->when(fn () => Ajustes::boolSinBase('ppq.albaranes.sincronizacion_automatica'))
    ->withoutOverlapping(10)
    ->appendOutputTo(storage_path('logs/ppq-albaranes.log'));

/*
| Órdenes de compra de Calleja desde la etiqueta «Ordenes» de Gmail. SOLO LECTURA de
| Gmail; escribe únicamente en `ordenes_compra_recibidas` y en el disco privado (el PDF).
| Idempotente por id de mensaje, así que releer los últimos días no duplica.
|
| Cada 10 minutos: la orden tiene que estar antes de facturar, para elegirla en el CCF
| en vez de copiarla a mano. La llave es la de la integración (`ppq.gmail.enabled`): sin
| Gmail habilitado no corre. No escribe nada fiscal, por eso no lleva un interruptor propio.
*/
Schedule::command('ordenes:sincronizar')
    ->everyTenMinutes()
    ->when(fn () => (bool) rescue(fn () => app(ConfiguracionGmail::class)->habilitado(), fn () => (bool) config('ppq.gmail.enabled', false), report: false))
    ->withoutOverlapping(15)
    ->appendOutputTo(storage_path('logs/ordenes-compra.log'));

/*
| Compras (documentos recibidos) desde el buzón Yahoo/IMAP. SOLO LECTURA del buzón; no
| borra, no mueve, no marca leído. Escribe únicamente en `documentos_recibidos`, en los
| adjuntos del disco local y en `documentos_recibidos_progreso`.
|
| `--aplicar` es obligatorio acá: sin él la corrida sería un dry-run que no guarda nada.
| Es idempotente (identidad por Message-ID), así que repetirla no duplica.
|
| Cada 15 minutos: un CCF de proveedor no es urgente al minuto, pero sí tiene que estar
| antes de que alguien arme el paquete del mes sin saber que faltaba. A esta frecuencia,
| la ventana incremental (marca de progreso menos el solape) es de pocos días y cada
| corrida cuesta una conexión y unas pocas búsquedas por día.
|
| `--solape=2` recupera los correos que llegan fechados el día anterior y absorbe los
| desfases de zona horaria del encabezado Date. Releer un día ya cubierto es barato: el
| cursor por UID hace que la relectura empiece donde terminó la anterior.
|
| El lock se acota a 20 minutos, por encima de lo que tarda una corrida incremental y por
| debajo del intervalo acumulado, para que un proceso muerto de golpe no frene la
| sincronización durante horas. El comando toma ADEMÁS su propio bloqueo (Cache::lock),
| que cubre también al botón de la pantalla —cosa que `withoutOverlapping` no ve—.
|
| PRIMERA corrida: conviene hacerla a mano con `--desde` para recuperar el backlog. Si la
| primera es esta, la marca se establece sobre los últimos días y lo anterior queda fuera
| del barrido incremental (el comando lo avisa por salida).
|
| La salida se guarda: los avisos que importan (días sin cerrar, buzón inaccesible,
| autenticación fallida) solo sirven si alguien puede leerlos después.
|
| DOS LLAVES, las dos necesarias:
|   1. «Bajar las compras del correo solo» en Configuración › Módulos › Compras, o
|      `DOCUMENTOS_RECIBIDOS_AUTO_SYNC=true` en .env si no hay nada guardado (apagado);
|   2. algo que ejecute `php artisan schedule:run` cada minuto en el servidor.
| Con una sola, no corre. Ver docs/SINCRONIZACION_COMPRAS.md §3.
|
| `--aplicar` NO es decorativo: el comando es dry-run por defecto para que una corrida
| manual sea segura, así que la tarea programada tiene que pedir el modo de aplicación
| explícitamente. Sin él la automática leería el buzón y no guardaría nada — el peor
| resultado posible, porque parecería estar funcionando. Hay una prueba que falla si
| este flag desaparece.
*/
Schedule::command('compras:sincronizar --aplicar --solape=2')
    ->everyFifteenMinutes()
    // INTERRUPTOR. `when()` se evalúa cuando el scheduler decide si corre, no al
    // registrar la tarea: así la definición SIEMPRE existe (y se puede inspeccionar y
    // probar) pero no ejecuta nada hasta que se enciende. Apagado por defecto. Lo guardado
    // en Configuración › Módulos › Compras manda sobre el .env (boolSinBase, como PPQ).
    ->when(fn () => Ajustes::boolSinBase('documentos_recibidos.sincronizacion_automatica'))
    ->withoutOverlapping(20)
    ->appendOutputTo(storage_path('logs/compras-sincronizacion.log'));

/*
| Gastos recurrentes. Crea las obligaciones que les tocan a las reglas activas.
|
| ESTE PROCESO CREA DEUDA, y es el único del sistema que lo hace sin que una persona
| apriete nada. De ahí que lleve TRES llaves, y hagan falta las tres:
|   1. `GASTOS_ENABLED=true`               — el módulo existe;
|   2. `GASTOS_RECURRENCIAS_AUTO=true`     — la generación desatendida está permitida;
|   3. algo que ejecute `schedule:run`     — el planificador corre.
| Con dos de tres, no genera. El comando comprueba la segunda ADEMÁS de este `when()`,
| así que una invocación a mano con `--aplicar` tampoco escribe si está apagada.
|
| `--aplicar` no es decorativo: el comando es dry-run por defecto para que una corrida
| manual sea segura, así que la tarea programada tiene que pedir el modo de aplicación
| explícitamente.
|
| UNA VEZ AL DÍA y temprano: una obligación mensual no gana nada con generarse a las
| 03:00 en vez de a las 06:00, pero conviene que exista antes de que alguien abra la
| pantalla a trabajar. No cada cinco minutos: no hay nada que detectar «apenas llega»,
| el calendario ya se sabe de antemano.
|
| Idempotente por índice único (regla + período): si corre dos veces, no duplica. Y si
| el servidor estuvo caído, recupera solo dentro de la ventana configurada; lo anterior
| se informa por salida y espera decisión humana.
|
| La salida se guarda: los períodos que quedaron fuera de la ventana solo sirven si
| alguien puede leerlos después.
*/
Schedule::command('gastos:generar-recurrentes --aplicar')
    ->dailyAt('05:30')
    ->when(fn () => ModuloSistema::Gastos->activo()
        && Ajustes::boolSinBase('gastos.recurrencias.generacion_automatica'))
    ->withoutOverlapping(30)
    ->appendOutputTo(storage_path('logs/gastos-recurrentes.log'));

/*
| Avisos de gastos: bandeja interna y resúmenes por correo.
|
| Va DESPUÉS de la generación del día, para que un vencimiento generado esta mañana
| pueda avisarse hoy mismo si corresponde.
|
| No manda «todo salió bien» ni un correo por cada movimiento: solo avisa de
| PENDIENTES REALES, y si no hay ninguno no escribe ni envía nada. Una corrida que no
| hace nada es una corrida normal.
|
| Fuera de producción el correo NO sale: queda registrado como simulado por
| App\Support\Correo\CandadoCorreoReal. Encender GASTOS_AVISOS_AUTO en una máquina de
| desarrollo no le escribe a nadie.
|
| Diario aunque la mayoría tenga resumen semanal: la bandeja interna sí es diaria, y
| el resumen semanal se emite únicamente el día de la semana que cada quien eligió.
*/
Schedule::command('gastos:avisos --aplicar')
    ->dailyAt('06:00')
    ->when(fn () => ModuloSistema::Gastos->activo()
        && Ajustes::boolSinBase('gastos.avisos.automaticos'))
    ->withoutOverlapping(20)
    ->appendOutputTo(storage_path('logs/gastos-avisos.log'));

/*
|--------------------------------------------------------------------------
| Cobros (Facturas por cobrar) — alta de documentos aceptados
|--------------------------------------------------------------------------
| Incorpora al seguimiento de cobros los CCF/NC que Hacienda ya aceptó.
|
| Es la pieza que hace que el módulo cumpla lo que promete: controlar CADA factura,
| «incluidas las que nunca se presentaron». Mientras el alta dependiera solo del botón
| de la pantalla, la factura olvidada era exactamente la que no entraba —y un agujero
| que nadie ve no se puede reclamar—. El botón sigue estando, como recuperación.
|
| Solo LEE `dtes` ya aceptados y escribe en `cobro_documentos`: no emite, no firma, no
| transmite, no cambia ningún estado fiscal y no bloquea filas que la emisión necesite.
| Una corrida a mitad de una facturación no la estorba.
|
| INTERRUPTOR propio y apagado por defecto, igual que las demás tareas del sistema: la
| definición existe siempre —se puede inspeccionar con `schedule:list` y probar en seco—
| pero no ejecuta nada hasta que se enciende en .env. El comando comprueba la MISMA llave
| cuando recibe `--aplicar`, así que una invocación accidental tampoco escribe.
|
| Cada hora y no cada cinco minutos: una factura que entra al seguimiento sesenta minutos
| más tarde no cambia nada del cobro, y consultar `dtes` doce veces por hora tampoco.
|
| Lleva `--vincular`, pero eso NO enciende la vinculación por sí solo: el comando exige
| además `cobros.vinculacion.automatica` (COBROS_VINCULACION_AUTO), una llave APARTE de la
| del alta. Con esa segunda llave apagada —el valor de fábrica—, esta corrida da de alta los
| CCF/NC aceptados de siempre y audita la vinculación sin escribir ningún vínculo. Se
| enciende a mano cuando `cobros:sincronizar --cliente=ID --vincular` en seco, sobre datos
| reales, respalde ese resultado.
*/
Schedule::command('cobros:sincronizar --aplicar --vincular')
    ->everyTenMinutes() // el albarán se une a su CCF poco después de llegar al correo
    ->when(fn () => Ajustes::boolSinBase('cobros.alta.automatica'))
    ->withoutOverlapping(30)
    ->appendOutputTo(storage_path('logs/cobros-alta.log'));

/*
|--------------------------------------------------------------------------
| Cobros (Facturas por cobrar) — lectura de los acuses y observaciones del cliente
|--------------------------------------------------------------------------
| SOLO LECTURA del buzón: no envía, no responde, no marca como leído y no mueve
| etiquetas. Escribe únicamente en `cobro_correos`, en `cobro_eventos` y en el acuse de
| la solicitud correspondiente.
|
| TRES llaves, y cada una responde algo distinto: que el sistema pueda hablar con Gmail
| (`ppq.gmail.enabled`), que este módulo pueda leer el buzón cuando alguien se lo pide
| (`cobros.correo.enabled`), y que lo haga sin que nadie se lo pida (esta). Juntarlas
| obligaría a encender la automática para poder probar la lectura, que es al revés de
| como hay que hacerlo.
|
| Idempotente: la identidad es el id del mensaje de Gmail, así que releer el buzón no
| crea filas nuevas ni vuelve a aplicar ningún acuse. Y pagina, así que una tanda grande
| no deja el backlog viejo fuera para siempre.
|
| Cada media hora: el acuse de Calleja llega cuando llega y media hora de retraso no
| cambia ninguna decisión de cobro.
*/
Schedule::command('cobros:leer-correos --aplicar')
    ->everyThirtyMinutes()
    // Por Ajustes y no por config(): la integración se prende y apaga desde
    // Configuración › Integraciones. Si la base no responde, cae al .env.
    ->when(fn () => (bool) rescue(fn () => app(ConfiguracionGmail::class)->habilitado(), fn () => (bool) config('ppq.gmail.enabled', false), report: false)
        && Ajustes::boolSinBase('cobros.correo.enabled')
        && Ajustes::boolSinBase('cobros.correo.automatica'))
    ->withoutOverlapping(15)
    ->appendOutputTo(storage_path('logs/cobros-correos.log'));

/*
|--------------------------------------------------------------------------
| Avisos por correo cuando algo falla (issue #163)
|--------------------------------------------------------------------------
| Solo LEE: trabajos fallidos, DTE rechazados o firmados sin transmitir, contingencia, respaldos, lector de
| asistencia, /salud y lo anotado por errores 500 y tareas que fallan. Escribe solo
| en la caché (estado de cada aviso) y manda correo cuando algo se abre, empeora o se
| normaliza, con tope diario por tipo. Ver App\Services\Alertas\Avisador.
|
| Cada 5 minutos: un DTE rechazado o un worker caído tienen que verse en minutos, y
| cada corrida son unas pocas consultas. Apagado por defecto (ALERTAS_ENABLED).
*/
Schedule::command('alertas:revisar')
    ->everyFiveMinutes()
    ->when(fn () => Ajustes::boolSinBase('alertas.enabled'))
    ->withoutOverlapping(10);

/*
| Rutas: las salidas que se armaron solas en «Por entregar» los días anteriores se
| finalizan temprano, antes de que salgan los vendedores. Sin esto quedaban en curso para
| siempre (la zona figuraba con viaje abierto en el tablero). No se liquidan: el dinero se
| entrega con el PDF del día. «Por entregar» hace lo mismo con la zona que
| marca, por si el planificador no corrió. Los viajes de varios días NO se cierran por
| fecha: dejan de sumar tras un día sin pedidos y se cierran cuando todo está entregado
| (App\Services\Rutas\Viajes::cerrarTerminados).
*/
Schedule::command('rutas:finalizar-automaticas')
    ->dailyAt('04:00')
    ->withoutOverlapping(10);

/*
| Pedidos: el resumen del día a quien esté en Configuración › Rutas (qué salió de la fábrica,
| qué faltó, qué no se trae y qué sigue por mandar, lo vendido en el día y el PDF del día de
| cada vendedor). De lunes a viernes a las 18:00 y el sábado a las 13:00; el domingo no se
| trabaja y no sale (30/11/2026). Hora de El Salvador aunque el servidor tenga otra zona.
| Solo lee; sin correo cargado no manda nada y lo deja en el log. Una vez por día: la auditoría marca el envío.
*/
Schedule::command('pedidos:correo-diario')
    ->weekdays()
    ->at(ResumenDiarioPedidos::HORA)
    ->timezone(HoraNegocio::zona())
    ->withoutOverlapping(10)
    ->appendOutputTo(storage_path('logs/pedidos-correo-diario.log'));
Schedule::command('pedidos:correo-diario')
    ->saturdays()
    ->at(ResumenDiarioPedidos::HORA_SABADO)
    ->timezone(HoraNegocio::zona())
    ->withoutOverlapping(10)
    ->appendOutputTo(storage_path('logs/pedidos-correo-diario.log'));

/*
| Planilla: el correo que la recuerda, uno por quincena, dos días de trabajo antes de pagar.
| Toca a las 7 de la mañana, hora de El Salvador. Corre cada hora hasta las 18 para que no se
| pierda si a las 7 el servidor estaba apagado o el correo falló: ya mandado, no se repite
| (la marca es la bitácora, ver App\Services\Planilla\RecordatorioPlanilla).
*/
Schedule::command('planilla:recordatorio')
    ->cron('0 '.RecordatorioPlanilla::HORA.'-18 * * *')
    ->timezone(HoraNegocio::zona())
    ->when(fn () => ModuloSistema::Planilla->activo())
    ->withoutOverlapping(10)
    ->appendOutputTo(storage_path('logs/planilla-recordatorio.log'));

// La tienda se recorre desde el principio en cada pasada; el cursor solo pagina.
Schedule::command('tienda:traer-pedidos --aplicar')
    ->everyMinute()
    ->when(fn () => Ajustes::boolSinBase('tienda.pedidos.automatica'))
    // Candado de 5 minutos: si una pasada se cae, la siguiente no queda trabada un día entero.
    ->withoutOverlapping(5)
    // Emite a Hacienda (ADR 0011): una emisión lenta no frena las otras tareas del programador.
    // Una tarea en segundo plano no dispara ScheduledTaskFailed: su vigilancia es
    // TiendaWebSinRespuesta (y la facturación que falla se anota en el comando). A propósito
    // no se escucha ScheduledBackgroundTaskFinished: corre cada minuto y un corte de un minuto
    // ya mandaría correo, con el tope de las otras tareas.
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/tienda-pedidos.log'));
