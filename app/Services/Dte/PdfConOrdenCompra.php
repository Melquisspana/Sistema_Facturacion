<?php

namespace App\Services\Dte;

use App\Enums\ModuloSistema;
use App\Models\Dte;
use App\Models\OrdenCompraRecibida;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;

/**
 * Un solo PDF para imprimir: primero el CCF (la misma representación de
 * {@see DtePdfService}) y después todas las páginas de la orden de compra recibida.
 *
 * Lo usan «Imprimir», cuando el CCF ya no es borrador y su orden llegó por correo, y
 * «PDF + orden» del borrador. «Ver PDF», «Descargar» y los correos al cliente y a
 * contabilidad siguen siendo únicamente el CCF.
 */
class PdfConOrdenCompra
{
    public function __construct(private readonly DtePdfService $pdfs) {}

    /**
     * El PDF para el navegador. Si no se pudo unir, vuelve a la ficha y dice qué hacer, sin
     * perder el aviso con el que se llegó (el del correo recién enviado).
     */
    public function respuesta(Dte $dte, OrdenCompraRecibida $orden): Response|RedirectResponse
    {
        try {
            $contenido = $this->unir($dte, $orden);
        } catch (RuntimeException $e) {
            Log::warning('CCF y orden: no se pudo unir', ['dte_id' => $dte->id, 'orden_id' => $orden->id, 'error' => $e->getMessage()]);
            session()->keep('status');

            // «Ver orden de compra» solo existe con la pantalla de órdenes prendida.
            return redirect()->route('facturacion.show', $dte)->with('error', 'No se pudo armar el CCF con su orden: el PDF de la orden de compra no se puede unir. '
                .(ModuloSistema::OrdenesRecibidas->activo()
                    ? 'Abrí los dos por separado con «Ver PDF» y «Ver orden de compra».'
                    : 'Abrí el CCF con «Ver PDF».'));
        }

        return response($contenido, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.pathinfo($this->pdfs->nombre($dte), PATHINFO_FILENAME).'-con-orden.pdf"',
        ]);
    }

    /**
     * @throws RuntimeException si el PDF de la orden falta o FPDI no lo puede leer (por
     *                          ejemplo, una compresión que la versión libre no abre)
     */
    public function unir(Dte $dte, OrdenCompraRecibida $orden): string
    {
        $disco = Storage::disk((string) config('dte.storage.disk', 'local'));
        if (! $disco->exists($orden->pdf_path)) {
            throw new RuntimeException('No se encontró el PDF guardado de la orden de compra.');
        }

        $ccf = $this->pdfs->pdf($dte)->output();
        $pdfOrden = (string) $disco->get($orden->pdf_path);

        try {
            $union = new Fpdi;
            foreach ([$ccf, $pdfOrden] as $documento) {
                $paginas = $union->setSourceFile(StreamReader::createByString($documento));
                for ($i = 1; $i <= $paginas; $i++) {
                    $plantilla = $union->importPage($i);
                    $tamano = $union->getTemplateSize($plantilla);
                    $union->AddPage($tamano['orientation'], [$tamano['width'], $tamano['height']]);
                    $union->useTemplate($plantilla);
                }
            }

            return $union->Output('S');
        } catch (\Throwable $e) {
            throw new RuntimeException('No se pudo unir el PDF de la orden de compra: '.$e->getMessage(), previous: $e);
        }
    }
}
