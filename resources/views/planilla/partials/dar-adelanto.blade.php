{{--
    El formulario de «Dar un adelanto». Al elegir la persona dice lo que ya debe, lo que va a deber
    con este y lo que gana por quincena. AVISA, NO FRENA: cuánto prestarle lo decide quien lo da.

    La cuenta del navegador es solo para mostrar; lo que se guarda lo valida el servidor
    (App\Services\Planilla\RegistrarAnticipo).
--}}
@php
    use App\Services\Gastos\Dinero;
@endphp
<form method="POST" class="mt-3 grid gap-4 sm:grid-cols-2"
      :action="'{{ url('planilla/empleados') }}/' + empleado + '/anticipos'"
      x-data="{
          empleado: @js($escrito('empleado')),
          importe: @js($escrito('importe')),
          cuentas: @js($cuentaPorEmpleado),
          enviando: false,
          get quien() { return this.cuentas[this.empleado] ?? null; },
          // «1,250.00» y «1,250» llevan coma de miles; «12,50», de decimales. Como en Preparar.
          centavos() {
              let s = String(this.importe).trim();
              if (s.includes('.') || /^[1-9]\d{0,2}(,\d{3})+$/.test(s)) { s = s.replaceAll(',', ''); }
              s = s.replace(',', '.');
              return /^\d{1,9}(\.\d{1,2})?$/.test(s) ? Math.round(parseFloat(s) * 100) : 0;
          },
          // Al salir del campo queda «1250.00», que es lo que acepta el servidor. Lo que no se entiende, se deja.
          ordenar() { if (this.centavos() > 0) { this.importe = (this.centavos() / 100).toFixed(2); this.$refs.importe.value = this.importe; } },
          monto(c) { return @js(Dinero::conMoneda(0, $moneda)).replace('0.00', (c / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })); },
          deuda() {
              const ya = this.quien.debe > 0 ? 'Ya debe ' + this.monto(this.quien.debe) : 'No debe nada';
              return this.centavos() > 0 ? ya + '; con este va a deber ' + this.monto(this.quien.debe + this.centavos()) + '.' : ya + '.';
          },
          esMucho() { return this.quien.gana !== null && this.centavos() > 0 && this.quien.debe + this.centavos() > this.quien.gana; },
      }"
      @submit="if (enviando) { $event.preventDefault(); } else { ordenar(); enviando = true; }" @pageshow.window="enviando = false">
    @csrf
    <input type="hidden" name="clave" value="{{ $clave }}">
    <input type="hidden" name="moneda" value="{{ $moneda }}">

    <div class="sm:col-span-2">
        <label for="empleado" class="{{ $etiqueta }}">¿A quién?</label>
        <select id="empleado" name="empleado" x-model="empleado" required class="{{ $campo }}">
            <option value="">Elegir persona…</option>
            @foreach ($empleados as $e)
                <option value="{{ $e->id }}">{{ $e->nombre }}</option>
            @endforeach
        </select>
    </div>

    <div>
        <label for="importe" class="{{ $etiqueta }}">¿Cuánto?</label>
        <input id="importe" name="importe" type="text" inputmode="decimal" autocomplete="off" required placeholder="0.00"
               x-ref="importe" x-model="importe" @blur="ordenar()" class="{{ $campo }} text-right tabular-nums">
        <x-input-error :messages="$errors->get('importe')" class="mt-1" />
    </div>
    <div>
        <label for="fecha" class="{{ $etiqueta }}">¿Cuándo se le entregó?</label>
        <input id="fecha" name="fecha" type="date" value="{{ $escrito('fecha', \App\Support\HoraNegocio::fechaHoy()) }}" max="{{ \App\Support\HoraNegocio::fechaHoy() }}" required class="{{ $campo }}">
        <x-input-error :messages="$errors->get('fecha')" class="mt-1" />
    </div>

    {{-- El lector de pantalla lo lee al cambiar de persona o de monto. --}}
    <div role="status" class="sm:col-span-2">
        <template x-if="quien">
            <div class="rounded-md border px-3 py-2 text-sm" :class="esMucho() ? 'border-amber-300 bg-amber-50 text-amber-800' : 'border-gray-200 bg-gray-50 text-gray-700'">
                <p class="font-medium tabular-nums" x-text="deuda()"></p>
                <p x-show="quien.gana !== null" class="tabular-nums"><span x-text="'Gana ' + monto(quien.gana ?? 0) + ' por quincena.'"></span> <span x-show="esMucho()">Con este, debe más de lo que gana en una.</span></p>
            </div>
        </template>
    </div>

    @if ($conGastos)
        {{-- El vínculo con el pago REAL cuando existe. Es único: ese pago no puede quedar como
             dos adelantos distintos. Con Gastos apagado no hay pagos que ofrecer. --}}
        <div class="sm:col-span-2" x-data="{ candidatos: @js($candidatosPorEmpleado), elegido: @js($escrito('pago_id')) }">
            <label for="pago_id" class="{{ $etiqueta }}">¿Salió por un pago ya registrado?</label>
            <select id="pago_id" name="pago_id" class="{{ $campo }}">
                <option value="">No, se entregó fuera del sistema</option>
                <template x-for="p in candidatos[empleado] || []" :key="p.id">
                    <option :value="p.id" :selected="String(p.id) === elegido" x-text="'Pago #' + p.id + ' · ' + p.fecha.split('-').reverse().join('/') + ' · ' + p.moneda + ' ' + p.importe"></option>
                </template>
            </select>
            <p class="mt-1 text-xs text-gray-500">Enlazarlo es mejor: deja el adelanto atado al dinero que de verdad salió.</p>
            <x-input-error :messages="$errors->get('pago_id')" class="mt-1" />
        </div>
    @endif

    <div>
        <label for="referencia" class="{{ $etiqueta }}">Referencia (opcional)</label>
        <input id="referencia" name="referencia" type="text" maxlength="180" value="{{ $escrito('referencia') }}" placeholder="Recibo 148, vale firmado…" class="{{ $campo }}">
        <x-input-error :messages="$errors->get('referencia')" class="mt-1" />
    </div>
    <div>
        <label for="descripcion" class="{{ $etiqueta }}">Nota (opcional)</label>
        <input id="descripcion" name="descripcion" type="text" maxlength="250" value="{{ $escrito('descripcion') }}" class="{{ $campo }}">
        <x-input-error :messages="$errors->get('descripcion')" class="mt-1" />
    </div>

    <div class="flex flex-col gap-3 border-t border-gray-100 pt-4 sm:col-span-2 sm:flex-row sm:justify-end">
        <button type="button" @click="dando = false" class="{{ $secundario }}">Cancelar</button>
        <button type="submit" :disabled="enviando" class="{{ $principal }} disabled:opacity-50">Registrar el adelanto</button>
    </div>
</form>
