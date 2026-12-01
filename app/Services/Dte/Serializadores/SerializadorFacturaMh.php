<?php

namespace App\Services\Dte\Serializadores;

use App\DataTransferObjects\Dte\Salida\DteSalidaData;
use App\Exceptions\Dte\DteNoSerializableException;
use App\Services\Dte\Serializadores\Concerns\MapeaCatalogosMh;
use App\Support\Dinero;

/**
 * Serializa una Factura de consumidor final (01) al array oficial (fe-f-v2).
 *
 * Particularidades: el receptor puede ser null (consumidor final); el IVA va
 * INCLUIDO (ivaItem por línea, totalIva en resumen) y no se itemiza en tributos.
 * Usa datos ya calculados; no recalcula impuestos; no firma/transmite.
 *
 * MH exige que ventaGravada/totalGravada sea el importe BRUTO (con IVA
 * incluido) del ítem gravado, no la base neta separada del IVA que se usa
 * internamente para contabilidad (rechazo real código 003 "cálculo de total
 * por ítem erróneo"). Aquí se reconstruye el bruto sumando de vuelta el IVA
 * (neto + ivaLinea); ivaItem/totalIva se mantienen informativos y no se
 * suman de nuevo al total.
 */
class SerializadorFacturaMh implements SerializadorMh
{
    use MapeaCatalogosMh;

    public function serializar(DteSalidaData $d): array
    {
        $problemas = [];
        $cuerpo = $this->cuerpo($d, $problemas);
        if ($problemas !== []) {
            throw new DteNoSerializableException($problemas);
        }

        return [
            'identificacion' => $this->identificacionComun($d->identificacion),
            'documentoRelacionado' => null,
            'emisor' => $this->emisor($d),
            'receptor' => $this->receptor($d),
            'otrosDocumentos' => null,
            'ventaTercero' => null,
            'cuerpoDocumento' => $cuerpo,
            'resumen' => $this->resumen($d, $cuerpo),
            'apendice' => $this->apendiceComun($d->apendice),
        ];
    }

    /** @return array<string, mixed> */
    private function emisor(DteSalidaData $d): array
    {
        $e = $d->emisor;

        return [
            'nit' => $e->nit,
            'nrc' => $e->nrc,
            'nombre' => $e->nombre,
            'codActividad' => (string) ($e->actividadEconomica ?? ''),
            'descActividad' => $this->descActividad($e->actividadEconomica),
            'nombreComercial' => $e->nombreComercial,
            'direccion' => $this->direccion($e->departamento, $e->municipio, $e->direccion, $e->distrito),
            'telefono' => $e->telefono,
            'correo' => $e->correo,
            'codEstable' => $e->codigoEstablecimiento ?: null,
            'codPuntoVenta' => $e->codigoPuntoVenta ?: null,
        ];
    }

    /** @return array<string, mixed>|null  Consumidor final → null. */
    private function receptor(DteSalidaData $d): ?array
    {
        $r = $d->receptor;
        if ($r === null) {
            return null;
        }

        return [
            'tipoDocumento' => $r->tipoDocumento,
            'numDocumento' => in_array($r->tipoDocumento, ['36', '13'], true)
                ? preg_replace('/\D+/', '', (string) $r->numDocumento)
                : $r->numDocumento,
            'nrc' => $r->nrc,
            'nombre' => $r->nombre,
            'codActividad' => $r->actividadEconomica,
            'descActividad' => $r->actividadEconomica ? $this->descActividad($r->actividadEconomica) : null,
            // Sin ubicación (consumidor final nombrado, ADR 0011) la dirección va null, que el
            // esquema admite, en vez de un complemento '—' con departamento y municipio vacíos.
            'direccion' => blank($r->departamento) && blank($r->municipio) && blank($r->distrito) && blank($r->direccion)
                ? null
                : $this->direccion($r->departamento, $r->municipio, $r->direccion ?: '—', $r->distrito),
            'telefono' => $r->telefono,
            'correo' => $r->correo,
        ];
    }

    /**
     * @param  array<int, string>  $problemas
     * @return array<int, array<string, mixed>>
     */
    private function cuerpo(DteSalidaData $d, array &$problemas): array
    {
        $items = [];
        foreach ($d->lineas as $l) {
            $uni = $this->uniMedida($l, $problemas);
            if ($l->tipoItem === null) {
                $problemas[] = "Línea {$l->numeroLinea}: falta tipo de ítem (CAT-011).";
            }

            // Bruto (con IVA incluido) esperado por MH para Factura; neto+iva = importe original.
            $ventaGravadaBruta = Dinero::redondear(Dinero::sumar($l->ventaGravada, $l->iva), 2);

            $items[] = [
                'numItem' => $l->numeroLinea,
                'tipoItem' => (int) ($l->tipoItem ?? 0),
                'numeroDocumento' => null,
                'cantidad' => (float) $l->cantidad,
                'codigo' => $l->codigo,
                'codTributo' => null,
                'uniMedida' => $uni,
                'descripcion' => $l->descripcion,
                'precioUni' => (float) $l->precioUnitario,
                'montoDescu' => (float) $l->descuento,
                'ventaNoSuj' => (float) $l->ventaNoSujeta,
                'ventaExenta' => (float) $l->ventaExenta,
                'ventaGravada' => (float) $ventaGravadaBruta,
                'tributos' => null, // IVA incluido: no se itemiza
                'psv' => 0.0,
                'noGravado' => 0.0,
                'ivaItem' => (float) $l->iva,
            ];
        }

        return $items;
    }

    /**
     * @param  array<int, array<string, mixed>>  $cuerpo
     * @return array<string, mixed>
     */
    private function resumen(DteSalidaData $d, array $cuerpo): array
    {
        $r = $d->resumen;
        // MH exige totalGravada, totalExenta y totalNoSuj = Σ de los ítems (campos 123-125; la
        // gravada va bruta, con IVA incluido: ver nota de clase). No salen del resumen guardado:
        // en la Factura esos ya vienen netos del descuento global, que va aparte en descuGravada
        // y descuExenta. Con el gravado el MH rechazaba la FE («resumen.totalGravada: El valor
        // difiere de sumatoria de items», apitest 24/10/2026); con el exento el descuento se
        // restaba dos veces y subTotal no cuadraba con montoTotalOperacion (campo 150).
        $sumaItems = fn (string $campo): float => (float) Dinero::redondear(
            array_reduce($cuerpo, fn (string $suma, array $item) => Dinero::sumar($suma, (string) $item[$campo]), '0'), 2);
        $totalGravada = $sumaItems('ventaGravada');
        $totalExenta = $sumaItems('ventaExenta');
        $totalNoSuj = $sumaItems('ventaNoSuj');
        $subTotalVentas = round($totalGravada + $totalExenta + $totalNoSuj, 2);
        $totalDescu = (float) $r->descuentoTotal;

        return [
            'totalNoSuj' => $totalNoSuj,
            'totalExenta' => $totalExenta,
            'totalGravada' => $totalGravada,
            'subTotalVentas' => $subTotalVentas,
            'descuNoSuj' => (float) $r->descuentoNoSujeto,
            'descuExenta' => (float) $r->descuentoExento,
            'descuGravada' => (float) $r->descuentoGravado,
            'porcentajeDescuento' => (float) $r->porcentajeDescuento,
            'totalDescu' => $totalDescu,
            'tributos' => null, // IVA incluido
            'subTotal' => round($subTotalVentas - $totalDescu, 2),
            'ivaRete' => (float) $r->ivaRetenido,
            'montoTotalOperacion' => (float) $r->montoTotalOperacion,
            'totalNoGravado' => 0.0,
            'totalPagar' => (float) $r->totalPagar,
            'totalLetras' => $r->totalLetras,
            'totalIva' => (float) $r->iva,
            'saldoFavor' => 0.0,
            'condicionOperacion' => (int) ($r->condicionOperacion ?? 1),
            'pagos' => $this->pagos($r),
            'numPagoElectronico' => null,
            'observaciones' => null,
        ];
    }
}
