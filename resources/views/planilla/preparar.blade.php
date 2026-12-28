@php
    use App\Models\Planilla\Planilla;
    use App\Models\Planilla\PlanillaConcepto;
    use Illuminate\Support\Str;

    $campo = 'block w-full rounded border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500';
    $importe = $campo.' text-right tabular-nums';
    $boton = 'inline-flex min-h-11 items-center justify-center rounded-md border border-gray-300 bg-white px-3 text-sm font-medium text-gray-700 hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600';

    $lineasIniciales = $planilla->detalles->map(fn ($d) => [
        'planilla_empleado_id' => $d->planilla_empleado_id,
        'nombre' => $d->nombre_snapshot,
        'cargo' => $d->cargo_snapshot,
        'salario' => (string) $d->salario,
        'periodo_desde' => $d->periodo_desde?->toDateString() ?? '',
        'periodo_hasta' => $d->periodo_hasta?->toDateString() ?? '',
        // El habitual se muestra debajo del campo como referencia. Cambiar el importe
        // de ESTA quincena no lo toca: son cosas distintas.
        'habitual' => $habituales[$d->planilla_empleado_id] ?? '',
        // Lo que se le propone si se quita y se vuelve a agregar: sus días, si entró o se fue a mitad.
        'propuesto' => $propuestos[$d->planilla_empleado_id] ?? null,
        'observaciones' => $d->observaciones,
        'conceptos' => $d->conceptos->map(fn ($x) => [
            'tipo' => $x->tipo, 'concepto' => $x->concepto, 'importe' => (string) $x->importe,
            'ley' => $x->ley ?? '', 'calculado' => (string) ($x->importe_calculado ?? ''),
            'destino' => $x->destino ?? '', 'tercero' => $x->tercero ?? '', 'referencia' => $x->referencia ?? '',
            'planilla_anticipo_id' => $x->planilla_anticipo_id ?? '',
        ])->values(),
    ])->values();

    // Vacaciones o indemnización: un pago de una persona, no una quincena.
    $vacaciones = $planilla->esIndividual();
    // El aguinaldo y la Quincena 25 son distintos de una quincena (Melqui, 11/12 y 14/12/2026):
    // no pagan tiempo y llevan UN solo monto por persona, que la empresa puede subir sobre lo de
    // ley. Por eso no hay «Pago del período» ni período trabajado ni extras: en su lugar va el
    // campo «Aguinaldo» o «Quincena 25» con lo de ley debajo, y se puede guardar sin generar
    // para imprimirlo y revisarlo antes. La Quincena 25 tampoco lleva descuentos: se paga entera.
    $aguinaldo = $planilla->esAguinaldoOQuincena25();
    $q25 = $planilla->clase === 'quincena25';
    // Sin salario a la vista: el monto es un ingreso y el salario viaja oculto en cero.
    $sinSalario = $vacaciones || $aguinaldo;
    $deEsto = $vacaciones ? 'de este pago' : ($q25 ? 'de esta Quincena 25' : ($aguinaldo ? 'de este aguinaldo' : 'de esta quincena'));
    // En un pago individual el monto es su ingreso («Vacaciones», «Indemnización»): esa columna lo dice.
    // En el aguinaldo el monto va en su propio campo: la columna de extras queda vacía.
    $extras = $vacaciones ? Planilla::CLASES[$planilla->clase] : ($aguinaldo ? '' : 'Extras');

    // Sin `toBase()`, cuando no queda nadie por agregar sigue siendo una colección de modelos, y sumarle
    // abajo a quien se quitó la hace caer.
    $disponiblesJs = $disponibles->toBase()->map(fn ($e) => [
        'id' => $e->id, 'nombre' => $e->nombre, 'cargo' => $e->cargo,
        'salario' => $propuestos[$e->id]['salario'] ?? '',
        'habitual' => $habitualesDisponibles[$e->id] ?? '',
        'periodo_desde' => $propuestos[$e->id]['periodo_desde'] ?? '',
        'periodo_hasta' => $propuestos[$e->id]['periodo_hasta'] ?? '',
    ])->values();

    // Si algo frenó «Guardar», no se guardó nada (con un reparo sí: ese se guarda igual). Las
    // filas vuelven con lo escrito, para no tener que escribirlo otra vez. Solo personas que
    // están en la planilla o se pueden agregar; lo demás se descarta.
    $noSeGuardo = $errors->any() && ! $errors->has('reparos');
    $escritas = $noSeGuardo && $planilla->borrador() && is_array(old('lineas'))
        ? collect(old('lineas'))->values()->filter(fn ($l) => is_array($l) && is_scalar($l['planilla_empleado_id'] ?? null))
            // Un pedido armado a mano puede traer una lista donde va un texto.
            ->map(fn (array $l) => array_filter($l, fn ($v, $campo) => is_scalar($v) || $campo === 'conceptos', ARRAY_FILTER_USE_BOTH))
        : null;
    $abiertas = [];

    if ($escritas !== null) {
        $guardadas = $lineasIniciales->keyBy('planilla_empleado_id');
        $porAgregar = $disponiblesJs->keyBy('id');
        $escritas = $escritas->filter(fn (array $l) => $guardadas->has((int) $l['planilla_empleado_id']) || $porAgregar->has((int) $l['planilla_empleado_id']))
            ->unique(fn (array $l) => (int) $l['planilla_empleado_id']);
        $ids = $escritas->map(fn (array $l) => (int) $l['planilla_empleado_id'])->all();
        // Con algo mal en el detalle, esa fila vuelve abierta: cerrada parece que se perdió.
        $abiertas = $escritas->keys()->filter(fn (int $i) => $errors->hasAny(["lineas.$i.conceptos.*", "lineas.$i.periodo_*"]))->keys()->all();

        $lineasIniciales = $escritas->map(function (array $l) use ($guardadas, $porAgregar, $aguinaldo) {
            $id = (int) $l['planilla_empleado_id'];
            $antes = $guardadas->get($id);
            $quien = $antes ?? $porAgregar->get($id);
            // De ISSS, AFP y renta solo viaja el importe: lo que propuso el sistema y a quién va, de lo guardado.
            $propuesto = collect($antes['conceptos'] ?? [])->where('ley', '!=', '')->keyBy('ley');

            return [
                'planilla_empleado_id' => $id, 'nombre' => $quien['nombre'], 'cargo' => $quien['cargo'],
                'salario' => $aguinaldo ? '0.00' : (string) ($l['salario'] ?? ''),
                'periodo_desde' => (string) ($l['periodo_desde'] ?? ''), 'periodo_hasta' => (string) ($l['periodo_hasta'] ?? ''),
                'habitual' => $quien['habitual'],
                'propuesto' => $antes !== null ? $antes['propuesto']
                    : ['salario' => $quien['salario'], 'periodo_desde' => $quien['periodo_desde'], 'periodo_hasta' => $quien['periodo_hasta']],
                'observaciones' => (string) ($l['observaciones'] ?? ''),
                'conceptos' => collect($l['conceptos'] ?? [])->filter(fn ($x) => is_array($x))->map(fn (array $x) => array_filter($x, 'is_scalar'))->map(fn (array $x) => [
                    'tipo' => (string) ($x['tipo'] ?? ''), 'concepto' => (string) ($x['concepto'] ?? ''),
                    'importe' => (string) ($x['importe'] ?? ''), 'ley' => (string) ($x['ley'] ?? ''),
                    'calculado' => $propuesto[$x['ley'] ?? '']['calculado'] ?? '',
                    'destino' => (string) ($x['destino'] ?? $propuesto[$x['ley'] ?? '']['destino'] ?? ''),
                    'tercero' => (string) ($x['tercero'] ?? $propuesto[$x['ley'] ?? '']['tercero'] ?? ''),
                    'referencia' => (string) ($x['referencia'] ?? ''), 'planilla_anticipo_id' => (string) ($x['planilla_anticipo_id'] ?? ''),
                ])->values(),
            ];
        })->values();

        // Quien estaba guardado y no venía en lo escrito se había quitado: se puede volver a agregar.
        $disponiblesJs = $porAgregar->except($ids)->values()->merge($guardadas->except($ids)->map(fn (array $l) => [
            'id' => $l['planilla_empleado_id'], 'nombre' => $l['nombre'], 'cargo' => $l['cargo'],
            'salario' => ($l['propuesto']['salario'] ?? '') ?: $l['habitual'], 'habitual' => $l['habitual'],
            'periodo_desde' => $l['propuesto']['periodo_desde'] ?? '', 'periodo_hasta' => $l['propuesto']['periodo_hasta'] ?? '',
        ])->values());
    }

    // Por qué no le toca la Quincena 25 a quien está o se puede agregar: va en su fila.
    $fueraDeLaQuincena25 = array_map(fn (string $motivo) => Str::ucfirst($motivo), $sinQuincena25 ?? []);
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-xl font-semibold leading-tight text-gray-800">
                    {{ $planilla->nombreEnPalabras() }}
                </h1>
                <p class="text-sm text-gray-500">
                    {{ $planilla->periodoEnPalabras() }}
                    @if ($planilla->clase !== 'regular' && ! $planilla->esIndividual()) · {{ Planilla::CLASES[$planilla->clase] }} @endif
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('planilla.show', $planilla) }}" class="{{ $boton }}">Volver a la planilla</a>
            </div>
        </div>
    </x-slot>

    <div class="px-4 py-5 sm:px-6">
        <div class="mx-auto max-w-6xl space-y-3">

            @if (session('planilla.aviso'))
                <div class="rounded-md border border-emerald-300 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800" role="status">{{ session('planilla.aviso') }}</div>
            @endif
            @if ($errors->any())
                <div class="rounded-md border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-700" role="alert">
                    @if ($noSeGuardo)
                        {{-- El resumen de la guía de pantallas; con un reparo sí se guardó. --}}
                        <p class="font-medium">Revisá estos datos. No se guardó nada.@if ($escritas !== null) Lo que escribiste sigue abajo.@endif</p>
                    @endif
                    <ul class="list-inside list-disc">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
                </div>
            @endif

            <p class="rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-sm text-sky-900">
                <strong>Esto es un borrador y no debe nada.</strong>
                @if ($q25)
                    Cambiá el monto de quien haga falta en «Quincena 25». Podés guardarla e imprimirla las
                    veces que quieras; al generar queda fija.
                @elseif ($aguinaldo)
                    Cambiá el monto de quien haga falta en «Aguinaldo». Podés guardarlo e imprimirlo las
                    veces que quieras; al generar queda fijo.
                @else
                    Revisalo y generalo.
                    Al generar queda lo que se le debe a cada persona, y sale la hoja para firmar.
                @endif
            </p>

            {{-- Generar es la única salida: guarda lo escrito y lleva a la confirmación, con las
                 personas y el total que calcula el servidor. Ese total es el que se confirma: la
                 suma de esta pantalla no recalcula ISSS, AFP ni renta. En el aguinaldo hay otra,
                 «Guardar sin generar», que guarda y vuelve a la ficha para imprimirlo.
                 Al enviar con la tecla del teclado no se sale del campo, y los montos se
                 ordenan al salir: por eso el blur. --}}
            <form method="POST" action="{{ route('planilla.guardar', $planilla) }}"
                  @submit="document.activeElement.blur()"
                  x-data="{
                      lineas: @js($lineasIniciales),
                      disponibles: @js($disponiblesJs),
                      anticipos: @js($anticipos),
                      aguinaldo: @js($aguinaldo),
                      // Lo de ley de cada persona, ya formateado (solo en el aguinaldo; null si falta un dato).
                      deLey: @js($deLey),
                      // Por qué no le toca la Quincena 25 a quien la ley deja afuera o se dio de baja.
                      fuera: @js($fueraDeLaQuincena25),
                      nuevo: '',
                      // Qué filas tienen el detalle abierto. Arranca vacío: la quincena
                      // normal no necesita abrir ninguna. Al volver de un error, las que tienen algo mal ahí.
                      abiertos: @js($abiertas),
                      abierto(i) { return this.abiertos.includes(i); },
                      alterna(i) {
                          const k = this.abiertos.indexOf(i);
                          if (k === -1) { this.abiertos.push(i); } else { this.abiertos.splice(k, 1); }
                      },
                      // La coma separa los miles («1,250.00», «1,250») o los decimales («12,50»).
                      sinMiles(v) {
                          let s = String(v ?? '').trim();
                          if (s.includes('.') || /^[1-9]\d{0,2}(,\d{3})+$/.test(s)) { s = s.replaceAll(',', ''); }
                          return s.replace(',', '.');
                      },
                      n(v) { const x = parseFloat(this.sinMiles(v)); return isNaN(x) ? 0 : x; },
                      m(v) { return v.toFixed(2); },
                      // Lo que no se entiende se deja como se escribió, igual que en «Dar un adelanto»: lo
                      // frena el servidor y dice de quién es. «5O.00», con la letra O, no es 5.00.
                      fmt(v) { return /^-?(?=\.?\d)\d*(\.\d{0,2})?$/.test(this.sinMiles(v)) ? this.n(v).toFixed(2) : String(v ?? '').trim(); },
                      otrosIngresos(l) { return l.conceptos.filter(x => x.tipo === 'ingreso').reduce((s, x) => s + this.n(x.importe), 0); },
                      totalIngresos(l) { return this.n(l.salario) + this.otrosIngresos(l); },
                      bolsa(l, cual) {
                          return l.conceptos.filter(x => {
                              if (x.tipo !== 'descuento') return false;
                              const conNombre = x.destino === 'tercero' && (x.tercero || '').trim() !== '';
                              if (cual === 'terceros') return conNombre;
                              if (cual === 'anticipos') return x.destino === 'anticipo';
                              if (cual === 'otros') return x.destino === 'otro';
                              return !conNombre && x.destino !== 'anticipo' && x.destino !== 'otro';
                          }).reduce((s, x) => s + this.n(x.importe), 0);
                      },
                      descuentos(l) { return ['terceros', 'anticipos', 'otros', 'pendientes'].reduce((s, k) => s + this.bolsa(l, k), 0); },
                      aPagar(l) { return this.totalIngresos(l) - this.descuentos(l); },
                      suma(f, arg) { return this.lineas.reduce((s, l) => s + (arg ? this[f](l, arg) : this[f](l)), 0); },
                      sumaSalarios() { return this.lineas.reduce((s, l) => s + this.n(l.salario), 0); },
                      agregar() {
                          const p = this.disponibles.find(d => String(d.id) === String(this.nuevo));
                          if (!p) return;
                          // En el aguinaldo nadie entra con sueldo ni período: entra con su ingreso
                          // y lo de ley propuesto (vacío si falta un dato).
                          const ag = this.aguinaldo;
                          this.lineas.push({ planilla_empleado_id: p.id, nombre: p.nombre, cargo: p.cargo,
                              salario: ag ? '0.00' : p.salario, habitual: p.habitual || '',
                              periodo_desde: ag ? '' : (p.periodo_desde || ''), periodo_hasta: ag ? '' : (p.periodo_hasta || ''),
                              // La propuesta viaja con la línea: si se vuelve a quitar, no se pierde.
                              propuesto: { salario: p.salario, periodo_desde: p.periodo_desde, periodo_hasta: p.periodo_hasta },
                              observaciones: '', conceptos: ag ? [this.ingresoAguinaldo(this.deLey[p.id] || '')] : [] });
                          this.disponibles = this.disponibles.filter(d => String(d.id) !== String(this.nuevo));
                          this.nuevo = '';
                      },
                      quitar(i) {
                          const l = this.lineas[i];
                          const p = l.propuesto || {};
                          this.disponibles.push({ id: l.planilla_empleado_id, nombre: l.nombre, cargo: l.cargo,
                              salario: p.salario || l.habitual || l.salario, habitual: l.habitual || '',
                              periodo_desde: p.periodo_desde || '', periodo_hasta: p.periodo_hasta || '' });
                          this.lineas.splice(i, 1);
                          // Los índices se corren al quitar una fila: si no se limpian,
                          // queda abierto el detalle de otra persona.
                          this.abiertos = [];
                      },
                      // ── Anticipos: la resta que se ve al elegir cuánto descontar ──
                      anticipoDe(l, x) {
                          return (this.anticipos[l.planilla_empleado_id] || [])
                              .find(a => String(a.id) === String(x.planilla_anticipo_id));
                      },
                      saldoAnticipo(l, x) { const a = this.anticipoDe(l, x); return a ? this.n(a.pendiente) : 0; },
                      quedaAnticipo(l, x) { return this.saldoAnticipo(l, x) - this.n(x.importe); },
                      // Los renglones donde ese adelanto ya está puesto. Sin ninguno, lleva su botón.
                      puestos(l, a) {
                          return l.conceptos.filter(x => x.destino === 'anticipo' && String(x.planilla_anticipo_id) === String(a.id));
                      },
                      // El mismo renglón que se arma a mano en el detalle, por el saldo exacto.
                      // Al quitar un renglón lo de abajo sube, y el botón de otro adelanto queda
                      // justo debajo del dedo: el segundo toque de un doble toque no cuenta.
                      quitado: 0,
                      descontarTodo(l, a) {
                          if (this.puestos(l, a).length || Date.now() - this.quitado < 600) return;
                          l.conceptos.push({ tipo: 'descuento', concepto: 'Adelanto', importe: a.pendiente, destino: 'anticipo', tercero: '', referencia: '', planilla_anticipo_id: a.id });
                      },

                      // ── Período particular: solo se CUENTAN los días, no se reparte
                      //    el importe. Contar ayuda a decidir; repartir sería decidir
                      //    por quien tiene que hacerlo.
                      dias(l) {
                          const d = l.periodo_desde || @js($planilla->desde->toDateString());
                          const h = l.periodo_hasta || @js($planilla->hasta->toDateString());
                          const ms = new Date(h + 'T00:00:00') - new Date(d + 'T00:00:00');
                          return isNaN(ms) ? 0 : Math.round(ms / 86400000) + 1;
                      },
                      diasDe(l) {
                          const n = this.dias(l);
                          const total = @js($planilla->desde->diffInDays($planilla->hasta) + 1);
                          return n > 0 ? n + ' de ' + total + (n === 1 ? ' día' : ' días') : '';
                      },
                      etiquetaPeriodo(l) {
                          const d = (l.periodo_desde || '').slice(8) || '??';
                          const h = (l.periodo_hasta || '').slice(8) || '??';
                          return d + '–' + h;
                      },
                      // ── Aguinaldo: el monto de cada persona es el importe de su ingreso
                      //    «Aguinaldo 2026», que es el ÚNICO que se envía (va escondido en el
                      //    detalle). El campo «Aguinaldo» de la fila no tiene name: lee y escribe
                      //    ese mismo dato, así el monto viaja una sola vez.
                      aguinaldoDe(l) { return l.conceptos.findIndex(x => x.tipo === 'ingreso'); },
                      montoAguinaldo(l) { const k = this.aguinaldoDe(l); return k === -1 ? '' : l.conceptos[k].importe; },
                      ponerAguinaldo(l, v) {
                          const k = this.aguinaldoDe(l);
                          if (k !== -1) { l.conceptos[k].importe = v; return; }
                          // Se guardó sin monto y quedó sin ingreso: escribir en el campo lo crea.
                          if (String(v).trim() !== '') { l.conceptos.push(this.ingresoAguinaldo(v)); }
                      },
                      // El nombre lo vuelve a poner el servidor; acá es para que se vea igual.
                      ingresoAguinaldo(importe) {
                          return { tipo: 'ingreso', concepto: @js($conceptoAguinaldo ?? ''), importe: importe, ley: '', calculado: '',
                              destino: '', tercero: '', referencia: '', planilla_anticipo_id: '' };
                      },
                      // ¿Hay algo en esta fila que merezca abrir el detalle? (El ingreso del aguinaldo no cuenta: ya se ve en la fila.)
                      pendientesDe(l) {
                          return l.conceptos.length > (this.aguinaldo && this.aguinaldoDe(l) !== -1 ? 1 : 0)
                              || !!l.periodo_desde || !!l.periodo_hasta
                              || (l.observaciones || '') !== '';
                      },
                      addConcepto(i, tipo) { this.lineas[i].conceptos.push({ tipo: tipo, concepto: '', importe: '', destino: '', tercero: '', referencia: '', planilla_anticipo_id: '' }); },
                      delConcepto(i, j) { this.lineas[i].conceptos.splice(j, 1); this.quitado = Date.now(); }
                  }">
                @csrf
                @method('PUT')

                {{-- ══════════ TOTALES: una RESTA, no cuatro cifras al lado ══════════

                     Antes eran cuatro tarjetas iguales y hacía falta una frase que
                     explicara que no se suman. La resta lo dice sola: los descuentos van
                     sangrados debajo de su propio total, y «a terceros» es una de sus
                     partes, no otro total equivalente. --}}
                <section class="rounded-lg border border-gray-200 bg-white p-4" aria-labelledby="resumen-planilla">
                    <h2 id="resumen-planilla" class="text-sm font-semibold uppercase tracking-wide text-gray-500">
                        Resumen · {{ $planilla->moneda }}
                    </h2>

                    <dl class="mt-2 space-y-1 text-sm">
                        <div class="flex items-baseline justify-between gap-4">
                            <dt class="text-gray-700">Total de ingresos</dt>
                            <dd class="whitespace-nowrap font-semibold tabular-nums text-gray-900" x-text="m(suma('totalIngresos'))"></dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-4 pl-4 text-xs text-gray-500">
                            <dt>Salarios</dt>
                            <dd class="whitespace-nowrap tabular-nums" x-text="m(sumaSalarios())"></dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-4 pl-4 text-xs text-gray-500">
                            <dt>Otros ingresos</dt>
                            <dd class="whitespace-nowrap tabular-nums" x-text="m(suma('otrosIngresos'))"></dd>
                        </div>

                        {{-- La Quincena 25 se paga entera: sus descuentos solo se ven si quedó uno de un
                             borrador de antes, que el reparo manda quitar. Sin terceros ni anticipos. --}}
                        <div class="flex items-baseline justify-between gap-4 border-t border-gray-100 pt-1"
                             @if ($q25) x-show="suma('descuentos') > 0" x-cloak @endif>
                            <dt class="text-gray-700">− Descuentos</dt>
                            <dd class="whitespace-nowrap font-semibold tabular-nums text-gray-900" x-text="m(suma('descuentos'))"></dd>
                        </div>
                        @unless ($q25)
                        <div class="flex items-baseline justify-between gap-4 pl-4 text-xs text-gray-500">
                            <dt>Se entregan a terceros</dt>
                            <dd class="whitespace-nowrap tabular-nums" x-text="m(suma('bolsa', 'terceros'))"></dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-4 pl-4 text-xs text-gray-500">
                            <dt>Adelantos ya pagados</dt>
                            <dd class="whitespace-nowrap tabular-nums" x-text="m(suma('bolsa', 'anticipos'))"></dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-4 pl-4 text-xs text-gray-500">
                            <dt>Otros descuentos</dt>
                            <dd class="whitespace-nowrap tabular-nums" x-text="m(suma('bolsa', 'otros'))"></dd>
                        </div>
                        <div x-show="suma('bolsa', 'pendientes') > 0" x-cloak
                             class="flex items-baseline justify-between gap-4 pl-4 text-xs text-amber-700">
                            <dt>Sin clasificar todavía</dt>
                            <dd class="whitespace-nowrap tabular-nums" x-text="m(suma('bolsa', 'pendientes'))"></dd>
                        </div>
                        @endunless

                        <div class="flex items-baseline justify-between gap-4 border-t-2 border-gray-300 pt-2">
                            <dt class="font-semibold text-gray-900">= A pagar a los empleados</dt>
                            <dd class="whitespace-nowrap text-lg font-bold tabular-nums text-indigo-900" x-text="m(suma('aPagar'))"></dd>
                        </div>
                    </dl>

                    <p class="mt-2 text-xs text-gray-500">
                        {{-- En la Quincena 25 no hay terceros: no lleva descuentos. --}}
                        El <strong>total de ingresos</strong> es lo que cuesta la planilla{{ $q25 ? '.' : '; lo que se entrega a terceros ya está dentro de los descuentos.' }}
                        @unless ($aguinaldo)
                            Mientras escribís, ISSS, AFP y renta quedan
                            como estaban: se recalculan al generar, y antes de confirmar ves el total que queda.
                        @endunless
                    </p>
                </section>

                @if ($avisos !== [])
                    <div class="rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-sm text-sky-900" role="status">
                        <p class="font-medium">Para revisar antes de confirmar:</p>
                        @include('planilla.partials.avisos-por-persona', ['lista' => $avisos])
                    </div>
                @endif

                @if ($reparos !== [])
                    <div class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-800" role="alert">
                        <p class="font-medium">Antes de confirmar hay que resolver:</p>
                        @include('planilla.partials.avisos-por-persona', ['lista' => $reparos])
                    </div>
                @endif

                {{-- ══════════ LAS PERSONAS ══════════

                     UN SOLO juego de campos. En pantallas anchas el bloque de cada persona
                     se convierte en una fila de rejilla alineada con la cabecera; por
                     debajo de `lg` se apila y cada campo lleva su etiqueta a la vista.

                     No hay tabla con desplazamiento horizontal: se probó y comprimía los
                     campos hasta cortar nombres e importes. Una rejilla que se apila
                     resuelve las dos cosas sin duplicar inputs —que es lo que pasaría con
                     dos maquetaciones, y enviaría cada dato dos veces—. --}}
                <div class="hidden rounded-t-lg border border-b-0 border-gray-200 bg-gray-50 px-4 py-2 lg:grid lg:grid-cols-12 lg:gap-3">
                    <p class="col-span-3 text-xs font-medium uppercase tracking-wide text-gray-500">Persona</p>
                    <p class="col-span-2 text-xs font-medium uppercase tracking-wide text-gray-500">{{ $vacaciones ? '' : ($aguinaldo ? Planilla::CLASES[$planilla->clase] : 'Pago del período') }}</p>
                    <p class="col-span-2 text-right text-xs font-medium uppercase tracking-wide text-gray-500">{{ $extras }}</p>
                    <p class="col-span-2 text-right text-xs font-medium uppercase tracking-wide text-gray-500">{{ $q25 ? '' : 'Descuentos' }}</p>
                    <p class="col-span-3 text-right text-xs font-medium uppercase tracking-wide text-gray-500">Total a pagar</p>
                </div>

                <div class="space-y-3 lg:space-y-0">
                    <template x-for="(l, i) in lineas" :key="l.planilla_empleado_id">
                        <section class="rounded-lg border border-gray-200 bg-white p-4 lg:grid lg:grid-cols-12 lg:gap-3 lg:rounded-none lg:border-t-0 lg:first:border-t"
                                 :aria-label="'Línea de ' + l.nombre">

                            {{-- ── Persona ── --}}
                            <div class="lg:col-span-3">
                                <p class="text-base font-semibold text-gray-900 lg:text-sm" x-text="l.nombre"></p>
                                <p class="text-xs text-gray-500" x-text="l.cargo || 'Sin cargo'"></p>
                                <input type="hidden" :name="'lineas['+i+'][planilla_empleado_id]'" :value="l.planilla_empleado_id">

                                {{-- Distintivos de lo que esta persona tiene FUERA de lo
                                     normal. Es lo que permite cerrar el detalle y aun así
                                     ver de un vistazo quién necesita revisión. --}}
                                <div class="mt-1 flex flex-wrap gap-1">
                                    <span x-show="l.periodo_desde || l.periodo_hasta" x-cloak
                                          class="rounded-full border border-amber-300 px-2 py-0.5 text-[0.65rem] font-medium text-amber-800"
                                          x-text="etiquetaPeriodo(l)"></span>
                                    {{-- Mientras el renglón esté, aunque el monto esté vacío: si no, el campo de abajo salta al escribir. --}}
                                    <span x-show="l.conceptos.some(x => x.destino === 'anticipo')" x-cloak
                                          class="rounded-full border border-violet-300 px-2 py-0.5 text-[0.65rem] font-medium text-violet-800">adelanto</span>
                                    <span x-show="bolsa(l, 'terceros') > 0" x-cloak
                                          class="rounded-full border border-sky-300 px-2 py-0.5 text-[0.65rem] font-medium text-sky-800">a un tercero</span>
                                    <span x-show="bolsa(l, 'pendientes') > 0" x-cloak
                                          class="rounded-full border border-red-300 px-2 py-0.5 text-[0.65rem] font-medium text-red-800">sin clasificar</span>
                                </div>

                                {{-- ── Sus adelantos ── Con un toque se descuenta todo; ahí mismo se pone
                                     menos o se quita. Si no lo toca, no se descuenta (Melqui, 26/12/2026).
                                     El campo no lleva name: escribe en el renglón del detalle, que es el
                                     que se envía. A la Quincena 25 no se le descuenta nada, y en una ya
                                     generada el saldo ya tiene restado ese descuento. --}}
                                @if (! $q25 && $planilla->borrador())
                                    <template x-for="a in (anticipos[l.planilla_empleado_id] || [])" :key="a.id">
                                        {{-- El botón que se toca desaparece: el foco pasa al grupo, que dice cómo quedó. Al campo no,
                                             que abriría el teclado del celular. --}}
                                        <div class="mt-2" x-show="n(a.pendiente) > 0 || puestos(l, a).length" role="group" tabindex="-1"
                                             @click="if ($event.target.tagName === 'BUTTON') $el.focus({ preventScroll: true })"
                                             :aria-label="'Adelanto del ' + a.fecha + ' de ' + l.nombre + (puestos(l, a).length ? ': se descuenta' : ': no se descuenta')">
                                            <p class="text-sm text-gray-700" x-text="'Adelanto del ' + a.fecha + ' · quedan ' + a.pendiente"></p>
                                            <button type="button" x-show="! puestos(l, a).length" @click="descontarTodo(l, a)" class="{{ $boton }} mt-1 w-full"
                                                    :aria-label="'Descontar todo: ' + a.pendiente + ' de ' + l.nombre">Descontar todo</button>
                                            <template x-for="x in puestos(l, a)" :key="l.conceptos.indexOf(x)">
                                                <div class="mt-1">
                                                    <label :for="'ade-'+i+'-'+l.conceptos.indexOf(x)" class="block text-xs text-gray-500">Se descuenta</label>
                                                    <input :id="'ade-'+i+'-'+l.conceptos.indexOf(x)" type="text" inputmode="decimal" placeholder="0.00"
                                                           x-model="x.importe" @blur="x.importe = fmt(x.importe)"
                                                           :aria-label="'Se descuenta a ' + l.nombre + ' del adelanto del ' + a.fecha"
                                                           :aria-describedby="'ade-queda-'+i+'-'+l.conceptos.indexOf(x)" :aria-invalid="quedaAnticipo(l, x) < 0"
                                                           class="{{ $importe }} min-h-11">
                                                    <div class="flex items-center justify-between gap-3">
                                                        <p :id="'ade-queda-'+i+'-'+l.conceptos.indexOf(x)" class="text-xs tabular-nums" :class="quedaAnticipo(l, x) < 0 ? 'text-red-700' : 'text-gray-500'"
                                                           x-text="quedaAnticipo(l, x) < 0 ? 'Es más de lo que queda.' : 'Después quedan ' + m(quedaAnticipo(l, x))"></p>
                                                        <button type="button" @click="delConcepto(i, l.conceptos.indexOf(x))" class="inline-flex min-h-11 items-center text-sm font-medium text-indigo-600 underline"
                                                                :aria-label="'No descontarle a ' + l.nombre + ' el adelanto del ' + a.fecha">No descontar</button>
                                                    </div>
                                                </div>
                                            </template>
                                        </div>
                                    </template>
                                @endif
                            </div>

                            {{-- ── Pago del período ── --}}
                            @if ($vacaciones)
                                {{-- Vacaciones no pagan tiempo: el salario va en 0 y no se muestra, para
                                     que no confunda. El monto es el ingreso «Vacaciones», en la otra columna.
                                     La celda queda vacía para que las columnas no se corran. --}}
                                <div class="lg:col-span-2">
                                    <input type="hidden" :name="'lineas['+i+'][salario]'" :value="l.salario">
                                </div>
                            @elseif ($aguinaldo)
                                {{-- Aguinaldo o Quincena 25: un solo campo, SIN name. Escribe en el importe
                                     del ingreso «Aguinaldo 2026» (escondido en el detalle), que es lo que
                                     se envía: un solo juego de campos. El salario viaja en cero (el
                                     servidor lo fuerza igual): sumarlo pagaría sueldo más aguinaldo. --}}
                                <div class="mt-3 lg:col-span-2 lg:mt-0">
                                    <input type="hidden" :name="'lineas['+i+'][salario]'" value="0.00">
                                    <label :for="'aguinaldo-'+i" class="block text-sm font-medium text-gray-700 lg:sr-only">{{ Planilla::CLASES[$planilla->clase] }}</label>
                                    <input :id="'aguinaldo-'+i" type="text" inputmode="decimal"
                                           :value="montoAguinaldo(l)"
                                           @input="ponerAguinaldo(l, $event.target.value)"
                                           @blur="ponerAguinaldo(l, fmt($event.target.value))"
                                           :aria-describedby="fuera[l.planilla_empleado_id] ? 'fuera-'+i : null"
                                           placeholder="0.00" class="{{ $importe }} min-h-11">
                                    <p class="mt-1 flex flex-wrap items-center gap-1 text-xs text-gray-500" x-show="deLey[l.planilla_empleado_id]" x-cloak>
                                        <span x-text="'de ley ' + deLey[l.planilla_empleado_id]"></span>
                                        <span x-show="fmt(montoAguinaldo(l)) !== deLey[l.planilla_empleado_id]"
                                              class="rounded-full border border-amber-300 px-2 py-0.5 text-[0.65rem] font-medium text-amber-800">cambiado</span>
                                    </p>
                                    {{-- Antes de guardar, no recién en el error de arriba. --}}
                                    <p :id="'fuera-'+i" class="mt-1 text-xs text-amber-700" x-show="fuera[l.planilla_empleado_id]" x-cloak
                                       x-text="fuera[l.planilla_empleado_id]"></p>
                                </div>
                            @else
                            <div class="mt-3 lg:col-span-2 lg:mt-0">
                                <label :for="'salario-'+i" class="block text-sm font-medium text-gray-700 lg:sr-only">Pago del período</label>
                                <input :id="'salario-'+i" type="text" inputmode="decimal"
                                       :name="'lineas['+i+'][salario]'" x-model="l.salario"
                                       @blur="l.salario = fmt(l.salario)"
                                       placeholder="0.00" class="{{ $importe }}">
                                <p class="mt-1 text-xs text-gray-400" x-show="l.habitual !== ''" x-cloak
                                   x-text="'habitual ' + l.habitual"></p>
                            </div>
                            @endif

                            {{-- ── Extras ── (en el aguinaldo, vacía: su monto ya está en su campo) --}}
                            @if ($aguinaldo)
                                <div class="lg:col-span-2"></div>
                            @else
                            <div class="mt-3 flex items-baseline justify-between gap-2 lg:col-span-2 lg:mt-0 lg:block lg:text-right">
                                <span class="text-sm font-medium text-gray-700 lg:hidden">{{ $extras }}</span>
                                <span class="text-sm tabular-nums"
                                      :class="otrosIngresos(l) > 0 ? 'text-gray-900' : 'text-gray-300'"
                                      x-text="otrosIngresos(l) > 0 ? m(otrosIngresos(l)) : '—'"></span>
                            </div>
                            @endif

                            {{-- ── Descuentos ── (en la Quincena 25, solo si quedó uno de antes; la celda
                                 queda igual para que las columnas no se corran) --}}
                            <div class="mt-1 flex items-baseline justify-between gap-2 lg:col-span-2 lg:mt-0 lg:block lg:text-right">
                                <span class="text-sm font-medium text-gray-700 lg:hidden"
                                      @if ($q25) x-show="descuentos(l) > 0" x-cloak @endif>Descuentos</span>
                                <span class="text-sm tabular-nums"
                                      @if ($q25) x-show="descuentos(l) > 0" x-cloak @endif
                                      :class="descuentos(l) > 0 ? 'text-gray-900' : 'text-gray-300'"
                                      x-text="descuentos(l) > 0 ? m(descuentos(l)) : '—'"></span>
                            </div>

                            {{-- ── Total a pagar ── --}}
                            <div class="mt-2 flex items-baseline justify-between gap-2 border-t border-gray-100 pt-2 lg:col-span-3 lg:mt-0 lg:block lg:border-t-0 lg:pt-0 lg:text-right">
                                <span class="text-sm font-semibold text-gray-700 lg:hidden">Total a pagar</span>
                                <span class="text-lg font-bold tabular-nums"
                                      :class="aPagar(l) < 0 ? 'text-red-700' : 'text-indigo-900'" x-text="m(aPagar(l))"></span>

                                <div class="mt-2 hidden lg:block">
                                    <button type="button" @click="alterna(i)"
                                            class="text-xs font-medium text-indigo-700 hover:underline"
                                            :aria-expanded="abierto(i) ? 'true' : 'false'"
                                            :aria-controls="'detalle-'+i"
                                            x-text="(abierto(i) ? 'Ocultar' : 'Detalle') + (pendientesDe(l) ? ' ·' : '')"></button>
                                </div>
                            </div>

                            <p x-show="aPagar(l) < 0" x-cloak class="mt-1 text-xs text-red-700 lg:col-span-12">
                                Los descuentos superan al total de ingresos.
                            </p>

                            {{-- En móvil el botón va abajo y a lo ancho, no perdido a la derecha. --}}
                            <div class="mt-3 lg:hidden">
                                <button type="button" @click="alterna(i)"
                                        class="{{ $boton }} w-full"
                                        :aria-expanded="abierto(i) ? 'true' : 'false'"
                                        :aria-controls="'detalle-movil-'+i"
                                        x-text="abierto(i) ? 'Ocultar detalle' : 'Ver detalle'"></button>
                            </div>

                            {{-- ══════════ EL DETALLE ══════════

                                 Lo que casi nunca hace falta: extras, descuentos, el
                                 período particular de quien entró a mitad y la nota.
                                 Cerrado por defecto, porque la quincena normal no lo
                                 necesita y abrirlo para todos sería la pantalla de antes.

                                 Va DENTRO del mismo <section> y ocupa las doce columnas,
                                 así que no hay un segundo juego de campos: los inputs son
                                 los mismos, se muestren o no. --}}
                            <div x-show="abierto(i)" x-cloak :id="'detalle-'+i"
                                 class="mt-3 rounded-md border border-gray-200 bg-gray-50 p-3 lg:col-span-12">

                                {{-- ── Período particular ── (vacaciones y aguinaldo no pagan tiempo: no lo llevan) --}}
                                @unless ($sinSalario)
                                <fieldset>
                                    <legend class="text-xs font-semibold uppercase tracking-wide text-gray-500">
                                        Período trabajado
                                    </legend>
                                    <p class="mt-1 text-xs text-gray-500">
                                        Vacío = la quincena completa ({{ $planilla->desde->format('d/m') }} al
                                        {{ $planilla->hasta->format('d/m') }}). Se rellena solo para quien entró o
                                        salió a mitad, y <strong>viaja al recibo y a la hoja de firmas</strong>.
                                    </p>
                                    <div class="mt-2 grid gap-2 sm:grid-cols-3">
                                        <div>
                                            <label :for="'pd-'+i" class="block text-xs text-gray-500">Trabajó desde</label>
                                            <input :id="'pd-'+i" type="date"
                                                   :min="@js($planilla->desde->toDateString())"
                                                   :max="@js($planilla->hasta->toDateString())"
                                                   :name="'lineas['+i+'][periodo_desde]'" x-model="l.periodo_desde"
                                                   class="{{ $campo }}">
                                        </div>
                                        <div>
                                            <label :for="'ph-'+i" class="block text-xs text-gray-500">Hasta</label>
                                            <input :id="'ph-'+i" type="date"
                                                   :min="l.periodo_desde || @js($planilla->desde->toDateString())"
                                                   :max="@js($planilla->hasta->toDateString())"
                                                   :name="'lineas['+i+'][periodo_hasta]'" x-model="l.periodo_hasta"
                                                   class="{{ $campo }}">
                                        </div>
                                        <div class="flex items-end">
                                            <p class="text-xs text-gray-500" x-show="l.periodo_desde || l.periodo_hasta" x-cloak>
                                                <span x-text="diasDe(l)"></span>
                                                <br>
                                                {{-- Se dice en voz alta: el importe NO se reparte solo. --}}
                                                <span class="text-amber-700">El importe lo escribís vos.</span>
                                            </p>
                                        </div>
                                    </div>
                                </fieldset>
                                @endunless

                                {{-- ── Extras y descuentos ── --}}
                                <div class="mt-4">
                                    {{-- La Quincena 25 no lleva extras ni descuentos: su monto va en la fila. --}}
                                    @unless ($q25)
                                        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">
                                            {{ $aguinaldo ? 'Descuentos' : 'Extras y descuentos' }} {{ $deEsto }}
                                        </p>
                                    @endunless
                                    @unless ($aguinaldo)
                                        <p class="mt-1 text-xs text-gray-500">
                                            Los extras empiezan vacíos cada vez, a propósito: uno que se copiara solo
                                            terminaría pagándose dos veces. ISSS, AFP y renta los propone el sistema:
                                            al cambiar el salario, se actualizan al guardar.
                                        </p>
                                    @endunless

                                    <template x-for="(x, j) in l.conceptos" :key="j">
                                        {{-- En el aguinaldo y la Quincena 25 su ingreso va escondido, pero se envía:
                                             es el monto del campo de la fila. Un segundo ingreso sí se ve, para
                                             quitarlo, y en la Quincena 25 un descuento que quedó de antes también. --}}
                                        <div class="mt-2 rounded-md border bg-white p-2"
                                             @if ($aguinaldo) x-show="j !== aguinaldoDe(l)" @endif
                                             :class="x.tipo === 'ingreso' ? 'border-emerald-200' : 'border-rose-200'">
                                            <p class="text-xs font-semibold"
                                               :class="x.tipo === 'ingreso' ? 'text-emerald-800' : 'text-rose-800'"
                                               x-text="x.tipo === 'ingreso' ? 'Extra' : 'Descuento'"></p>
                                            <input type="hidden" :name="'lineas['+i+'][conceptos]['+j+'][tipo]'" :value="x.tipo">
                                            <input type="hidden" :name="'lineas['+i+'][conceptos]['+j+'][ley]'" :value="x.ley || ''">

                                            <div class="mt-1 grid grid-cols-3 gap-2">
                                                <div class="col-span-2">
                                                    <label :for="'con-'+i+'-'+j" class="block text-xs text-gray-500">Concepto</label>
                                                    <input :id="'con-'+i+'-'+j" type="text" maxlength="150"
                                                           :name="'lineas['+i+'][conceptos]['+j+'][concepto]'" x-model="x.concepto"
                                                           :readonly="!!x.ley" list="conceptos-sugeridos" class="{{ $campo }}">
                                                </div>
                                                <div>
                                                    <label :for="'imp-'+i+'-'+j" class="block text-xs text-gray-500">Importe</label>
                                                    <input :id="'imp-'+i+'-'+j" type="text" inputmode="decimal" placeholder="0.00"
                                                           :name="'lineas['+i+'][conceptos]['+j+'][importe]'" x-model="x.importe"
                                                           @blur="x.importe = fmt(x.importe)" class="{{ $importe }}">
                                                </div>
                                            </div>

                                            <p x-show="x.ley" x-cloak class="mt-1 text-xs text-gray-500"
                                               x-text="fmt(x.importe) === fmt(x.calculado) ? 'Propuesta del sistema. Va a ' + x.tercero + '.' : 'Corregido a mano (propuesta: ' + fmt(x.calculado) + '). Va a ' + x.tercero + '.'"></p>

                                            <template x-if="x.tipo === 'descuento' && !x.ley">
                                                <div class="mt-2">
                                                    <label :for="'des-'+i+'-'+j" class="block text-xs text-gray-500">¿Qué es este descuento?</label>
                                                    <select :id="'des-'+i+'-'+j" :name="'lineas['+i+'][conceptos]['+j+'][destino]'" x-model="x.destino"
                                                            class="{{ $campo }}">
                                                        <option value="">Elegir…</option>
                                                        @foreach (PlanillaConcepto::DESTINOS as $clave => $texto)
                                                            <option value="{{ $clave }}">{{ $texto }}</option>
                                                        @endforeach
                                                    </select>

                                                    <div x-show="x.destino === 'tercero'" x-cloak class="mt-2">
                                                        <label :for="'ter-'+i+'-'+j" class="block text-xs text-gray-500">¿A quién se le entrega?</label>
                                                        <input :id="'ter-'+i+'-'+j" type="text" maxlength="180"
                                                               :name="'lineas['+i+'][conceptos]['+j+'][tercero]'" x-model="x.tercero"
                                                               placeholder="Cooperativa, banco, juzgado…" class="{{ $campo }}">
                                                    </div>

                                                    {{-- ── Anticipos: la resta a la vista ──
                                                         Se ELIGE el anticipo, no se escribe: una referencia a
                                                         mano no impide descontar el mismo dinero otra vez el
                                                         mes que viene. Y se muestra la resta completa —saldo
                                                         antes, cuánto se descuenta ahora, cuánto queda—
                                                         porque decidir «cuánto descontar» sin ver el saldo es
                                                         adivinar. --}}
                                                    <div x-show="x.destino === 'anticipo'" x-cloak class="mt-2">
                                                        <label :for="'ant-'+i+'-'+j" class="block text-xs text-gray-500">¿Cuál adelanto?</label>
                                                        <select :id="'ant-'+i+'-'+j" :name="'lineas['+i+'][conceptos]['+j+'][planilla_anticipo_id]'"
                                                                x-model="x.planilla_anticipo_id" class="{{ $campo }}">
                                                            <option value="">Elegir adelanto…</option>
                                                            <template x-for="a in (anticipos[l.planilla_empleado_id] || [])" :key="a.id">
                                                                {{-- Las opciones llegan después que el valor: sin `selected`, al reabrir quedaba vacío. --}}
                                                                <option :value="a.id" :selected="String(a.id) === String(x.planilla_anticipo_id)" x-text="a.etiqueta"></option>
                                                            </template>
                                                        </select>

                                                        <dl x-show="x.planilla_anticipo_id !== ''" x-cloak
                                                            class="mt-2 grid grid-cols-3 gap-px overflow-hidden rounded border border-violet-200 bg-gray-200 text-center">
                                                            <div class="bg-violet-50 px-2 py-1.5">
                                                                <dt class="text-[0.65rem] uppercase tracking-wide text-violet-700">Saldo pendiente</dt>
                                                                <dd class="text-sm tabular-nums text-violet-800" x-text="m(saldoAnticipo(l, x))"></dd>
                                                            </div>
                                                            <div class="bg-violet-50 px-2 py-1.5">
                                                                <dt class="text-[0.65rem] uppercase tracking-wide text-violet-700">Se descuenta</dt>
                                                                <dd class="text-sm tabular-nums text-violet-800" x-text="m(n(x.importe))"></dd>
                                                            </div>
                                                            <div class="bg-violet-50 px-2 py-1.5">
                                                                <dt class="text-[0.65rem] uppercase tracking-wide text-violet-700">Queda</dt>
                                                                <dd class="text-sm font-semibold tabular-nums"
                                                                    :class="quedaAnticipo(l, x) < 0 ? 'text-red-700' : 'text-violet-800'"
                                                                    x-text="m(quedaAnticipo(l, x))"></dd>
                                                            </div>
                                                        </dl>

                                                        <p x-show="x.planilla_anticipo_id !== '' && quedaAnticipo(l, x) < 0" x-cloak
                                                           class="mt-1 text-xs text-red-700">
                                                            Se está descontando más de lo que queda por recuperar.
                                                        </p>

                                                        <p x-show="(anticipos[l.planilla_empleado_id] || []).length === 0" x-cloak
                                                           class="mt-1 text-xs text-amber-700">
                                                            Esta persona no tiene adelantos con saldo.
                                                            <a href="{{ route('planilla.anticipos') }}" class="underline">Registrar uno</a>.
                                                        </p>
                                                        <input :id="'ref-'+i+'-'+j" type="text" maxlength="180"
                                                               :name="'lineas['+i+'][conceptos]['+j+'][referencia]'" x-model="x.referencia"
                                                               placeholder="Nota (opcional)" class="{{ $campo }} mt-1 text-xs">
                                                    </div>

                                                    <p x-show="x.destino !== ''" x-cloak class="mt-1 text-xs text-gray-500"
                                                       x-text="@js(PlanillaConcepto::DESTINOS_AYUDA)[x.destino] || ''"></p>
                                                </div>
                                            </template>

                                            <div x-show="!x.ley" class="mt-2 flex justify-end">
                                                <button type="button" @click="delConcepto(i, j)" class="{{ $boton }} border-transparent text-red-700 hover:bg-red-50"
                                                        :aria-label="'Quitar ' + (x.concepto || (x.tipo === 'ingreso' ? 'este extra' : 'este descuento'))">
                                                    Quitar
                                                </button>
                                            </div>
                                        </div>
                                    </template>

                                    {{-- En el aguinaldo va un solo monto: si la empresa da más, se sube ese.
                                         La Quincena 25 se paga entera: la ley no deja descontarle nada. --}}
                                    @unless ($q25)
                                    <div class="mt-2 flex flex-wrap gap-2">
                                        @unless ($aguinaldo)
                                            <button type="button" @click="addConcepto(i, 'ingreso')" class="{{ $boton }} border-emerald-300 text-emerald-800 hover:bg-emerald-50">
                                                Agregar extra
                                            </button>
                                        @endunless
                                        <button type="button" @click="addConcepto(i, 'descuento')" class="{{ $boton }} border-rose-300 text-rose-800 hover:bg-rose-50">
                                            Agregar descuento
                                        </button>
                                    </div>
                                    @endunless
                                </div>

                                {{-- ── Nota y quitar ── --}}
                                <div class="mt-4 flex flex-wrap items-end justify-between gap-3">
                                    {{-- En el celular ocupa su renglón y el botón va debajo: con flex-1 se achicaba al lado. --}}
                                    <div class="min-w-0 w-full sm:w-auto sm:flex-1 sm:max-w-md">
                                        <label :for="'nota-'+i" class="block text-xs text-gray-500">Nota {{ $deEsto }} (opcional)</label>
                                        <input :id="'nota-'+i" type="text" :name="'lineas['+i+'][observaciones]'" x-model="l.observaciones"
                                               maxlength="500" class="{{ $campo }} min-h-11 text-xs">
                                    </div>
                                    <button type="button" @click="quitar(i)" class="{{ $boton }} text-gray-600"
                                            :aria-label="'Quitar a ' + l.nombre + ' ' + @js($deEsto)">
                                        Quitar {{ $deEsto }}
                                    </button>
                                </div>
                            </div>
                        </section>
                    </template>
                </div>

                <div x-show="lineas.length === 0" x-cloak class="rounded-lg border border-dashed border-gray-300 bg-white px-4 py-10 text-center">
                    <p class="text-sm text-gray-600">Todavía no hay nadie en esta planilla.</p>
                </div>

                {{-- Agregar personas. Si no queda nadie por agregar NO se muestra un
                     selector vacío: se ofrece la única acción que tiene sentido. --}}
                <div class="rounded-b-lg border border-gray-200 bg-gray-50 p-3 lg:rounded-t-none">
                    <template x-if="disponibles.length > 0">
                        <div class="flex flex-wrap items-end gap-2">
                            <div class="min-w-0 flex-1 sm:max-w-sm">
                                <label for="agregar-persona" class="block text-xs text-gray-500">Agregar a la planilla</label>
                                <select id="agregar-persona" x-model="nuevo" class="{{ $campo }} min-h-11">
                                    <option value="">Elegir persona…</option>
                                    <template x-for="d in disponibles" :key="d.id">
                                        <option :value="d.id" x-text="d.nombre + (d.cargo ? ' · ' + d.cargo : '')"></option>
                                    </template>
                                </select>
                            </div>
                            <button type="button" @click="agregar()" :disabled="nuevo === ''"
                                    class="{{ $boton }} disabled:opacity-50">Agregar</button>
                        </div>
                    </template>

                    <template x-if="disponibles.length === 0">
                        @if ($planilla->esIndemnizacion())
                            <p class="text-sm text-gray-600">
                                Un pago de indemnización es de una sola persona. El de otra se calcula desde su ficha, en Personal.
                            </p>
                        @elseif ($vacaciones)
                            <p class="text-sm text-gray-600">
                                Un pago de vacaciones es de una sola persona. Para pagarle a otra, usá
                                <a href="{{ route('planilla.vacaciones') }}" class="font-medium text-indigo-700 underline">Pagar vacaciones</a>.
                            </p>
                        @else
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <p class="text-sm text-gray-600">Ya están en la planilla todas las personas registradas.</p>
                                <a href="{{ route('personal.empleados') }}" class="{{ $boton }}">Registrar o vincular una persona</a>
                            </div>
                        @endif
                    </template>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3">
                    @if ($aguinaldo)
                        <p class="text-xs text-gray-500">{{ $q25 ? 'La Quincena 25 se paga entera: sin ISSS, AFP, renta ni ningún otro descuento.' : 'En el aguinaldo el sistema no descuenta ISSS, AFP ni renta.' }}</p>
                        {{-- «Guardar sin generar» envía el formulario (no es un enlace): lo que después se
                             imprime ya está guardado. Va primero, así Enter en un campo guarda y no genera. --}}
                        <div class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row">
                            <button type="submit" name="accion" value="guardar" class="{{ $boton }} w-full sm:w-auto">
                                Guardar sin generar
                            </button>
                            <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center rounded-md bg-indigo-600 px-5 text-sm font-semibold text-white hover:bg-indigo-700 sm:w-auto">
                                {{ $q25 ? 'Generar la Quincena 25' : 'Generar el aguinaldo' }}
                            </button>
                        </div>
                    @else
                    <p class="text-xs text-gray-500">
                        ISSS, AFP y renta son una propuesta que se puede corregir; no calcula aporte patronal
                        ni horas extra.
                    </p>
                    <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center rounded-md bg-indigo-600 px-5 text-sm font-semibold text-white hover:bg-indigo-700 sm:w-auto">
                        {{ $vacaciones ? 'Generar el pago' : 'Generar la planilla' }}
                    </button>
                    @endif
                </div>
            </form>

            <datalist id="conceptos-sugeridos">
                @foreach (array_merge(config('planilla.ingresos_sugeridos'), config('planilla.descuentos_sugeridos')) as $s)
                    <option value="{{ $s }}"></option>
                @endforeach
            </datalist>
        </div>
    </div>
</x-app-layout>
