<?php

namespace App\Mail\Planilla;

use App\Services\Planilla\QuincenaQueToca;
use App\Services\Planilla\RecordatorioPlanilla;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * El recordatorio de que toca pagar la planilla. Cuándo y a quién lo decide
 * {@see RecordatorioPlanilla}; los datos salen de {@see QuincenaQueToca}. Solo cantidades:
 * nunca nombres ni importes.
 */
class RecordatorioPlanillaCorreo extends Mailable
{
    use Queueable;

    /** El de los documentos impresos (resources/views/vendor/mail/html/themes/documento.css). */
    public $theme = 'documento';

    /**
     * @param  array<string, mixed>  $toca  la quincena, como la da {@see QuincenaQueToca}
     * @param  ?string  $anterior  el nombre de la quincena anterior, si quedó sin hacer
     */
    public function __construct(public array $toca, public ?string $anterior = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->cuando().' la planilla');
    }

    public function content(): Content
    {
        $desde = CarbonImmutable::parse($this->toca['desde']);
        $hasta = CarbonImmutable::parse($this->toca['hasta'])->locale('es');

        return new Content(markdown: 'emails.planilla-recordatorio', with: [
            'nombre' => $this->toca['nombre'],
            'cuando' => $this->cuando(),
            'dias' => 'del '.$desde->day.' al '.$hasta->translatedFormat('j \d\e F'),
            'aMedias' => $this->toca['estado'] === 'a_medias',
            'conAdelanto' => $this->toca['con_adelanto'],
        ]);
    }

    /** «El jueves 31 toca pagar»; con el mes, si la fecha que se le puso cae en otro. */
    private function cuando(): string
    {
        $pago = $this->toca['fecha_pago']->locale('es');
        $dia = $pago->translatedFormat($pago->isSameMonth($this->toca['hasta']) ? 'l j' : 'l j \d\e F');

        return 'El '.$dia.($this->toca['atrasada'] ? ' tocaba pagar' : ' toca pagar');
    }
}
