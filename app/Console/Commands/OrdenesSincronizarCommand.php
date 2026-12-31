<?php

namespace App\Console\Commands;

use App\Ajustes\Integraciones\ConfiguracionGmail;
use App\Exceptions\Ppq\GmailDesconectadoException;
use App\Exceptions\Ppq\GmailNoDisponibleException;
use App\Models\OrdenCompraRecibida;
use App\Services\Ppq\GmailClient;
use App\Services\Ppq\OrdenCompraParser;
use App\Services\Ppq\SalaSucursalResolver;
use App\Services\Rutas\OrdenDelPedido;
use App\Support\OrdenCompra;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Trae las órdenes de compra de Calleja desde la etiqueta de Gmail («Ordenes» por
 * defecto) a `ordenes_compra_recibidas`, con su PDF en el disco privado.
 *
 * SOLO LECTURA de Gmail: no marca, no mueve y no borra correos. Idempotente por
 * `gmail_message_id`: un correo ya guardado no se vuelve a bajar.
 *
 * Una orden que no se puede leer se guarda igual, como `sin_leer`, para revisarla a
 * mano. Lo único que no se guarda es un correo sin PDF (no hay qué guardar): se avisa
 * por salida.
 *
 * La sala que corrige una orden puede mandarla con el MISMO número (30/12/2026): si la vieja
 * se descartó con «Esperar orden nueva», la nueva se queda con el número (ver sueltaElNumero).
 * Si la vieja se está usando, no la pisa, pero lo deja anotado (ver anotarQueLlegoOtra).
 *
 * Antes de ir a Gmail, cada corrida vuelve a leer las `sin_leer` desde su PDF guardado,
 * para que una mejora del lector arregle sola las que ya llegaron (ver releerSinLeer).
 */
class OrdenesSincronizarCommand extends Command
{
    protected $signature = 'ordenes:sincronizar
        {--dias=3 : Días hacia atrás a revisar (para traer lo anterior, un número mayor)}';

    protected $description = 'Trae las órdenes de compra de Calleja desde Gmail (solo lectura, idempotente)';

    /**
     * Cuándo empezó esta corrida: es el `created_at` de todo lo que trae. Gmail da primero el
     * correo más nuevo, así que la última que mandó la sala es la de la corrida más nueva y,
     * dentro de la misma, la de `id` más bajo.
     */
    private Carbon $corrida;

    public function handle(GmailClient $gmail, ConfiguracionGmail $configuracion, OrdenCompraParser $parser, SalaSucursalResolver $salas): int
    {
        $this->corrida = Carbon::now()->startOfSecond();
        $this->releerSinLeer($parser, $salas);

        if (! $gmail->disponible()) {
            $this->error('Gmail no está disponible (integración deshabilitada o cuenta desconectada): no se trajo ninguna orden.');

            return self::FAILURE;
        }

        $dias = max(1, (int) $this->option('dias'));
        $desde = Carbon::today()->subDays($dias - 1);
        $consulta = 'label:'.$configuracion->labelOrdenes().' after:'.$desde->format('Y/m/d');
        $conteo = ['nuevas' => 0, 'sin_leer' => 0, 'ya_estaban' => 0, 'sin_pdf' => 0];

        try {
            $token = null;
            do {
                $pagina = $gmail->idsDeCobros($consulta, $token, 100);
                $token = $pagina['siguiente'];

                $conocidos = OrdenCompraRecibida::whereIn('gmail_message_id', $pagina['ids'])->pluck('gmail_message_id')->all();
                foreach (array_diff($pagina['ids'], $conocidos) as $id) {
                    $this->guardar($id, $gmail, $parser, $salas, $conteo);
                }
                $conteo['ya_estaban'] += count($conocidos);
            } while ($token !== null);
        } catch (GmailDesconectadoException $e) {
            $this->error(($e instanceof GmailNoDisponibleException ? 'Gmail no respondió: ' : 'Gmail se desconectó: ').$e->getMessage());
            $this->warn('Lo guardado hasta acá queda. La próxima corrida sigue donde quedó.');

            return self::FAILURE;
        }

        $this->info(sprintf('Desde %s: %d orden(es) nuevas (%d sin leer) · %d ya estaban · %d correo(s) sin PDF.',
            $desde->format('d/m/Y'), $conteo['nuevas'], $conteo['sin_leer'], $conteo['ya_estaban'], $conteo['sin_pdf']));

        return self::SUCCESS;
    }

    /**
     * Vuelve a leer, desde el PDF guardado en el disco privado, las órdenes que quedaron
     * «sin leer». No toca Gmail y es idempotente: la que se lee pasa a `leida` y ya no se
     * vuelve a intentar. Solo llena lo que estaba vacío; lo que ya tenía dato no se pisa,
     * salvo la sala: tiene que ser la del número, y si la guardada es otra se recalcula
     * desde el número (con su sucursal).
     *
     * Sigue «sin leer» si el PDF no está, si el lector no encuentra el número, si el
     * número ya es de otra orden (un reenvío) que no lo suelta ({@see sueltaElNumero()}) o si
     * de él no sale la sala: eso lo decide alguien a mano.
     *
     * Para no repetir lo mismo cada 10 minutos, cada orden se intenta UNA vez por versión
     * del lector (OrdenCompraParser::VERSION, marcada en caché, sin migración) y el aviso
     * sale esa vez; al descartar una orden se vuelven a intentar las de su sala
     * ({@see OrdenDelPedido::esperarNueva()}). Las que tienen el mismo PDF que una ya leída o
     * descartada ni se intentan: son el mismo correo reenviado y no van a cambiar. Va primero
     * la última que llegó: si la sala corrigió dos veces, vale esa.
     */
    private function releerSinLeer(OrdenCompraParser $parser, SalaSucursalResolver $salas): void
    {
        $disco = Storage::disk((string) config('dte.storage.disk', 'local'));
        $releidas = 0;
        $posicionSala = OrdenCompra::posicionSala();

        $pendientes = OrdenCompraRecibida::where('estado', OrdenCompraRecibida::SIN_LEER)
            ->whereNotIn('pdf_hash', OrdenCompraRecibida::whereIn('estado', [OrdenCompraRecibida::LEIDA, OrdenCompraRecibida::DESCARTADA])->select('pdf_hash'))
            ->orderByDesc('created_at')->orderBy('id')->get();

        foreach ($pendientes as $orden) {
            if (Cache::get($orden->marcaRelectura()) === OrdenCompraParser::VERSION) {
                continue;
            }
            Cache::forever($orden->marcaRelectura(), OrdenCompraParser::VERSION);

            if (! $disco->exists($orden->pdf_path)) {
                $this->warn("Orden #{$orden->id}: no está su PDF ({$orden->pdf_path}); sigue «sin leer».");

                continue;
            }

            $datos = $parser->desdePdf((string) $disco->get($orden->pdf_path));
            if ($datos['numero'] === null) {
                continue;
            }

            $previa = OrdenCompraRecibida::where('numero', $datos['numero'])->whereKeyNot($orden->id)->first();
            if ($previa !== null && ! self::sueltaElNumero($previa, $orden->pdf_hash)) {
                if (self::laRetieneUnBorrador($previa)) {
                    Cache::forget($orden->marcaRelectura());

                    continue;
                }
                self::anotarQueLlegoOtra($previa, $orden->created_at, $orden->pdf_hash, $datos['lineas']);
                $this->warn("Orden #{$orden->id}: el número {$datos['numero']} ya es de la orden #{$previa->id}; sigue «sin leer» para revisarla.");

                continue;
            }

            $sala = OrdenCompra::salaDesde($datos['numero'], $posicionSala);
            if ($sala === null) {
                $this->warn("Orden #{$orden->id}: del número {$datos['numero']} no sale la sala; sigue «sin leer».");

                continue;
            }
            if ($orden->sala_codigo !== $sala) {
                $orden->sala_codigo = $sala;
                $orden->cliente_sucursal_id = null;
            }
            $datos['cliente_sucursal_id'] = $salas->resolver($sala)['cliente_sucursal_id'];

            foreach (['numero', 'cliente_sucursal_id', 'fecha_creacion', 'fecha_despacho', 'total', 'lineas'] as $campo) {
                if ($orden->{$campo} === null && ($datos[$campo] ?? null) !== null) {
                    $orden->{$campo} = $datos[$campo];
                }
            }
            $orden->estado = OrdenCompraRecibida::LEIDA;

            try {
                DB::transaction(function () use ($previa, $orden) {
                    self::soltarElNumero($previa, $orden->pdf_hash);
                    $orden->save();
                });
            } catch (UniqueConstraintViolationException) {
                // Otra corrida le dio ese número a otra orden en el mismo instante.
                $this->warn("Orden #{$orden->id}: el número {$datos['numero']} ya es de otra orden; sigue «sin leer» para revisarla.");

                continue;
            }
            $releidas++;
        }

        if ($releidas > 0) {
            $this->info("{$releidas} orden(es) que estaban «sin leer» se leyeron de nuevo desde su PDF.");
        }
    }

    /**
     * ¿La orden que tiene el número se lo deja a la que llega? Solo si se descartó con «Esperar
     * orden nueva», ningún CCF vigente la lleva y la que llega es otra: el PDF reenviado de una
     * que ya llegó, aunque ya no tenga el número, no es una orden nueva.
     */
    private static function sueltaElNumero(OrdenCompraRecibida $previa, string $hashDeLaNueva): bool
    {
        return $previa->estado === OrdenCompraRecibida::DESCARTADA && ! self::yaLlego($hashDeLaNueva)
            && OrdenCompraRecibida::ccfPorNumero([$previa->numero]) === [];
    }

    /** ¿Ese PDF es el de una orden que ya se leyó o se descartó? */
    private static function yaLlego(string $hash): bool
    {
        return OrdenCompraRecibida::whereIn('estado', [OrdenCompraRecibida::LEIDA, OrdenCompraRecibida::DESCARTADA])->where('pdf_hash', $hash)->exists();
    }

    /**
     * Descartada, y lo único que le retiene el número es un CCF en borrador: si lo eliminan, la
     * que llegó se queda con el número. Por eso esa se vuelve a intentar en cada corrida.
     */
    private static function laRetieneUnBorrador(OrdenCompraRecibida $previa): bool
    {
        return $previa->estado === OrdenCompraRecibida::DESCARTADA
            && (OrdenCompraRecibida::ccfPorNumero([$previa->numero])[$previa->numero] ?? null)?->esEditable() === true;
    }

    /**
     * Llegó otra orden con el número de una que se está usando: queda «sin leer», y en la
     * bitácora de la que lo tiene, para que las pantallas avisen
     * ({@see OrdenCompraRecibida::conOtraPosterior()}). No, si es un PDF que ya había llegado, si
     * trae lo mismo o si es anterior a la que tiene el número.
     *
     * @param  list<array<string, string>>|null  $lineas  los productos de la que llegó
     */
    private static function anotarQueLlegoOtra(OrdenCompraRecibida $previa, CarbonInterface $llego, string $hash, ?array $lineas): void
    {
        // `!=` y no `!==`: MySQL devuelve las claves del JSON en otro orden.
        if ($previa->estado === OrdenCompraRecibida::LEIDA && $llego->gt($previa->created_at) && $previa->lineas != $lineas && ! self::yaLlego($hash)) {
            activity('orden_compra')->performedOn($previa)->withProperties(['numero' => $previa->numero, 'pdf_hash' => $hash])->log(OrdenCompraRecibida::LLEGO_OTRA);
        }
    }

    /**
     * La vieja queda descartada y sin número, con bitácora. Va en la transacción que guarda la
     * nueva y vuelve a mirar con la fila bloqueada: si mientras tanto la volvieron a usar no la
     * toca, y guardar la nueva choca con el número único, como cualquier repetida.
     */
    private static function soltarElNumero(?OrdenCompraRecibida $previa, string $hashDeLaNueva): void
    {
        $previa = $previa === null ? null : OrdenCompraRecibida::whereKey($previa->id)->lockForUpdate()->first();
        if ($previa === null || ! self::sueltaElNumero($previa, $hashDeLaNueva)) {
            return;
        }
        $numero = $previa->numero;
        // Sin tocar `updated_at`: dice cuándo se descartó.
        OrdenCompraRecibida::withoutTimestamps(fn () => $previa->update(['numero' => null]));
        activity('orden_compra')->performedOn($previa)->withProperties(['numero' => $numero])
            ->log('dejó su número a la orden corregida que llegó por correo');
    }

    /** @param  array<string, int>  $conteo */
    private function guardar(string $id, GmailClient $gmail, OrdenCompraParser $parser, SalaSucursalResolver $salas, array &$conteo): void
    {
        $pdfs = array_values(array_filter($gmail->adjuntos($id), fn (array $a) => str_contains(strtolower($a['mime']), 'pdf')
            || str_ends_with(strtolower($a['filename']), '.pdf')));

        if ($pdfs === []) {
            $conteo['sin_pdf']++;
            $this->warn("Correo {$id}: no trae PDF, no se guardó. Revisalo en Gmail.");

            return;
        }
        if (count($pdfs) > 1) {
            $this->warn("Correo {$id}: trae ".count($pdfs).' PDF; se guarda el primero que se pudo leer.');
        }

        // El primer PDF con número; si ninguno lo tiene, el primero, como «sin leer».
        $elegido = null;
        foreach ($pdfs as $pdf) {
            $datos = $parser->desdePdf($pdf['data']);
            if ($datos['numero'] !== null) {
                $elegido = [$pdf, $datos];
                break;
            }
            $elegido ??= [$pdf, $datos];
        }
        [$pdf, $datos] = $elegido;

        $hash = hash('sha256', $pdf['data']);

        // Otro correo ya trajo este número (un reenvío o una orden corregida): se guarda
        // como «sin leer» para que alguien decida, sin pisar la que ya estaba. Si la que
        // estaba se descartó para esperar esta, esta se queda con el número.
        $previa = $datos['numero'] === null ? null : OrdenCompraRecibida::where('numero', $datos['numero'])->first();
        if ($previa !== null && ! self::sueltaElNumero($previa, $hash)) {
            self::anotarQueLlegoOtra($previa, $this->corrida, $hash, $datos['lineas']);
            $this->warn("Correo {$id}: la orden {$datos['numero']} ya había llegado en otro correo (#{$previa->id}); se guarda como «sin leer» para revisarla.");
            $datos['numero'] = null;
            $datos['estado'] = OrdenCompraRecibida::SIN_LEER;
        }

        $ruta = OrdenCompraRecibida::CARPETA_PDF.'/'.$hash.'.pdf';
        Storage::disk((string) config('dte.storage.disk', 'local'))->put($ruta, $pdf['data']);

        try {
            $orden = DB::transaction(function () use ($previa, $datos, $hash, $ruta, $id, $salas) {
                self::soltarElNumero($previa, $hash);

                return OrdenCompraRecibida::forceCreate([
                    'numero' => $datos['numero'],
                    'sala_codigo' => $datos['sala_codigo'],
                    'cliente_sucursal_id' => $salas->resolver($datos['sala_codigo'])['cliente_sucursal_id'],
                    'fecha_creacion' => $datos['fecha_creacion'],
                    'fecha_despacho' => $datos['fecha_despacho'],
                    'total' => $datos['total'],
                    'lineas' => $datos['lineas'],
                    'pdf_path' => $ruta,
                    'pdf_hash' => $hash,
                    'gmail_message_id' => $id,
                    'estado' => $datos['estado'],
                    'created_at' => $this->corrida,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // Otra corrida lo guardó en el mismo instante: ya está.
            $conteo['ya_estaban']++;

            return;
        }

        $conteo['nuevas']++;
        if ($datos['estado'] === OrdenCompraRecibida::SIN_LEER) {
            // Ya la leyó este mismo lector: la relectura no la repite ni repite el aviso.
            if ($previa === null || ! self::laRetieneUnBorrador($previa)) {
                Cache::forever($orden->marcaRelectura(), OrdenCompraParser::VERSION);
            }
            $conteo['sin_leer']++;
            $this->warn("Correo {$id}: no se pudo leer el número de la orden; quedó «sin leer» para revisarla a mano.");
        }
    }
}
