<?php

namespace App\Services\Dte;

use App\Enums\EstadoDte;
use App\Enums\TipoDte;
use App\Exceptions\Dte\DteJsonException;
use App\Exceptions\Dte\DteJsonInvalidoException;
use App\Exceptions\Dte\DteNoMapeableException;
use App\Exceptions\Dte\DteNoSerializableException;
use App\Exceptions\Dte\GeneracionException;
use App\Models\Correlativo;
use App\Models\Dte;
use App\Models\DteLinea;
use App\Models\User;
use App\Support\Dinero;
use App\Support\Dte\OrdenProductosOc;
use App\Support\Dte\PlazoNotaCredito;
use App\Support\Dte\ReglaOrdenCompra;
use App\Support\EjercicioControl;
use App\Support\HoraNegocio;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pasa un DTE de BORRADOR a GENERADO: valida el documento, consume el correlativo
 * interno de forma transaccional, asigna un número INTERNO/provisional y el número de
 * SISTEMA visible (solo producción), cambia el estado con la máquina de estados y
 * construye el JSON oficial preliminar (número de control + código de generación +
 * archivo en storage), todo de forma ATÓMICA.
 *
 * Alcance: NO firma, NO transmite a Hacienda, NO guarda sello. Si el JSON oficial no
 * pasa la validación del schema, se revierte TODA la generación (el documento queda
 * en borrador y el correlativo no se consume) y se reporta el error.
 */
class DteGeneracionService
{
    public function __construct(
        private readonly DteStateMachine $maquina,
        private readonly DteJsonService $json,
        private readonly NumeroSistemaService $numeroSistema,
    ) {}

    /**
     * @param  list<string>  $avisosOcConfirmados  avisos de {@see ReglaOrdenCompra::avisos()} que
     *                                             el usuario confirmó: quedan en la bitácora.
     *
     * @throws GeneracionException
     */
    public function generar(Dte $dte, ?User $usuario = null, ?string $motivoExcepcionPlazo = null, array $avisosOcConfirmados = []): Dte
    {
        $this->validar($dte);

        // FUERA de la transacción, y a propósito: ver «Orden de candados» más abajo.
        $contingencia = app(ContingenciaService::class)->activa();

        return DB::transaction(function () use ($dte, $usuario, $motivoExcepcionPlazo, $avisosOcConfirmados, $contingencia) {
            /*
             | ORDEN DE CANDADOS, Y POR QUÉ NO SE LEE NADA ANTES DE TENERLOS.
             |
             |   1. la fila de ESTE documento (un borrador: nadie más la espera);
             |   2. la contingencia activa, si hay;
             |   3. el CCF, si esto es una nota de crédito;
             |   4. el correlativo.
             |
             | Contingencia antes que documento es el mismo orden de la conversión
             | automática ({@see ContingenciaAutomaticaService}), que bloquea la contingencia y
             | después el documento que convierte, y ese documento puede ser el CCF de una
             | nota. Con el orden invertido acá, una nota y una conversión podrían quedar
             | esperándose entre sí.
             |
             | MySQL trabaja en REPEATABLE READ: la primera lectura COMÚN de la transacción
             | fija la foto que verán todas las demás. Dos notas sobre el mismo CCF se ponen en
             | fila en el paso 3; si la segunda leyera algo antes de esperar ahí, al entrar
             | sumaría el saldo del CCF con una foto anterior a la primera y las dos pasarían.
             | Por eso hasta el paso 3 solo hay lecturas CON candado, que no fijan la foto:
             | la contingencia activa se busca antes de abrir la transacción y acá adentro solo
             | se bloquea y se vuelve a mirar.
             */
            // Lo primero, con la fila bloqueada: otro pedido pudo generar este mismo
            // documento después de que este lo cargó. Sin esto, el segundo tomaba otro
            // número de control y pisaba el código de generación del primero.
            $actual = Dte::whereKey($dte->id)->lockForUpdate()->first();
            if ($actual === null || ! $actual->esEditable()) {
                throw new GeneracionException('Solo se puede generar un documento en borrador (estado actual: '
                    .($actual?->estado->label() ?? 'eliminado').').');
            }

            if ($avisosOcConfirmados !== []) {
                activity()->performedOn($dte)->causedBy($usuario)
                    ->withProperties(['orden_compra' => $dte->numero_orden_compra, 'avisos' => array_values($avisosOcConfirmados)])
                    ->log('Generó el CCF confirmando los avisos de la orden de compra');
            }
            if ($contingencia !== null) {
                $contingencia = $contingencia->newQuery()->whereKey($contingencia->id)->lockForUpdate()->first();
                if ($contingencia?->estado === 'activa') {
                    $dte->tipo_modelo = 2;
                    $dte->tipo_operacion = 2;
                    $dte->tipo_contingencia = $contingencia->tipo;
                    $dte->motivo_contingencia = $contingencia->motivo;
                    $dte->contingencia_id = $contingencia->id;
                }
            }
            if ($dte->tipo_dte === TipoDte::NotaCredito && $dte->dte_relacionado_id !== null) {
                // Dos NC concurrentes se serializan por el CCF. SQLite no bloquea;
                // lockForUpdate lo ejerce el job MySQL de la CI.
                $ccf = Dte::whereKey($dte->dte_relacionado_id)->lockForUpdate()->first();
                if ($ccf?->esTransitorio()) {
                    throw new GeneracionException('El CCF es transitorio: no se puede emitir una NC hasta que obtenga sello de recepción.');
                }
                if ($plazo = PlazoNotaCredito::fueraDePlazo($dte)) {
                    $motivoExcepcionPlazo = trim($motivoExcepcionPlazo ?? '');
                    if ($motivoExcepcionPlazo === '') {
                        throw new GeneracionException(PlazoNotaCredito::aviso($plazo));
                    }
                    if (mb_strlen($motivoExcepcionPlazo) > 500) {
                        throw new GeneracionException('El motivo de la excepción de plazo admite hasta 500 caracteres.');
                    }
                    activity()->performedOn($dte)->causedBy($usuario)
                        ->withProperties($plazo + ['motivo_excepcion_plazo' => $motivoExcepcionPlazo])
                        ->log('Excepción legal al plazo de 3 meses de la nota de crédito');
                }
                $saldo = app(SaldoMontoCcf::class);
                if ($problema = $saldo->exceso($dte)) {
                    throw new GeneracionException($problema);
                }
                foreach ($dte->lineas()->whereNotNull('dte_linea_original_id')->get()->groupBy('dte_linea_original_id') as $id => $lineas) {
                    $original = DteLinea::whereKey($id)->first();
                    if ($original === null || $ccf === null || (int) $original->dte_id !== (int) $ccf->id) {
                        throw new GeneracionException('La línea de esta nota no pertenece al CCF relacionado.');
                    }
                    $disponible = $saldo->saldoLinea($original, $dte->id);
                    $cantidad = $lineas->reduce(fn (string $total, DteLinea $l) => Dinero::sumar($total, (string) $l->cantidad), '0');
                    if (Dinero::comparar($cantidad, $disponible) > 0) {
                        throw new GeneracionException('La línea '.$original->numero_linea.' del CCF '.($ccf->numero_control ?? $ccf->numero_interno ?? '#'.$ccf->id).' ya fue acreditada por otra nota: quedan '.$disponible.'.');
                    }
                }
            }

            // Bloquea la fila del correlativo para evitar números duplicados.
            $correlativo = Correlativo::whereKey($this->resolverCorrelativo($dte)->id)
                ->lockForUpdate()
                ->first();

            // La fecha y la hora de emisión son las de ESTE momento, en la hora del negocio,
            // no las de cuando se creó el borrador (regla del dueño, 12/11/2026). Se fijan
            // acá, ya con el correlativo bloqueado, para que el orden de los números siga
            // el de las horas. Después de generar el observer ya no deja cambiarlas: la
            // firma, un reintento o una conversión a contingencia usan las de ahora.
            $ahora = HoraNegocio::ahora();
            $dte->fecha_emision = $ahora->format('Y-m-d');
            $dte->hora_emision = $ahora->format('H:i:s');

            $ejercicio = $ahora->year;
            $ultimo = $this->ejercicioDelUltimoNumero($correlativo, $ejercicio);

            if ($ultimo !== null && $ejercicio < $ultimo) {
                // Solo pasa si el reloj del servidor volvió atrás: la fecha es la de hoy.
                throw new GeneracionException('La fecha de hoy según el servidor ('.$ahora->format('d/m/Y').') es del ejercicio '.$ejercicio.', pero la numeración de este tipo de documento ya pasó al ejercicio '.$ultimo.'. Revisá la fecha y la hora del servidor antes de generar.');
            }

            $reinicio = $ultimo !== null && $ejercicio > $ultimo;
            $anterior = $correlativo->ultimo_numero;
            if ($reinicio) {
                $correlativo->ultimo_numero = 0;
            }

            // Aún en borrador: el observer permite estos cambios de cabecera.
            $dte->correlativo_id = $correlativo->id;
            $dte->ejercicio = $ejercicio;

            // Nunca un número que ya usó esta serie (tipo, ambiente, ejercicio, establecimiento
            // y punto de venta), aunque lo haya usado otro correlativo: uno sin punto de venta
            // creado desde cero, o el de la caja que vuelve después de que otro numeró por él.
            // El general (sin punto de venta) numera por la serie de la caja que emite: si su
            // último número lo tomó otra caja, es de la serie de esa caja y acá no cuenta.
            $base = $correlativo->ultimo_numero;
            $usado = $this->mayorUsadoEnSerie($dte, $correlativo);
            // Si la oficina fijó el número a mano después, se respeta aunque coincida con uno de otra caja.
            $porSerie = $correlativo->punto_venta_id === null
                && $this->loTomoOtraCaja($correlativo, $dte, $base)
                && $correlativo->numeroFijadoAManoEl() === null;
            $numero = ($porSerie ? $usado : max($base, $usado)) + 1;

            // Lo que el motor mueve por su cuenta queda en la auditoría de Configuración con su
            // motivo, y el guardado no suma un «modificó el correlativo», que es para lo que
            // alguien cambió a mano. El avance normal, de a uno, sigue anotándose como consumo.
            $explicado = false;
            if ($reinicio) {
                activity('configuracion')->performedOn($correlativo)
                    ->withProperties([
                        'ejercicio_anterior' => (int) $ultimo,
                        'ejercicio' => $ejercicio,
                        'ultimo_numero_anterior' => $anterior,
                        'ultimo_numero' => $numero,
                    ])
                    ->log('reinició el correlativo por cambio de ejercicio de '.$ultimo.' a '.$ejercicio);
                $explicado = true;
            }
            if ($usado > $base) {
                activity('configuracion')->performedOn($correlativo)
                    ->withProperties([
                        'ultimo_numero_anterior' => $base,
                        'mayor_usado_en_serie' => $usado,
                        'ultimo_numero' => $numero,
                    ])
                    ->log('adelantó el correlativo de '.$base.' a '.$numero.': este documento sale con el '.$numero.' porque hasta el '.$usado.' ya se había usado en esta caja');
                $explicado = true;
            } elseif ($porSerie && $usado < $base) {
                activity('configuracion')->performedOn($correlativo)
                    ->withProperties([
                        'ultimo_numero_anterior' => $base,
                        'mayor_usado_en_serie' => $usado,
                        'ultimo_numero' => $numero,
                    ])
                    ->log('siguió la serie de esta caja: el correlativo general iba en el '.$base.' por otra caja y este documento sale con el '.$numero);
                $explicado = true;
            }

            $correlativo->ultimo_numero = $numero;
            $correlativo->consumoDelMotor = true;
            $explicado
                ? activity()->withoutLogs(fn () => $correlativo->save())
                : $correlativo->save();

            $dte->numero_interno = $this->formatearNumeroInterno($dte, $numero);

            // Numeración GLOBAL VISIBLE del sistema: este es su punto irreversible, el
            // mismo en que se consume el correlativo fiscal. Solo producción; si el JSON
            // no valida, el rollback deshace ambos números a la vez. Un borrador nunca
            // llega acá, así que nunca consume número.
            $this->numeroSistema->asignar($dte);

            $dte->save();

            // Congela el orden de las líneas según la orden de compra (solo CCF) y
            // reasigna numero_linea 1..n ANTES de transicionar (aún en borrador: el
            // observer permite editar líneas). Así el JSON oficial y el PDF quedan en el
            // mismo orden. No cambia cantidades, precios ni totales.
            $this->reordenarLineasSegunOc($dte);

            // Transición de estado + bitácora (única vía válida).
            $this->maquina->transicionar($dte, EstadoDte::Generado, $usuario, 'Generación del documento');

            // JSON oficial preliminar dentro de la MISMA transacción: si falla la
            // validación, el rollback deja el documento en borrador (sin números a medias).
            $this->generarJsonOficial($dte);

            return $dte->refresh();
        });
    }

    /**
     * Construye el JSON oficial preliminar del documento recién generado (numeración
     * oficial + serialización + validación contra el schema del MH + archivo guardado).
     * Los tipos sin serializador oficial se generan sin JSON (comportamiento previo).
     *
     * @throws GeneracionException si el documento no se puede mapear/serializar/validar
     */
    private function generarJsonOficial(Dte $dte): void
    {
        if (! $this->json->soporta($dte->tipo_dte)) {
            return; // tipos sin JSON oficial conservan el flujo anterior (solo número interno)
        }

        try {
            $this->json->generar($dte); // asigna numero_control + codigo_generacion y guarda json_generado_path
        } catch (DteJsonInvalidoException $e) {
            throw new GeneracionException(
                'El documento no se generó porque Hacienda lo rechazaría: '
                // El texto de un error sin traducir no trae punto.
                .Str::finish(implode(' | ', array_slice($e->errores, 0, 6)), '.').' Corregí los datos e intentá de nuevo.'
            );
        } catch (DteNoMapeableException|DteNoSerializableException $e) {
            throw new GeneracionException(
                'El documento no se generó: no se pudo construir el JSON oficial ('
                .implode(' | ', array_slice($e->problemas, 0, 6)).'). Corregí los datos e intentá de nuevo.'
            );
        } catch (DteJsonException $e) {
            throw new GeneracionException('El documento no se generó: '.$e->getMessage());
        }
    }

    /**
     * Ordena las líneas del CCF según la orden de compra (código de barras / nombre;
     * lo no listado al final) y reasigna numero_linea 1..n, de modo que el JSON oficial
     * (numItem) y el PDF salgan en ese mismo orden. Solo aplica a documentos NUEVOS que
     * se están generando desde borrador (aún editables) y solo al CCF; las notas de
     * crédito y otros tipos conservan su orden. No modifica cantidades, precios ni totales.
     *
     * Público para poder verificarlo de forma aislada; en el flujo real lo invoca
     * {@see generar()} sobre el borrador antes de transicionar a generado.
     */
    public function reordenarLineasSegunOc(Dte $dte): void
    {
        if ($dte->tipo_dte !== TipoDte::CreditoFiscal) {
            return;
        }

        $ordenadas = $dte->lineas()->get()
            ->sortBy(fn (DteLinea $l) => [
                OrdenProductosOc::rank($l->codigo_barra, $l->descripcion),
                mb_strtoupper((string) $l->descripcion),
            ])
            ->values();

        $numero = 1;
        foreach ($ordenadas as $linea) {
            if ((int) $linea->numero_linea !== $numero) {
                $linea->numero_linea = $numero;
                $linea->save();
            }
            $numero++;
        }

        $dte->load('lineas'); // recargar en el nuevo orden para el JSON oficial / PDF
    }

    /**
     * @throws GeneracionException
     */
    private function validar(Dte $dte): void
    {
        if (! $dte->esEditable()) {
            throw new GeneracionException('Solo se puede generar un documento en borrador (estado actual: '.$dte->estado->label().').');
        }

        // La copia de un rechazado que Hacienda después aceptó: no se emite sin revisarla.
        if ($motivo = app(CopiaDeAceptadoTardio::class)->motivoParaNoEmitir($dte)) {
            throw new GeneracionException($motivo);
        }

        // La nota que anula un CCF refacturado, o su CCF nuevo, editados después: ya no cuadran.
        if ($motivo = app(Refacturacion::class)->motivoParaNoEmitir($dte)) {
            throw new GeneracionException($motivo);
        }

        if ($dte->lineas()->count() === 0) {
            throw new GeneracionException('No se puede generar un documento sin líneas.');
        }

        if ($dte->total_pagar === null || Dinero::comparar($dte->total_pagar, '0') < 0) {
            throw new GeneracionException('Los totales del documento no son válidos. Recalcule antes de generar.');
        }

        if (! $dte->establecimiento_id || ! $dte->punto_venta_id) {
            throw new GeneracionException('El documento debe tener establecimiento y punto de venta del emisor.');
        }

        // FEX con Cliente DTE de documento provisional: no puede generarse hasta que
        // el usuario coloque el documento real (evita que salga una FEX inventada).
        if ($dte->tipo_dte === TipoDte::FacturaExportacion && ($dte->cliente?->tieneDocumentoProvisional() ?? false)) {
            throw new GeneracionException('El Cliente DTE tiene un documento provisional. Ingrese el documento real antes de continuar.');
        }

        $this->validarOrdenCompra($dte);
        $this->validarDocumentoRelacionadoNc($dte);

        // Debe existir un correlativo válido para consumir.
        $this->resolverCorrelativo($dte);
    }

    /**
     * Una Nota de Crédito (05) NO puede generarse sin documento relacionado.
     *
     * No es una preferencia nuestra: el esquema oficial del MH declara
     * `documentoRelacionado` en el `required` de la raíz, como array con `minItems: 1`, y
     * lo hace igual en fe-nc-v3 y en fe-nc-v4. Una nota sin CCF no tiene forma válida; la
     * única manera de emitirla sería inventarle una relación, que es exactamente lo que no
     * se puede hacer con un documento fiscal.
     *
     * Por eso el candado está acá, en el punto irreversible: la avería de una visita sin
     * pedido SÍ puede registrarse y guardarse —el producto dañado existe—, pero se queda
     * en borrador hasta que alguien le vincule un CCF aceptado del mismo cliente. La
     * pantalla lo dice con todas las letras en vez de dejar el botón fallando sin motivo.
     *
     * @throws GeneracionException
     */
    private function validarDocumentoRelacionadoNc(Dte $dte): void
    {
        if ($dte->tipo_dte !== TipoDte::NotaCredito || $dte->dte_relacionado_id !== null) {
            return;
        }

        throw new GeneracionException(
            'Avería registrada; falta relacionar un CCF para emitir. '
            .'Hacienda exige un documento relacionado en toda nota de crédito: '
            .'vinculá un CCF aceptado del mismo cliente antes de generar.'
        );
    }

    /**
     * En CCF, si el cliente o la sucursal exigen orden de compra, debe estar presente.
     *
     * @throws GeneracionException
     */
    private function validarOrdenCompra(Dte $dte): void
    {
        if ($dte->tipo_dte !== TipoDte::CreditoFiscal) {
            return;
        }

        if (ReglaOrdenCompra::requeridaParaDte($dte) && blank($dte->numero_orden_compra)) {
            throw new GeneracionException('Este cliente requiere número de orden de compra para emitir CCF.');
        }
    }

    /**
     * Devuelve el correlativo a consumir: el del DTE si lo tiene, o uno activo que
     * coincida por tipo / establecimiento / ambiente (y punto de venta si aplica).
     *
     * @throws GeneracionException
     */
    private function resolverCorrelativo(Dte $dte): Correlativo
    {
        if ($dte->correlativo_id && $dte->correlativo && $dte->correlativo->activo) {
            return $dte->correlativo;
        }

        $correlativo = Correlativo::query()
            ->where('activo', true)
            ->where('tipo_dte', $dte->tipo_dte->value)
            ->where('establecimiento_id', $dte->establecimiento_id)
            ->where('ambiente', $dte->ambiente->value)
            ->where(function ($q) use ($dte) {
                $q->where('punto_venta_id', $dte->punto_venta_id)->orWhereNull('punto_venta_id');
            })
            ->orderByRaw('punto_venta_id IS NULL') // prioriza el que coincide con el punto de venta
            ->first();

        if (! $correlativo) {
            throw new GeneracionException('No hay un correlativo válido para este tipo de documento, establecimiento y ambiente.');
        }

        return $correlativo;
    }

    /**
     * El ejercicio al que pertenece el último número del correlativo. Si lo último que lo movió
     * fue la oficina (por ejemplo, para seguir lo que se numeró en Conta Portable), es el del
     * año en que lo fijó, aunque haya documentos de antes. Si no, es el de su último documento,
     * y sin documentos cuenta como 2026, porque antes de 2027 no hubo reinicios. Lo fijado nunca
     * pasa del año de hoy; los documentos sí, y entonces frenan la emisión. null si está en cero.
     *
     * Lee los documentos con candado compartido: así ve lo último confirmado aunque la foto de
     * la transacción se haya fijado antes de esperar el candado del correlativo.
     */
    private function ejercicioDelUltimoNumero(Correlativo $correlativo, int $hoy): ?int
    {
        $deDocumentos = Dte::withTrashed()
            ->where('correlativo_id', $correlativo->id)
            ->whereNotNull('ejercicio')
            ->sharedLock()
            ->max('ejercicio');
        $deDocumentos = $deDocumentos === null ? null : (int) $deDocumentos;
        if ($deDocumentos !== null && $deDocumentos > $hoy) {
            return $deDocumentos;
        }

        $fijado = $correlativo->numeroFijadoAManoEl();
        if ($fijado !== null) {
            return min(EjercicioControl::de(HoraNegocio::aLocal($fijado)), $hoy);
        }
        if ($deDocumentos !== null) {
            return $deDocumentos;
        }

        return $correlativo->ultimo_numero > 0 ? EjercicioControl::ANTERIOR_AL_REINICIO : null;
    }

    /**
     * El número más alto ya usado en la serie del documento (mismo prefijo de número interno),
     * borrados incluidos, porque siguen ocupando el número. Con el correlativo a 15 cifras
     * y relleno de ceros, el mayor texto es el mayor número. 0 si la serie está vacía.
     *
     * Lo que la caja numeró fuera del sistema (por ejemplo, alineado a Conta Portable) solo
     * queda en el último número de su correlativo. Si numera otro, como el general, tampoco
     * repite esos números, mientras sean del mismo ejercicio.
     *
     * Con candado compartido, como {@see ejercicioDelUltimoNumero()}: otro correlativo de la
     * misma serie bloquea su propia fila, y sin el candado esta lectura podía no ver lo que ya
     * confirmó.
     */
    private function mayorUsadoEnSerie(Dte $dte, Correlativo $correlativo): int
    {
        $prefijo = substr($this->formatearNumeroInterno($dte, 0), 0, -15);
        $mayor = (int) substr((string) Dte::withTrashed()->where('numero_interno', 'like', $prefijo.'%')->sharedLock()->max('numero_interno'), -15);

        if ($dte->punto_venta_id !== null && (int) $correlativo->punto_venta_id !== (int) $dte->punto_venta_id) {
            $deLaCaja = Correlativo::query()
                ->where('tipo_dte', $dte->tipo_dte->value)
                ->where('establecimiento_id', $dte->establecimiento_id)
                ->where('punto_venta_id', $dte->punto_venta_id)
                ->where('ambiente', $dte->ambiente->value)
                ->sharedLock()
                ->first();
            if ($deLaCaja !== null && $this->ejercicioDelUltimoNumero($deLaCaja, (int) $dte->ejercicio) === (int) $dte->ejercicio) {
                $mayor = max($mayor, $deLaCaja->ultimo_numero);
            }
        }

        return $mayor;
    }

    /**
     * ¿El número `$numero` del correlativo general lo tomó, este ejercicio, un documento de otra
     * caja y ninguno de la caja que emite? Entonces es de la serie de esa caja. Si no lo tomó
     * ningún documento, lo fijó la oficina y sí cuenta. Con candado compartido, como las demás
     * lecturas del motor.
     */
    private function loTomoOtraCaja(Correlativo $correlativo, Dte $dte, int $numero): bool
    {
        if ($numero <= 0) {
            return false;
        }

        $cajas = Dte::withTrashed()
            ->where('correlativo_id', $correlativo->id)
            ->where('ejercicio', $dte->ejercicio)
            ->where('numero_interno', 'like', '%-'.str_pad((string) $numero, 15, '0', STR_PAD_LEFT))
            ->sharedLock()
            ->pluck('punto_venta_id');

        return $cajas->isNotEmpty() && ! $cajas->contains($dte->punto_venta_id);
    }

    /**
     * Número INTERNO/provisional:
     * INT-{tipo}-{ambiente}-{ejercicio}-{serie}-{correlativo a 15 dígitos}.
     * Ej.: INT-03-00-2026-M001P001-000000000000001.
     * Ambiente y ejercicio evitan colisiones entre series que reinician desde uno.
     * No es el número de control del MH.
     */
    private function formatearNumeroInterno(Dte $dte, int $numero): string
    {
        $dte->loadMissing(['establecimiento', 'puntoVenta']);
        $serie = ($dte->establecimiento?->codigo ?? '').($dte->puntoVenta?->codigo ?? '');
        $ambiente = $dte->ambiente?->value ?? (string) $dte->ambiente;
        $correlativo = str_pad((string) $numero, 15, '0', STR_PAD_LEFT);

        return 'INT-'.$dte->tipo_dte->value.'-'.$ambiente.'-'.$dte->ejercicio.'-'.$serie.'-'.$correlativo;
    }
}
