<?php

namespace App\Services\Dte;

use App\Exceptions\Dte\DteHaciendaSinConexionException;
use App\Exceptions\Dte\DteTransmisionDeshabilitadaException;
use App\Exceptions\Dte\DteTransmisionException;
use App\Models\Dte;
use Illuminate\Support\Sleep;

/**
 * POLÍTICA DE REINTENTOS previa a contingencia.
 *
 * EL PROBLEMA QUE RESUELVE NO ES "QUE ENTRE". Es no duplicar. Cuando recepción no
 * responde, el DTE pudo haber sido recibido igual: la petición se perdió de vuelta, no
 * de ida. Reenviar a ciegas en ese caso transmite dos veces el mismo hecho económico,
 * con dos códigos de generación distintos, y eso no se arregla borrando nada — se
 * arregla invalidando ante Hacienda. Por eso, antes de CADA reenvío se consulta.
 *
 * LOS DOS CASOS DEL MANUAL V2.0
 *   Caso 1 — recepción no responde tras el umbral (8 s).
 *   Caso 2 — el firmador falla y no procesa la respuesta del servicio de recepción.
 *   Los dos terminan en la misma pregunta —¿entró o no?— y en la misma respuesta:
 *   consultar, y reenviar como máximo 2 veces.
 *
 *   En ESTA arquitectura la firma y la transmisión son pasos separados: el firmador no
 *   está en el camino de la respuesta de recepción. Así que el Caso 2 se materializa
 *   como un documento que llega YA FIRMADO de un intento anterior cuyo desenlace nadie
 *   conoce — el usuario que vuelve a pulsar el botón. Para ése se consulta ANTES del
 *   primer envío (`$estadoIncierto`).
 *
 *   Lo que NO es el Caso 2: que la firma falle y no llegue a producir un JWS. Ahí no
 *   hubo envío que consultar, y preguntarle a Hacienda por un documento que nunca salió
 *   solo agrega una petición inútil. Ese camino lanza su excepción de firma y no entra
 *   acá (ver FirmaTransmisionDte::procesar).
 *
 * EL CICLO
 *   1. Enviar.
 *   2. ¿Respuesta definitiva (aceptado / rechazado)? → terminado, se aplica y se sale.
 *   3. ¿Silencio (timeout / conexión caída)? → CONSULTAR el estado.
 *        - El MH lo tiene → esa es la respuesta buena. Se aplica. NO se reenvía.
 *        - El MH no lo tiene → reenviar (paso 1), si quedan reenvíos.
 *        - No se pudo DETERMINAR → NO se reenvía. Se corta con
 *          'estado_recepcion_incierto'.
 *        - Hacienda no contestó NADA y está probado que ningún envío de este documento
 *          llegó a salir de la máquina → reenviar (paso 1), si quedan reenvíos. Ver
 *          «SIN CONEXIÓN», más abajo.
 *   4. Sin reenvíos → 'reintentos_agotados'.
 *
 * LA REGLA QUE GOBIERNA TODO: **solo se reenvía cuando se ha DETERMINADO que el
 * documento no fue recibido.** El manual manda reenviar «si no ha sido recibido», y una
 * consulta que falla no demuestra eso: no demuestra nada. Los dos errores posibles no
 * son simétricos —no enviar se arregla enviando más tarde; enviar dos veces deja un
 * duplicado emitido, con numeración oficial gastada, que solo se corrige invalidando
 * ante Hacienda—. Ante la duda, siempre detenerse.
 *
 * Y "consulta que falla" incluye la que ni siquiera se puede formular: si consultar
 * lanza una excepción de precondición, tampoco se determinó nada, así que tampoco se
 * envía. Lo único que se deja pasar hacia arriba es el candado
 * ({@see DteTransmisionDeshabilitadaException}): un candado no se degrada a resultado,
 * porque quien lo abre es una persona, no un reintento.
 *
 * EL TOPE SON 2 REENVÍOS, Y SE CUENTAN SOBRE EL DOCUMENTO, NO SOBRE LA LLAMADA. En el
 * camino normal esta clase hace el envío inicial y hasta 2 reenvíos: 3 en total. En el
 * Caso 2 el envío inicial YA OCURRIÓ —fuera de esta invocación, en el intento cuyo
 * desenlace se desconoce—, así que cuando la consulta previa confirma que el MH no lo
 * tiene, a esta llamada le quedan 2 envíos, no 3. Contarlo de otro modo dejaría 4
 * transmisiones del mismo documento repartidas entre dos pulsaciones del botón, que es
 * exactamente lo que el tope existe para impedir.
 *
 * SIN CONEXIÓN (17/11/2026). Si se cae internet la consulta tampoco contesta, y con la
 * regla de arriba sola el documento quedaba firmado y trabado. Hay un caso en que no
 * hace falta que Hacienda conteste para saber que no lo tiene: cuando ningún envío de
 * ese documento llegó a salir de esta máquina. Eso lo prueba la bitácora de envíos
 * ({@see BitacoraEnvioDte}) con lo que mide cURL en cada intento, y solo vale con la
 * contingencia encendida ({@see puertaSinSalida()}). No es una excepción a la regla: se
 * sigue reenviando únicamente cuando está DETERMINADO que no fue recibido.
 *   - La consulta se hace igual después de cada envío. Si contesta algo, manda lo que
 *     conteste; la prueba nueva solo vale cuando no hubo NINGUNA respuesta.
 *   - Un solo envío en duda, de esta corrida o de una anterior, cierra este camino para
 *     ese documento. No saber no autoriza.
 *   - Un documento emitido hace más del tope que permite pasarlo a contingencia
 *     (`retroceso_max_minutos`) tampoco lo usa: no podría convertirse, y se corta como
 *     siempre en vez de repetir envíos que no llevan a nada.
 *   - Sin token y sin poder pedirlo (el login tampoco conecta) el envío ni se intenta:
 *     cuenta como un intento que no salió.
 *   - Lo que nunca salió no gasta el tope: un documento que llega firmado por este
 *     camino dispone del ciclo completo.
 *   - Cada intento sin salida dura al menos el umbral del manual antes del siguiente:
 *     tres rechazos instantáneos no son un corte, son un parpadeo.
 *
 * QUÉ **NO** HACE, a propósito:
 *   - NO activa contingencia. NO crea ni transmite evento de contingencia. Cuando se
 *     agotan los reintentos devuelve un resultado explícito que dice que la
 *     contingencia haría falta, y ahí se detiene: es una decisión con requisitos
 *     propios, que toma {@see ContingenciaAutomaticaService} con ese resultado.
 *   - NO regenera el código de generación ni el número de control. Se reenvía el
 *     MISMO documento; regenerarlos convertiría un reintento en un documento nuevo.
 *   - NO inventa candados: todo pasa por {@see DteTransmisionService::transmitir()},
 *     que sigue evaluando los suyos en cada intento.
 *
 * DECISIÓN SOBRE QUÉ CUENTA COMO "SIN RESPUESTA". Solo 'error_conexion' (timeout o
 * conexión caída). Un token rechazado, un HTTP 500 o un JSON roto SON respuestas: el
 * servidor contestó. Reintentarlos no es la política del manual, es insistir, y en el
 * caso del 500 podría duplicar. Se devuelven tal cual, sin reenviar.
 */
class DteTransmisionResiliente
{
    /** Resultados del MH que cierran el ciclo: ya no hay nada que reintentar. */
    private const DEFINITIVOS = ['aceptado', 'rechazado'];

    /** Único resultado que significa "no hubo respuesta" y habilita la consulta. */
    private const SIN_RESPUESTA = 'error_conexion';

    /** Única respuesta de consulta que DEMUESTRA que el MH no tiene el documento. */
    private const NO_RECIBIDO = 'no_encontrado';

    /**
     * No se pudo DETERMINAR si Hacienda tiene el documento. Vale tanto para la consulta
     * previa como para la del bucle: el vocabulario es uno solo a propósito, porque la
     * situación —y la decisión— son la misma en los dos sitios.
     */
    public const ESTADO_INCIERTO = 'estado_recepcion_incierto';

    /**
     * Nombre del campo que acompaña SIEMPRE a ESTADO_INCIERTO y dice por qué se cortó:
     * la consulta no llegó a determinar nada (falló, no concluyó, o no se pudo ni
     * formular). Va aparte de `resultado` porque quien lee el resultado necesita las dos
     * cosas —qué pasa con el documento, y qué pasó con la consulta— y deducir la segunda
     * a partir de la primera es justo el atajo que produjo el error que esto corrige.
     */
    public const CONSULTA_NO_DISPONIBLE = 'consulta_no_disponible';

    public function __construct(
        private readonly DteTransmisionService $transmision,
        private readonly DteConsultaService $consulta,
        private readonly BitacoraEnvioDte $bitacora,
    ) {}

    /**
     * Transmite aplicando la política de reintentos.
     *
     *
     * @param  bool  $estadoIncierto  CASO 2 del manual. `true` cuando el documento llega
     *                                YA firmado de un intento anterior cuyo desenlace no
     *                                se conoce: entonces se CONSULTA antes del primer
     *                                envío, no solo tras un timeout.
     * @return array{
     *     resultado: string, http_status: int|null, mensaje: string, sello: string|null,
     *     envios: int, consultas: int, contingencia_requerida: bool,
     *     consulta_no_disponible: bool, consulta_resultado: string|null,
     *     sin_salida: bool, traza: array<int, string>
     * }
     *
     * `resultado` añade a los de {@see DteTransmisionService::transmitir()}:
     *   'reintentos_agotados'        → se agotaron los reenvíos sin respuesta definitiva.
     *                                  `contingencia_requerida` = true. Hacienda no tiene
     *                                  el documento, y se sabe por una de dos pruebas: la
     *                                  consulta contestó «no encontrado»
     *                                  (`consulta_resultado`), o ningún envío llegó a
     *                                  salir de la máquina (`sin_salida` = true, con
     *                                  `consulta_resultado` null).
     *   'estado_recepcion_incierto'  → no se pudo determinar si Hacienda lo tiene. NO se
     *                                  envió ni se reenvió, para no arriesgar un
     *                                  duplicado. El documento queda intacto y NO se
     *                                  activa contingencia. Va SIEMPRE acompañado de
     *                                  `consulta_no_disponible` = true, y del resultado
     *                                  crudo de la consulta en `consulta_resultado`
     *                                  (null si la consulta no se pudo ni formular).
     *
     * @throws DteTransmisionDeshabilitadaException si los candados bloquean el envío
     */
    public function transmitir(Dte $dte, bool $estadoIncierto = false): array
    {
        // Un transitorio nunca tuvo recepción normal: tampoco corresponde la
        // consulta previa de un reintento, que podría contactar al MH sin internet.
        if (config('dte.contingencia.enabled', false) && $dte->contingencia_id !== null) {
            throw new DteTransmisionException('Documento de contingencia: debe regularizarse por evento y lote.');
        }

        // La copia de un rechazado que Hacienda después aceptó no se emite sin revisarla.
        // Va acá además de en el envío: así se frena antes de la consulta previa, sin
        // hablar con Hacienda y con el motivo de verdad en vez de «estado incierto».
        if ($motivo = app(CopiaDeAceptadoTardio::class)->motivoParaNoEmitir($dte)
            ?? app(Refacturacion::class)->motivoParaNoEmitir($dte)) {
            throw new DteTransmisionException($motivo);
        }

        // Política apagada: comportamiento idéntico al anterior, un solo envío.
        if (! (bool) config('dte.transmision.reintentos.enabled', true)) {
            return $this->conMetadatos($this->transmision->transmitir($dte), 1, 0, [], false);
        }

        $maxReenvios = max(0, (int) config('dte.transmision.reintentos.max_reenvios', 2));
        $traza = [];
        $envios = 0;
        $consultas = 0;

        // ¿El envío inicial ya lo gastó un intento anterior? Solo se sabe cuando la
        // consulta previa lo DETERMINA; mientras no, esta llamada dispone del ciclo
        // completo (inicial + reenvíos).
        $yaHuboEnvioPrevio = false;

        // Con qué se probó, la última vez, que Hacienda no tiene el documento: con lo
        // que contestó la consulta, o con que ningún envío salió de la máquina.
        $ultimaPrueba = 'consulta';

        // --- CASO 2 del manual: el desenlace del intento anterior es incierto. ---
        // En MOCK no se pregunta: no hay nada real que consultar y hacerlo sacaría una
        // petición a la red en el único modo que promete no tocarla.
        if ($estadoIncierto && ! (bool) config('dte.transmision.mock', false)) {
            $consultas++;

            // SIN CONEXIÓN: la consulta no tuvo ninguna respuesta y está probado que
            // ningún envío de este documento salió nunca.
            $sinSalida = false;

            try {
                $previa = $this->consulta->consultar($dte);
            } catch (DteTransmisionDeshabilitadaException $e) {
                // Candado cerrado: se propaga tal cual, no se disfraza de resultado.
                throw $e;
            } catch (DteTransmisionException $e) {
                // Sin token y sin conexión para pedirlo: la consulta ni se hizo.
                $sinSalida = $e instanceof DteHaciendaSinConexionException && $this->puertaSinSalida($dte);

                if (! $sinSalida) {
                    // No se pudo ni formular la consulta (falta NIT, falta código de
                    // generación). Tampoco se determinó nada → misma decisión: no se envía.
                    $traza[] = 'consulta previa no se pudo hacer: NO se envía';

                    return $this->corteIncierto(
                        'No se pudo consultar en Hacienda si este DTE ya fue recibido, y no es seguro '
                            .'reenviarlo hasta saberlo: podría duplicarse.',
                        $e->getMessage(), null, null, 0, $consultas, $traza,
                    );
                }

                $previa = ['resultado' => self::SIN_RESPUESTA, 'recibido' => false];
            }

            $traza[] = 'consulta previa (estado incierto) → '.$previa['resultado']
                .($previa['recibido'] ? ' (RECIBIDO)' : '');

            if ($previa['recibido']) {
                // Ya había entrado en el intento anterior. Enviar de nuevo lo duplicaría.
                $aplicado = $this->transmision->aplicarResultadoDeConsulta($dte, $previa);
                $traza[] = 'ya estaba recibido: no se envía';

                return $this->conMetadatos($aplicado, 0, $consultas, $traza, false);
            }

            $sinSalida = $sinSalida
                || ($previa['resultado'] === self::SIN_RESPUESTA && $this->puertaSinSalida($dte));

            // La consulta no concluyó. NO se envía.
            //
            // El manual manda reenviar cuando se DETERMINA que no fue recibido, y una
            // consulta que falla no determina nada: no demuestra que Hacienda no lo
            // tenga. Enviar aquí sería apostar, y el lado malo de la apuesta es un
            // documento duplicado —ya emitido, con numeración oficial gastada, que solo
            // se corrige invalidando ante Hacienda—. El otro lado es un envío que se
            // hace más tarde. No son comparables.
            if (! $sinSalida && $previa['resultado'] !== self::NO_RECIBIDO) {
                $traza[] = 'estado previo indeterminado: NO se envía';

                return $this->corteIncierto(
                    'No se pudo determinar en Hacienda si este DTE ya fue recibido, y no es seguro '
                        .'reenviarlo hasta saberlo: podría duplicarse.',
                    $previa['mensaje'], $previa['http_status'], $previa['resultado'], 0, $consultas, $traza,
                );
            }

            // DETERMINADO que no entró: se puede reenviar sin duplicar. Pero el envío
            // del intento anterior ya gastó el primero de los tres, así que a esta
            // llamada le quedan los reenvíos, no el ciclo completo. Lo que nunca salió
            // no gastó nada: por ese camino queda el ciclo entero.
            if ($sinSalida) {
                $ultimaPrueba = 'sin_salida';
                $traza[] = 'sin conexión, y ningún envío de este documento llegó a salir: se envía';
            } else {
                $yaHuboEnvioPrevio = true;
                $traza[] = 'confirmado NO recibido: quedan '.$maxReenvios.' reenvíos';
            }
        }

        // Envío inicial + hasta $maxReenvios reenvíos —o SOLO los reenvíos, si el
        // inicial ya lo hizo el intento anterior—. El bucle NO puede pasar de ahí: el
        // límite es la condición, no un `break` que alguien pueda mover.
        $enviosPermitidos = $yaHuboEnvioPrevio ? $maxReenvios : $maxReenvios + 1;

        for ($intento = 1; $intento <= $enviosPermitidos; $intento++) {
            $envios++;
            $numeroReenvio = $yaHuboEnvioPrevio ? $intento : $intento - 1;
            $etiqueta = $numeroReenvio === 0 ? 'envío inicial' : 'reenvío '.$numeroReenvio.'/'.$maxReenvios;

            $inicioIntento = microtime(true);

            try {
                $r = $this->transmision->transmitir($dte);
            } catch (DteHaciendaSinConexionException $e) {
                // Sin token y sin conexión para pedirlo: el envío no se hizo. Fuera del
                // camino sin conexión es el error de siempre.
                if (! $this->puertaSinSalida($dte)) {
                    throw $e;
                }

                $r = ['resultado' => self::SIN_RESPUESTA, 'http_status' => null, 'mensaje' => $e->getMessage(), 'sello' => null];
            }
            $traza[] = $etiqueta.' → '.$r['resultado'];

            // Respuesta definitiva: ya la aplicó transmitir(). Terminado.
            if (in_array($r['resultado'], self::DEFINITIVOS, true)) {
                return $this->conMetadatos($r, $envios, $consultas, $traza, false);
            }

            // Cualquier otra respuesta que NO sea silencio: el servidor contestó algo.
            // No se reintenta (ver decisión en la cabecera de la clase).
            if ($r['resultado'] !== self::SIN_RESPUESTA) {
                return $this->conMetadatos($r, $envios, $consultas, $traza, false);
            }

            // --- Silencio. Antes de decidir nada, preguntar si entró. ---
            $consultas++;
            $sinSalida = false;

            try {
                $c = $this->consulta->consultar($dte);
            } catch (DteTransmisionDeshabilitadaException $e) {
                throw $e;
            } catch (DteTransmisionException $e) {
                // Sin token y sin conexión para pedirlo: la consulta ni se hizo.
                $sinSalida = $e instanceof DteHaciendaSinConexionException && $this->puertaSinSalida($dte);

                if (! $sinSalida) {
                    // Mismo criterio que en la consulta previa: sin consulta no hay
                    // determinación, y sin determinación no se reenvía. Acá pesa más
                    // todavía, porque el envío que acaba de quedarse mudo pudo entrar.
                    $traza[] = 'consulta no se pudo hacer: se corta sin reenviar';

                    return $this->corteIncierto(
                        'No se pudo consultar en Hacienda si el DTE fue recibido, y no es seguro '
                            .'reenviarlo hasta saberlo: podría duplicarse.',
                        $e->getMessage(), null, null, $envios, $consultas, $traza,
                    );
                }

                $c = ['resultado' => self::SIN_RESPUESTA, 'recibido' => false];
            }

            $traza[] = 'consulta → '.$c['resultado'].($c['recibido'] ? ' (RECIBIDO)' : '');

            if ($c['recibido']) {
                // Entró. Esta es la respuesta buena: se aplica por el camino normal
                // (sello, historial, estado) y NO se reenvía.
                $aplicado = $this->transmision->aplicarResultadoDeConsulta($dte, $c);
                $traza[] = 'estado tomado de la consulta: no se reenvía';

                return $this->conMetadatos($aplicado, $envios, $consultas, $traza, false);
            }

            // SIN CONEXIÓN: ni el envío ni la consulta tuvieron respuesta, y la bitácora
            // prueba que ningún envío de este documento salió de la máquina (tampoco el
            // de recién). Está determinado que Hacienda no lo tiene. Se le pregunta a la
            // bitácora cada vez: lo que valía en el intento anterior no vale para este.
            if ($sinSalida || ($c['resultado'] === self::SIN_RESPUESTA && $this->puertaSinSalida($dte))) {
                $ultimaPrueba = 'sin_salida';
                $traza[] = 'sin conexión con Hacienda y ningún envío de este documento llegó a salir: '
                    .'se puede reintentar sin duplicar';

                if ($intento < $enviosPermitidos) {
                    $this->completarUmbral($inicioIntento);
                }

                continue;
            }

            if ($c['resultado'] !== self::NO_RECIBIDO) {
                // Mismo criterio que en la consulta previa, y por la misma razón: sin
                // determinar el estado no se reenvía. Acá el envío acaba de salir, así
                // que el riesgo de duplicar es todavía más directo.
                $traza[] = 'estado indeterminado: se corta sin reenviar';

                return $this->corteIncierto(
                    'No se pudo determinar en Hacienda si el DTE fue recibido, y no es seguro '
                        .'reenviarlo hasta saberlo: podría duplicarse.',
                    $c['mensaje'], $c['http_status'], $c['resultado'], $envios, $consultas, $traza,
                );
            }

            // Confirmado NO recibido: el siguiente giro del bucle reenvía (si queda).
            $ultimaPrueba = 'consulta';
            $traza[] = 'confirmado NO recibido: se puede reenviar sin duplicar';
        }

        // Se agotaron los reenvíos y el MH nunca confirmó haberlo recibido. `$envios`
        // puede ser 0: con max_reenvios=0 y un Caso 2 confirmado no queda ningún envío
        // permitido, y decir "se hicieron 0 envíos" sin más sonaría a fallo del sistema
        // cuando en realidad es el tope haciendo su trabajo.
        return $this->conMetadatos([
            'resultado' => 'reintentos_agotados',
            'http_status' => null,
            'mensaje' => 'Reintentos agotados — contingencia requerida. '
                .($envios === 0
                    ? 'No quedaba ningún reenvío permitido (max_reenvios='.$maxReenvios.') y Hacienda '
                        .'no tiene el documento.'
                    : 'Se hicieron '.$envios.' envíos y Hacienda no confirmó la recepción en ninguno.')
                .' El documento sigue sin transmitir; NO se activó la contingencia.',
            'sello' => null,
        ], $envios, $consultas, $traza, true, false,
            $ultimaPrueba === 'consulta' ? self::NO_RECIBIDO : null, $ultimaPrueba === 'sin_salida');
    }

    // ---------------------------------------------------------------- interno

    /**
     * ¿Vale, para este documento y en este momento, la prueba de «ningún envío salió»?
     *
     * Solo con la contingencia encendida, fuera del modo simulado, si la bitácora de
     * envíos lo demuestra y si el documento todavía puede pasar a contingencia por el
     * tope de minutos desde su emisión. Fuera de ese tope la vuelta sin conexión no
     * llevaría a nada: se corta como siempre. Se pregunta CADA VEZ: no se guarda nada en
     * memoria ni se confía en lo que valía para un intento anterior.
     */
    private function puertaSinSalida(Dte $dte): bool
    {
        return (bool) config('dte.contingencia.enabled', false)
            && ! (bool) config('dte.transmision.mock', false)
            && $this->bitacora->sinEnviosEnDuda($dte)
            && app(ContingenciaAutomaticaService::class)->dentroDeLaVentana($dte);
    }

    /**
     * Un intento sin salida dura, como mínimo, el umbral del manual (el tiempo de espera
     * de Hacienda) antes del siguiente. Una conexión rechazada falla al instante: sin
     * esto, tres rechazos seguidos declararían una contingencia por un corte de un
     * segundo. Completa lo que falte; si el intento ya tardó eso, no espera nada.
     */
    private function completarUmbral(float $inicioIntento): void
    {
        $falta = max(1, (int) config('dte.transmision.timeout', 8)) - (microtime(true) - $inicioIntento);

        if ($falta > 0) {
            Sleep::for((int) ceil($falta * 1000))->milliseconds();
        }
    }

    /**
     * Corte por estado indeterminado: NO se envió (ni se reenvió) nada más, NO se tocó
     * el documento —ni código de generación ni número de control— y NO se activó
     * contingencia. Es un único sitio a propósito: los dos puntos de corte de la clase
     * dicen lo mismo porque deciden lo mismo, y tenerlo escrito dos veces fue lo que
     * permitió que uno de ellos se desviara del otro.
     *
     * @param  string|null  $consultaResultado  resultado crudo de la consulta, o null si
     *                                          no se pudo ni formular.
     * @param  array<int, string>  $traza
     * @return array{resultado: string, http_status: int|null, mensaje: string, sello: string|null, envios: int, consultas: int, contingencia_requerida: bool, consulta_no_disponible: bool, consulta_resultado: string|null, sin_salida: bool, traza: array<int, string>}
     */
    private function corteIncierto(
        string $encabezado,
        string $detalle,
        ?int $httpStatus,
        ?string $consultaResultado,
        int $envios,
        int $consultas,
        array $traza,
    ): array {
        return $this->conMetadatos([
            'resultado' => self::ESTADO_INCIERTO,
            'http_status' => $httpStatus,
            'mensaje' => $encabezado.' No se envió nada nuevo, no se cambió el documento y NO se '
                .'activó contingencia. Reintentá cuando el servicio de consulta responda. '
                .'Detalle: '.$detalle,
            'sello' => null,
        ], $envios, $consultas, $traza, false, true, $consultaResultado);
    }

    /**
     * @param  array{resultado: string, http_status: int|null, mensaje: string, sello: string|null}  $r
     * @param  array<int, string>  $traza
     * @return array{resultado: string, http_status: int|null, mensaje: string, sello: string|null, envios: int, consultas: int, contingencia_requerida: bool, consulta_no_disponible: bool, consulta_resultado: string|null, sin_salida: bool, traza: array<int, string>}
     */
    private function conMetadatos(
        array $r,
        int $envios,
        int $consultas,
        array $traza,
        bool $contingencia,
        bool $consultaNoDisponible = false,
        ?string $consultaResultado = null,
        bool $sinSalida = false,
    ): array {
        return array_merge($r, [
            'envios' => $envios,
            'consultas' => $consultas,
            'contingencia_requerida' => $contingencia,
            self::CONSULTA_NO_DISPONIBLE => $consultaNoDisponible,
            'consulta_resultado' => $consultaResultado,
            // Hacienda no lo tiene porque ningún envío salió de la máquina, y no porque
            // lo haya dicho la consulta. Solo puede ser true al agotar los reintentos.
            'sin_salida' => $sinSalida,
            'traza' => $traza,
        ]);
    }
}
