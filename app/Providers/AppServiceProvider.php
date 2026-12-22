<?php

namespace App\Providers;

use App\Ajustes\Ajustes;
use App\Ajustes\CatalogoAjustes;
use App\Ajustes\Correo\ConfiguracionCorreoRuntime;
use App\Ajustes\Integraciones\ConfiguracionBuzonAdicional;
use App\Ajustes\Integraciones\ConfiguracionDocumentosRecibidos;
use App\Ajustes\RepositorioAjustes;
use App\Enums\AreaSistema;
use App\Listeners\AuditoriaAccesos;
use App\Services\Alertas\ComprobadorConexion;
use App\Services\Alertas\ComprobadorConexionHttp;
use App\Services\Alertas\RegistroEventos;
use App\Services\Asistencia\AutenticadorDispositivo;
use App\Services\Contabilidad\SubidaDrivePaquete;
use App\Services\Contabilidad\SubidaDrivePaqueteContrato;
use App\Services\DocumentosRecibidos\BuzonConFreno;
use App\Services\DocumentosRecibidos\Contracts\MailboxClient;
use App\Services\DocumentosRecibidos\ImapMailboxClient;
use App\Services\DocumentosRecibidos\NullMailboxClient;
use App\Services\Dte\DteTransmisionService;
use App\Services\Dte\PerfilDocumentoResolver;
use App\Services\Gastos\Contracts\ProteccionDeGastos;
use App\Services\Gastos\InstalacionGastos;
use App\Services\Planilla\ProteccionPlanilla;
use App\Services\Rutas\FuentePedidos;
use App\Services\Rutas\FuentePedidosSala;
use App\Support\MemoDePedido;
use App\Support\PasswordRules;
use App\Support\Sistema\NotificacionesRespaldo;
use App\Support\WorkerHeartbeat;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Lecturas de caché que se hacen una sola vez por pedido o por trabajo de la cola.
        $this->app->scoped(MemoDePedido::class);

        // Centro de Configuración. Singleton porque el resolver memoriza el mapa de
        // overrides mientras la huella de caché no cambie: compartir la instancia
        // dentro de la petición evita releer la tabla una vez por consumidor.
        // El catálogo y el conversor no tienen estado mutable; el repositorio recibe
        // el store de caché POR DEFECTO (compartido entre web, worker y CLI), que es
        // lo que permite que una escritura llegue a todos los procesos.
        $this->app->singleton(RepositorioAjustes::class, static fn ($app) => new RepositorioAjustes(
            $app->make(Factory::class)->store()
        ));
        $this->app->bind(SubidaDrivePaqueteContrato::class, SubidaDrivePaquete::class);
        $this->app->singleton(CatalogoAjustes::class);
        $this->app->singleton(Ajustes::class);
        $this->app->singleton(ConfiguracionCorreoRuntime::class);

        // Estado del esquema de Gastos. Singleton para que la comprobación de «¿están
        // migradas las tablas de fase 2?» cueste una consulta por petición y no una por
        // consumidor: la responde el menú, que se dibuja en todas las pantallas.
        $this->app->singleton(InstalacionGastos::class);

        // Quién protege las obligaciones que Gastos no creó. Gastos define la interfaz
        // y pregunta; Planilla contesta por los sueldos. Singleton porque memoriza la
        // lista de obligaciones protegidas, y esa lista la consultan casi todas las
        // consultas de la pantalla de Gastos dentro de la misma petición.
        //
        // ProteccionPlanilla ya se desactiva sola si sus tablas no están migradas, así
        // que se puede atar siempre, también cuando Planilla no está instalada.
        $this->app->singleton(ProteccionDeGastos::class, ProteccionPlanilla::class);

        // De dónde salen las fechas de pedido para el ritmo de Rutas: los pedidos de sala,
        // completados con los CCF que no salieron de un pedido.
        $this->app->bind(FuentePedidos::class, FuentePedidosSala::class);

        // Cómo saben los avisos si el servidor llega a internet cuando falla una tarea.
        $this->app->bind(ComprobadorConexion::class, ComprobadorConexionHttp::class);

        // Perfil documental del cliente. Singleton por la misma razón que el resolver de
        // ajustes: memoriza qué clientes tienen perfil, y recalcular una nota de crédito
        // lo consulta varias veces mientras cuadra los totales. Compartir la instancia
        // dentro de la petición convierte esas consultas en una sola —y hace que
        // PerfilDocumentoResolver::olvidar() sirva de verdad para quien cambie un perfil
        // en caliente, en vez de limpiar la memoria de una instancia que nadie usa.
        $this->app->singleton(PerfilDocumentoResolver::class);

        // Fuente de correo de "Documentos recibidos" (INDEPENDIENTE de Gmail/PPQ):
        // driver 'imap' → lector IMAP de solo lectura (Yahoo); cualquier otro valor,
        // o falta de soporte/credenciales, cae al Null (revisión deshabilitada).
        $this->app->bind(
            MailboxClient::class,
            // El driver ya es un ajuste administrable: se pregunta al resolver, no a
            // config(), para que apagar la lectura desde la pantalla tenga efecto
            // sin tocar el .env. El lector se construye por el contenedor porque
            // ahora recibe su configuración inyectada.
            // Con el freno de Yahoo (#162): Compras y Cobros respetan la misma espera.
            static fn ($app) => $app->make(ConfiguracionDocumentosRecibidos::class)->lecturaActivada()
                ? new BuzonConFreno($app->make(ImapMailboxClient::class))
                : new NullMailboxClient
        );

        // Segundo buzón de compras (opcional, solo .env): mismo lector, otra configuración.
        $this->app->bind(
            ConfiguracionBuzonAdicional::LECTOR,
            static function ($app) {
                $configuracion = $app->make(ConfiguracionBuzonAdicional::class);

                return $configuracion->lecturaActivada()
                    ? new BuzonConFreno(new ImapMailboxClient($configuracion))
                    : new NullMailboxClient;
            }
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Una sola política de contraseñas (config/security.php) para TODO cambio de
        // contraseña: el panel de usuarios ya la usaba, pero el cambio desde el perfil y el
        // restablecimiento por correo caían en el mínimo de 8 de Laravel.
        Password::defaults(fn () => PasswordRules::reglas());

        // El enlace de «olvidé mi contraseña» sale siempre con APP_URL y nunca con el Host
        // del pedido: desde la red local se podría mandar un Host ajeno para que el correo
        // lleve el token a otro dominio. Apache ya filtra el Host; esta es la segunda barrera.
        ResetPassword::createUrlUsing(static fn ($usuario, string $token) => rtrim((string) config('app.url'), '/')
            .route('password.reset', ['token' => $token, 'email' => $usuario->getEmailForPasswordReset()], false));

        // Bitácora de accesos: login, logout, intentos fallidos, bloqueos y restablecimientos.
        Event::subscribe(AuditoriaAccesos::class);

        // SEGUNDA BARRERA del candado de correo real ({@see \App\Support\Correo\CandadoCorreoReal}):
        // fuera de producción se fuerza el mailer a `log`, así ni un flujo que se olvide de
        // consultar el candado (o los correos propios de Laravel, como el reset de contraseña)
        // puede llegar al SMTP real. En producción no se toca nada.
        if (! $this->app->environment('production')) {
            config(['mail.default' => 'log']);
        }

        /*
        | LÍMITE DE PETICIONES DE LOS LECTORES DE ASISTENCIA.
        |
        | El `throttle:60,1` que traía el módulo se aplicaba POR IP, y todos los
        | lectores salen por la misma IP del router: con tres aparatos detrás de un
        | NAT compartían 60 peticiones por minuto entre todos. El enrolamiento lo
        | volvió bloqueante, porque añade un sondeo cada pocos segundos que competía
        | con las marcaciones reales.
        |
        | Se reparte por LECTOR y no por IP. Dos límites a la vez, y los dos hacen
        | falta:
        |
        |   1. por código de lector -> cada aparato tiene su propio presupuesto, así
        |      que uno que sondee mucho no deja sin marcar a los demás;
        |   2. por IP, más alto     -> techo global. El código viaja en una cabecera
        |      y todavía no está autenticado cuando el limitador actúa, así que sin
        |      este segundo límite bastaría con rotar el valor de la cabecera para
        |      saltarse el primero.
        |
        | 120/min por lector alcanza de sobra: un sondeo cada 3 s son 20, más las
        | marcaciones y los reportes de progreso.
        */
        RateLimiter::for('asistencia-dispositivo', function (Request $request) {
            $codigo = trim((string) $request->headers->get(AutenticadorDispositivo::CABECERA_CODIGO, ''));

            return [
                Limit::perMinute(120)->by('lector:'.($codigo !== '' ? $codigo : 'sin-codigo')),
                Limit::perMinute(300)->by('ip:'.$request->ip()),
            ];
        });

        /*
        | LÍMITE DE PEDIDOS DEL PUENTE DE CLAUDE.
        |
        | Laravel adelanta el límite y lo corre ANTES de la puerta (`claude.puerta`), así que
        | se cuenta por la IP de la conexión: contado para todos juntos, cualquiera de la red
        | podría gastar el cupo del puente. Cada uno con su prefijo; con el mismo, los dos
        | contadores se pisarían.
        */
        RateLimiter::for('claude', function (Request $request) {
            $desde = (string) $request->server->get('REMOTE_ADDR');
            // En JSON aunque el puente no diga qué acepta: la puerta todavía no corrió.
            $demasiados = static fn (Request $request, array $cabeceras) => response()->json(
                ['message' => 'Demasiados pedidos seguidos. Hay que esperar.'], 429, $cabeceras);

            return [
                Limit::perMinute(10)->by('min:'.$desde)->response($demasiados),
                Limit::perDay(60)->by('dia:'.$desde)->response($demasiados),
            ];
        });

        // Heartbeat del worker de colas: cada iteración del daemon `queue:work` dispara
        // Looping (aun estando ocioso) y marca "vivo" en cache. Solo se dispara dentro del
        // proceso worker; en peticiones web queda registrado pero no se ejecuta. Observación
        // pura: no toca la cola, el envío ni la firma/transmisión.
        Event::listen(Looping::class, static fn () => WorkerHeartbeat::pulse());

        // Tarea programada que termina con error o con código distinto de cero: se anota
        // para los avisos por correo (issue #163). El correo lo decide `alertas:revisar`.
        // Si el servidor no llega a internet, se anota como «sin conexión».
        Event::listen(ScheduledTaskFailed::class, static fn (ScheduledTaskFailed $e) => RegistroEventos::anotarTareaFallida(
            RegistroEventos::nombreTarea($e->task),
        ));

        // CONFIGURACIÓN DE CORREO AL DÍA EN EL WORKER.
        //
        // El worker de colas vive horas y el MailManager cachea el mailer que
        // construye: sin esto, un cambio de servidor SMTP hecho desde la pantalla no
        // tendría efecto sobre los correos de la tarde hasta reiniciar el proceso, y
        // nadie relacionaría una cosa con la otra.
        //
        // Se engancha a JobProcessing —antes de CADA trabajo— y no al arranque, que
        // es lo único que un proceso largo puede hacer para enterarse. Cubre también
        // los trabajos de correo que se escriban en el futuro sin que haya que
        // acordarse de llamar a nada. El coste es una lectura cacheada y olvidar un
        // array; el transporte se reconstruye una vez por envío de todas formas.
        //
        // NO decide si el correo sale: eso sigue siendo del candado de entorno.
        Event::listen(JobProcessing::class, static function () {
            app(ConfiguracionCorreoRuntime::class)->aplicar();
        });

        // AVISOS DE RESPALDO CON LO GUARDADO EN PANTALLA. Los comandos de spatie avisan
        // por correo en el mismo proceso: antes de que corran se aplican el servidor de
        // correo y el destinatario de Configuración. Si la base no responde, el servidor
        // queda el del .env: el aviso de un respaldo fallido tiene que poder salir igual.
        Event::listen(CommandStarting::class, static function (CommandStarting $evento) {
            if (! in_array($evento->command, ['backup:run', 'backup:clean', 'backup:monitor'], true)) {
                return;
            }

            rescue(static fn () => app(ConfiguracionCorreoRuntime::class)->aplicar(), report: false);
            NotificacionesRespaldo::aplicar();
        });

        // Contador de trabajos fallidos (junto a «Configuración» en la barra superior y a
        // «Salud del sistema» en el índice de Configuración). Solo se consulta para quien
        // puede abrir Salud del sistema (`sistema.salud`, el permiso de su ruta); para el
        // resto es 0 sin tocar la BD. Solo lectura de failed_jobs; no reintenta ni borra.
        View::composer('configuracion._nav', static function ($view) {
            $veSalud = (bool) auth()->user()?->can('sistema.salud');
            $view->with('jobsFallidos', $veSalud ? (int) DB::table('failed_jobs')->count() : 0);
        });

        View::composer('layouts.navigation', static function ($view) {
            $veSalud = (bool) auth()->user()?->can('sistema.salud');
            $view->with('jobsFallidos', $veSalud ? (int) DB::table('failed_jobs')->count() : 0);

            // Badge de modo DTE (paralelo/respaldo/principal) visible para quienes facturan
            // (administrador/facturación), para que quede claro en TODA pantalla si el
            // sistema nuevo podría transmitir real o sigue en modo paralelo/preproducción.
            // Solo lectura: reutiliza evaluarCandados(), no transmite ni muestra secretos.
            $esGestor = (bool) auth()->user()?->can('dte.emitir');
            $view->with('modoDte', $esGestor ? app(DteTransmisionService::class)->estadoOperativo() : null);

            // Áreas de trabajo (ver App\Enums\AreaSistema): cuál se está viendo y
            // cuáles puede ver este usuario, para el selector superior y para elegir
            // la sidebar. Es PRESENTACIÓN: la autorización real vive en el middleware
            // de cada grupo de rutas. El área activa se deriva de la URL, nunca de la
            // sesión. Solo permisos (que Spatie cachea) y config: CERO consultas.
            // Quien solo ve Fábrica tiene solo «Pedidos» también fuera de /fabrica (por
            // ejemplo en /profile, que por la URL caería en Facturación).
            $areasVisibles = AreaSistema::visiblesPara(auth()->user());
            $view->with('areaActiva', $areasVisibles === [AreaSistema::Fabrica] ? AreaSistema::Fabrica : AreaSistema::activaDesdeRequest());
            $view->with('areasVisibles', $areasVisibles);
        });

        // Mismo estado operativo DTE para las pantallas de facturación (ficha + creación),
        // así el aviso "MODO PARALELO SEGURO — NO EMITE PRODUCCIÓN" y la guardia de botones
        // están disponibles sin recalcular en cada controlador. Solo gestores; solo lectura.
        View::composer('facturacion.*', static function ($view) {
            if (! array_key_exists('modoDte', $view->getData())) {
                $esGestor = (bool) auth()->user()?->can('dte.emitir');
                $view->with('modoDte', $esGestor ? app(DteTransmisionService::class)->estadoOperativo() : null);
            }
        });
    }
}
