# Guía de pantallas

**Estado:** aprobada por Melqui el 03/11/2026, con las tres decisiones de la sección 4. Revisión hecha el 03/11/2026 sobre `master` en `8e3a908`.

Para Melqui el sistema es una sola aplicación, pero cada módulo se hizo en otro momento y quedó a su manera. Esta guía fija **una sola forma** para cada cosa que se repite en las pantallas. Cada forma se tomó de la mejor versión que **ya existe** en el sistema; no se inventó nada de cero.

Reglas para aplicarla:

- Se aplica módulo por módulo, en PR chicos (ver la [sección 3](#3-plan-por-pr)). Ninguno cambia lo que hace una pantalla, solo cómo se ve y cómo se dice.
- Si una pantalla tiene un motivo real para ser distinta (por ejemplo, Gastos maneja varias monedas), se deja como está y se anota el motivo en la vista.
- Código nuevo: seguir esta guía desde ya.

---

## 1. Lo que se encontró

Números contados en las 337 vistas de `resources/views`.

| Tema | Qué pasa hoy | Dónde |
|---|---|---|
| **Idioma** | `APP_LOCALE=en` y no existe `lang/es`. La paginación dice «Showing 1 to 15 of 80 results» y «Next». Los errores de validación sin mensaje propio salen en inglés. Los meses salen en inglés: el inicio dice «Tuesday 03 de November de 2026» y Rutas, «03 Nov 2026». | Todo el sistema. Cobros, Planilla y Gastos ya lo esquivan cada uno por su lado (`->locale('es')` y un calendario propio). |
| **Botón principal** | 60 combinaciones distintas de clases para el mismo botón índigo. `x-primary-button` existe, pero es gris oscuro y en MAYÚSCULAS (viene de Breeze), y solo lo usan 33 vistas. | Todos |
| **Colores de botón** | El color no dice nada: «Agregar» es ámbar en una pantalla y gris en otra; «Terminar ruta» es verde y gris; «Buscar» es rosa y gris; «Imprimir» y «Descargar Excel» son verdes. | Facturación, PPQ, Rutas, Exportaciones |
| **Guardar y Cancelar** | Dos órdenes: Planta pone Cancelar a la izquierda y Guardar a la derecha; Facturación, Clientes, Productos, Ajustes, Usuarios y Asistencia ponen Guardar primero y Cancelar como enlace de texto. Gastos mezcla los dos. | Todos |
| **Encabezado** | El título es `h1` en Gastos y Planilla y `h2` en el resto (la página queda sin `h1`). 36 encabezados con botón no se acomodan en el celular (sin `flex-wrap`). | Planta (15), Rutas (10), Exportaciones, PPQ, Clientes, Productos, Usuarios, Personal |
| **Volver** | 25 textos distintos («Volver», «← Volver al listado», «Volver a Cobros»…). En Facturación está abajo; en Gastos, Rutas, PPQ y Cobros, arriba. | Todos |
| **Mensajes de éxito y error** | 4 componentes que hacen lo mismo (`x-asistencia.avisos`, `x-planta.avisos`, `x-rutas.avisos`, `x-gastos-aviso`) y además el mensaje escrito a mano en 30+ vistas. Tres nombres de sesión para lo mismo: `status`, `gastos.aviso`, `planilla.aviso`. El error es rojo en casi todo y rosa en la ficha de Facturación. Solo Gastos y Planilla avisan al lector de pantalla (`role="status"`). | Todos |
| **Errores de formulario** | Tres formas: `x-input-error`, `@error` escrito a mano y el componente `x-configuracion.campo`. Algunas pantallas muestran además un resumen arriba («Revisá estos datos. No se guardó nada.»), otras no. | Todos |
| **Obligatorio u opcional** | Planta marca con `*` lo obligatorio; Facturación, Gastos, PPQ, Clientes y Rutas marcan «(opcional)» lo que no lo es; el resto no marca nada. | Todos |
| **Trato** | Gastos, Planilla y Rutas tratan de «vos» («Revisá», «Elegí»); Planta y Ajustes de «usted» («Seleccione», «Cree el primero»); Facturación usa los dos. | Todos |
| **Tarjetas** | Tres estilos de caja: sombra (`shadow sm:rounded-lg`, 41 vistas), borde (`border border-gray-200`, Gastos y Planilla) y anillo (`ring-1 rounded-xl`, Planta y Rutas). | Todos |
| **Filtros** | El botón «Filtrar» es gris oscuro en unas pantallas e índigo en otras. «Limpiar» solo aparece en algunas. Contingencia tiene tres paginaciones en la misma pantalla sin `withQueryString()`: al cambiar de página en una, las otras vuelven a la primera. | Facturación, Planta, PPQ, Exportaciones |
| **Sin resultados** | Cada lista lo dice a su manera; casi ninguna distingue «todavía no hay nada» de «nada coincide con el filtro». | Todos |
| **Fechas** | La forma común es `d/m/Y` (119 veces) y `d/m/Y H:i` (60). Gastos muestra `2026-11-03` en 9 lugares. Rutas muestra «03 Nov 2026» (sale en inglés por el idioma). | Gastos, Rutas |
| **Montos** | `$1,234.56` escrito a mano con `number_format` en 136 lugares; Gastos y Planilla usan `Dinero::mostrar` con el código de moneda delante («USD 1,234.56»). Hay dos clases `Dinero` (`App\Support` y `App\Services\Gastos`). | Todos |
| **Modo oscuro** | Conviven dos sistemas: clases `dark:` con los tonos `ink`/`paper` que solo existen en `tailwind.config.js` (Planta, Rutas, Asistencia, componentes) y los arreglos globales de `app.css` para la paleta gris (el resto). Faltan arreglos para tonos que sí se usan: `text-amber-900` (15 vistas), `text-red-800` (13), `text-blue-800` (9), `border-indigo-200` (9), `text-emerald-700` (8), `text-slate-*`, `text-purple-700`, `bg-purple-50`. Esos textos quedan oscuros sobre fondo oscuro. | Facturación, Gastos, Planilla, PPQ, Ajustes |
| **Celular** | Gastos, Planilla y Rutas tienen botones y campos de 44 px (`min-h-11`) y lista en tarjetas en el celular. El resto tiene botones de 36 px y tablas que se corren de lado. | Todos menos Gastos, Planilla y Rutas |
| **Etiquetas de estado** | Seis componentes que dibujan la misma pastilla de color: `x-planta.badge`, `x-rutas.estado-badge`, `x-estado-dte-badge`, `x-configuracion.badge`, `x-asistencia.estado` y `x-planta.toggle-activo` (estos dos últimos son el mismo botón Activo/Inactivo). | Planta, Rutas, Facturación, Ajustes, Asistencia |
| **Confirmaciones** | `confirm()` del navegador en 40 lugares, `x-modal` en Cobros y Perfil, y pantallas propias de confirmación para Hacienda. Está bien que haya niveles; falta decir cuándo va cada uno. | Todos |

---

## 2. La forma única

### Idioma y trato

- Todo en castellano, también lo que escribe Laravel: paginación, errores de validación, nombres de meses y días.
- Trato de **vos** (Gastos, Planilla y Rutas, que son las pantallas más nuevas y como habla la oficina): «Revisá», «Elegí», «Guardá». *Decidido por Melqui.*
- Frases cortas que digan qué pasó y qué hacer. Sin palabras técnicas («dry-run», «mock», «payload») en lo que ve la oficina.

### Encabezado de la pantalla

Tomado de Gastos.

```blade
<x-slot name="header">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-xl font-semibold leading-tight text-gray-800">Insumos</h1>
        {{-- acciones: como mucho un botón principal y un «Volver» --}}
    </div>
</x-slot>
```

- Un solo `h1` por pantalla, en el encabezado.
- Las acciones de la pantalla («Nuevo insumo», «Volver a…») van a la derecha del título y bajan solas en el celular.

### Barra lateral

- Los grupos se arman con `x-sidebar-group` y sus opciones con `x-sidebar-link`.
- **Los títulos de grupo de la barra van en una línea, cortos**: una o dos palabras («Seguimiento», «Contabilidad», «Ventas y facturación» es el máximo). Un título partido en dos se lee como dos grupos. *Pedido de Melqui, 10/11/2026.*
- Si alguno no entra, el componente lo corta con «…» y el texto completo queda al pasar el mouse; eso es un aviso de que hay que acortarlo, no una forma de usarlo.
- La opción de adentro no repite la palabra del grupo: grupo «Seguimiento», opción «Facturas por cobrar».

### Botones

Tomado de Gastos y Planilla (botones de 44 px, que se tocan bien con el dedo). Las clases viven **solo** en los componentes `x-primary-button`, `x-secondary-button` y `x-danger-button`, que ya existen; se cambia cómo se ven, no se crean otros.

| Tipo | Para qué | Aspecto |
|---|---|---|
| **Principal** | La acción que se viene a hacer. **Una sola por pantalla o formulario.** | Índigo: `inline-flex min-h-11 items-center justify-center rounded-md bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-700` |
| **Secundario** | Cancelar, Volver, Filtrar, Imprimir, Descargar. | Blanco con borde: `inline-flex min-h-11 items-center justify-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50` |
| **Peligro** | Eliminar, Anular, Invalidar, Revertir. | Rojo: igual que el principal con `bg-red-600 hover:bg-red-700` |
| **Terminar** | Solo para cerrar algo que salió bien en Rutas: «Entregado» (el cierre de día y «Terminar ruta» de las salidas de antes se retiraron el 11/11/2026). Quién lo entregó se elige en la misma tarjeta del CCF con pastillas, una por persona que va en la salida. En «Por entregar» (12/11/2026) viene elegido el que tiene el celular y «cambiar» abre una pastilla por vendedor activo; en la sala con albarán el botón verde es «Anotar quién lo entregó». | Verde: igual que el principal con `bg-green-600 hover:bg-green-700` |

- Sin mayúsculas sostenidas: «Guardar insumo», no «GUARDAR INSUMO».
- El ámbar, el celeste y el rosa son para avisos y etiquetas, **nunca** para botones.
- Texto del principal: verbo + qué. «Guardar insumo», «Registrar pago», «Emitir factura». En una edición, «Guardar cambios».
- Texto de cancelar: siempre «Cancelar». Lleva a donde se estaba antes (la lista o la ficha) y no borra nada.
- Las acciones en una fila de tabla son enlaces de texto índigo («Editar», «Ver»), no botones.

**Lugar.** Tomado de Planta y del diálogo de `x-modal`: al pie del formulario, separados por una línea, alineados a la derecha, **Cancelar a la izquierda y el principal a la derecha**. En el celular quedan uno arriba del otro, a todo el ancho, en el mismo orden: Cancelar arriba y el principal abajo. No se usa `flex-col-reverse` ni `order-*`: el CSS de producción no se compila en el servidor y esas clases no están, así que los botones quedaban en fila.

```blade
<div class="flex flex-col gap-3 border-t border-gray-100 pt-4 sm:flex-row sm:justify-end">
    <x-secondary-button :href="route('planta.insumos.index')">Cancelar</x-secondary-button>
    <x-primary-button>Guardar insumo</x-primary-button>
</div>
```

(`x-secondary-button` hoy es solo `<button>`; para usarlo como enlace se le agrega `href` en el PR de piezas comunes.)

### Formularios

Tomado de `x-configuracion.campo`, que ya junta etiqueta, ayuda y error en un solo lugar; se mueve a `x-campo` para que lo use todo el sistema.

- Etiqueta arriba del campo: `block text-sm font-medium text-gray-700`.
- Ayuda debajo, en gris chico: `mt-1 text-xs text-gray-500`.
- Error debajo del campo, en rojo: `mt-1 text-sm text-red-600`. Siempre junto a su campo.
- Si hay errores, además un resumen arriba del formulario (de Gastos): «Revisá estos datos. No se guardó nada.» con la lista, `role="alert"`.
- Se marca lo **opcional** con «(opcional)» en la etiqueta; lo obligatorio no lleva marca pero sí el atributo `required`. (Es lo que hacen Facturación, Gastos, PPQ, Clientes y Rutas. Planta deja el `*`.)
- Al volver de un error, los campos conservan lo escrito (`old()`). Los archivos no se pueden conservar: se avisa que hay que elegirlos de nuevo (como hace Gastos).
- Campos de 44 px de alto (`min-h-11`) en las pantallas que se usan en el celular.

**Buscar mientras se escribe.** Tomado de Sacar pedido (12/11/2026). Es un formulario `GET` común con su botón «Buscar», que anda sin JavaScript; encima, Alpine escrito en la vista (sin bundle nuevo) muestra la lista debajo del campo desde 2 letras, con una espera corta entre teclas. La lista sale de una ruta JSON con el mismo permiso de la pantalla, `throttle`, un tope de resultados y solo los campos que se muestran. Las filas son enlaces de 44 px; la flecha abajo entra en la lista, las flechas se mueven y Escape vuelve al campo; un `role="status"` dice cuántas hay. Si no hay ninguna, se dice y se ofrece lo que la pantalla ofrece para ese caso. Si la consulta falla, se avisa que se toque «Buscar».

**Elegir varios registros.** Tomado de Configuración › Rutas, «Salas donde no se sacan pedidos» (12/11/2026). Un `fieldset` con su `legend` y casillas de 44 px con el nombre (y el código y el cliente en gris), dentro de una caja con borde y scroll (`max-h-64 overflow-y-auto`); arriba, un campo «Buscar sala» que filtra con Alpine escrito en la vista. Va una casilla oculta vacía con el mismo nombre para que desmarcarlas todas llegue como «ninguna». El servidor vuelve a exigir que cada registro exista y esté activo; la confirmación muestra los nombres, no los números.

### Confirmaciones

Tres niveles, según lo que se pierde si uno se equivoca:

1. **Se puede deshacer o no importa** (guardar, filtrar, marcar leído): sin confirmación.
2. **Borra o anula algo interno** (eliminar sala, quitar huella, eliminar correlativo): `confirm()` del navegador con pregunta y consecuencia: «¿Eliminar esta sala? No se puede deshacer.»
3. **Toca a Hacienda, dinero o a otra persona** (emitir en producción, invalidar, transmitir): bloque de confirmación en la propia pantalla, como `x-dte.confirmacion-produccion` y `x-configuracion.confirmacion-n2`, que dice qué va a pasar con los datos del caso.

### Mensajes de éxito y de error

Tomado de `x-rutas.avisos` (éxito, error y errores de validación en un solo componente) más lo que agregó Gastos para el lector de pantalla.

- Un solo componente `x-avisos`, que reemplaza a los cuatro de hoy y a los escritos a mano.
- Tres claves de sesión y nada más: `status` para éxito, `error` para fallas y `espera` para lo que no falló pero todavía no se hizo. `gastos.aviso` y `planilla.aviso` pasan a `status`.
- Éxito: caja verde `rounded-md border border-green-200 bg-green-50 p-3 text-sm text-green-700` con `role="status"`.
- Error: caja roja (no rosa) igual, con `role="alert"`.
- Espera (25/11/2026): caja ámbar `rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800` con `role="status"`. Va cuando algo **no falló pero todavía no se hizo** y hay que esperar o reintentar: «Ya hay un respaldo en curso; esperá unos minutos y recargá la página.». No es un error (rojo) ni un éxito (verde): el verde diría que se hizo y el rojo, que algo anda mal. Lo que falta configurar no es un aviso: se dice con la etiqueta ámbar de la pantalla. Hoy la dibujan el marco de Configuración y «Preparar emisión real».
- Va arriba del contenido, debajo del encabezado. Al final se dibuja una sola vez desde el layout, así ninguna pantalla puede perder un mensaje.
- **Versión nueva** (30/11/2026): al volver a la app del teléfono, si hubo una subida, la página se recarga sola. Si la persona había tocado algo sin mandar, no se recarga: arriba, fijo encima de todo, va el aviso ámbar de «espera» en franja (`border-b` en vez de caja), sobre fondo blanco para que en oscuro no se transparente, con «Hay una versión nueva: tocá para actualizar» y el botón principal «Actualizar» de 44 px, en `role="status"`. Sin `alert()` ni `confirm()`. Lo dibuja solo `layouts.partials.version-nueva`, que incluyen `layouts/app` y `layouts/vendedor` junto con su `<meta name="app-version">`; todo layout nuevo con sesión los incluye también.
- Texto: qué pasó, en pasado y con el dato que importa. «Pago de $120.00 registrado.», «No se pudo emitir: Hacienda no respondió. Probá de nuevo en unos minutos.»

### Listas y tablas

Tomado de Planta (tabla, filtros y «Limpiar») y de Gastos (lista en tarjetas en el celular).

- **Caja:** `rounded-lg border border-gray-200 bg-white` (la de Gastos y Planilla). El modo oscuro lo resuelve `app.css`; no hacen falta clases `dark:`.
- **Filtros:** formulario `GET` arriba de la tabla, etiquetas chicas, botón secundario «Filtrar» y enlace «Limpiar» que aparece solo si hay algún filtro puesto.
- **Encabezado de la tabla:** `bg-gray-50 text-left text-xs font-medium uppercase tracking-wide text-gray-500`.
- **Números y montos** alineados a la derecha con `tabular-nums`. La columna de acciones va última, a la derecha, y se llama «Acciones».
- **Pocas opciones en el celular:** en Rutas, en lugar del formulario, pastillas que son enlaces (`?ver=`): «Faltan 3 · Entregados 5 · Todos 8», la elegida en índigo y con `aria-current="page"`. Si la elegida no tiene nada, se dice y se ofrece «Ver todos».
- **Paginación:** `->paginate()->withQueryString()` en el controlador, para no perder los filtros al cambiar de página, y `{{ $lista->links() }}` al pie de la caja (`border-t border-gray-100 px-4 py-3`).
- **Sin resultados:** una sola fila, centrada, `py-10 text-center text-gray-500`, con dos textos distintos:
  - sin filtros: «Todavía no hay insumos.» + enlace «Registrar el primero» si tiene permiso;
  - con filtros: «Nada coincide con estos filtros.» + enlace «Limpiar filtros».
- **Celular:** en las pantallas que se usan en ruta o en el celular (Rutas, Cobros, Gastos), la tabla se cambia por una lista de tarjetas (`sm:hidden` / `hidden sm:block`). En las de oficina alcanza con que la tabla se corra de lado (`overflow-x-auto`).
- **Facturación, Seguimiento y Contabilidad en el celular** (pedido de Melqui, 12/11/2026: «son un montón de tablas que no salen completas»). Debajo de `md` ninguna tabla se corre de lado a 375 px; desde `md` la tabla queda exactamente como antes. Dos formas, según la tabla:
  - **Tarjetas aparte** cuando la fila no tiene formularios con JavaScript: una `<ul class="md:hidden">` con una tarjeta por fila, debajo de la tabla, y la tabla dentro de `hidden md:block` (o `hidden md:table`). Arriba lo principal (número o nombre y cliente), debajo fecha, estado y monto, y al pie las acciones como botones de 44 px (`min-h-11`), las mismas y con los mismos permisos que la fila.
  - **Filas apiladas** cuando la fila tiene formularios o Alpine que no se pueden duplicar (el editor del CCF, el catálogo de la NC, la selección de «Crear PPQ», el buscador de salas): la misma tabla con `block md:table`, `hidden md:table-header-group`, `block md:table-row-group` y cada fila `grid grid-cols-2 md:table-row` (las celdas anchas con `col-span-2`, las que sobran con `hidden md:table-cell`). En el celular cada dato lleva su nombre encima con `<span class="md:hidden block text-xs text-gray-500">`. Sin `table-footer-group`: el pie usa `block md:table-row-group`.
  - Lo que el CSS de producción no tiene y no se usa: `md:flex`, `md:min-h-0`, `md:py-*`, `md:px-*`, `md:text-left`, `md:text-center`, `md:table-footer-group`, `basis-full`. Para volver al alto de siempre se usa `sm:min-h-0`.
- **Filtros plegables en el celular:** el formulario de filtros va dentro de `<x-filtros-celular :activos="n" id="filtros-…">`. Debajo de `md` queda detrás de un botón «Filtros» de 44 px con un numerito si hay filtros puestos; desde `md` se ve abierto, como siempre. El formulario de adentro no cambia. Las pastillas de pocas opciones (meses, rangos, estados) quedan a la vista.

### Pestañas

Tomado de Gastos. Para las partes de una misma pantalla (Gastos por estado; el tablero de Rutas: Resumen, Viajes, Mapa y Ventas; Clientes de Rutas: Clientes y Todos los pedidos).

- Una fila de enlaces dentro de un `<nav>` con `aria-label`: `flex flex-wrap gap-1 border-b border-gray-200`.
- Cada pestaña: `inline-flex min-h-11 items-center rounded-t-md px-3 text-sm`. La elegida lleva `border-b-2 border-indigo-600 font-semibold text-indigo-700` y `aria-current="page"`; las otras, `text-gray-600 hover:text-gray-900`.
- Si una pestaña pide un permiso, sin él no se dibuja. La ruta igual lleva su candado.

### Menú del celular del vendedor

Del flujo único de Rutas (10/11/2026). Las pantallas del vendedor no llevan barra lateral: arriba va una fila de pastillas con sus pantallas, siempre en este orden: **Inicio**, **Sacar pedido**, **Por entregar** y, desde el 28/11/2026, **Clientes** (con `rutas.pedidos.ver`).

- Un `<nav>` con `aria-label` y `grid gap-2`: con tres pastillas, `grid-cols-3`; con cuatro, `grid-cols-2 sm:grid-cols-4` (dos filas de dos en el celular, una fila desde `sm`). Cada pastilla: `inline-flex min-h-11 items-center justify-center whitespace-nowrap rounded-full px-2 text-sm font-medium`. La elegida va en índigo (`bg-indigo-600 text-white`) y con `aria-current="page"`.
- Cada título entra en una línea en el celular más angosto (375 px). Un título nuevo que no entre no se agrega: se busca uno más corto.
- En la barra lateral de la oficina el orden es Pedidos y entregas (solo para quien la ve, desde el 26/11/2026), Tablero y Clientes, y al final **una sola** entrada, «Menú del vendedor», que abre el Inicio del celular (a quien solo puede mirar, «Por entregar»). Las tres pantallas no se repiten en la barra. *Pedido de Melqui, 11/11/2026.* Desde el 28/11/2026 Ventas es pestaña del Tablero, Zonas y Todos los viajes se abren desde el Tablero (y lo dejan resaltado), y «Pedidos» es «Clientes», con «Todos los pedidos» como pestaña.
- Quien entra sin ficha de vendedor no queda en una pantalla vacía: se le dice «Tu usuario no es vendedor» y se le ofrece «Por entregar».
- **Instalar como app** (13/11/2026): en Android, abrir el sistema en Chrome, tocar los tres puntos y «Instalar app» (o «Agregar a pantalla principal»); en iPhone, abrirlo en Safari, tocar Compartir y «Agregar a inicio». Queda con el logo y abre sin la barra del navegador. Todo layout nuevo incluye `layouts.partials.instalar-app` en el `<head>`.

### Las palabras de Rutas

De la revisión del 11/11/2026. En todo Rutas, y en Pedidos y Facturación cuando nombran lo mismo:

- **Zona** es lo que antes se llamaba ruta (el catálogo). Sin zona se dice «Sin zona». En el mapa, el departamento o distrito es el **lugar**. No hay selector de nivel: tocar un departamento entra a sus distritos y «‹ Todo el país» vuelve.
- Una sala está **atrasada** (ya pasó su fecha de visita) o **por visitar** (le toca en estos días). No se dice «le toca» ni «dónde falta»: la vista se llama «A dónde ir».
- **Viaje** es lo que antes se llamaba salida. El enlace dice «Ver viaje». «Salida» queda solo para las armadas a mano de antes del 10/11/2026.
- El viaje está **Abierto** o **Cerrado** (o Cancelado). No se mezcla con «en curso», «finalizada» ni «en camino». Sale de `SalidaRuta::estadoLegible()`.
- **Sugerido** es solo la hoja que firma el gerente de la sala. La pantalla del celular se llama «Pedido de <sala>».
- Las fechas de un viaje van como todas: `dd/mm/aaaa`, y un rango, «14/08/2026 al 16/08/2026».

### Mapas y gráficos

Tomado del mapa de ventas de Rutas (09/11/2026; segunda versión del 11/11/2026, aprobada por Melqui sobre una maqueta).

- Los colores propios del dibujo (rampas, rayado, leyenda) van como variables en un bloque `<style>` de la vista, con sus tonos para la clase `dark` de `<html>`. Lo demás (cajas, textos, botones) usa las clases de siempre.
- **El color dice lo mismo en claro y en oscuro:** el que más tiene es el tono más fuerte en los dos temas. El cero va en gris, con su rótulo («$0 este mes»); donde no hay datos, rayado («Sin salas»). Ningún color del dibujo es igual al fondo, y los bordes entre lugares se ven.
- Cuando el color es un estado y no una cantidad, pocos colores con nombre (rojo: hay salas atrasadas; amarillo: solo por visitar; gris: al día), nunca una escala que haya que descifrar. El número va escrito encima.
- **Las cifras van sobre el dibujo** (nombre y monto corto), sin encimarse: si no entra el nombre, queda la cifra; lo que no entra está en la lista.
- **Al lado del dibujo (abajo en el celular), una lista que dice lo mismo en palabras**, ya ordenada («1. La Libertad · $1,548.75 · 26 salas · compraron 10»). La tabla completa queda plegada debajo, con encabezados cortos: sirve sin el dibujo y con lector de pantalla. Como la lista ya hace de tarjetas, esa tabla no se cambia por tarjetas en el celular.
- La leyenda va debajo del dibujo, no encima: no tapa el mapa.
- **En el celular el dibujo no atrapa el dedo:** sin `touch-action: none` ni arrastre; deslizar sobre el mapa mueve la página. Para ver el detalle se toca un lugar y el mapa se acerca solo.
- Pocos controles: la vista, el mes y la zona. No se agrega un selector si tocar el dibujo alcanza.
- Las librerías van como archivo en `public/vendor/<nombre>/` con su licencia, no por CDN: así andan en contingencia y sin internet.

### Fichas y detalles

Tomado de las fichas de Gastos y Rutas.

- En el encabezado: título con lo que identifica la cosa («Factura 00000123», «Ruta Oriente») y, a la derecha, «Volver a <lugar>» como botón secundario. Nunca solo «Volver».
- Arriba de todo: la etiqueta de estado y los avisos.
- Primero los datos que se buscan al abrir la ficha (quién, cuánto, cuándo, estado); después el detalle (líneas, movimientos); al final el historial y los datos técnicos.
- Datos en lista de pares `dt`/`dd`: la etiqueta en gris chico arriba y el valor debajo.
- Las acciones de la ficha (Editar, Anular, Imprimir) van juntas, en una sola barra arriba del detalle, con las reglas de los botones.

### Fechas y montos

- **Fecha:** `d/m/Y` → `03/11/2026`. **Con hora:** `d/m/Y H:i` → `03/11/2026 14:05`. Los segundos solo en Auditoría.
- En listas del celular se puede usar la fecha corta `d/m` o «hoy»/«ayer».
- Los campos de fecha (`<input type="date">`) siguen usando `Y-m-d` por dentro; eso no se ve.
- **Monto:** `$1,234.56`, siempre con dos decimales, alineado a la derecha.
- Si el monto no es en dólares, va el código de moneda delante: `EUR 1,234.56`. Es el único caso donde Gastos sigue distinto, porque maneja varias monedas.
- Una sola función para mostrar montos (`App\Support\Dinero`), en vez de `number_format` escrito en cada vista.

### Modo claro y oscuro

- En las vistas se usan **solo** los colores normales de Tailwind (gris, índigo, verde, ámbar, rojo, celeste). `app.css` los pasa al tono oscuro.
- Los tonos `ink` y `paper` de `tailwind.config.js` quedan **solo** para la barra superior, la barra lateral y los componentes compartidos.
- Todo color que se use en una vista tiene que tener su arreglo en `app.css`. Hoy faltan los de la tabla de la sección 1; se agregan en un PR.
- Las clases `dark:` que ya existen en Planta, Rutas y Asistencia se van quitando cuando se toque cada pantalla; no se hace un PR solo para eso.
- Cada PR de pantallas se revisa en claro, en oscuro y con el ancho de un celular.

### Etiquetas de estado

- Un solo componente `x-insignia` (sale de `x-planta.badge`) que recibe el color que da el enum: `x-rutas.estado-badge`, `x-estado-dte-badge` y `x-configuracion.badge` lo usan por dentro.
- `x-planta.toggle-activo` se reemplaza por `x-asistencia.estado`, que ya hace lo mismo y además recibe el permiso; pasa a llamarse `x-estado-activo`.
- Colores con significado: verde = listo/activo, ámbar = falta algo, rojo = rechazado/error, gris = inactivo/borrador, índigo/azul = en proceso.
- **«De Claude»** (22/12/2026) no es un estado: dice de dónde salió el borrador. Va en celeste (`bg-sky-100 text-sky-700`) junto al tipo de documento, no en la columna de estado.

### Pantalla táctil (Pedidos)

Para la pantalla de la PC de pedidos (`/fabrica/pedidos`), que se usa de pie, con el dedo o con el mouse de una laptop. Agregado el 09/11/2026.

- **Nombre** (12/11/2026): en todo lo que se ve, esa PC se llama «Pedidos» (el rol, el área, el menú, la hoja impresa y «Llegó de pedidos» en Facturación). La producción de verdad vendrá después con su propio rol. Las claves internas no cambian: el rol y el área `fabrica`, el permiso `fabrica.pedidos.mandar` y las rutas `/fabrica/...`.

- **Pantalla completa** (12/11/2026): sin la barra lateral ni el menú del sistema (`<x-app-layout :pantalla-completa="true">`). Arriba solo la empresa, la persona y «Salir»; quien ve más que Pedidos tiene además «Volver al sistema». La lista es de nombres en botones grandes; al tocar uno se abre el pedido, con una fila arriba para pasar a otro pedido o volver a «Todos».
- **Monitor** (15/11/2026): lista y pedido abierto usan `max-w-full`; la lista conserva cuatro columnas (`lg:grid-cols-4`) y «Hechos hoy», dos. Datos de la sala en línea con `flex flex-wrap`; desde `lg`, cada producto usa `lg:flex lg:flex-wrap`, nombre y «Pidió» juntos y controles con `shrink-0`. Sin código de producto (sí en la hoja impresa). Desde `xl`, dos columnas (`xl:grid-cols-2`). Producto con `px-4 py-2 sm:px-5`, sin padding vertical responsive que lo sobrescriba; errores y «Por qué no va» debajo con `w-full`. Así 12 productos caben en 1366×768 hasta la barra de envío; nombres largos, notas o motivos pueden ocupar más. Debajo de `lg`, controles debajo del nombre. Se conservan botones de 48 px y cantidad `text-2xl`. Solo clases existentes en el CSS de producción.
- **Botón principal:** `min-h-12 py-5 text-xl font-bold rounded-xl`, índigo («Imprimir y mandar»). En la barra de la hoja, «Imprimir sin mandar» tiene el mismo tamaño pero blanco con borde (30/11/2026); el índigo lleva `border border-transparent` para medir lo mismo.
- **Secundarios:** `min-h-12 py-4 text-lg font-semibold rounded-xl`, blancos con borde («Dejar para después», «Deshacer», «Corregir», «Imprimir de nuevo»).
- **Peligro** (13/11/2026): igual que un secundario pero rojo (`bg-red-600 hover:bg-red-700`, texto blanco). Es «No mandar nada de este pedido» («No mandar lo que falta» si ya salió una parte), que va aparte, debajo de la barra de «Dejar para después» e «Imprimir y mandar», para no tocarlo sin querer. Abre un diálogo (`x-modal`, con `role="dialog"`) que pregunta por qué, con motivos para tocar («No hay producto», «El cliente canceló», «Pedido repetido») u «Otro» con texto, Cancelar a la izquierda y «Sí, no mandar nada» en rojo a la derecha. Sin motivo no deja, tampoco en el servidor. El motivo queda en la auditoría y se ve en «Hechos hoy» y en el correo diario. Por dentro el estado sigue siendo «No se trae».
- **Fila de otros pedidos** (15/11/2026): botones con `min-h-12 py-2` para compactar sin perder los 48 px táctiles; el resto de secundarios conserva `py-4`. Un solo renglón en todo tamaño. «Todos» queda fijo al principio y los demás (los que se están armando primero) se deslizan de lado en su propia caja (`overflow-x-auto` con `min-w-0`), sin que la página se corra.
- **Cantidad:** `text-2xl font-bold tabular-nums`, alineada a la derecha.
- Sin texto con prefijo de pantalla: el botón dice lo que hace.
- Lo que se puede deshacer no se confirma: sale el aviso con un botón «Deshacer».
- `confirm()` solo para «Deshacer» o «Corregir» un envío y para «Borrar lo marcado». «No mandar…» usa su diálogo con motivo, no `confirm()`, y se deshace igual desde la lista. «Corregir» (12/11/2026) anula el envío del día y abre el pedido con lo que llevaba ya marcado; la hoja del envío nuevo dice arriba «Corrige al envío N.º X».
- La lista se recarga sola cuando nadie la usa (dedo, mouse, rueda o teclado); la hoja que se está llenando, nunca (guarda sola). Cada recarga renueva la sesión: para quien ve más que Pedidos, deja de recargarse antes de que la sesión venza por inactividad.
- **La caja armada que todavía no sale** (24/11/2026; barra del 30/11/2026): la barra fija de la hoja lleva «Dejar para después» aparte, como secundario, y los dos de imprimir juntos, del mismo tamaño y con la misma importancia: «Imprimir sin mandar» (blanco con borde) e «Imprimir y mandar» (índigo). En la computadora y la tableta van a la derecha; en el celular, lado a lado (`grid grid-cols-2`) debajo de «Dejar para después», en la misma barra fija, sin tapar media pantalla. «Imprimir sin mandar» deja el pedido en «Terminados» y abre la «Orden para la caja» (ver «Documentos impresos»), que no manda nada y se saca las veces que haga falta. «Listo para salir», que lo dejaba ahí sin papel, ya no está. Con la caja en «Terminados», arriba, junto a la etiqueta gris «Terminado», sale «Quitar de «Terminados»» (secundario, sin confirmar), para la caja que en realidad quedó a medias; no va en la barra, para no competir con los de imprimir. Los dos, «Imprimir sin mandar» y «Quitar», como «Dejar para después», primero terminan de guardar lo marcado. «Imprimir sin mandar» además deja guardado lo que hay en la caja aunque no se haya tocado nada (lo que no marcaron va todo): el pedido queda «Armando», el vendedor ya no lo cambia con el papel pegado en la caja y una corrección posterior de la oficina se compara contra lo que hay en la caja. Marcarlo revisa, como «Imprimir y mandar», que el pedido no haya cambiado mientras la hoja estaba abierta (si cambió, avisa y no lo marca) y que vaya algo en la caja; una caja lista en la que después no va nada, o a la que la oficina le cambia las cantidades, deja de estar lista. Después de la orden, el aviso con «Deshacer» espera en la lista. **«Terminados»** (28/11/2026) es su propio apartado de la lista, junto a «Por mandar»: las cajas terminadas que solo esperan que alguien se las lleve a la casa, con la misma tarjeta, sin «Armando» y sin colores llamativos; en «Por mandar» quedan «De días anteriores» y «De hoy» como siempre. Debajo de cada tarjeta, «Mandar» (principal, a todo el ancho): registra el envío igual que «Imprimir y mandar» (mismas validaciones, versión y permisos) pero sin imprimir, porque la caja ya tiene su papel, y vuelve a «Terminados» con el aviso y «Deshacer»; recién ahí llega a facturación y el correo lo da por salido. Si el pedido cambió o ya no está en «Terminados», avisa en vez de mandar. La caja que nunca sacó su papel lleva además «Imprimir y mandar» (secundario). Se manda de uno en uno. En la oficina la insignia dice «Terminado en la fábrica» (hoja y detalle del pedido, «Viajes», «Llegó de pedidos»); el correo diario de pedidos, su PDF y «Pedidos y entregas» los juntan en «Terminados, esperan que los traigan», dentro de lo que quedó allá y aparte de lo que salió, y en «Tus pedidos de hoy» el vendedor lee «Terminado en la fábrica, espera que lo traigan». La tarjeta (al principio de la línea chica) y la hoja («Pedido N.º») dicen el mismo N.º que va en grande en la orden: con el papel en la mano se sabe de qué pedido es la caja, aunque la sala tenga dos pedidos abiertos.
- La hoja guarda con un solo retardo corto y, al salir (también con «Salir» de la barra de arriba), primero termina de guardar; si el guardado falla, se queda y avisa. Cerrar o recargar la pestaña con algo sin guardar o en vuelo pide confirmación del navegador. Los errores del guardado se muestran con texto propio en castellano (por ejemplo, «Se cerró la sesión. Volvé a entrar.»), nunca el mensaje en inglés del sistema.

### Páginas para imprimir

Los pedidos web (16/11/2026) llevan WEB y 🎁 Regalo en la lista; al abrirlos se ve cada cajita sin precios, dirección ni teléfono. Se mandan completos y sin borrador; «Esperando factura» queda deshabilitado hasta tener factura aceptada. «Para recoger» reúne los armados sin entregar con «Ya lo recogieron» táctil. La recogida no se deshace desde fábrica: el seguimiento remoto solo avanza; las correcciones se resuelven en oficina.

El pedido web con ruta (16/11/2026) entra a «Por entregar» de su zona con su propia tarjeta: «Pedido web · Nombre I.» con WEB, la dirección y el teléfono, «Entregar a: …» y «Regalo: el paquete va sin precios» si es regalo, las cajitas y «Ya pagado» en verde en lugar del monto y la forma de pago. Lleva «¿Quién lo entregó?» y solo el botón verde «Entregado»: sin PDF, hoja, avería ni «No se pudo». En «Marcados hoy» y en el PDF del día va con su nombre y «Ya pagado», con «Deshacer» como las salas. Si el comprador dejó notas de entrega, la tarjeta las muestra en una línea: «Notas del comprador: …». Debajo de «Ya pagado» va «A más tardar: dd/mm/aaaa» (21/12/2026), la misma fecha que ve el comprador en la página: el día del pago más 10 días corridos. Sin zona no lleva fecha. Si se pasó sin entregarse, «Se pasó la fecha» en rojo. En el detalle del viaje de la oficina va solo «Pedido web · Nombre I.» con WEB y «Ya pagado», sin dirección, teléfono ni notas; en «Terminar el día», con el mismo nombre. En el Tablero, cada zona suma «N pedidos web por entregar, ya pagados» aparte de sus CCF, sin sumarlos al monto.

En la web se imprime únicamente la factura oficial 01. Para regalos se imprime únicamente una tarjeta carta con acento rosa (`#853452` / `#A54368`, `x-documento.estilos acento="rosa"`), nombre, mensaje y firma de la marca. Por ser una tarjeta personal, no lleva recuadro ni leyenda tributaria, precios ni datos del comprador.

Para lo que se imprime o se guarda como PDF desde el navegador: la lista de empaque (`facturacion/listas/imprimir`), la hoja de lo que se despachó (`rutas/pedidos/hoja`), la hoja de cada envío que imprime la PC de pedidos (`fabrica/pedidos/imprimir`, que se imprime sola al abrir) y la orden para la caja (`fabrica/pedidos/caja`, igual). Agregado el 09/11/2026.

- Documento aparte: su propio `<html>`, sus estilos en un `<style>` y sin el bundle de la aplicación ni la barra. No lleva modo oscuro.
- Color de acento con los mismos colores del sistema: índigo para el encabezado y la tabla, verde, ámbar y rojo con el significado de las etiquetas de estado. Se imprime tal cual (`-webkit-print-color-adjust: exact; print-color-adjust: exact;`). **Regla:** la hoja se tiene que leer igual en una impresora en blanco y negro: nada se dice solo con color, los textos de color son tonos oscuros (`700`/`800`) y las cajas claras llevan borde. Entra en hoja carta vertical (`@page { size: letter portrait; }`).
- La lista de empaque (`facturacion/listas/imprimir`) todavía sale en blanco y negro; se pasa a color cuando se toque esa pantalla.
- La hoja de despacho de pedidos (`fabrica/pedidos/imprimir`, 12/11/2026) es la excepción a la franja índigo: copia la forma del PDF del CCF (`facturacion/pdf`: línea de color arriba, logo y empresa a la izquierda, recuadro del documento a la derecha, sala de entrega, tabla con encabezado oscuro, firmas y pie; bordes finos y grises del CCF) sin montos ni datos tributarios, y para que no se confunda con una factura usa el verde de esa paleta (`#235C42`/`#2F6B4E`) en vez del vino, con «HOJA DE DESPACHO», «Documento interno de pedidos» y «No es factura · Sin valor tributario» en el recuadro; firma «Entrega (pedidos)». Sin número de envío; la orden de compra solo si el pedido la tiene; una corrección dice «Corrige la hoja de las HH:MM».
- Arriba, una barra que no se imprime (`.no-print`) con «Volver a <lugar>» y el botón «Imprimir», de 44 px de alto.
- Encabezado en una franja índigo: el nombre de la empresa (`config('app.name')`, nunca escrito a mano), el título con lo que es («Lo que se despachó») y el número a la derecha.
- Los datos en cajitas suaves etiqueta/valor; el estado como insignia del color que da el enum. Después la tabla con encabezado índigo y texto blanco, filas alternadas suaves, números grandes a la derecha y el encabezado que se repite en cada hoja (`thead { display: table-header-group; }`).
- Fechas `d/m/Y` y con hora `d/m/Y H:i`, como en el resto.
- Lo que hay que ver de un vistazo va marcado con una letra en un recuadro, que el color solo refuerza: la «F» de lo que faltó, como la que se ponía a mano, en rojo sobre fondo rojo claro y con `aria-label="Faltó"`; al lado, en rojo, cuánto faltó. Lo que todavía va en otro envío, en ámbar.
- Al pie, el espacio para las firmas.
- Lo que el papel no necesita no va: la hoja de pedidos no lleva precios.

### Documentos impresos

Desde el 12/11/2026 (lo pidió el dueño): la mayoría de los documentos que se imprimen o salen en PDF tienen la forma del PDF del CCF (`facturacion/pdf`), pero cada uno con su acento, para que se parezcan y ninguno se confunda con una factura. Reemplaza a la franja índigo de «Páginas para imprimir» en los documentos que se pasan a esta forma; los demás se pasan cuando se toquen.

- **Forma común:** línea fina del acento arriba; logo y empresa a la izquierda; a la derecha el recuadro del documento con su nombre en grande y sus datos (fecha, vendedor…); bloques con borde fino y cabecera gris; tablas con encabezado oscuro (`#20242C`) y filas con línea fina; firmas sobre una línea fina; pie chico y gris. Tinta `#20242C`, bordes `#C9CDD4`/`#D4D8DE`.
- **Leyenda obligatoria** en el recuadro, debajo del nombre: «No es factura · Sin valor tributario». Solo el CCF y los demás DTE no la llevan. Un reporte interno que no acompaña mercadería puede cambiarla con `leyenda="…"` en el encabezado, siempre diciendo que no es factura (el de Ventas: «Documento interno · No es factura»).
- **La leyenda nunca le resta validez a un documento que sale de la empresa o que se firma.** La lista de empaque viaja con la mercadería a la aduana y al cliente: no dice «no es factura» ni «documento interno», sino lo que es («Acompaña a la factura · Accompanies the invoice»). Los de Planilla dicen «Documento interno», como su pie («Control interno de remuneraciones»); el contrato y los recibos de vacaciones y de indemnización van sin leyenda (`leyenda=""`), porque prueban lo que manda la ley y se firman. La hoja de asistencia dice «Documento interno».
- **Componentes compartidos** (`resources/views/components/documento`): `<x-documento.estilos acento="…" />` dentro del `<style>` del documento, `<x-documento.encabezado>` (línea, logo, empresa y recuadro con la leyenda; las filas del recuadro van en el slot) y `<x-documento.firmas :quienes="[…]" />`. Sirven igual en el navegador y en DomPDF: todo con tablas, sin flex ni grid, y los tamaños en `em` (cada documento fija su letra en `body`). En DomPDF el logo va como data-URI (`DtePdfService::logoSrc()`); en el navegador, con `asset()`.
- **Correos con la marca:** `<x-mail::documento titulo="…">` en lugar de `<x-mail::message>` y `public $theme = 'documento';` en el Mailable (tema `vendor/mail/html/themes/documento.css`). **Se adapta al celular** (Melqui, 30/11/2026: con la letra del teléfono grande, el correo se veía chiquito y raro, porque Gmail achicaba la tarjeta de 600 px fijos para que entrara): la tarjeta, el encabezado y el pie van a todo el ancho de la pantalla hasta 600 px (`width: 100%; max-width: 600px`), en los estilos en línea y no solo en el `@media`, que algunos Gmail no leen. Nada obliga a mover la pantalla de lado: ningún ancho fijo en los estilos ni `width="600"` en las tablas; el `width="570"` que deja la plantilla común de Laravel (`vendor/mail/html/layout`, la de todos los correos) en la tarjeta y el pie lo anula su estilo en línea `width: 100%`. La letra es de 16 px en el texto y en las listas, y el teléfono la puede agrandar (`-webkit-text-size-adjust: 100%`, nunca `none`). El encabezado lleva 16 px de relleno a los costados: en 320 px caben el sello y el nombre, que baja de renglón si no entra. Lo cuida `CorreoDiarioPedidosTest::test_el_correo_se_adapta_al_celular_sin_anchos_fijos`. Arriba, el logo como un sello y al lado la empresa con el nombre del correo debajo, sin recuadro. Colores de la marca (25/11/2026; antes, azul pizarra): tinta `#2B2421`, gris cálido `#6F625C`, fondo `#F6F1EE`, tarjeta blanca con borde `#EADFD9` y el rojo del logo `#C23B26` solo de acento (la franja de arriba de la tarjeta, la marca a la izquierda de cada parte y el nombre del correo). **El logo va por su dirección, nunca adjunto ni incrustado** (Melqui, 30/11/2026: incrustado, con `cid:`, le llegaba todos los días como una imagen adjunta más; lo único adjunto es el PDF): `mail.logo_url`, que se lee de `MAIL_LOGO_URL` en el `.env` y no tiene valor por defecto (el repositorio es público y no lleva el dominio real). Es un PNG de 216×216 con su propio círculo blanco, para que se vea igual en el modo oscuro de Gmail, y lo publica la página web, no el sistema. Va en `<td class="doc-logo-cell" width="72">` con `<img class="doc-logo" width="72" height="72" alt="Logo de {empresa}">`: 72 px y no menos, porque a 64 o menos el modo oscuro de Gmail para Android lo toma por ícono y lo invierte. Sin dirección, o si no es `https://`, el correo sale sin logo, solo con el nombre. Hoy lo usa solo el correo de pedidos del día; los demás correos siguen con el tema de Laravel.
- **El correo diario de pedidos** (`emails/pedidos-resumen-diario`, Melqui 25/11/2026; desde el 30/11/2026 sale de lunes a viernes a las 18:00 y el sábado a las 13:00, y el domingo no, y la nota del final lo dice así: «Este resumen llega de lunes a viernes a las 6 de la tarde y el sábado a la 1.») se lee en tres partes, en este orden: «Llegó de los vendedores», «Salió de la fábrica» (con lo que faltó y por qué) y «Quedó allá» (primero «Terminados, esperan que los traigan», lo que la fábrica dejó en «Terminados» y todavía no salió; después «Armando» y al final «Sin empezar», cada grupo con su título en la tinta, del tamaño del texto y en negrita, para distinguirlos de un vistazo); al final, «Ventas del día». **Un renglón corto por pedido, sin N.º ni productos** (Melqui, 30/11/2026: «no tiene que tener correlativo cada pedido»; los arma `ResumenDiarioPedidos::renglones()`), con la sala en negrita: en «Llegó», la sala y el vendedor; en «Salió», la sala y la hora (las dos, si salió en dos envíos) y, en frases cortas, lo que faltó con su motivo («Faltó 1 producto: Sin harina.», «faltaron 2 productos: no había»), lo que no se mandó o volvió a la fábrica («no se mandó (El cliente canceló)») y el envío deshecho; en «Quedó allá», la sala y su día («de hoy», «de ayer» o «del 06/11»; «el resto del pedido de hoy» si ya salió una parte). Una sala con dos pedidos en la misma parte sale en dos renglones; en «Llegó» y «Salió» el día se agrega solo si son de días distintos, que es lo único que los distingue. Los ceros no se dicen; una parte sin nada lo dice en una frase («No llegaron pedidos nuevos.», «Hoy no salió ningún pedido.», «No quedó nada por mandar.»). Sin botones ni enlaces al sistema. **Lleva solo dos PDF, con nombres claros** (Melqui, 30/11/2026), en este orden: «Pedidos del 09-11-2026.pdf» y «Vendedores del 09-11-2026.pdf» (`ResumenDiarioPedidos::adjunto()`). El de pedidos (`fabrica/pedidos/resumen-diario-pdf`) lleva el mismo resumen en tablas («Sala | Vendedor», «Sala | Hora | Qué faltó y por qué», «Sala | Del») y después la hoja de despacho de cada envío, una por página, que no cambia: con cada producto, su cantidad y lo que faltó. El de vendedores lleva el día de cada vendedor con movimiento, cada uno desde una página nueva y en orden de nombre, con la misma hoja del PDF que baja él en «Terminar el día» y la oficina en Viajes (`rutas/mi-salida/_dia-pdf-hoja`), que siguen saliendo de a uno. Sin vendedores con movimiento, ese PDF no va y el correo dice «Hoy ningún vendedor marcó entregas.». El correo nombra cada PDF tal como llega, igual en la nota y en los avisos: «La hoja de despacho de cada envío, con sus productos, va en el PDF adjunto «Pedidos del 09-11-2026.pdf».» (sin envíos, «El mismo resumen va en el PDF adjunto…»), «El día de cada vendedor va en el PDF adjunto «Vendedores del 09-11-2026.pdf», con lo marcado hasta las 6 de la tarde.». Si falla un PDF, el correo sale igual con «No se pudo adjuntar el PDF «…».»; si falla la hoja de un vendedor, el PDF va con los demás y el correo dice «No se pudo poner en el PDF el día de: …».

| Documento | Acento | Nombre en el recuadro |
|---|---|---|
| CCF y demás DTE (`facturacion/pdf`) | Vino `#6E2142` | El tipo de DTE (sin leyenda) |
| Tarjeta de regalo web (`fabrica/pedidos/tarjeta-regalo`) | Rosa `#853452` / `#A54368` | Un regalo para…; tarjeta personal sin recuadro ni leyenda tributaria |
| Hoja de despacho de pedidos (`fabrica/pedidos/imprimir`) | Verde `#235C42` / `#2F6B4E` | HOJA DE DESPACHO |
| Orden para la caja (`fabrica/pedidos/caja`), la que va encima de la caja armada que todavía no sale | Verde, el mismo de la hoja de despacho: Melqui pidió el mismo formato (24/11/2026) | ORDEN PARA LA CAJA, con el N.º de pedido en grande, el aviso «Todavía no salió» y la columna «Falta»; sin firmas |
| PDF del día del vendedor (`rutas/mi-salida/dia-pdf`, con la hoja `_dia-pdf-hoja`; el «Vendedores del …» del correo diario junta la de cada uno, una por página) | Azul pizarra `#2B4A6F` / `#3B5F8A` | RESUMEN DEL DÍA |
| PDF del correo diario de pedidos (`fabrica/pedidos/resumen-diario-pdf`): el resumen y las hojas de despacho | Verde, el de la hoja de despacho | RESUMEN DE PEDIDOS |
| Hoja del pedido de la oficina y de «Por entregar» (`rutas/pedidos/hoja`), la que firma el gerente | Ocre `#7A5212` / `#9A6B1F` | HOJA DE PEDIDO |
| PDF de Ventas por zona (`rutas/ventas/pdf`), solo Administrador y Jefatura | Grafito `#33373D` / `#4A4F58` | REPORTE DE VENTAS, con la leyenda «Documento interno · No es factura» |
| Lista de empaque impresa (`facturacion/listas/imprimir`), la de exportación | Petróleo `#1D5560` / `#2A6F7C` | LISTA DE EMPAQUE, con la leyenda «Acompaña a la factura · Accompanies the invoice» |
| Impresos de Planilla (`planilla/partials/membrete` e `impresos-estilo`: hoja para firma, recibos, comprobante de adelanto) y el contrato (`planilla/contrato-pdf`) | Violeta `#4A3A7A` / `#5D4C93` | El nombre de cada uno (PLANILLA PARA FIRMA, AGUINALDO 2026 PARA FIRMA y QUINCENA 25 2027 PARA FIRMA con el año del pago, RECIBO DE PAGO, CONTRATO INDIVIDUAL DE TRABAJO…), con «Documento interno» o sin leyenda |
| Hoja de asistencia de Producción (`asistencia/hoja`) | Terracota `#8A3F24` / `#A5512F` | HOJA DE ASISTENCIA, con la leyenda «Documento interno» |

Un documento nuevo elige un acento que no esté en la tabla, lo agrega a `components/documento/estilos` y a esta tabla.

---

## 3. Plan por PR

Ordenado por cuánto ayuda en el uso diario. Cada PR es chico, se puede revisar solo y no cambia lo que hacen las pantallas. Ninguno toca `CHANGELOG.md`.

| # | PR | Qué cambia | Por qué en este lugar |
|---|---|---|---|
| 1 | **Castellano en todo el sistema** | `lang/es` (paginación, validación, contraseñas), idioma `es` por defecto. Los `->locale('es')` que ya existen se dejan: no estorban y protegen documentos como el contrato. | Arregla de una vez el inglés que se ve en todas las pantallas. Al desplegar hay que cambiar `APP_LOCALE=es` en el `.env` del servidor. Revisar pruebas que esperen textos en inglés. |
| 2 | **Modo oscuro: tonos que faltan** | Solo `app.css`: los tonos de la sección 1 que hoy no se leen. | Texto ilegible hoy, arreglo de un solo archivo. |
| 3 | **Piezas comunes** | `x-avisos`, botones con el aspecto nuevo (y `href` en el secundario), `x-campo`, `x-insignia`, `x-estado-activo`. Solo se cambian los lugares que ya usan esos componentes. | Todo lo que sigue depende de esto. |
| 4 | **Facturación** | Avisos, botones (orden y color), encabezados, fichas con «Volver» arriba, paginación de Contingencia con `withQueryString()`. | Es lo que más usa la oficina todos los días. |
| 5 | **Cobros y PPQ** | Avisos, botones, filtros, sin resultados, lista en el celular en Cobros. | Uso diario de la oficina. |
| 6 | **Gastos** | Fechas `d/m/Y`, clave `status`, botones a los componentes. Ya es el más cercano a la guía. | Uso diario; cambio chico. |
| 7 | **Planilla** | Clave `status`, botones, encabezados. | Uso quincenal. |
| 8 | **Rutas** | Encabezados que se acomoden, fechas `d/m/Y`, botones verdes solo para «Terminar», `x-avisos`. | Lo usan los vendedores en el celular. **Esperar** a que la sesión «Enlazar Usuarios con las fichas de Personal» esté en `master` y tomar lo suyo como referencia. |
| 9 | **Personal, Usuarios y Asistencia** | Igual que el resto. | **Esperar** a la misma sesión; hoy se están unificando ahí. |
| 10 | **Clientes, Productos, Exportaciones, Documentos recibidos, Contabilidad** | Avisos, botones, encabezados, formularios. | Uso frecuente, menos diario. |
| 11 | **Planta** | Quitar clases `dark:` repetidas al tocar, «(opcional)» en vez de `*`, trato de vos, encabezados que se acomoden. | Ya es de lo más ordenado. |
| 12 | **Ajustes y Auditoría** | Trato de vos, botones, avisos. | Uso ocasional. |
| 13 | **Cierre** | `x-avisos` se dibuja una sola vez desde el layout y se quitan los que quedaron en las vistas. Borrar los componentes viejos que ya nadie usa. | Solo cuando todos los anteriores estén en `master`. |

Cada PR de pantallas incluye: las pruebas que ya existen pasando, una revisión en claro, en oscuro y en el celular, y en la descripción la lista de pantallas tocadas.

---

## 4. Decisiones de Melqui

Tomadas el 03/11/2026:

1. **Trato de vos**, como Gastos, Planilla y Rutas.
2. **Cancelar a la izquierda y Guardar a la derecha**, como Planta y los diálogos. En Facturación cambia de lugar.
3. **Verde solo para «Terminar» en Rutas** («Entregado», «Terminar día», «Terminar ruta»). Todo lo demás, índigo.

### Avisos abiertos en el Inicio (19/11/2026)

Los avisos del sistema que siguen abiertos van en el Inicio, debajo de «Atención inmediata», en la misma caja roja (`rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700`) pero como `<section>` con su título «Avisos abiertos (N)» y sin `role="alert"`, para que no se lean dos alertas seguidas en cada carga. Cada aviso: título en negrita, detalle, «Desde dd/mm/aaaa hh:mm», qué hacer, «El correo de este aviso todavía no salió» si no salió, y el enlace «Revisar» de 44 px de alto. Sin avisos no se dibuja. Si los avisos están apagados, sin correo o atrasados, una línea gris aparte lo dice. Solo con el permiso de Salud del sistema.

### Franja de contingencia (14/12/2026)

Arriba de todas las pantallas (`x-aviso-contingencia`, desde `layouts/app`) sale **solo lo que pide hacer algo**: la contingencia activa con «Terminar contingencia», los documentos firmados sin enviar y una línea corta por cada contingencia terminada que todavía tiene algo pendiente, con sus fechas, qué falta, el plazo (si está por vencer o vencido, en negrita) y el enlace «Revisar». Manda el plazo que vence primero, pero uno vencido no tapa otro que todavía corre (otra parte con lotes por enviar): sale el primero de cada uno. Si duró tres días o más y el aviso sigue por enviar, la línea pide también el Informe Técnico de Contingencia. Lo pendiente sale de `LoteDteService::pendientes()`; la ficha de la contingencia lo muestra con la misma regla, en `x-plazos-contingencia` (24 h del aviso, 72 h de cada lote, «Por vencer» y «Vencido»). Un documento rechazado no cuenta como pendiente (ya terminó: se emite corregido) y, con la contingencia vencida, ningún plazo sale como vigente, porque ya no se manda nada de ninguna parte. «Revisar» nunca lleva a una pantalla sin la acción: si lo único que falta son lotes y alguno todavía se puede mandar, va a «Pendientes de envío» con los documentos de esa contingencia (`?contingencia=`), los que faltan enviar primero, donde está «Enviar a Hacienda»; si falta el aviso o ya venció todo, a la ficha, que además enlaza a esos mismos documentos mientras haya lotes que se puedan mandar. Toda la franja usa el ámbar de «espera» en franja (`border-b border-amber-300 bg-amber-50 text-amber-800`) y su error, el rojo de la guía (`border-red-200 bg-red-50 text-red-700`): los dos se leen en oscuro. «Revisar» y el enlace de los documentos miden 44 px de alto; «Terminar contingencia» es el botón secundario de 44 px. La franja dibuja solo el error `contingencia`, la clave con la que vuelven «Terminar contingencia» y las demás acciones de contingencia (enviar el aviso, los lotes, consultar); la ficha y «Pendientes de envío» no lo repiten. Un `tipo`, un `motivo` o un `cese` es un campo de otro formulario (activar, «Guardar corrección» de la ficha, un ajuste, quitar el cobro de un PPQ) y va debajo de su campo, con el resumen «Revisá estos datos. No se guardó nada.». Esa línea la ve cualquiera, porque es un plazo legal; «Revisar», los documentos firmados sin enviar y «Terminar contingencia» piden el permiso de contingencia. Sin nada que hacer, no se dibuja. «Activar modo contingencia» y la lista de pendientes están en «Pendientes de envío», que se abre desde «Contingencia» en la cabecera de Facturación; las dos cosas, solo con el interruptor prendido y el permiso de contingencia. Los errores de activar van debajo de su campo, una sola vez, con el resumen «Revisá estos datos. No se guardó nada.». *El dueño la veía en todas las pantallas y pidió «quitame eso».*

### Pedidos web en oficina (16/11/2026)

La lista usa los filtros, filas apiladas, insignias y modal compartidos. Por defecto muestra, en la misma tabla, dos partes con su título: arriba «Requieren atención» (alertas, avisos rechazados, Para revisar, Facturando o Importado sin factura con más de 30 minutos sin cambios y, desde el 21/12/2026, los de ruta que pasaron su fecha de entrega sin entregarse, sin importar la fecha del pago; es la misma regla del aviso por correo, 19/11/2026) y debajo «Últimos 30 días», el más nuevo primero y sin repetir los de arriba, para que la pantalla no quede vacía cuando todo va bien (19/11/2026). Cada parte dice claro cuando no tiene nada. En «Entrega», el de ruta que falta entregar lleva «· a más tardar dd/mm/aaaa» y, si se pasó, la etiqueta roja «Se pasó la fecha»; sin zona («Por asignar») no lleva fecha. Con un filtro de estado, la lista de siempre. Reintentar exige permiso de gestión, confirmación y ausencia de factura; si ya existe, se corrige en Facturación. Hasta que exista la presentación en App\Support\Dinero, se reutiliza App\Services\Gastos\Dinero::mostrar para centavos, con $ delante.

En el pedido abierto, solo la fila de otros pedidos se actualiza cada 30 segundos, sin tocar lo marcado. Un pedido web nuevo avisa durante ocho segundos con role=status y aria-live=polite.

### Llegó de pedidos (24/11/2026)

Facturación › «Llegó de pedidos» (`facturacion/por-facturar`), con su lugar en la barra lateral de «Ventas y facturación», debajo de «Documentos fiscales», y marcada al estar ahí.

- **Abre con todo lo que falta facturar**, sin importar el día. El día que salió de pedidos es un filtro aparte (formulario `GET` con «Filtrar» y «Limpiar»); con un día elegido se ven los mismos grupos con lo que salió ese día y un aviso ámbar si quedó algo de otros días.
- **Grupos, en este orden**, cada uno con su `h2` y cuántos tiene: «Orden distinta al pedido» (30/12/2026), «Para facturar (OC lista)», «Esperando OC» (también la que hay que revisar: de otra sala o con un CCF), «Esperando el resto» (salió una parte y ya se facturó: sin «Facturar», para que el resto no salga en otro CCF con la misma OC sin que nadie lo note) y, al final y cerrado (`<details>`), «Ya facturados hoy», con «Ver» / «Ocultar» en índigo al lado del título: con el título en `flex` el navegador no dibuja el triangulito y sin esa pista no se sabe que se abre. Un grupo vacío no se dibuja.
- **Pastillas por zona** arriba, como en Rutas › «Por entregar» (`?ruta=`, solo para mirar): «Todas N» y una por zona. Si la zona elegida no tiene nada, se dice y se ofrece «Ver todas».
- **Una fila por sala**, en una caja `rounded-lg border border-gray-200 bg-white`: nombre, estado, la insignia de la OC, código, zona, N.º y fecha del pedido, quién lo sacó, la OC y cómo va la facturación; a la derecha «Imprimir hoja» (secundario) y «Facturar» (principal). En el celular los botones bajan a todo el ancho.
- **Fila que se abre:** la cabecera de la fila es un `<button>` dentro del `h3` (`aria-expanded` y `aria-controls`), con «Ver productos» / «Ocultar productos»; debajo, el panel con `x-show` y `x-cloak` lleva los envíos y la tabla Producto · Pidió · Llegó · Falta. Lo que tiene enlaces (la OC, el CCF, el borrador) va fuera del botón.
- La insignia dice **«OC lista»**, nunca «Lista» sola, para que no se confunda con el estado del pedido («Terminado en la fábrica»).
- **La orden del correo contra el pedido** (30/12/2026): si hay una sola OC y llegó por correo, sus cantidades se comparan solas (`App\Services\Rutas\OrdenDelPedido`) con lo que llegó y, si no es igual, con lo que se pidió; con cualquiera de los dos está bien. Es informativo: nunca frena.
  - **Igual:** «✓ Igual al pedido», verde, junto al número de la OC. Nada más cambia.
  - **Distinta:** insignia ámbar «Orden distinta», en su propio grupo, arriba de todos. Sin abrir la fila, una caja ámbar que en el título dice cuántos productos cambian (la lista se desliza y no se ve entera), con un renglón por cada uno («Cocada: orden 3, pedido 15.»), las dos sumas, sin IVA y antes del descuento, y dos botones en lugar de «Facturar»: «Facturar así» (principal, hace lo mismo que «Facturar») y «Esperar orden nueva» (secundario). La que además hay que revisar por otra cosa sigue en «Esperando OC» con «Revisar OC», y también lleva la caja.
  - **No se pudieron leer sus productos:** junto al número, en ámbar, «No se pudieron leer los productos de la orden: al facturar, abrila con «Ver CCF y orden».».
  - **Llegó otra con el mismo número** y sus productos no son iguales: el número lo sigue teniendo la primera, así que se compara con esa. Junto al número, en ámbar, «Llegó otra orden con este mismo número: revisala en el correo. Si vale la nueva, tocá «Esperar orden nueva».», y ese botón sale también al lado de «Facturar». No frena.
  - **«Esperar orden nueva»** descarta la orden sin confirmar, porque se deshace: el pedido queda en «Esperando OC» con «Se espera la orden nueva.» y «Descartaste la orden … · Volver a usarla». Si el vendedor había anotado ese número, se le quita al pedido y al deshacer vuelve al que lo tenía, se toque en el pedido que se toque. No sale si la orden ya tiene un CCF, es de otra sala o es igual a otro pedido de la sala, esté o no en la lista. Si la nueva llega con el mismo número, se queda con él y la vieja ya no se puede volver a usar; si llegaron varias, vale la última. «Facturar» desde una lista vieja, con una orden que otro ya descartó, abre el formulario y lo dice; con ese número escrito a mano sí se puede.
  - **La ficha del pedido** lleva la misma caja y los mismos botones. Con la orden igual o sin leer, «Esperar orden nueva» está en la sección «Orden de compra», por si trae mal un precio.
  - **En el formulario del CCF** con pedido, cada orden de la lista dice «Igual al pedido» (verde) o «Distinta del pedido» (ámbar). En «Órdenes recibidas», la descartada lleva la etiqueta gris «Descartada».
  - Con un borrador abierto ya no se compara acá: lo hace el editor («La orden de compra contra el CCF», más abajo).
- **«Facturar» va directo al borrador** cuando hay una sola OC clara (la que anotó el vendedor, o la única del correo) o la sala no pide OC, y el emisor se elige solo. El formulario sale solo si falta la OC, hay varias para elegir o hay que elegir el emisor; ahí la única OC del correo ya viene puesta. Si la sala tiene otro pedido abierto sin OC propia, la del correo puede ser de ese: no va directo ni viene puesta, sale en «Esperando OC» con «Revisar OC» y el aviso «La sala tiene otro pedido sin OC: revisá de cuál es esta OC.», y se elige en el formulario viendo su detalle. Si algo frena al ir directo, se abre el formulario con lo que falta. El resto que llega con una parte ya facturada nunca va directo: lleva la OC del CCF de esa parte (no una del correo, que suele ser la del próximo pedido), sale en «Esperando OC» con «Revisar OC» y el aviso «Esa OC ya tiene un CCF», y el formulario la trae puesta con ese aviso. La ficha del pedido usa el mismo botón (`facturacion/por-facturar/_facturar`).
- Siguen igual: un borrador por sala, el CCF con todo lo que llegó (se baja en el editor lo que la OC no pide) y dos envíos en un solo CCF.
- **«Volvió a la fábrica»** (27/11/2026): secundario, entre «Imprimir hoja» y «Facturar», solo para quien factura y solo si nada del pedido está en un CCF (tampoco en borrador). Abre un `x-modal` con la pregunta, qué va a pasar («no vuelve a pendiente ni se manda otra vez; no cambia inventario, cobros ni documentos»), el campo «Motivo» (obligatorio, hasta 200) y, al pie, «Cancelar» y el de peligro «Sí, volvió a la fábrica». Si el servidor rechaza el motivo, el diálogo vuelve abierto en esa fila con lo escrito. El pedido queda cerrado con la etiqueta gris «Volvió a la fábrica»; en su ficha, «Volvió a la fábrica el dd/mm/aaaa · Motivo: … · Lo marcó …», y sus envíos sin tachar, con «Salió y volvió a la fábrica», no como deshechos.

### La orden de compra contra el CCF (30/12/2026)

Cuando la orden de un CCF llegó por correo, sus productos se comparan solos con los del CCF, por código de barras (`App\Support\Dte\ComparacionOrdenCompra`).

- **En el editor, arriba del panel de productos** (`facturacion/partials/orden-contra-ccf`), que se repinta con cada cambio de cantidad. Si son iguales, una línea verde: «✓ La orden es igual a este CCF», y nada más que hacer. Si no llegó por correo, una línea gris: «La orden … no llegó por correo: no se pudo comparar.»; no frena.
- **Si es distinta**, la caja ámbar de aviso, con cuántos productos cambian en el título y una tabla corta Producto · Orden · CCF, solo con lo que cambia, y debajo las dos sumas, sin IVA y antes del descuento (nunca el total a pagar). Si cambia el precio y no la cantidad, van los dos precios. Debajo, qué hacer si la orden viene mal, «Facturar así» (secundario: genera y queda en la bitácora qué cambiaba) y «Ver CCF y orden». Mientras esté distinta, «Generar documento» no sale en el panel y el «Generar» de arriba queda apagado; al corregir las cantidades, el aviso se va solo y vuelve.
- **Si no se pudieron leer sus productos**, la misma caja pide abrirla y revisarla, también con «Facturar así».
- **Si después llegó otra con el mismo número** y otros productos, una caja ámbar lo dice arriba de la comparación, que sigue siendo con la primera: si vale la nueva, no se genera, se elimina el borrador y se toca «Esperar orden nueva» en la ficha del pedido.
- **Si la orden llega con el CCF ya generado** y no es igual, la ficha del CCF lo dice en una caja ámbar (`facturacion/partials/orden-despues-del-ccf`) con lo que cambia y las dos sumas. No frena nada.
- La diferencia es uno más de los avisos de la orden: «Generar» y «Emitir en producción» no pasan sin confirmarla, y el diálogo de emisión la lista con un renglón por producto. La caja fija de arriba del editor queda solo para lo que anda mal en el número (la forma, la sala), y su «Revisé la orden: generar igual» confirma solo eso: si además cambian los productos, no genera y lo dice.
- **«Imprimir»** saca en un solo PDF el CCF y su orden cuando el CCF ya no es borrador y la orden llegó por correo; el botón lo dice: «Imprimir CCF y orden», en Facturación y en Cobros. «Enviar correo y abrir PDF» abre eso mismo. «Ver PDF», «Descargar PDF» y los correos siguen siendo solo el CCF. En un borrador, «Imprimir» saca solo el CCF y queda «PDF + orden» para mirar los dos.

### Borradores que deja Claude (22/12/2026)

Un crédito fiscal que Claude dejó en borrador ([decisión 0012](decisiones/0012-borradores-que-deja-claude.md)) se ve como cualquier otro, más esto:

- **Aviso arriba, en la ficha y en el editor** (`facturacion/partials/lo-dejo-claude`): la caja ámbar de «espera» con «Lo dejó Claude el 21/12/2026 19:05» en negrita, «Lo que se pidió: «…»» con la frase tal cual, un renglón «Avisó al dejarlo: …» por cada aviso, el cliente con su NIT y su NRC (los nombres se repiten), qué revisar antes de emitir (también productos y cantidades: una cantidad mal dictada solo la nota una persona) y cómo se corrige. Le habla a cualquiera de la oficina, no a quien lo pidió. Ya emitido queda una línea gris: «Lo dejó Claude el …».
- **Etiqueta «De Claude»** en la lista de Facturación, en la tabla y en la tarjeta del celular, solo mientras sea borrador.
- **Lo que hace falta para emitir está en la ficha de cualquier borrador**, no solo en los de Claude: el aviso «La orden de compra … ya se usó en el CCF …» (`facturacion/partials/aviso-oc-repetida`, el mismo del editor; no sale en el CCF nuevo de una refacturación, que repite la orden a propósito) y «Condición: Contado / Crédito» en «Datos del documento», que también sale en Cobros. Jefatura no la ve.

### La planilla que toca (26/12/2026)

Una tarjeta con **una sola acción** (`planilla/partials/la-que-toca`) dice qué quincena toca hacer, cuándo se paga y cuántas personas tienen adelanto por descontar. El mismo texto sale en dos lugares:

- **Arriba de Planillas**, siempre que haya alguien a quien pagarle: caja blanca con el botón principal. Para no tener dos principales, «Generar una planilla» pasa a secundario y se llama «Otra planilla».
- **En el Inicio**, debajo de los avisos abiertos, solo desde dos días de trabajo antes del pago y hasta que se genere: la caja ámbar de «espera», como `<section>` con su título y sin `role="alert"`, y el enlace de 44 px. No se guarda en caché, así que generada se quita en el acto. Si algo falla al calcularla, el Inicio carga igual sin ella.
- **La acción** dice cómo va: «Hacer la planilla» entra directo a la revisión con la quincena y la fecha de pago puestas, que si ya pasó es la de hoy (la revisión no guarda nada), «Seguir» abre el borrador e «Imprimir», la hoja de la que ya está hecha.
- **Solo cantidades**, nunca nombres ni importes. La ve quien puede hacer la planilla y ver los importes, con Planilla encendida.
- **El correo que la recuerda** (`emails/planilla-recordatorio`) dice lo mismo: uno solo por quincena, dos días de trabajo antes, a las 7, a la lista de Configuración › Módulos › Avisos de fallas. Lleva el aspecto del resumen de pedidos (`mail::documento`, tema `documento`), con el botón de 44 px que abre Planillas.
- En la lista de Planillas cada una se nombra en palabras («Segunda quincena de diciembre») con las fechas debajo; el código (2026-12-Q2) queda solo en el número del recibo. La ficha, la revisión, «Preparar», «Pagos», los impresos y sus avisos la nombran igual (`Planilla::nombreEnPalabras()`; donde las fechas no están al lado, con el año: `nombreConAnio()`).
- **Se dice «adelanto»**, nunca «anticipo», que queda solo en los nombres de adentro.
- **Descontar un adelanto** (Melqui, 26/12/2026): en «Preparar», debajo del nombre de la persona, una línea por cada adelanto con saldo («Adelanto del 12/12 · quedan 40.00») con su botón secundario «Descontar todo» de 44 px. Al tocarlo, en su lugar queda el campo «Se descuenta» con todo lo que queda, para poner menos ahí mismo, lo que quedaría después y «No descontar». Es el mismo renglón del detalle, que no hace falta abrir. Si no se toca, o se deja en 0, no se descuenta. El que ya está puesto sigue saliendo aunque diga «quedan 0.00» (otra planilla ya lo descontó o se revirtió su pago), con su aviso en rojo, para poder quitarlo. No sale en la Quincena 25 ni en una planilla ya generada.
- **Al pie de la revisión** (`planilla/generar`): «Cancelar», «Cambiar algo antes» y «Sí, generar la planilla», que es el principal. «Cambiar algo antes» la deja en borrador y abre «Preparar»; solo sale si nada la frena y no hay nada por revisar. Al tocar uno se apagan los dos, para que un doble toque no caiga en «ya existe».
- **La fecha de pago que ya pasó** (27/12/2026): en la revisión, caja ámbar de «espera» con «La fecha de pago es el 15/01/2027, que ya pasó.» y el secundario «Poner la de hoy (28/01/2027)». Nunca se cambia sola: puede ser que se haya pagado ese día. El aguinaldo, la Quincena 25 y los pagos de una persona solo se mueven dentro de su mes y de sus fechas de pago, y unas vacaciones, si el sueldo no cambió en el medio; si no, dice por qué y no ofrece el botón.

### Adelantos (26/12/2026)

Personal › «Adelantos» (`planilla/anticipos`): cuánto deben, quién y en qué quincena se descontó cada uno. Solo para quien ve los importes de la planilla.

- **Arriba, «Te deben $1,435.00 · 5 personas»**, con el botón principal «Dar un adelanto». Suma los mismos saldos que usa la planilla al descontar (`PlanillaAnticipo::pendiente()`): lo puesto en un borrador todavía no baja la deuda y lo de una planilla anulada vuelve. Monedas distintas van en renglones aparte, sin sumarse. Los montos, con `Dinero::conMoneda()`.
- **Una fila por persona, que se abre al tocarla** (`planilla/partials/adelantos-de-persona`): nombre y «Debe $85.00» en ámbar. Quien ya no trabaja lleva la etiqueta ámbar «Ya no trabaja desde el …». Los que ya no deben van al final, plegados; dentro de cada persona, los adelantos ya descontados también. Las dos líneas llevan «Ver» / «Ocultar» en índigo, como «Ya facturados hoy» en «Llegó de pedidos».
- **La cuenta de cada adelanto** (`planilla/partials/adelanto-cuenta`), como una resta: lo que se le dio, cada descuento con el enlace a su planilla en palabras y con el año (y «· Fuera de calendario» si lo es, para no confundirla con la quincena de esas fechas), y lo que queda. «En borrador» y «Se anuló» dicen al lado qué pasó con la deuda.
- **«Dar un adelanto»** se abre en la misma pantalla. Al elegir la persona dice lo que ya debe, lo que va a deber con este y cuánto gana por quincena; pasa a ámbar si va a deber más que eso. Avisa, no frena. No acepta una fecha futura. «¿Salió por un pago ya registrado?» solo sale con Gastos encendido.
- **«Borrar»** es un enlace rojo de 44 px, solo en un adelanto que ninguna planilla menciona. Abre un `x-modal` con de quién es, de cuánto, el motivo obligatorio y, al pie, «Cancelar» y el de peligro «Sí, borrar el adelanto». Si no se puede, el botón no sale y una línea gris dice por qué.
- **El comprobante** lleva la resta del día en que se entregó, también al reimprimirlo. Si ya se descontó algo, un renglón aparte dice cuánto y cuánto queda. Las dos copias van siempre en una sola carta (`.hi-dos-copias`).

### Clientes de Rutas (28/11/2026)

Rutas › «Clientes» (`rutas/clientes`), en lugar de «Pedidos»: el historial de las salas para cobrar y para ver qué se le dejó. Mismo permiso que los pedidos (`rutas.pedidos.ver`). Dos pestañas: **Clientes**, la de entrada, y **Todos los pedidos**, la lista de siempre en su misma dirección (`rutas/pedidos`, con `?salida=` y `mandado_el`).

- **El vendedor también** (Melqui, 28/11/2026): tiene `rutas.pedidos.ver` sin `rutas.ver`, así que no ve el Tablero ni nada con montos. Ve Clientes, la historia y el PDF en su layout del teléfono, con «Clientes» marcado en su menú; sin pestañas ni «Ver pedido», que son de la oficina. El encabezado (título y «Volver a clientes») va arriba del contenido.
- **Todas las salas activas para todos**, sin filtrar por la zona del vendedor (no la registran al salir). Buscador por nombre o código y zona opcional: formulario `GET` con «Buscar» secundario y «Limpiar» solo con filtros.
- **Una tarjeta por sala**, también en la computadora (`md:grid-cols-2 xl:grid-cols-3`): el nombre (abre la historia), «N CCF por cobrar» en ámbar si tiene, código y zona; «Último pedido» con fecha, quién lo sacó y cuántas cajas de cada producto (hasta 6; el resto, «Y N productos más en el historial»); «Último CCF» con «CCF …1234», la fecha y la etiqueta de la entrega; al pie, «Ver historial» a todo el ancho.
- **Sin montos** en la lista ni en la historia: solo cantidades. El PDF del CCF sí los trae (aprobado).
- **Entrega del CCF**, con la regla de «Por entregar»: «Entregado el dd/mm/aaaa» en verde (registrado o con su albarán de entrega), «Por entregar» en ámbar y «Sin registro de entrega» en gris para lo de antes del control de entregas.
- **Historia de la sala** (`rutas/clientes/{sala}`): «Volver a clientes» arriba; código, zona y «N CCF por cobrar»; Pedidos y CCF, del más nuevo al más viejo, de a 10 con «Ver más pedidos» / «Ver más CCF» (dos columnas desde `lg`). Cada pedido lleva su etiqueta de estado y «Ver pedido», que abre el detalle con «Volver a la sala» (vuelve a esta historia; desde «Todos los pedidos», «Volver a pedidos»); cada CCF, su entrega, «Por cobrar» si lo está, la OC si tiene, y dos botones del mismo ancho: «Ver PDF» y «Compartir».
- **Sala desactivada** (28/11/2026): no sale en la lista, pero su historia abre (un enlace viejo) con la etiqueta gris «Desactivada» junto al título y una línea que lo explica. En «Sacar pedido», su enlace viejo no da un 404 seco: vuelve a la búsqueda con el aviso rojo «Esta sala está desactivada: ya no se le sacan pedidos…», sin el nombre de la sala.
- **Compartir un PDF desde el teléfono:** es un componente compartido, `<x-rutas.compartir-pdf :url :archivo :titulo :que />`, y todo PDF que el vendedor tenga que guardar o mandar lo usa en vez de un enlace de descarga: Clientes (cada CCF), «Por entregar» (cada CCF) y «Mi salida» (el PDF del día, el de hoy y el de cada día anterior), desde el 03/12/2026. **Por qué:** en el iPhone, sobre todo con el sistema instalado como app, un PDF que se descarga (o que se abre en la misma ventana) queda a pantalla completa sin forma de guardarlo, mandarlo ni volver (en Android, el enlace de descarga sí bajaba el PDF). Pinta dos botones secundarios del mismo ancho, «Ver PDF» y «Compartir», con el número o el día para el lector de pantalla. «Ver PDF» abre una ventana aparte (`target="_blank" rel="noopener"`), que en el iPhone trae su botón de compartir y se cierra para volver. «Compartir» baja el PDF y abre el menú de compartir del aparato (`navigator.share` con el archivo: Guardar en Archivos, Drive, WhatsApp). No solo en el iPhone: Chrome en Android y Chrome o Edge en la computadora también comparten archivos y abren su menú; solo donde no se puede compartir (Firefox, por ejemplo) lo descarga. Mientras baja dice «Preparando…» y no se puede tocar dos veces. Si el teléfono pide tocar de nuevo (Safari), el archivo queda listo y lo dice; sin señal, «No se pudo traer el PDF. Revisá la señal y probá de nuevo.»; con la sesión cerrada, «Se cerró la sesión. Volvé a entrar y probá de nuevo.»; si el PDF ya no está o la ruta redirige (un día de «Mi salida» que ya no se puede abrir), «Ese PDF ya no está. Recargá la página.», sin seguir la redirección, así al recargar la página dice por qué. Nunca comparte otra cosa que el PDF. El Alpine va escrito en el componente (`Alpine.data` en `alpine:init`, una sola vez por página con `@once`) y el botón lleva `x-cloak`: sin JavaScript no se ve y «Ver PDF» anda igual (el layout del vendedor esconde `x-cloak` como los demás). La ruta del PDF responde en el navegador (`inline`), nunca como adjunto. En «Por entregar», si el CCF salió de un pedido, «Hoja para firmar» va arriba a todo el ancho y los dos del PDF debajo. En la oficina, el detalle del viaje no lleva el componente: tocar la sala o el número abre el CCF en otra ventana, `inline`, nunca como descarga (03/12/2026).

### Pedidos y entregas (26/11/2026)

Rutas › «Pedidos y entregas» (`rutas/pedidos-y-entregas`): la pantalla de la dueña para el celular, de solo mirar. Permiso `rutas.pedidos-entregas.ver` (Jefatura y Administrador). Jefatura y el Administrador entran a Rutas por ella (pedido de Melqui, 26/11/2026); el jefe de vendedores, por el Tablero. Es la primera opción de la barra de Rutas para quien la ve.

- **Período** (30/11/2026): tres pastillas que son enlaces, **Hoy**, **Día anterior** y **Últimos 7 días** (`?periodo=hoy|anterior|7dias`, «atrás» funciona; cualquier otro valor es Hoy), en `flex flex-wrap gap-2`, del ancho de su texto para que entren en una fila a 375 px; la elegida en índigo con `aria-current="page"`. El día anterior es el último de trabajo: el domingo no se trabaja, así que el lunes (y el domingo) es el sábado. Los últimos 7 días van de hace 6 días a hoy. Las direcciones viejas `?periodo=ayer` y `?periodo=semana` llevan a las nuevas.
- **El día en grande** debajo de las pastillas (`text-2xl font-semibold`): «Sábado 28/11/2026», o el rango «24/11/2026 al 30/11/2026» en los últimos 7 días. Con un día, dos flechas que son enlaces con el secundario de la guía, en `grid max-w-md grid-cols-2 gap-2`: «‹ Día anterior» a la izquierda y «Día siguiente ›» a la derecha (`col-start-2`), de a un día de trabajo (se saltan el domingo) con el día en la URL (`?dia=AAAA-MM-DD`). «Día siguiente» no pasa de hoy y no aparece en hoy; «Día anterior» no va antes de `rutas.entregas_desde`. Un `?dia=` que no es una fecha, es futuro, viene en lista o es anterior a ese límite se ignora y muestra hoy. Si el día es hoy o el día anterior, su pastilla va elegida; si es otro, ninguna. Debajo, «Actualizado a las HH:MM». Sin recarga automática.
- **Cinco bloques, en el orden en que pasa el día** (Melqui, 30/11/2026: antes «Salió hoy» iba dentro de la fábrica y contaba también lo sacado el sábado, y no cuadraba con los pedidos de arriba): **Sacaron los vendedores** (lo que entró en el período), **Salió de la fábrica** (lo que salió en el período, aunque se haya sacado otro día), **Sigue en la fábrica** (lo de ahora, de cualquier día: «Terminados, esperan que los traigan», «Armando» y «Sin empezar»), **Entregado** y **Vendido**.
- **Concisa, que diga cuál pedido es** (Melqui, sobre las capturas): cada bloque es la caja de la guía con el título en negrita y el total chico al lado («Sacaron los vendedores · 1», «Salió de la fábrica · 6», «Entregado · 2 (1 no se pudo)», lo que no se pudo en rojo). Sin números gigantes, sin tablas de conteo ni frases como «pedidos entraron hoy».
- **La lista a la vista, una línea por pedido o entrega** (`rutas/_pye-lista`), **sin N.º de pedido** (30/11/2026: «no tiene que tener correlativo cada pedido»): a la izquierda la sala, o «Sala · CCF …0004» en lo entregado (el CCF se queda: sirve para cobrar); a la derecha lo que importa: quién lo sacó (siempre, también en el celular), el atraso solo si pasa de un día («hace 4 días», en ámbar), la hora, ✓ verde o «No se pudo» en rojo. Lo que salió y se había sacado otro día lleva al lado de la sala un aviso chico gris, «del sábado» (más de una semana antes, «del 06/11»). El resto de un pedido que ya salió en parte, «resto». El nombre no se corta: si no entra, la línea sigue abajo. Quién lo entregó va en letra chica solo donde la tarjeta es ancha (`hidden sm:inline md:hidden xl:inline`). Subgrupos con un subtítulo gris en mayúsculas chicas y su total («Sin empezar · 3», o la zona).
- **Hasta 8 líneas por grupo**; el resto, detrás de «Ver los N restantes» (`<details>` con un `summary` de 44 px, «Ocultar» con Alpine).
- **Vacío, en una línea:** «Nada hoy.», «Nada ayer.», «Nada el sábado.» o «Nada en los últimos 7 días.» («Nada en la fábrica.» en «Sigue en la fábrica», que es lo de ahora). Lo vendido, en una línea: «$100.50 sin IVA · 3 facturas».
- Una columna en el celular; desde `md`, dos (`md:grid-cols-2 items-start`). Cada tarjeta lleva `min-w-0`: sin eso, un renglón sin cortes ensancha la grilla y aparece el scroll de lado a 375 px.
- Solo mira: sin formularios. El único botón es el principal «Sacar un pedido» del encabezado, con `rutas.pedidos.registrar`.
