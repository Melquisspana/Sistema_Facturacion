# Registro de cambios

Este archivo registra los cambios relevantes del proyecto siguiendo el formato de Keep a Changelog, con categorías en español y las entradas más recientes primero.

Cada despliegue a producción lleva la etiqueta `vAAAA.MM.DD` (con `.2`, `.3`… si hay más de uno el mismo día) y su entrada en este archivo, con la fecha y los cambios incluidos. Los cambios pendientes se agrupan en `[Sin publicar]`. No se incluyen datos del servidor ni detalles operativos del despliegue.

El historial anterior a este archivo está en el registro de git.

## [Sin publicar]

## [2026.12.30] - 2026-12-30

El sistema avisa si la orden de compra del correo no es igual al pedido o al CCF, y la imprime junto al CCF (#531). Cinco librerías se ponen al día por avisos de seguridad (#532). Sin migraciones ni permisos nuevos.

### Agregado

- Llegó de pedidos y la ficha del pedido: cada sala dice si la orden del correo es igual al pedido. Si no lo es, muestra qué cambia producto por producto y los dos montos, y se elige «Facturar así» o «Esperar orden nueva» (#531).
- Pedidos: «Esperar orden nueva» descarta la orden y el pedido queda esperando la otra. Se deshace con «Volver a usarla» (#531).
- CCF: el editor compara la orden con las líneas, también en los CCF que no salen de un pedido, y se actualiza al cambiar cantidades. Si hay diferencia, generar y emitir piden confirmarla y queda en la bitácora (#531).
- Órdenes de compra: avisa si la orden distinta llegó con el CCF ya generado, si llegó otra con el mismo número antes de facturar y si no se pudieron leer los productos. Estos avisos no frenan (#531).

### Cambiado

- CCF: «Imprimir» saca el CCF y su orden en un solo PDF cuando la orden llegó por correo. «Ver PDF», «Descargar» y los correos al cliente y a contabilidad siguen siendo solo el CCF (#531).

### Seguridad

- Dependencias: cinco librerías se actualizan por nueve avisos del 26 y 28 de diciembre (#532).

## [2026.12.28] - 2026-12-28

La planilla dice con claridad qué está mal escrito y avisa si la fecha de pago ya pasó (#529). Sin migraciones ni permisos nuevos. No cambia ningún cálculo de sueldos, ISSS, AFP, renta ni días.

### Agregado

- Planilla: si la fecha de pago ya pasó, la revisión lo avisa y ofrece «Poner la de hoy». Nunca cambia sola, y si ese día no se puede pagar lo mismo dice por qué (#529).
- Planilla: si el mismo adelanto está en dos renglones que juntos pasan de lo que queda, se avisa al guardar «Preparar» y no recién al generar (#529).

### Cambiado

- Planilla: la ficha de la planilla, la de la persona, Pagos y los avisos nombran la quincena en palabras. El código queda solo en el número del recibo impreso (#529).
- Planilla: en el celular la hoja para firmas se desliza dentro de su cuadro. El papel sale igual (#529).

### Corregido

- Planilla: un monto negativo o que no se entiende dice de quién es y vuelve con todo lo escrito. Antes el aviso no se entendía y se perdía lo escrito (#529).
- Planilla: un monto con una letra, como «5O.00», ya no pasa solo a otro número (#529).
- Planilla: con dos adelantos por descontar, el aviso dice que son dos en vez de uno con la suma (#529).

## [2026.12.27] - 2026-12-27

La planilla de la quincena sale en 3 toques y un correo la recuerda (#526), los adelantos se descuentan con un toque y tienen su pantalla (#527) y cada uno lleva su comprobante (#525). Sin migraciones ni permisos nuevos. No cambia ningún cálculo de sueldos, ISSS, AFP, renta ni días.

### Agregado

- Planilla: arriba de todo sale la quincena que toca, con el día de pago y un solo botón para hacerla, seguirla o imprimirla. El Inicio la muestra desde dos días de trabajo antes del pago (#526).
- Planilla: un correo por quincena la recuerda dos días de trabajo antes, a las 7 de la mañana, sin nombres ni importes. Si ya está generada, no sale (#526).
- Planilla: «Descontar todo» en «Preparar», con el monto a la vista para poner menos y «No descontar». Si no se toca, no se descuenta nada (#527).
- Planilla: «Cambiar algo antes» deja la planilla en borrador desde la revisión, sin tener que generarla (#527).
- Planilla: la pantalla «Adelantos» dice cuánto deben en total, quién y en qué quincena se descontó. Al dar uno nuevo muestra cuánto va a deber la persona y avisa si pasa de una quincena (#527).
- Planilla: un adelanto mal anotado se borra escribiendo el motivo, si ninguna planilla lo menciona. Queda en Auditoría (#527).
- Planilla: cada adelanto tiene su comprobante para imprimir, también desde el celular (#525).

### Cambiado

- Planilla: la fecha de pago se propone sola, el 15 o el último día del mes, y el sábado si cae domingo (#526).
- Planilla: la hoja de firmas y los recibos se imprimen juntos, y el recibo dice la fecha de pago (#526).
- Planilla: las quincenas se nombran en palabras, «Segunda quincena de diciembre», y donde decía «anticipo» dice «adelanto» (#526, #527).
- Planilla: el comprobante reimpreso repite la cuenta que se firmó y dice aparte lo que ya se descontó (#527).

### Corregido

- Planilla: si otra planilla ya descontó el adelanto, el borrador lo dice. Antes pedía anotarlo de nuevo y se podía descontar dos veces (#527).
- Planilla: un adelanto dejado en 0 ya no queda como descontado, y descontar uno ya no apaga el aviso del otro (#527).
- Planilla: un monto escrito «1,250.00» queda en 1250.00 y no en 1.25 (#527).
- Planilla: un doble toque en «Sí, generar la planilla» ya no termina en un aviso de que ya existe (#527).
- Planilla: el adelanto con el pago revertido ya no saca un comprobante para firmar, y reenviar un formulario ya usado con otros datos avisa que no se registró nada (#525).
- Planilla: los impresos ya no sacan una hoja vacía de más (#525).

## [2026.12.23] - 2026-12-23

Claude puede dejar un crédito fiscal en borrador (#519, #522), Cobros y Planilla quedan listos para el cambio de año (#521) y se corrige un aviso de seguridad (#520). Sin migraciones ni cambios de permisos. El módulo «Borradores de Claude» nace apagado.

### Agregado

- Facturación: Claude deja un crédito fiscal en borrador a pedido, con el precio, el descuento, la condición y la retención que pone el sistema. Si falta un dato, no guarda nada y pregunta. Revisarlo y emitirlo sigue siendo de una persona. Se prende en Configuración › Módulos (#519).
- Facturación: antes de dejar el borrador frena si la orden ya se usó, si la sala tiene otro borrador abierto, un rechazado sin rehacer o mercadería de la fábrica sin facturar, y dice cómo se resuelve. Hasta 5 borradores suyos sin emitir a la vez (#519).
- Facturación: la misma orden con un cero de más o de menos también frena, y el borrador avisa si el monto no cuadra con la orden del correo o si hay otro igual de la misma sala. Los avisos se ven en la ficha y en el editor (#522).
- Facturación: la lista, la ficha y el editor dicen cuándo un borrador lo dejó Claude y qué revisar (#519).

### Cambiado

- Facturación: la ficha de cualquier borrador muestra el aviso de orden repetida, que antes salía solo en el editor, y la ficha de los documentos dice si es contado o crédito (#519).
- Facturación: en el formulario del CCF, el monto de cada orden del correo dice «sin IVA» (#522).
- Órdenes de compra: se leen también las de 11 y 12 números, y a una corta le avisa si le falta un número (#521).
- Planilla: «Renta antes del sistema» muestra también a quien se fue y puede estar en un recálculo, conserva a la vista lo ya confirmado y en enero abre en el año que se cierra (#521).

### Corregido

- Cobros: el albarán entra con su orden aunque tenga de 11 a 15 números. Antes, si no eran 14, entraba sin orden y la factura quedaba «por entregar» (#521).
- Cobros: un albarán que entró sin orden y vuelve a llegar con ella se completa, sin quedar dos veces (#521).
- Cobros: la nota de devolución encuentra su CCF aunque el mismo número exista en dos años, y ya no se ofrece enlazar el albarán que trae la orden de otro CCF (#521).
- Facturación: si Hacienda contesta con un motivo que no es texto, emitir, consultar, invalidar y las pantallas de contingencia ya no dan error, y el motivo queda guardado (#521).
- Rutas: en Ventas, una nota de crédito con descuento resta lo que vale y no el importe sin descontar. Cambian un poco también los meses pasados que tengan averías con descuento (#521).

### Seguridad

- axios pasa a 1.22.0. `npm audit` queda sin avisos (#520).

## [2026.12.22] - 2026-12-22

Una red interna aparte para leer la base sin alcanzar al firmador (#517). Sin migraciones, sin cambios de permisos y con la misma versión de la aplicación.

### Agregado

- Servidor: `mysql` entra también a una red interna sin internet, `consultas_base`, para un servicio de solo lectura que vive en otro proyecto de compose y usa su propio usuario, que solo puede leer vistas. La aplicación y el firmador siguen en su red de siempre (#517).

## [2026.12.21.2] - 2026-12-21

La fecha tope de entrega de los pedidos web por ruta (#513), los datos que ya no traban un documento con el motivo del rechazo a la vista (#514) y una librería con aviso de seguridad (#515). Sin migraciones ni cambios de permisos.

### Agregado

- Pedidos web: el pedido por ruta tiene una fecha tope de entrega, el día del pago en El Salvador más 10 días corridos. El vendedor la ve en «Por entregar» («A más tardar: …») y la oficina en «Pedidos web»; la página la recibe con los avisos «preparando» y «en ruta». Sin zona no lleva fecha (#513).
- Pedidos web: el que pasa su fecha sin entregarse lleva «Se pasó la fecha», sube a «Requieren atención» y sale en el correo de avisos, que dice desde qué día está atrasado (#513).
- Facturación: la ficha de un documento rechazado muestra siempre el motivo de Hacienda y qué hacer. Si ya hay una copia, la enlaza y pide no duplicar otra vez; si es de una refacturación, manda a «Refacturar». «Pendientes de envío» muestra el mismo motivo (#514).

### Cambiado

- Facturación: lo que frena un documento antes de salir se lee en español, con el dato, cuánto debe medir y dónde se corrige (#514).
- Exportación: el borrador y el PDF muestran la dirección y el teléfono que van a viajar a Hacienda (#514).

### Corregido

- Pedidos web: si la factura se invalida con otra que la reemplaza, el pedido sin entregar pasa a la nueva y sigue en «Por entregar». Antes desaparecía de la lista del vendedor. La factura vieja ya no se puede registrar ni cobrar desde una salida (#513).
- Facturación: ya no traban el documento una dirección vacía en el CCF, un teléfono de menos de 8 caracteres, un código de producto de más de 25 letras ni una etiqueta de orden de compra de menos de 3. El NIT de la empresa viaja sin guiones (#514).
- Invalidación: el pasaporte, el carnet u otro documento del cliente viaja igual que en el documento emitido. Antes se le quitaban las letras y los signos (#514).

### Seguridad

- league/commonmark pasa a 2.11.1. `composer audit` queda sin avisos (#515).

## [2026.12.21] - 2026-12-21

El NRC de un cliente ya no hace que Hacienda rechace el documento por llevar guion (#512). Sin migraciones ni cambios de permisos.

### Cambiado

- Clientes y Facturación: los buscadores encuentran a un cliente por su NRC con guion o sin guion: el directorio de clientes, las pantallas para hacer un documento, el CCF de una nota de crédito y el documento que reemplaza a otro (#512).
- Facturación: la bitácora de la firma anota cuando el NRC del documento guardado se corrigió antes de firmar (#512).

### Corregido

- Clientes: el NRC se guarda solo con números, aunque se escriba con guion o espacios, y se exige que tenga de 2 a 8. Antes se guardaba con guion y Hacienda rechazaba el documento con «receptor/nrc no cumple el formato» (#512).
- Facturación: el NRC de la empresa y el del cliente viajan solo con números en todos los tipos de documento. Un documento generado antes de este cambio se corrige al firmarlo, y también al volver a firmarlo en contingencia (#512).
- Clientes: al editar un cliente que no es contribuyente y tiene guardado un NRC que no sirve, el formulario muestra ese campo con el error. Antes el campo quedaba escondido y no había cómo corregirlo (#512).

## [2026.12.20.2] - 2026-12-20

«Refacturar» con notas parciales que el cliente ya descontó (#510) y las librerías con los avisos de seguridad de mediados de diciembre (#508). Sin migraciones ni cambios de permisos.

### Cambiado

- Facturación: «Refacturar» acepta un CCF con notas de crédito parciales que el cliente ya descontó. La nota de la refacturación anula solo lo que le falta al CCF, bolsa por bolsa, con su propio IVA y su propia retención, y el CCF nuevo sigue por la venta entera. Si el redondeo del IVA no deja llegar a $0.00 justo, la nota baja el gravado de a un centavo hasta que cabe, y la pantalla dice en cuánto queda el CCF viejo (#510).
- Facturación: una nota parcial cuenta como descontada solo si Hacienda la aceptó, está «Pagada» en Cobros, no tiene un pago en revisión y no está en un PPQ que todavía se arma. Si no, «Refacturar» muestra una caja ámbar que nombra la nota y dice qué hacer (#510).
- Facturación: la confirmación de «Refacturar» dice el monto de la nota, nombra las parciales con su monto y muestra la resta. «Usar la nota que ya hiciste» acepta una nota hecha a mano por lo que falta (#510).
- Facturación: la nota de una refacturación se frena también al firmar, al transmitir y en los lotes de contingencia si apareció otra nota, o si una parcial dejó de valer o de estar descontada. Antes solo se miraba al «Generar» (#510).

### Corregido

- Cobros: el CCF viejo anulado por una refacturación aceptada queda con saldo $0.00 y cuenta como saldado. Antes podía mostrar un saldo por cobrar que no existe o un negativo (#510).
- Cobros: la nota parcial ya descontada de un CCF refacturado no pasa a «no aplica», y su AC04 no frena el pase del albarán al CCF nuevo (#510).

### Seguridad

- Guzzle pasa a 7.19.1, FPDI («PDF + orden») a 2.6.12 y Symfony a 7.4.27, con sus dependencias. Se cierran los 28 avisos de seguridad y `composer audit` queda sin avisos. FPDI ahora tiene un tope de 32 MB al descomprimir: una orden de compra fuera de lo normal sale con el aviso de que no se pudo unir (#508).

## [2026.12.20] - 2026-12-20

El botón «Refacturar» para un CCF que el cliente no pudo registrar (#507) y la Quincena 25 en borrador, sin descuentos y con freno para quien no le toca (#506). Sin migraciones ni cambios de permisos.

### Agregado

- Facturación: la ficha de un CCF aceptado tiene «Refacturar», dentro de «Revertir con nota de crédito». Con un toque deja en borrador el CCF nuevo con fecha de hoy y la nota de crédito exacta que deja al CCF viejo en $0.00; si el cliente tiene el % en la nota, se calcula para que el neto sea el mismo. Si el CCF nuevo ya se hizo (a mano o con «Duplicar»), se elige de la lista y no se crea otro; lo mismo con una nota que ya lo deje en $0.00. No se emite nada en ese paso: cada documento se emite desde su ficha (#507).
- Cobros: cuando Hacienda acepta el CCF nuevo y la nota de una refacturación, el albarán del CCF viejo pasa solo al nuevo. Si no puede pasar, la ficha dice por qué y ofrece «Pasar el albarán al CCF nuevo» (#507).
- Facturación: las fichas del CCF viejo, del nuevo y de la nota dicen a qué refacturación pertenecen, qué falta emitir y cómo terminó (#507).

### Cambiado

- Planilla: la Quincena 25 se arma en borrador, igual que el aguinaldo. Tiene un solo campo «Quincena 25» por persona, con lo de ley debajo, «Imprimir el borrador», «Guardar sin generar» y «Generar la Quincena 25». Los impresos dicen «Quincena 25» y no «aguinaldo» (#506).
- Planilla: la Quincena 25 no admite descuentos, ni anticipos ni terceros, porque la ley la manda pagar entera. El anticipo pendiente queda para la quincena siguiente (#506).
- Planilla: la Quincena 25 no deja guardar ni generar un monto para quien gana más de $1,500 al mes, entró después del 14 de enero o se dio de baja con el borrador armado. El motivo sale en su fila y lo escrito no se pierde (#506).
- Facturación y Cobros: mientras un CCF se refactura no se le hace otra nota por el total, no entra a un PPQ (ni desde Cobros ni a mano) y su nota se frena si llega un pago. No se puede refacturar un CCF con pagos registrados o en revisión, con un borrador de nota o dentro de un PPQ que todavía se arma (#507).

## [2026.12.14.2] - 2026-12-14

La franja de contingencia de arriba de las pantallas, que ahora sale solo cuando hay algo que hacer, y «Activar modo contingencia», que pasa a «Pendientes de envío» (#504); y las NC ya descontadas o con un pago en revisión, que ya no se agregan a un PPQ a mano, por Gmail ni desde la búsqueda (#503). Sin migraciones ni cambios de permisos.

### Agregado

- Facturación: botón «Contingencia» en la cabecera, que abre «Pendientes de envío». Sale solo con el modo contingencia habilitado y para quien maneja la contingencia (#504).
- Contingencia: «Pendientes de envío» puede mostrar solo los documentos de una contingencia, primero los que faltan enviar, con «Ver todos» para volver a la lista completa. Se llega así desde «Revisar» o desde la ficha de la contingencia (#504).

### Cambiado

- Contingencia: la franja de arriba de las pantallas sale solo si hay algo que hacer (#504):
  - la contingencia activa, con «Terminar contingencia», como antes;
  - «Hay N documentos firmados sin enviar a Hacienda»;
  - una línea por cada contingencia terminada que todavía tiene algo pendiente: qué falta (el aviso, los documentos sin sello o el Informe Técnico si duró tres días o más), el plazo, «Por vencer» o «Vencido» en negrita, y «Revisar»;
  - ya no salen siempre el enlace a «Pendientes de envío», el desplegable para activar ni una caja por cada contingencia terminada, aunque no tuviera nada pendiente.
- Contingencia: «Activar modo contingencia» pasa a «Pendientes de envío». Con una contingencia activa no se ofrece (#504).
- Contingencia: «Revisar» lleva adonde está la acción. Si solo faltan documentos por enviar y todavía hay plazo, va a «Pendientes de envío» con los de esa contingencia. Si falta el aviso o ya venció todo, va a la ficha. La ficha muestra los mismos plazos que la franja (24 h del aviso y 72 h de cada lote) y, mientras haya plazo, un enlace para enviar los documentos sin sello (#504).
- Contingencia: los colores de la franja se leen en modo oscuro, y «Revisar», el enlace de documentos y «Terminar contingencia» miden 44 px de alto en el celular. La guía de pantallas suma la sección «Franja de contingencia» (#504).
- PPQ: la búsqueda ya no ofrece agregar una NC que el cliente ya descontó o que tiene un pago en revisión: dice «No disponible para PPQ» y explica el motivo (#503).
- PPQ: una NC con un pago en revisión en Cobros tampoco entra sola al armar, entre las NC nuevas del lote ni en «Dejar listos» del TXT, porque si ese pago se confirma ya estaría descontada. Para los CCF y para «Eliminar lote» no cambia nada (#503).
- PPQ: si «quitar cobro» no acepta el motivo, la ficha del lote dice «No se quitó el cobro» y por qué. Antes ese aviso salía solo en la franja de arriba de la pantalla (#504).

### Corregido

- Contingencia: un documento rechazado ya no deja su contingencia pendiente para siempre, y una contingencia vencida ya no muestra como vigentes los plazos de otras partes. La franja y la ficha cuentan como pendiente solo lo firmado y sin sello, igual que el envío y los correos (#504).
- Contingencia: cada error sale una vez, debajo de su campo, al activar y en «Guardar corrección». Antes la franja de arriba repetía el error del tipo, del motivo o del cese de cualquier formulario (#504).
- PPQ: una NC que el cliente ya descontó en un pago, o con un pago en revisión en Cobros, ya no se agrega a un lote a mano ni desde Gmail. Se rechaza antes de guardar nada y el aviso dice por qué (#503).
- PPQ: una NC de este sistema que entró a un lote por Gmail y que el cliente ya descontó en el pago neto del TXT se reconoce como descontada y no vuelve a un lote. Corrige también la lista del TXT, «Dejar listos» y el Excel «desde inicio» (#503).
- PPQ y Cobros: el informe del TXT y los motivos de Cobros que nombran un lote ya no dicen «PPQ PPQ» cuando la referencia empieza así (#503).

## [2026.12.14] - 2026-12-14

El aguinaldo en borrador antes de generarlo (#500), eliminar un PPQ ya presentado y las NC ya descontadas que no vuelven solas a un PPQ (#501), los productos de cada pedido en el orden de la hoja del cliente (#497), dos cortes seguidos en contingencia (#499), el aviso «Sin internet» en el celular del vendedor (#498), el código de un producto eliminado (#496) y Laravel 12.77 con los avisos de seguridad de diciembre (#502). También entran los datos de ejemplo inventados en pruebas, plantillas y comentarios (#493, #495). Sin migraciones nuevas ni cambios de permisos: a migraciones ya aplicadas solo se les cambiaron comentarios y el formato, sin cambiar lo que hacen.

### Agregado

- Planilla: el aguinaldo se arma primero en borrador. «Armar el aguinaldo en borrador» lo deja sin generar y sin deber nada, y su ficha tiene «Imprimir el borrador», con la hoja y el recibo sellados «Borrador» y sin firmas, y «Cambiar montos o generar» (#500).
- Rutas: el celular del vendedor también tiene el aviso «Sin internet». Con el modo contingencia habilitado, si abre una pantalla sin señal ve «No se pudo abrir el sistema», y la pantalla se vuelve a abrir sola cuando vuelve la señal. Si toca un botón que manda datos sin señal, como «Entregado», el aviso no sale y esa pantalla no se vuelve a abrir sola, para no anotar dos veces una entrega (#498).

### Cambiado

- Planilla › aguinaldo (#500):
  - cada persona tiene un solo campo, «Aguinaldo», con lo de ley debajo y la marca «cambiado» si no coincide;
  - «Guardar sin generar» guarda y vuelve a la ficha para imprimir otra vez;
  - al generar avisa a quién se le da más o menos que lo de ley, con los dos montos, sin frenar. Después queda fijo, como siempre;
  - la hoja y el recibo dicen «Aguinaldo 2026 para firma», «Detalle del aguinaldo» y el año, en vez de quincena y período;
  - el pie de la hoja y del recibo dice «En el aguinaldo el sistema no descuenta ISSS, AFP ni renta», en vez de que son una propuesta del sistema revisada por una persona;
  - quincenas, vacaciones e indemnización siguen igual.
- PPQ: «Eliminar lote» sirve en cualquier momento: armado, presentado, con el reporte del caso u observado. La ficha dice por qué no se puede, en lugar del botón, si (#501):
  - tiene pagos o el TXT de pagos subido;
  - sus CCF están en un quedan de Cobros;
  - un documento también está en otro PPQ vigente;
  - un CCF tiene la constancia de «recibido» de otro lote.
- PPQ: eliminar un PPQ ya presentado pide el motivo en un diálogo que explica lo que pasa (#501):
  - sus CCF y NC vuelven a «por presentar»;
  - el «recibido» del caso y la presentación de ese lote no se borran: quedan como «Descartado» en Cobros;
  - el motivo queda en una nota de cada documento, en las observaciones y en la auditoría;
  - lo pagado, el archivo de NC y lo que el caso ya había devuelto no se tocan;
  - si el PPQ nuevo lleva el mismo número de caso, se registra un «recibido» nuevo.
- Pedidos de sala: los productos de cada pedido salen en el orden de la hoja del cliente, por la posición de cada producto en la orden de compra, y no en el orden en que se cargaron. Lo que no tiene posición va al final, por nombre (#497):
  - Fábrica: el pedido, la caja, la hoja de despacho y «Hechos hoy»;
  - el correo del día y su PDF de despacho;
  - oficina: el pedido, su hoja, corregir, anular, «No mandar lo que falta», la auditoría y los avisos de cantidades;
  - vendedor: sus pedidos, «No vino» en Por entregar y Clientes;
  - Facturación: lo que llegó de fábrica y la propuesta del CCF.
- Rutas: al vendedor, la página «Sin internet» ya no le muestra cómo entrar por la red del local, que es solo de la oficina. Facturación, Contabilidad, Jefatura y el jefe de vendedores la siguen viendo. Si a alguien le cambian el rol sin salir, en la próxima pantalla el teléfono guarda el aviso que le corresponde (#498).
- Transmisión a Hacienda: si Hacienda o la red cortan la respuesta a mitad de un envío, el documento ya no se vuelve a mandar por su cuenta sin quedar anotado. El envío queda en duda y lo resuelve la consulta a Hacienda, así nunca sale dos veces sin registro. Puede aparecer algún «error de conexión» que antes no se veía (#502).
- Productos › Exportación: el aviso «Sin agrupar» dice que ahí caen las presentaciones del catálogo anterior y las de un Excel importado, y que se agrupan importando otra presentación con el mismo nombre. Para quien gestiona el catálogo, la palabra «importando» lleva a la pantalla de importar (#493).
- Importaciones: las plantillas de salas y de precios traen filas de ejemplo inventadas, y se pueden importar tal cual sin errores (#493).
- Datos de ejemplo: los datos iniciales traen productos inventados, y las pruebas, los comentarios y los textos de ejemplo usan productos, salas, albaranes y órdenes de compra inventados. En pantalla solo cambian textos de ejemplo: el del número de albarán en Facturación, Cobros, PPQ y NC de exportaciones, el de los dos avisos de error del albarán de la NC, los nombres de ejemplo de la ficha de productos de exportación y la descripción del ajuste «Dígitos de la sala en la orden de compra». La ayuda del comando `ppq:sala-codigo` también usa un ejemplo inventado (#493, #495).

### Corregido

- Contingencia: con dos cortes seguidos, la segunda contingencia ya no empieza antes de que termine la primera. Entre dos contingencias queda por lo menos un segundo (#499):
  - el documento emitido hasta el fin de la anterior, inclusive, no pasa a contingencia: queda firmado y sin cambios, y aparece enseguida en «Para revisión manual» con el motivo, por ejemplo «la contingencia anterior terminó a las 10:05:00 y este documento se emitió antes o en ese mismo segundo»;
  - corregir el cese ya no deja encimar una contingencia con la siguiente, y avisa que el cese tiene que quedar antes del inicio de la otra;
  - si dos períodos quedaron encimados por otro camino, el aviso no se arma ni sale a Hacienda;
  - una contingencia que terminó sin documentos ni avisos no frena a la siguiente.
- PPQ: una NC que el cliente ya descontó no vuelve sola a un PPQ nuevo al armar desde Cobros, al completar un lote ni con las NC sueltas del cliente. Queda afuera la que tiene pago registrado en Cobros o la que el cliente ya descontó en el pago neto de su CCF en el TXT, aunque ese lote se haya eliminado (#501).
- Cobros: el informe del TXT ya no ofrece devolver al siguiente PPQ, como «no descontada», una NC ya pagada: va en «No aplican», con el motivo de que el cliente ya la descontó antes (#501).
- PPQ: el diálogo y las notas ya no dicen «PPQ PPQ» cuando la referencia empieza así (#501).
- Planilla › aguinaldo: quitar a alguien y volver a agregarlo ya no le suma su sueldo. Dentro de un aguinaldo el salario queda en 0.00, va un solo monto por persona y el nombre del concepto lo pone el sistema (#500).
- Productos: crear o editar un producto con el código interno o el código de barra de uno eliminado daba error 500. Ahora el aviso sale debajo del campo, dice de qué producto es el código y pide usar otro, porque un producto eliminado no se recupera desde el sistema. Si otra persona guarda el mismo código al mismo tiempo, sale el mismo aviso (#496).
- Importación de precios (#496):
  - una fila con el código de un producto eliminado, o con el código de barra de otro producto, queda con su error y las demás entran; antes se cortaba toda la importación con error 500;
  - una fila sin código interno ni código de barra se ignora con su aviso; antes entraba como un producto sin código;
  - una fila sin código interno avisa por el código de barra que trae;
  - un código de barra «0» queda guardado, y el mismo archivo se puede volver a importar sin error.

### Quitado

- Exportaciones: el comando `exportacion:unificar-catalogo`, que agrupaba el catálogo anterior. Ya se usó y no queda nada que agrupar con él (#493).

### Seguridad

- Laravel pasa de 12.75 a 12.77, el lector de PDF de albaranes y órdenes de compra (pdfparser) de 2.12 a 2.15, y Guzzle, html5 y Pint a sus versiones corregidas, con sus dependencias: 25 paquetes en total. Se cierran los 12 avisos de seguridad de diciembre y `composer audit` queda sin avisos (#502).

## [2026.12.06] - 2026-12-06

Laravel 12.75 con sus arreglos de seguridad (#489), montos con la letra e que daban error 500 (#489, #491), la posición en la orden de compra guardada en cada producto (#492) y el CCF del detalle del viaje en otra ventana para el iPhone (#488). Una migración: `productos.posicion_oc`. Sin cambios de permisos.

### Agregado

- Productos: campo «Posición en la orden de compra» en la ficha, opcional, de 1 a 999. Lo cambia quien gestiona productos y cada cambio queda en la bitácora (#492).
- Productos: comando `productos:cargar-orden-oc {archivo} {--aplicar}`. Carga las posiciones desde un CSV privado sin pisar las que se pusieron o quitaron a mano, y termina diciendo cuántas diferencias quedan (#492).

### Cambiado

- Facturación y Rutas: el orden de la orden de compra sale de la posición de cada producto y no de una lista fija en el código. Vale para el `numItem` del CCF, su PDF, el editor del borrador y Sacar pedido. Lo que no tiene posición va al final, por nombre (#492).
- PPQ: el alta por Gmail guarda el albarán y su renglón juntos o no guarda nada, igual que la vía local (#491).
- Rutas: en el detalle del viaje, la sala y el número del CCF abren el PDF en otra ventana en vez de descargarlo (#488).
- Avisos por AJAX: cuando se juntan varios errores, el final dice «(y 1 error más)» (#491).

### Corregido

- Los montos y cantidades escritos con la letra e (`1e3`, `1e-5000`) se rechazan con un aviso en el campo (#489, #491):
  - en PPQ se guardaban como 0.00 o terminaban en error 500;
  - en Facturación (precio, descuento y cantidad a acreditar de la NC) y en Planta (recepciones y traslados) daban error 500.
- Rutas: en el iPhone, el PDF del CCF del detalle del viaje quedaba a pantalla completa, sin forma de guardarlo, mandarlo ni volver (#488).
- Productos: al editar un producto, «Tipo de producto» salía vacío y había que volver a elegirlo (#492).

### Seguridad

- Laravel pasa de 12.71 a 12.75 junto con sus dependencias, y `composer audit` queda sin avisos (#489).

## [2026.12.04] - 2026-12-04

El vendedor ve y comparte desde el iPhone el PDF del CCF y el del día (#487), y los cabos sueltos de las reglas del pedido de sala (#486). Sin migraciones ni cambios de permisos.

### Agregado

- Rutas: en «Por entregar» y en «Terminar el día», cada PDF lleva «Ver PDF», que lo abre en otra ventana, y «Compartir», que abre el menú de compartir del aparato (Archivos, Drive, WhatsApp). Es el mismo componente de Clientes (#487).
- Rutas: el aviso del pedido web en la oficina lleva el enlace «Ir a Pedidos web», para quien puede abrirlo (#486).

### Cambiado

- Rutas: el PDF del CCF en «Por entregar» se abre en el navegador en vez de descargarse. El PDF de hoy lleva su fecha, así que compartido pasada la medianoche sigue siendo el de ese día (#487).
- Rutas: el «Ojo» al enlazar una tienda nueva ya no avisa por un pedido que volvió a la fábrica ni por uno que «No se trae», mira también el viaje y dice la fecha del otro pedido (#486).
- Rutas: los pedidos web dicen lo mismo en todas las pantallas: «Los pedidos web se resuelven en Pedidos web.» (#486).

### Corregido

- Rutas: en el iPhone, el PDF del CCF y el del día quedaban a pantalla completa, sin forma de guardarlos, mandarlos ni volver (#487).
- Rutas: «Compartir» dice «Se cerró la sesión» solo cuando se cerró. Si el día ya no se puede abrir, pide recargar (#487).
- Rutas: la fábrica ya no vuelve a pendiente un «No se trae» si la sala ya tiene otro pedido de ese día o de ese viaje. Antes quedaban dos (#486).

## [2026.12.02] - 2026-12-02

Montos de Planilla y de Facturación que no cuadraban (#480, #482), dos arreglos de Cobros (#483) y las reglas del pedido de sala en un solo lugar, con los cambios aprobados (#481, #484). Sin migraciones ni cambios de permisos.

### Agregado

- Rutas: la oficina tiene «No mandar lo que falta» en el detalle del pedido, con su motivo. Es el mismo cierre de la fábrica: lo que falta queda a la vista (la F en la hoja, «Cerrados con faltantes» y el correo del día) y la fábrica lo puede reabrir (#484).

### Cambiado

- Planilla: «Generar» desde Preparar ya no confirma en un clic. Muestra «Se va a generar» con el total que calcula el sistema y, si algo cambió mientras tanto, no genera y avisa el total nuevo (#480).
- Rutas, pedido de sala (#481, #484):
  - las reglas del pedido quedan en un solo lugar;
  - cualquier cambio de la oficina saca el pedido de «Terminados», y la fábrica imprime el papel nuevo;
  - con un envío ya en un CCF, la oficina no cambia la sala ni anula, pero sigue corrigiendo y cerrando lo que falta;
  - lo que volvió a la fábrica o «No se trae» ya no impide sacar otro pedido para la sala;
  - los pedidos web no se corrigen ni se anulan desde la oficina: se resuelven en Pedidos web;
  - el vendedor ve un solo aviso por motivo en todas sus pantallas.
- Excel de la contadora y paquete mensual: el «Subtotal gravado» es la base neta de descuento, y en los totales las notas de crédito restan (#482).

### Corregido

- Planilla (#480):
  - la renta se calcula sobre el ISSS y la AFP que de verdad se descuentan, también si se corrigieron a mano;
  - el adelanto con el pago revertido ya no cuenta como deuda.
- Facturación (#482):
  - Factura con exento y descuento global: el JSON ya no resta dos veces el descuento del exento;
  - exportación con descuento global: `totalGravada` es la suma de los ítems y cuadra con la regla de Hacienda;
  - el PDF y la pantalla de la Factura muestran los mismos números que el JSON;
  - la tarjeta de totales explica el $0.00 de retención en las notas de crédito cuyo CCF retuvo.
- Cobros (#483):
  - la nota de crédito que el cliente ya descontó en el pago neto del CCF no vuelve al próximo PPQ ni sale como no descontada en el Excel;
  - el TXT de pagos subido en la ficha del lote PPQ también queda registrado en Facturas por cobrar.
- Rutas (#484):
  - lo que volvió a la fábrica ya no dice «en despacho»;
  - el vendedor no puede corregir un pedido web;
  - «Facturar» un pedido web sin sala dice que es web.

## [2026.12.01] - 2026-12-01

El correo del día con solo dos PDF y legible en el celular (#477), y la app del teléfono que se pone al día sola después de una subida (#478). También entran las pruebas de las reglas del pedido de sala (#474), que no cambian nada del sistema. Sin migraciones ni cambios de permisos. `compose.yaml` le pasa `APP_IMAGE_TAG` al contenedor web.

### Agregado

- La app del teléfono se pone al día sola: al volver a ella, si hubo una subida, la página se recarga. Si había algo escrito sin mandar, no recarga: avisa arriba «Hay una versión nueva: tocá para actualizar». Pregunta como mucho una vez por minuto, y sin señal o sin sesión no hace nada. Hay una ruta nueva, `/version` (#478).
- Pruebas que fijan las reglas de hoy del pedido de sala: quién puede sacar, corregir, anular, mandar, deshacer, facturar y marcar «volvió», y en qué estado (#474).

### Cambiado

- Correo de pedidos del día:
  - lleva solo dos PDF, «Pedidos del DD-MM-AAAA» y «Vendedores del DD-MM-AAAA». El segundo tiene el día de todos los vendedores, cada uno en su página. Los PDF del día de cada vendedor en «Terminar el día» y en Viajes no cambian;
  - se adapta al ancho del celular, con letra de 16 px que el teléfono puede agrandar (#477).

## [2026.11.30] - 2026-11-30

La pantalla «Pedidos y entregas» de la dueña y el correo del día, más claros (#473, #475), y los botones de la hoja de la fábrica (#472). Sin migraciones ni cambios de permisos. En el `.env` se agrega `MAIL_LOGO_URL`.

### Cambiado

- Rutas › «Pedidos y entregas»:
  - las pastillas son «Hoy», «Día anterior» y «Últimos 7 días». «Día anterior» es el último día de trabajo: el lunes muestra el sábado;
  - la fecha va en grande, con flechas para ir de a un día; las flechas se saltan el domingo;
  - la pantalla va en el orden del día: Sacaron los vendedores, Salió de la fábrica, Sigue en la fábrica, Entregado y Vendido, cada parte con su número y sin número de pedido (#473, #475).
- Correo de pedidos del día:
  - sale de lunes a viernes a las 6 de la tarde y el sábado a la 1; el domingo no sale;
  - el resumen del correo y del PDF dice la sala, el vendedor y la hora, sin productos ni número de pedido; las hojas de despacho siguen igual;
  - el logo se muestra desde la página web y ya no llega como imagen adjunta, así que lo único adjunto es el PDF (#473, #475).
- Fábrica: «Imprimir sin mandar» va junto a «Imprimir y mandar», del mismo tamaño. Se quita «Listo para salir», y el estado se llama «Terminado en la fábrica» (#472).

## [2026.11.29] - 2026-11-29

La fábrica separa las cajas terminadas que esperan que alguien se las lleve de las que ya salieron (#470). Sin migraciones ni cambios de permisos.

### Agregado

- Fábrica: apartado «Terminados» al lado de «Por mandar», con las cajas terminadas que solo esperan que las lleven de la fábrica a la casa. Llegan ahí con «Imprimir sin mandar» o «Listo para salir». Cada una tiene «Mandar», que registra el mismo envío que «Imprimir y mandar», con las mismas validaciones, pero sin volver a imprimir: la caja ya tiene su papel. La caja que nunca sacó su papel también ofrece «Imprimir y mandar» (#470).

### Cambiado

- Correo de pedidos de las 18:00 y su PDF: «Salió de la fábrica» lista solo lo que de verdad salió. En «Quedó allá», «Terminados, esperan que los traigan» va aparte de «Armando» y «Sin empezar» (#470).
- Sacar pedido: en «Tus pedidos de hoy», un pedido terminado en la fábrica dice «Terminado en la fábrica, espera que lo traigan» (#470).

## [2026.11.28.4] - 2026-11-28

El aviso «Sin internet» del teléfono (#468) y tres arreglos de Rutas (#469). Sin migraciones ni cambios de permisos.

### Corregido

- Contingencia: al volver al sistema desde el segundo plano, el teléfono prueba la conexión 3 veces antes de mostrar «Sin internet». El aviso dice «No se pudo abrir el sistema», vuelve a probar solo cada 15 segundos y tiene «Volver a intentar». Sigue sin scripts (#468).
- Rutas › Personal: un filtro armado a mano se ignora en vez de dar error 500 (#469).
- Sacar pedido: una sala desactivada avisa que lo está, en vez de un 404 sin explicación (#469).
- Rutas: «Volver» del detalle de un pedido abierto desde Clientes vuelve a la historia de la sala (#469).

## [2026.11.28.3] - 2026-11-28

«Clientes» también para los vendedores (#467). Sin migraciones. El rol vendedor suma un permiso.

### Cambiado

- Rutas: el vendedor tiene «Clientes» en el menú de su teléfono, con las salas, su historia y el PDF del CCF para compartir. No ve el Tablero, Ventas ni montos, ni corrige o anula pedidos. El rol vendedor recibe `rutas.pedidos.ver` (#467).

## [2026.11.28.2] - 2026-11-28

El panel «Clientes» de Rutas en lugar de «Pedidos» (#466). Sin migraciones ni cambios de permisos.

### Agregado

- Rutas › Clientes: todas las salas con lo último que se les sacó (fecha, quién y cajas por producto), su último CCF y cuántos tienen por cobrar, sin montos. Cada sala abre su historia de pedidos y CCF. El PDF del CCF se ve, se descarga, se imprime y se comparte por WhatsApp desde el teléfono. La lista de siempre queda como la pestaña «Todos los pedidos» (#466).

### Cambiado

- Rutas: «Ventas» pasa a ser una pestaña del Tablero y «Zonas» sale del menú; se abre desde el Tablero (#466).

## [2026.11.28] - 2026-11-28

Antes del primer día de los vendedores con el sistema: lo que encontró el probador del día del vendedor (#464), el importador de salas con distrito (#462) y la limpieza de huellas sueltas del lector (#463). Sin migraciones ni cambios de permisos. La contingencia sigue apagada.

### Agregado

- Asistencia: el comando `asistencia:limpiar-sensor` muestra las huellas que quedaron grabadas en el sensor y que el sistema no conoce. Con `--confirmar` deja pendiente borrarlas, y el lector las borra la próxima vez que arranca. Nunca toca las de la gente registrada ni las reservadas, y no se borra nada solo (#463).

### Cambiado

- Importación de salas: enlaza el distrito, o lo toma del municipio viejo, y comprueba que departamento, municipio y distrito sean coherentes. Las salas que quedan sin distrito se cuentan y se avisan, porque sin distrito no se puede hacer el CCF (#462).
- Lector de asistencia: un dedo sin registrar dice «Huella no registrada». El teclado abre con cualquier toque, al instante, aunque el sensor esté leyendo ruido. Un dedo registrado tiene más tiempo antes de que el lector diga que no lo conoce (#463, firmware).
- Respaldo a Drive: el reintento de la comprobación vuelve a calcular la edad mínima, así un archivo nuevo no da una falla falsa (#460). En el servidor ya estaba puesto desde el 27/11.

### Corregido

- Rutas: un dato que llega en lista en vez de texto, en Sacar pedido, Por entregar, Tablero, Viajes y al marcar entregas, ya no da error 500: vuelve con un aviso (#464).
- Sacar pedido: un pedido que volvió a la fábrica ya no impide sacar uno nuevo para esa sala. En «Tus pedidos de hoy» dice «Volvió a la fábrica: si la sala lo quiere, sacá otro pedido» (#464).

## [2026.11.27.3] - 2026-11-27

«Volvió a la fábrica» para los pedidos que salieron y no se entregaron (#457), el total de Compras que resta las notas de crédito (#455) y una limpieza de código (#458). Sin migraciones ni cambios de permisos. También entran la CI más rápida (#456), que no cambia nada del servidor, y el reintento del respaldo (#454), que todavía falta instalar en el servidor (ver abajo).

### Agregado

- Facturación › «Llegó de pedidos»: botón «Volvió a la fábrica», para quien puede facturar. Cierra con motivo un pedido que salió y no se entregó, lo saca de lo pendiente de facturar y deja constancia en la ficha. No toca inventario, cobros ni documentos (#457).

### Cambiado

- CI: un PR pasa de unos 38 a unos 21 minutos, con las mismas pruebas. Ahora son 6 partes en SQLite y 8 en MySQL repartidas por peso, y un PR de solo CHANGELOG o firmware pasa en segundos. Los checks obligatorios de master son 16 (#456).
- Respaldo a Drive: las comprobaciones se repiten una vez antes de avisar «FALLÓ» (#454). **Todavía no está instalado:** el servidor corre una versión anterior del script, hecha a mano, y hay que decidir cómo pasarlo.

### Corregido

- Compras › Documentos recibidos: el total resta las notas de crédito y no suma los comprobantes de retención (#455).

### Quitado

- Los comandos de relleno de una sola vez `ppq:backfill-salas` y `municipios:codigos-mh`, que nada usaba. `.env.example` documenta las variables de Rutas (#458).

## [2026.11.27.2] - 2026-11-27

Gastos con los últimos errores del #16 arreglados, aunque el módulo sigue apagado (#449); un solo aviso cuando se corta internet (#451); y el teclado del lector que se abre tocando cualquier pantalla (#450). Sin migraciones ni cambios de permisos.

### Cambiado

- Avisos: si una tarea programada falla porque el servidor no llega a internet, llega un solo aviso «Sin conexión a internet» con las tareas afectadas, en vez de «Tareas programadas con error: N». Al volver la red llega «Ya se normalizó: Conexión a internet» (#451).
- Lector de asistencia: un toque en cualquier parte de la pantalla abre el teclado de números, también mientras muestra un aviso o el resultado de una marca (#450).

### Corregido

- Gastos: el abono con el reparto elegido a mano solo va a compras abiertas de esa cuenta (#449).
- Gastos: repetir un gasto anual pagado lejos de su fecha ya no deja ese año «por confirmar», así que no se puede pagar dos veces (#449).
- Gastos: un dato manipulado en formularios y filtros da un aviso, no un error del sistema (#449).

## [2026.11.27] - 2026-11-27

Marcar asistencia con un número de 4 dígitos, además de la huella, y el lector que marca sin internet (#448). Una migración: el número de cada persona y el método de cada marca. Sin cambios de permisos: el número lo pone quien ya puede gestionar las huellas. La contingencia sigue apagada.

### Agregado

- Personal: en la ficha de cada persona, junto a las huellas, «Número para marcar», de 4 dígitos. Lo pone la oficina o lo propone el sistema. Nunca se repite entre dos personas y, una vez guardado, no se vuelve a mostrar: si alguien lo olvida, se le pone otro (#448).
- Lector de asistencia: al tocar la pantalla sale un teclado de números, y con los 4 dígitos marca igual que con la huella. Cinco números equivocados seguidos traban el teclado un minuto (#448).
- Lector de asistencia: sin internet, las marcas con huella y con número se guardan y se mandan solas, en orden, cuando vuelve la conexión. Llegan a la hora en que se marcó (#448).
- Asistencia: cada marca dice «Con huella» o «Con número» en Marcaciones, en la ficha, en «Marcas de hoy», en la hoja para imprimir y en Jornadas (#448).

### Cambiado

- Personal: quien no tiene huella pero sí número sale como «Solo número», no como «Sin huella» (#448).

### Corregido

- Lector de asistencia: ya no lee huellas fantasma con la pantalla táctil encendida (#448).
- Lector de asistencia: si se cae el sensor de huella, el lector sigue andando y se marca con el número (#448).

## [2026.11.26.3] - 2026-11-26

El lote repetido que salió en el ensayo con el Hacienda de pruebas (#444), el logo del correo en modo oscuro (#445) y Jefatura sin entregas (#446). Sin migraciones ni cambios de permisos. La contingencia sigue apagada.

### Cambiado

- Rutas: el Administrador también entra a Rutas por «Pedidos y entregas» (#446).

### Corregido

- Contingencia: si Hacienda contesta que ya tiene un lote con ese número de envío, el lote ya no queda rechazado ni se reenvía. Se da por recibido y sus documentos se consultan uno por uno. «Pendientes de envío» lo explica (#444).
- Contingencia: si Hacienda contesta que ya tiene el aviso de contingencia, la parte en duda lo dice y pide confirmarlo con «Hacienda sí lo tiene», sin mandar otro (#444).
- Correo: el logo ya no sale invertido en el modo oscuro de Gmail (#445).
- Rutas: Jefatura saca pedidos pero no entrega. Ya no aparece en «¿Quién lo entregó?», en la lista de vendedores ni en el tablero, y su ficha pierde la función de vendedora la próxima vez que entra (#446).

## [2026.11.26.2] - 2026-11-26

Lo que dejó el simulacro de contingencia (#440, con el #441 adentro) y «Pedidos y entregas» (#442). Sin migraciones. Permisos: el nuevo `rutas.pedidos-entregas.ver`, para jefatura y administrador, y jefatura suma `rutas.pedidos.registrar`. La contingencia sigue apagada.

### Agregado

- Rutas: «Pedidos y entregas», para mirar desde el celular, sin cambiar nada. Muestra lo que pidieron las salas, lo que está en la fábrica, lo entregado por zona y lo vendido sin IVA, con Hoy, Ayer y Semana. Jefatura entra a Rutas por esta pantalla (#442).
- Rutas: Jefatura puede sacar pedidos (#442).
- Contingencia: la ficha del documento y «Pendientes de envío» dejan mandarle al cliente el documento provisional a mano, y avisan si no salió (#440).

### Cambiado

- Contingencia: si nadie manda el aviso a Hacienda, sale solo a las 2 horas del cese, no a las 12 (#440).
- Contingencia: el PDF del documento provisional dice «Emitida en contingencia: pendiente de sello de Hacienda» en vez de «Preliminar · no válido fiscalmente», y no lleva la línea técnica (#440).
- Contingencia: con el envío automático encendido, el cliente recibe el provisional al emitirse y el completo cuando Hacienda lo sella. El provisional que no salió por falta de internet se manda otra vez al terminar la contingencia (#440).
- Correo del documento: un PDF preliminar mandado a mano ya no frena el envío automático del documento válido (#440).
- Contingencia: la franja «Volvió la conexión» aparece solo si de verdad volvió. La parte dada por recibida ya no se ve como rechazada, y el aviso que salió sin respuesta dice que Hacienda puede tenerlo (#441).

### Corregido

- La página de «sin permiso» (403) sale en castellano en todo el sistema (#441).
- Contingencia: el correo «por vencer» dice a qué hora vence y ya no cuenta los documentos vencidos, que tienen su propio aviso (#441).

## [2026.11.26] - 2026-11-26

Por pagar conserva lo escrito (#428), librerías al día y revisión automática del código (#436), y las decisiones de Melqui sobre exportaciones (#437) y sobre planta y configuración (#438). Sin migraciones ni cambios de permisos.

### Agregado

- CI: «Auditoría de dependencias» revisa las librerías de PHP y del navegador contra los avisos de seguridad publicados. Es informativa: muestra los avisos pero no frena (#436).
- CI: «Análisis estático (Larastan)» revisa `app/` y `routes/` sin correr el sistema y marca la línea de cada error nuevo. Los errores que ya existían quedan en la línea base, y es check obligatorio de master (#436).
- Productos: si el Excel del catálogo de exportación trae una presentación nueva de un producto que ya existe, se la agrega. Si ese producto estaba sin agrupar, le crea su producto base y deja las dos presentaciones bajo él (#437).
- Configuración: un aviso ámbar para lo que no falló pero todavía no se hizo, como «Ya hay un respaldo en curso», en Sistema y en «Preparar emisión real». La guía de pantallas lo incluye (#438).
- `ajustes:estado` avisa cada clave del archivo del servidor que no se usa porque la aplicación tiene guardado otro servidor, sin mostrar el valor (#438).

### Cambiado

- Listas de empaque: al duplicar, cada línea toma el empaque y los pesos de Productos, y el nombre y la dirección del exportador de Configuración. La línea queda como en la lista vieja, con aviso, si la presentación cambió, si el producto o la presentación están archivados o ya no existen, o si la línea no vino del catálogo (#437).
- Listas de empaque: «Duplicar» se apaga al apretarlo, así un doble clic no deja dos copias (#437).
- Exportaciones: las cinco rutas de precios de exportación por cliente que ninguna pantalla usaba responden 409 y dicen dónde se hace eso ahora (#437).
- Configuración: al cambiar el servidor del correo, de un buzón o la dirección de la tienda web, la clave guardada se borra en la misma operación y el aviso dice dónde cargarla. La confirmación lo avisa antes, y la pantalla de cada clave dice a qué servidor va (#438).
- Configuración: Integraciones, Sistema, Correo › Documentos fiscales y Contabilidad anotan en la auditoría solo lo que cambió. Si no cambió nada, no queda ninguna línea (#438).
- Producción › Empaques: desactivar desde «Editar» el empaque predeterminado le quita la marca, como en el listado (#438).
- Configuración: «Confirmar y guardar» se apaga al enviar (#438).
- Laravel 12.71 y Symfony 7.4.24, vite 7.3.8 y otras librerías del navegador, sin cambios en el uso del sistema (#436).

### Corregido

- Gastos › Por pagar: «Compré y pagué», «Pagar», «Abonar», «Anotar el monto» y «Registrar pago» vuelven abiertos y con lo escrito cuando algo falla, con el aviso debajo de su campo. Conservan la clave que evita pagos dobles (#428).
- Gastos › Por pagar: con la sesión vencida, el formulario vuelve con lo escrito y avisa que no se guardó nada. Un segundo clic en «Registrar el pago» avisa que ya estaba saldada en vez de dar una página de error (#428).
- Gastos › Por pagar: un doble clic en «Guardar el monto» ya no abre «Pagar» o «Abonar» con datos equivocados. En el celular, la etiqueta «Empresa» ya no tapa el nombre del proveedor (#428).
- Gastos › Por pagar: el lector de pantalla dice qué campo está mal, los botones dicen si su formulario está abierto y los campos miden 44 px (#428).
- Configuración: la clave del archivo del servidor solo viaja al servidor de ese archivo. La cola de correos ya no pierde esa clave ni sigue usando un servidor que se quitó (#438).
- Configuración: vaciar un campo que sale del archivo del servidor ya no anota un cambio falso (#438).

### Seguridad

- Se cierran los 11 avisos publicados de Laravel y Symfony, dos de ellos de symfony/mailer por STARTTLS, y los de las librerías del navegador, como vite y follow-redirects (#436).

## [2026.11.25.2] - 2026-11-25

Barrido de botones sin prueba, tandas 3, 4 y 5: Planilla, Gastos y PPQ (#424), exportaciones (#425), y planta, integraciones y respaldo (#426). Sin migraciones ni cambios de permisos.

### Agregado

- Gastos › Por pagar: «Saltar» en «Fecha pasada · por confirmar». Pide el motivo, avisa que no se puede deshacer y usa los mismos permisos y el mismo candado que «Saltar» en la ficha de la regla (#424).
- PPQ: borrar un lote queda en la auditoría como `ppq.lote_eliminado`, con el número, el cliente, cuántos CCF y NC tenía, a qué estado volvió cada CCF y quién lo borró (#424).
- Bitácora: quedan registrados los cambios de precio de exportación de un cliente, los del catálogo, lo que crea el Excel y el cambio de cliente de una lista de empaque (#425).
- Configuración › Sistema: la auditoría anota quién apretó «Generar respaldo ahora» y cómo terminó (#426).

### Cambiado

- Listas de empaque: al duplicar, cada línea toma el precio que el cliente tiene hoy y la ficha avisa qué cambió. Conserva el de la lista vieja, con aviso, cuando el cliente no tiene precio para ese producto, el precio está apagado o en $0, o la presentación cambió en Productos (#425).
- Listas de empaque: cambiar el cliente de un borrador pasa las líneas al cliente nuevo con su precio. Se niega si la lista tiene una factura de exportación emitida a otro cliente (#425).
- Listas de empaque: el FDA sale de Configuración, no del navegador. La copia lleva el que está configurado hoy (#425).
- Productos: el Excel del catálogo de exportación calcula onzas y libras igual que el formulario y avisa qué filas no importó (#425).
- Gastos: al reanudar una regla ya no se crean de golpe los meses que vencieron en la pausa. «Generar», la tarea programada y su simulación avisan cuáles quedaron sin crear (#424).
- Gastos › Por pagar: las fechas muestran el año y todos los formularios ponen Cancelar a la izquierda, con botones de 44 px (#424).
- Gastos: «Lo que viene» de una regla que arranca más adelante muestra sus primeros seis períodos (#424).
- Respaldo: cada corrida tiene su propio archivo y corre una sola a la vez. El aviso de falla manda a «Última ejecución», en la misma pantalla (#426).

### Corregido

- Planilla › Anticipos: solo se aceptan pagos hechos a esa persona, nunca el de su quincena ni por más que el pago. La lista solo ofrece los pagos que quien registra puede ver en Gastos (#424).
- Gastos: «Saltar» rechaza un período mal escrito y funciona en todos los años de una regla anual. La ficha de la regla abre aunque tenga saltos viejos sin fecha (#424).
- Listas de empaque: la copia de una lista archivada nace como borrador, una lista pendiente de revisión no se puede duplicar, una línea de otra lista se rechaza y una lista archivada no se puede borrar. El cliente deshabilitado de un borrador sigue saliendo en Editar (#425).
- Productos: el Excel del catálogo ya no crea cajas imposibles, y un archivo dañado da un aviso en vez de la página de error (#425).
- Configuración › Sistema: un respaldo que quedó a medias se marca como fallido y se borra. El doble clic ya no corre dos respaldos ni manda un aviso falso de falla, y el botón se apaga al apretarlo. Un respaldo bueno ya no sale como «NO se encuentra» (#426).
- Configuración › Integraciones: «Quitar valor guardado» deja una sola línea en la auditoría, y el mensaje avisa cuando el secreto queda sin ningún valor (#426).
- Configuración › Opciones: el horario del lector acepta que abra y cierre dentro de la misma hora (#426).
- Producción › Empaques: «Editar» guarda la referencia del cliente. Un empaque inactivo no queda como predeterminado ni se reactiva con una bolsa o viñeta fuera de uso (#426).

## [2026.11.25] - 2026-11-25

Entregas de la fábrica y correo de las 18:00 ordenado (#422). Sin migraciones ni cambios de permisos.

### Agregado

- Pedidos: «Imprimir sin mandar» saca la «Orden para la caja» con el N.º del pedido grande y la columna «Falta», sin registrar el envío ni mandarlo a facturar, y guarda la hoja aunque no se haya tocado (#422).
- Pedidos: «Listo para salir» marca la caja como va a salir, aunque le falte algo; se puede quitar, siempre guarda lo que hay en la caja y avisa si el pedido cambió con la hoja abierta. Los listos van en su propio grupo, arriba de la lista (#422).
- Facturación: «Llegó de pedidos» en el menú, con una fila por sala, chips por ruta y los grupos «Para facturar (OC lista)», «Esperando OC», «Esperando el resto» y «Ya facturados hoy» (#422).

### Cambiado

- Facturación: «Facturar» va directo al borrador cuando la OC está clara, con la OC del correo ya puesta (#422).
- «Listo para salir» se llama igual en la fábrica, la oficina, Viajes y el correo (#422).
- Correo de las 18:00: va en el orden «Llegó de los vendedores», «Salió de la fábrica», «Quedó allá» («Listos para salir», «Armando» y «Sin empezar», con el día de cada pedido) y «Ventas del día». Lleva los colores de la marca, el logo dentro del correo y no trae el botón «Ver en el sistema». El PDF adjunto, «Pedidos del …», sigue el mismo orden (#422).
- Pedidos: en el celular, la barra fija de la hoja lleva solo dos botones (#422).

### Corregido

- Facturación: la OC que llegó por correo para un pedido ya no se usa para el resto de otro pedido de la misma sala, ni viene puesta si la sala tiene otro pedido abierto sin OC (#422).
- Pedidos: si la oficina corrige las cantidades de un pedido listo para salir, deja de estar listo y queda en la bitácora (#422).

## [2026.11.24.2] - 2026-11-24

Avisos de la tienda web y vigilantes de datos raros (#420). Sin migraciones ni cambios de permisos. La página de la tienda se subió antes, con su migración de índices.

### Agregado

- Tienda web: el sistema trae la lista de errores de la página cada 5 minutos, pide la consulta de pagos sin aviso en cada pasada y la limpieza una vez por hora. Avisa por correo, con tope diario por tipo, cuando:
  - la página no responde;
  - no puede cobrar o un pago no abrió;
  - la llave secreta de la verificación anti-robots está mal puesta;
  - el fusible cerró la tienda;
  - hay otras fallas;
  - hay rechazos anti-robots, en un correo aparte.

  Cada aviso dice qué hacer y se cierra solo (#420).
- Vigilantes de datos raros en el Inicio y por correo (#420):
  - CCF «preparado» sin PPQ vivo, el mismo CCF en dos PPQ o CCF invalidados que siguen en cobro;
  - documentos de producción sin el sello de Hacienda, o una nota sobre un CCF invalidado;
  - las alertas en rojo de Salud del sistema.
- Inicio: caja «Avisos abiertos» para quien tiene `sistema.salud`, con qué hacer y el botón «Revisar» (#420).

### Cambiado

- Pedidos web: un pedido pagado que sigue sin factura pasada media hora sube a «Requieren atención» y avisa (#420).

## [2026.11.24] - 2026-11-24

Barrido de botones sin prueba, tandas 1 y 2: cobros, PPQ, precios, salas y clientes (#418), y numeración fiscal y contraseñas (#417). Sin migraciones ni cambios de permisos.

### Corregido

- Facturación: el siguiente documento ya no repite un número usado en su caja, aunque lo haya usado otro correlativo. En 2027 se respeta el número que la oficina fija a mano, y «Generar y transmitir» avisa con claridad si otro documento tomó el mismo número, en vez de dar error (#417).
- Configuración:
  - un correlativo con facturas no se borra, no baja de su último número y no cambia de tipo, establecimiento, punto de venta ni ambiente (#417);
  - un establecimiento o punto de venta con facturas no cambia de código ni se borra ni se mueve, y los códigos tienen el formato que acepta Hacienda (#417).
- Acceso: confirmar la contraseña, cambiarla y cambiar el correo comparten un límite de 6 intentos fallidos por minuto, con aviso en el formulario (#417).
- PPQ:
  - un lote ya no toma estado ni cliente del formulario;
  - un lote presentado, pagado u observado ya no se edita ni se elimina (#418);
  - quitar un CCF que Calleja no aceptó de un quedan presentado sin acuse lo devuelve a «por presentar» y puede entrar en otro lote. El reporte del caso y el TXT siguen la misma regla (#418).
- Cobros: presentar dos veces o un acuse con otra referencia ya no hacen retroceder ni pisan una solicitud, y no se aceptan fechas futuras (#418).
- Precios e importaciones: nunca quedan dos precios especiales activos, y reimportar el archivo exportado ya no cambia precios ni el inventario, el estado, el tipo o el impuesto de un producto (#418).
- Clientes: una sala o un cliente con documentos, pedidos, cobros, PPQ o precios especiales no se elimina, y la ficha dice por qué (#418).

## [2026.11.19.2] - 2026-11-19

Facturación: detalles de la primera Factura de la página (#416). Sin migraciones ni cambios de permisos.

### Cambiado

- Facturación › Pedidos web abre con «Requieren atención» arriba y, debajo, los pedidos de los últimos 30 días, el más nuevo primero. Antes, si nada requería atención, la lista quedaba vacía y parecía que el pedido no había entrado (#416).

### Corregido

- El PDF que recibe el cliente (correo, Rutas, fábrica y paquete de contabilidad) ya no lleva el «Estado técnico (interno)». La copia de la oficina en Facturación lo conserva (#416).
- El PDF ya no muestra «Descuento global -$0.00» cuando no hay descuento. La columna «Código» sigue con el código de barras (#416).
- La bitácora del JSON dice el tipo real del documento (Factura, CCF, Exportación o Nota de Crédito) y no siempre «CCF» (#416).

## [2026.11.19] - 2026-11-19

Personal: Empleados y Accesos abren solo con los activos (#412). Pantallas: el logo sin el cuadro claro y con ícono de pestaña (#414). Sin migraciones ni cambios de permisos.

### Cambiado

- Personal › Empleados y Personal › Accesos abren solo con los activos. Quien se dio de baja sigue en el filtro «Inactivos» o «Todos», con su ficha y su historial intactos. Si «Activos» deja la lista vacía, ofrece «Ver inactivos» (#412).
- Personal › Accesos: el aviso «Hay N usuarios sin ficha» cuenta solo las cuentas activas. «Todos los accesos» pasa a llamarse «Volver a accesos» (#412).
- Pantallas: el logo de arriba a la izquierda es solo la cara de la niña, sin el cuadro claro, también en modo oscuro. La pestaña del navegador muestra la cara, porque antes el ícono estaba vacío (#414).

## [2026.11.18] - 2026-11-18

Contingencia: arreglos del simulacro del 17/11 (#410). El sistema queda listo para entrar solo en contingencia sin internet, pero sigue **apagado** (`DTE_CONTINGENCIA_ENABLED`) hasta la prueba en el servidor, el ensayo en apitest y la prueba física. PPQ: «quitar» ya no deja facturas trabadas (#411). Sin migraciones ni cambios de permisos.

### Corregido

- Contingencia:
  - sin internet, entra sola en contingencia cuando el documento nunca salió de la máquina. Ante cualquier duda de que salió, queda para revisión como antes (#410);
  - si la tarea automática se corta a la mitad, vuelve a correr en minutos y no al día siguiente (#410);
  - la reconexión da por terminada la contingencia solo cuando la recepción de Hacienda contesta, no basta con el login (#410);
  - con el firmador o el inicio de sesión caídos, el aviso y los lotes dicen qué pasó y se pueden reintentar, sin error del servidor (#410);
  - un aviso de contingencia que quedó en duda no se manda repetido sin que una persona lo verifique. Hay dos botones: «Ya verifiqué en Hacienda» y «Hacienda sí lo tiene» (#410);
  - un lote rechazado se reintenta con espera creciente, para al tercer rechazo y avisa por correo (#410);
  - el aviso de plazo vencido cuenta bien las 72 h y avisa 6 horas antes; una contingencia manual con Hacienda respondiendo avisa que hay que terminarla (#410);
  - los mensajes dicen qué pasó en palabras simples, y la nota de crédito sobre un CCF provisional dice por qué no se puede (#410).
- PPQ:
  - «quitar» un CCF de un lote lo devuelve a «por presentar», con nota y bitácora; si deja su nota de crédito en el lote, lo avisa (#411);
  - completar el historial ya no marca «presentado» lo que solo está en un lote borrado o lo que se devolvió para el próximo PPQ (#411).

## [2026.11.17.3] - 2026-11-17

Inicio: «Rutas por visitar» cuenta también los pedidos web por entregar (#407). Sin migraciones ni cambios de permisos.

### Cambiado

- Inicio: en «Rutas por visitar», cada ruta muestra cuántos pedidos web tiene por entregar («N web»), al lado de los CCF (#407).

## [2026.11.17.2] - 2026-11-17

Fábrica: los pedidos de días anteriores ya no van en amarillo (#405). Sin migraciones ni cambios de permisos.

### Cambiado

- Pedidos (pantalla de la fábrica): los pedidos de «De días anteriores» se ven como los de hoy. Solo llevan la fecha «Del dd/mm/aaaa · hace N días», en gris (#405).

## [2026.11.17] - 2026-11-17

Rendimiento a partir de la prueba de carga del 16/11 (#404). El servidor suelta antes las conexiones quietas, y el Inicio, Cobros y Por entregar quedan más livianos. Sin migraciones ni cambios de permisos.

### Cambiado

- **Servidor:** Apache libera en 2 s, en vez de 5, la conexión de quien ya no pide nada. En la prueba, con 500 usuarios, la espera bajó de 15 s a menos de medio segundo (#404).
- **Inicio:** el aviso de rutas atrasadas se guarda 5 minutos en vez de calcularse en cada visita (#404).
- **Cobros:** los nombres de las salas y las devoluciones AC04 de la página se buscan juntos, no fila por fila (#404).
- **Rutas › Por entregar:** la lista de «¿Quién lo entregó?» va una sola vez por página. En el celular del vendedor la página pesa menos de la mitad y se usa igual (#404).

## [2026.11.16.4] - 2026-11-16

Rutas: el pedido no se pierde sin señal y las cantidades exageradas se confirman (#396). Se puede corregir quién entregó, y hay aviso del viaje abierto (#397). Inicio con «Por cobrar» y «Por entregar» (#398). El pedido web lleva nombre en el viaje y muestra las notas del comprador (#399). Compras: una caída de Gmail ya no avisa como contraseña mala (#402). Sin migraciones ni cambios de permisos.

### Agregado

- Rutas › Sacar pedido:
  - lo escrito se guarda en el celular mientras no hay señal y vuelve al abrir el formulario;
  - una cantidad de más del triple de lo que suele llevar la sala, o de más de 200 sin historia, pide confirmar antes de guardar (#396).
- Rutas: la oficina corrige quién entregó un CCF sin deshacer la entrega, con motivo y bitácora, también en días cerrados (#397).
- Rutas: si el viaje del vendedor sigue abierto desde otro día, Mi salida y Sacar pedido preguntan si sigue en ese viaje o empieza uno nuevo (#397).
- Inicio: «Por cobrar» y «Por entregar», con la misma cuenta que sus pantallas, para quien puede verlas (#398).
- Rutas › Por entregar: el pedido web muestra las notas del comprador (#399).

### Cambiado

- Rutas: el pedido web se nombra «Pedido web · Nombre I.» en el detalle del viaje, el tablero y el día del vendedor, en vez de «Sala sin identificar». Cuenta como entrega y no suma al efectivo (#399).
- Repo: números de orden de compra inventados en las pruebas, y fuera las skills que no se usan (#400).

### Corregido

- Compras: cuando Gmail contesta «[UNAVAILABLE]», una caída suya de minutos, ya no se toma por contraseña mala ni manda el aviso de tarea caída. Una contraseña mala sigue avisando (#402).

## [2026.11.16.3] - 2026-11-16

Unión con la tienda web: el pedido pagado entra a la fábrica, lleva su factura y llega a Rutas (#386, #388, #389, #390, #393). La tienda queda apagada hasta que se habilite. El historial de pedidos esconde los anulados (#394). El correo diario es corto y trae el detalle en PDF (#395). Cinco migraciones nuevas (pedidos web y su seguimiento) y ningún cambio de permisos.

### Agregado

- Tienda web: el sistema trae de la tienda los pedidos pagados, sin abrir ninguna puerta a internet. Cada pedido queda guardado una sola vez, con los datos del comprador cifrados (#386).
- Tienda web: cada pedido pagado lleva su factura de consumidor final, que se arma con el mismo cálculo de los DTE. Mientras no se active la factura automática, la oficina la revisa antes (#388).
- Tienda web: el pedido aparece en la pantalla de la fábrica con la etiqueta WEB y su hoja de despacho. Los que se retiran en la planta van a «Para recoger» (#389).
- Tienda web: el pedido con ruta sale en Rutas › Por entregar como «ya pagado», sin cobro al entregar (#390).
- Facturación › Pedidos web: la oficina ve los pedidos de la tienda, marca como revisados los que piden atención y puede volver a avisar a la tienda (#393).

### Cambiado

- Pedidos: el historial esconde los pedidos anulados y se filtra por estado; «Todos menos anulados» es lo que se ve al entrar (#394).
- Pedidos: el correo diario es corto: lo que salió de la fábrica y lo vendido por cada vendedor. El detalle va en el PDF de la fábrica, adjunto (#395).

### Corregido

- Tienda web: un pago doble que llega tarde queda avisado para revisión. Un aviso que la tienda rechaza ya no se da por enviado. El pedido muestra el nombre del surtido elegido (#393).

## [2026.11.16.2] - 2026-11-16

Pedidos: las notas del vendedor se ven en la fábrica (#391). Se subió solo este cambio sobre 2026.11.16.1; la unión con la tienda web (#386, #388, #389, #390) ya está en master, pero todavía no en producción. Sin migraciones ni cambios de permisos.

### Agregado

- Pedidos (pantalla de la fábrica): si el vendedor dejó notas, por ejemplo cambios por avería, el pedido lleva la etiqueta «Con notas del vendedor» en la lista, una franja amarilla corta al abrirlo y un recuadro en la hoja de despacho que se imprime al mandar (#391).

## [2026.11.16.1] - 2026-11-16

Pedidos: un pedido de 12 productos se ve entero en el monitor de la fábrica, sin bajar (#385). Sin migraciones ni cambios de permisos.

### Cambiado

- Pedidos (pantalla de la fábrica): cada producto en un renglón, con el nombre y «Pidió» junto a «Va», «Todo» y «Nada»; los datos de la sala en una franja y la fila de otros pedidos más baja. Sin el código de producto, que en la fábrica no se usa; sigue en la hoja impresa (#385).

## [2026.11.13.3] - 2026-11-13

El sistema se puede instalar como app en el celular (#376). «Salir» ya no tarda (#379). Inicio más claro y ordenado, sin lo que ya no se usa (#377, #380). En Pedidos, «No mandar nada» se entiende y pide confirmación (#375). Arreglos de dinero de la auditoría en DTE, Cobros, PPQ y Gastos (#373, #374).

### Agregado

- El sistema se instala como app en el celular: manifiesto e íconos; abre a pantalla completa, sin la barra del navegador (#376).
- Pedidos: «No mandar nada de este pedido» (o «No mandar lo que falta»), con confirmación y motivo; los otros pedidos van en un solo renglón (#375).

### Cambiado

- Inicio: las ventas del mes son la cifra principal; accesos rápidos según el permiso de cada rol; lo técnico solo para quien administra; últimos documentos en tarjetas en el celular (#377). Fuera «Compras pendientes», «Nueva Factura» y «Nueva lista de empaque»; quedan seis accesos (#380).
- «Salir» es inmediato: ya no se borra todo lo guardado del sitio. Si después de salir alguien toca «atrás», la página se vuelve a pedir en vez de mostrarse (#379).

### Corregido

- Invalidación de un DTE sin respuesta de Hacienda: queda el rastro y la ficha avisa que hay que verificar en el portal antes de reintentar (#374).
- Cobros: «Pagado» se recalcula cuando entra una nota de crédito; una sola NC por deducción. PPQ no dice pagado con un importe corto (#374).
- Gastos: al anular un gasto nacido de un documento de Compras, el documento se puede volver a registrar; la NC del proveedor vuelve a quedar disponible; el sueldo no se ofrece como «se repite»; pagos revertidos tarde y pagos simultáneos sin interbloqueo (#373).

## [2026.11.13.2] - 2026-11-13

Facturación y el jefe de vendedores pueden corregir o anular un pedido; la PC de pedidos no (#369). «¿Es alguna de estas?» muestra las tiendas nuevas del día (#370). Jefatura ya no ve datos técnicos (#371). Un solo «Salir» (#372). En el celular se ve lo que faltaba (#367). Sin migraciones ni cambios de permisos.

### Agregado

- Rutas › Pedidos: Facturación y el jefe de vendedores corrigen o anulan un pedido de sala; la PC de pedidos solo lo prepara (#369).
- «¿Es alguna de estas?» muestra también las tiendas nuevas que otros vendedores cargaron ese día, y el alta del cliente las enlaza todas (#370).

### Cambiado

- Un solo «Salir»: también cierra la sesión de Cloudflare Access, y al volver a entrar con el PIN nuevo se entra directo, sin otro inicio de sesión (#372).
- Jefatura sin datos técnicos en Inicio, Cobros, PPQ, Compras, Paquete mensual, Listas de empaque y Llegó de pedidos (#371).
- Celular: ficha del documento, Cobros, PPQ, Paquete mensual y Compras en tarjetas (#367).

## [2026.11.13] - 2026-11-13

Todo lo que necesitan los vendedores y la PC de pedidos para empezar el 14/11: la pantalla de pedidos a pantalla completa con «Imprimir y mandar» (#356) y «Corregir» (#358), «¿Quién lo entregó?» con botones y sin nadie elegido (#360), los errores probables de los vendedores (#363) y el nombre «Pedidos» en lugar de «Fábrica» (#362). Los documentos impresos toman la forma del CCF sin confundirse con él (#358, #359, #361, #366). Facturación, Seguimiento y Compras se ven bien en el celular (#364). Jefatura ve solo lo que pasó por Hacienda y abre el PDF, y «Salir» por fin sale (#365). La caché se lee una vez por pedido (#354). Sin migraciones ni cambios de permisos.

### Agregado

- Pedidos: pantalla completa sin menú, lista de nombres, pedido abierto con los otros arriba, «Imprimir y mandar» con la hoja de despacho (#356). «Corregir» un envío del día ya impreso: la hoja nueva dice a cuál corrige. Vista para monitor, con los productos en dos columnas (#358).
- Configuración › Rutas › «Salas donde no se sacan pedidos»: esas salas no aparecen en «Sacar pedido» y el servidor rechaza pedidos en ellas (#362).
- Rutas: avisos ante errores probables: cantidad mucho mayor que lo habitual de la sala, tienda nueva enlazada a una sala que ya tiene pedido ese día; el doble toque en «No se pudo» no cuenta dos fallas; con la sesión vencida el formulario vuelve con lo escrito (#363).
- «Salir» deja una marca que impide que el ingreso automático por Cloudflare Access vuelva a abrir la sesión; el login ofrece «Entrar con mi cuenta» (#365).

### Cambiado

- Rutas › Por entregar: «¿Quién lo entregó?» son botones con nombre y apellido; nadie viene elegido y el servidor no guarda una entrega ni un «No se pudo» sin quién (también desde la oficina). La tienda nueva muestra la zona del viaje; «No vino» dice la unidad del producto (#360).
- La PC de pedidos se llama «Pedidos» en pantallas, menú, hoja impresa, correo y «Llegó de pedidos»; las claves internas no cambian (#362).
- Documentos impresos con la forma del CCF, otro acento y su leyenda: hoja de despacho, PDF del día del vendedor, correo del resumen diario, hoja del pedido, PDF de Ventas, lista de empaque, impresos de planilla, contrato y hoja de asistencia (#358, #359, #361, #366).
- Jefatura: Documentos fiscales muestra solo aceptados y anulados por Hacienda con «Ver PDF»; no genera el formato de NC. El mapa del jefe de vendedores muestra cantidades, nunca montos (#365).
- Facturación, Seguimiento y Compras en el celular: tarjetas en lugar de tablas y filtros plegables; en escritorio, igual (#364).
- Rendimiento: la huella de los ajustes, el nombre de la empresa y el latido del worker se leen una vez por pedido; el tablero de Rutas pasó de 94 lecturas de caché a ninguna (#354).
- CI: estilo y pruebas al día tras #354 (#357).

### Corregido

- «Salir» nunca cerraba la sesión detrás de Cloudflare Access: el ingreso automático la volvía a abrir (#365).
- La lista de pedidos no se recargaba sola (error de sintaxis en Alpine) (#358).
- PDF de Ventas: «N salas más en la pantalla de …» decía el nombre equivocado (#361).

### Quitado

- Órdenes recibidas queda apagada por ahora (interruptor en Configuración › Módulos); la lectura del correo sigue (#365).

## [2026.11.12.2] - 2026-11-12

Rutas queda lista para que los vendedores la usen todos los días: el CCF sale de «Por entregar» apenas cae su albarán (#351), toda entrega anota quién la entregó (#353), «atrás» vuelve al instante en las pantallas de la oficina (#352) y entran los ajustes que pidió el dueño al verla subida (#350). La planilla sigue las reglas confirmadas por el dueño y la contadora (#349). El DTE toma la fecha del día en que se emite (#347) y hay un aviso nuevo para los firmados sin transmitir (#345). El servidor arranca con las rutas y los eventos ya armados (#348) y la CI principal corre en 4 partes (#344). Sin migraciones. Se quitan los permisos `rutas.salidas.armar` (Administrador y Jefe de vendedores) y `rutas.salidas.terminar` (Administrador), que quedaron sin uso.

### Agregado

- Rutas › Por entregar: toda entrega lleva «¿Quién lo entregó?». Viene elegido quien tiene el celular y cualquier vendedor puede elegir a otro de los que tienen la función Vendedor en Personal. En las salas con albarán solo se anota quién; la entrega queda «esperando albarán» y se completa sola cuando cae (#353).
- Alertas: aviso de los DTE de producción que llevan más de 30 minutos firmados sin transmitir, con qué hacer (#345).

### Cambiado

- Rutas › Por entregar: el CCF sale apenas existe su albarán de entrega (AC01), venga vinculado por orden de compra, por el documento, por Seguimiento o por una línea de PPQ. Los albaranes de crédito ya no lo tapan, y un albarán ligado a dos CCF distintos se marca para revisar (#351).
- Rutas: las pantallas de la oficina se restauran al instante con «atrás»; las del vendedor que marcan cosas, el detalle del pedido y del viaje, Zonas, Personal y las descargas no se guardan. «Salir» borra lo guardado en el navegador. «Por entregar» hace menos consultas y el mapa pesa menos (#352).
- Rutas: «Todos los viajes» y la pestaña Vendedores salen del menú; cada viaje abierto tiene «Cancelar viaje» y abajo «Ver viajes anteriores». Sacar pedido ordena los productos como Facturación y busca la sala mientras se escribe (#350).
- Planilla: quien entra o se va a mitad del período cobra los días trabajados (sueldo ÷ 30 × días). El tope del ISSS es por mes, sumando quincenas y vacaciones. La planilla mensual paga el sueldo completo con descuentos. Las vacaciones llevan descuentos y el bono no lleva renta (#349).
- DTE: la fecha y la hora de emisión son las del momento de generar, no las del borrador. La invalidación solo se guarda si la respuesta es de ese documento y trae sello (#347).
- Servidor: al arrancar se guardan armadas las rutas y los eventos; si fallan, arranca igual sin ellos (#348).
- CI: la prueba principal corre en 4 partes en paralelo (#344).

## [2026.11.12] - 2026-11-12

Rutas queda con el Tablero como centro y sin el flujo viejo de salidas armadas a mano (#339), con el mapa de ventas nuevo (#341). El correo diario pasa a las 6 de la tarde con lo vendido en el día y el PDF de cada vendedor (#343). Entra la auditoría de código hecha entre Codex y Claude (#340) y los arreglos serios de dinero y concurrencia que salieron de ella (#342). La CI corre MySQL estricto en 4 partes y por fin termina (#338). Sin migraciones. Se quitan los permisos `rutas.ventas.ver` al rol Facturación y `rutas.salidas.terminar` al rol Jefe de vendedores.

### Agregado

- Rutas: mapa de ventas nuevo, con dos vistas («Ventas» y «A dónde ir»), el monto escrito sobre cada departamento, colores que se leen en claro y en oscuro, y una lista al lado que dice lo mismo en palabras. Al filtrar por zona entran también las salas sin ruta fija que esa zona cubre (#341).
- Pedidos: el correo diario sale a las 18:00, suma «Vendido hoy hasta las 6 de la tarde» (solo el total del día, sin IVA) y adjunta el PDF del día de cada vendedor con movimiento, el mismo de «Terminar el día» (#343).
- DTE: un mismo documento no se puede emitir dos veces a la vez; el segundo pedido recibe «Este documento ya se está emitiendo». El candado también cubre la anulación interna y el JSON que se genera al enviar un correo (#342).
- DTE: una aceptación de Hacienda con sello prevalece sobre un rechazo anterior del mismo código de generación. Si ese rechazado ya tenía una copia corregida, la copia no se emite hasta que alguien con permiso de emitir diga que es otra venta, con un motivo que queda en la bitácora (#342).
- Contingencia: «Volver a consultar en Hacienda» para un documento rechazado de un lote ya cerrado, con una espera de 2 minutos por lote (#342).

### Cambiado

- Rutas: el menú abre con el Tablero; lo del celular es una sola entrada, «Menú del vendedor», y el Administrador hace ahí todo lo del vendedor. Ventas es solo de Administrador y Jefatura. «CCF por entregar» y Ventas por zona cuentan todas las salas, con la zona que cubre su lugar (#339).
- DTE: una respuesta de Hacienda sin sello de recepción, o de otro documento u otro ambiente, ya no acepta ni rechaza el documento: queda firmado, con la anotación de qué faltó, y el reintento de siempre lo resuelve (#342).
- Planilla: con un anticipo por descontar, o con alguien de baja dentro del período, la planilla queda en borrador para revisarla antes de confirmar. El aguinaldo no se genera dos veces en el mismo año, tampoco si se generan dos a la vez (#342).
- Gastos: pagar, ajustar y anular una planilla leen el saldo con candado, para que dos movimientos a la vez no se pasen de una cuota (#342).
- PPQ: una fila del archivo de pagos sin importe ya no deja el documento como pagado; se aparta y se muestra como fila incompleta (#340).
- Albaranes de crédito: AC02 y AC04 en una sola lista para el quedan, Cobros y el archivo de carga masiva de notas de crédito; AC06 deja de aceptarse (#340).
- Perfil: cambiar el correo exige la contraseña actual (#340).
- Gastos: el correo de resumen respeta su tope de filas, con los totales completos (#340).
- CI: la suite contra MySQL estricto corre en 4 partes en paralelo y termina con resultado (#338).

### Corregido

- El menú no se cae si falla el contador de avisos de Gastos (#340).
- Planilla: al adjuntar un documento firmado se comprueba que el archivo se guardó; si algo falla no queda registro ni archivo suelto (#340).

### Quitado

- Rutas: «Salir ahora», el bloque «Programadas», el cierre de día viejo con «Reabrir día», «Terminar ruta» con la liquidación y sus PDF, la hoja vieja del vendedor y «Facturados después de entregar». Las salidas viejas ya guardadas se siguen viendo en «Todos los viajes», en solo lectura (#339).
- Perfil: borrar la propia cuenta. Las cuentas se administran solo desde Personal (#340).
- La verificación de correo que venía con la plantilla, los controladores y vistas viejos de Exportaciones y otro código sin uso (#340).
- Gastos: la marca «provisional / confirmado» en pantalla, que ninguna pantalla cargaba (#340).

## [2026.11.11.2] - 2026-11-11

Rutas pasa a ser un solo flujo, del pedido a la entrega (#331): el viaje se arma solo al sacar el primer pedido, cualquier vendedor entrega cualquier CCF y marca cómo le pagaron, y el día se cierra con un PDF para entregar el dinero a la oficina. Trae 3 migraciones (`2026_11_10_200000`, `2026_11_10_210000` y `2026_11_10_220000`) y el permiso `clientes.alta` para Facturación.

### Agregado

- Rutas: el viaje reemplaza a la ruta fija. Se abre solo con el primer pedido del vendedor, dura los días que haga falta y se cierra cuando todo está entregado. Las rutas quedan como catálogo de zonas. La decisión está en `docs/decisiones/0010-el-viaje-reemplaza-a-la-ruta-fija.md`.
- Rutas › Sacar pedido: el vendedor busca la sala o escribe el nombre de una tienda nueva, y ve cantidades, no precios. Puede corregir el pedido hasta que saca el de la sala siguiente o la fábrica lo marca. Ve la historia de la sala: lo último que pidió, cómo pagó la última entrega y cuántas facturas debe.
- Facturación: la tienda nueva de un pedido se da de alta al facturar, con el permiso `clientes.alta`, que vale solo con un pedido de tienda nueva sin enlazar. No edita ni borra clientes, ni toca el perfil documental.
- Rutas › Por entregar: los CCF facturados aparecen solos, por zona. Al entregar se marca cómo pagaron (efectivo, cheque, transferencia o quedan, con su número y fecha de pago) o por qué no se pudo. El supermercado que cobra por el portal no pide forma de pago. Si faltó producto, la tarjeta lo dice.
- Rutas › Terminar el día: resumen de entregas, cobros y gastos, y el PDF del día con «Entregó / Recibió» para entregar a la oficina el efectivo, los cheques y los quedan. Hay PDF de cada día del viaje; el vendedor ve los suyos y la oficina los de cualquier viaje.
- Rutas › Tablero › Viajes: los viajes abiertos con el paso de cada pedido (sacado, en fábrica, facturado, entregado), las facturas que no se pudieron entregar 2 veces o más y los quedan por cobrar, primero los que no tienen fecha de pago.

### Cambiado

- Rutas: las mismas palabras en todo el módulo: «zona» (antes ruta), «viaje» (antes salida) y viaje «abierto» o «cerrado». Las fechas van en dd/mm/aaaa. «Sugerido» queda solo para la hoja que firma el gerente.
- Rutas: ya no se arman salidas a mano; el permiso `rutas.salidas.armar` dejó de usarse.
- Rutas: el viaje es de quien lo abrió. Quien entrega un CCF de otro vendedor no pasa a ver ese viaje como suyo ni lo puede cortar.
- Rutas: en un viaje, el vendedor solo deshace lo que marcó hoy; lo de días anteriores lo deshace la oficina.

## [2026.11.11] - 2026-11-11

Primer despliegue con el servidor ya en Linux. Los CCF y las NC entran al seguimiento de cobros en el momento en que Hacienda los acepta (#330), se puede anular un gasto sin borrarlo (#316), Asistencia imprime la hoja diaria de Producción (#321) y el tablero de Rutas muestra el ritmo de visita real de cada sala (#323). Trae 1 migración (`2026_11_10_120000`) y ningún permiso nuevo.

### Agregado

- Gastos: «Anular gasto» desde la ficha, con motivo obligatorio. El gasto queda Anulado, con quién, cuándo y por qué, y deja de contar en totales, avisos y resúmenes. No se anula con pagos vigentes (hay que revertirlos primero) ni si viene de Planilla (#316).
- Asistencia: hoja diaria de Producción para imprimir, con entrada, salida y espacio para firmar, y un aviso solo informativo de quien llega tarde seguido o tiene horas de menos en la quincena. El horario de los avisos está en Configuración › Asistencia (#321).
- Rutas: cada sala muestra si está «Al día», «Le toca» o «Atrasada», según cada cuánto compra, con el último pedido y la próxima visita. El tablero agrupa por zona y el modo «Dónde falta» del mapa usa ese ritmo (#323).
- Contabilidad: el paquete mensual guarda su enlace de Drive, con «Abrir en Drive», y si el envío falla ofrece descargar el ZIP (#319).

### Cambiado

- Cobros: el CCF y la NC entran al seguimiento en el momento en que Hacienda los acepta, sin esperar a la tarea de cada 10 minutos, que queda como red de seguridad. Si el alta falla, el documento queda aceptado igual. La bandeja avisa cuántas facturas recién aceptadas están entrando (#330).
- Menú: «Cobros de supermercados» pasa a ser el grupo «Seguimiento» con la opción «Facturas por cobrar», y los títulos de grupo van en una sola línea (#322, #327).
- Compras: si el correo frena el buzón por demasiados intentos, el sistema espera cada vez más (de 5 a 60 minutos) y lo avisa, en vez de fallar como contraseña mala (#318).
- PPQ: el archivo de quedan lee la sala y el tipo de entrega una sola vez (#313).
- Pruebas: nombres claramente ficticios en lugar de nombres que parecen reales (#314).

### Corregido

- Gastos: el historial de pagos muestra bien el importe repartido entre varios gastos, y el rojo de «Revertir» se lee en modo oscuro (#320).

## [2026.11.10] - 2026-11-10

Pedidos de sala de punta a punta: la fábrica marca lo que manda, la oficina ve «Llegó de la fábrica», imprime la hoja de cada sala y factura con «Facturar» un solo CCF con todo lo que llegó (#291, #293, #296), con el correo diario de las 5 pm (#292). También el mapa de ventas por zona en Rutas (#298), los feriados de Hacienda en Configuración (#297), la numeración por ejercicio en el TXT de pronto pago (#289) y una tanda de arreglos de Cobros, Planilla, Gastos y Facturación. Trae 2 migraciones (`2026_11_09_100000` y `2026_11_09_200000`) y los permisos `fabrica.pedidos.mandar` y `rutas.mapa.ver`, con el rol Fábrica.

### Agregado

- Fábrica: pantalla propia donde se marca qué se manda de cada pedido de sala, en uno o varios envíos, con lo que faltó y su motivo, y «Deshacer» el mismo día; un envío ya facturado no se deshace. Rol Fábrica nuevo, sin permisos de facturación (#291, #296).
- Pedidos: correo diario a las 17:00 con lo que salió de la fábrica, lo que faltó y lo pendiente, a los destinatarios de Configuración › Rutas (#292).
- Facturación › «Llegó de la fábrica»: una tarjeta por sala con lo que pidió el vendedor, lo que llegó y la F en lo que faltó, el estado de la OC y de la facturación, y los filtros «Del día» y «Sin facturar»; la hoja de cada sala para imprimir, a color y sin precios, con el CCF y lo que regresa (#293, #296).
- Facturación: «Facturar» un pedido abre el CCF lleno con todo lo que llegó y no se facturó; varios envíos van en un solo CCF, sin facturar dos veces, y el envío vuelve a «Por facturar» si el CCF se borra, se invalida o lo rechaza Hacienda. El editor avisa lo que pasa de lo que llegó (#296).
- Rutas: pestaña «Mapa» en el tablero con las ventas del mes por departamento y distrito, dónde falta y por dónde pasan las rutas, para Administración, Jefatura, Facturación y el jefe de vendedores (#298).
- Configuración: feriados de Hacienda por año para el plazo de invalidación, con el calendario oficial 2026 de respaldo (#297); el nombre de la empresa en pantallas, correos e impresos sale de Empresa emisora (#310).
- Configuración: respaldos, correos, Auditoría, Personal, Accesos externos, compras automáticas, lectores y el cliente del pronto pago en pantalla, y atajos a Producción, Gastos y «Marcas de hoy» (#283, #284, #285, #287).
- Asistencia: la huella que el lector grabó después de cancelar el registro se puede anotar desde la ficha de Personal (#303).
- Auditoría › Órdenes de compra para revisar: también los CCF cuya OC es de otra sala (#299).

### Cambiado

- Cobros: el TXT de pronto pago cruza por número de control y ejercicio (#289); el menú se llama «Cobros de supermercados» (#290); la NC del ajuste usa la tasa de IVA y de retención configuradas (#308).
- Quedan y archivo de NC: lo que ya no vale ante Hacienda (CCF invalidado, NC no aceptada) sale solo del archivo, se avisa en la ficha y queda en la bitácora; no se archiva un archivo vacío (#306).
- Planilla: una quincena o mensual anulada se puede volver a hacer en su mismo período, salvo que tenga pagos o deudas vivas en Gastos (#305); arreglos de importes (#288).
- La ayuda de la orden de compra dice que lleva de 13 a 15 números (#299).
- Cobros y PPQ: la sala de la orden de compra se lee una vez por pantalla o archivo (#307).

### Corregido

- Órdenes recibidas: una OC con CCF rechazado vuelve a pendiente (#294).
- Cobros: un QD de otro cliente ya no se reutiliza ni frena los pagos del TXT, el alta automática no se cae con un número de control de otro cliente, y el barrido de correos no pierde mensajes tras un atraso (#301).
- Avisos claros donde antes salía un error del sistema en Gastos, Planilla, Rutas y Cobros; las referencias SOL y NC del mismo día ya no chocan (#302).
- Gastos: seis arreglos antes de activarlo: revertir un débito pagado, «pendientes al corte», la cuenta del proveedor, el aviso de período generado, repetir la segunda quincena y reintento de resúmenes (#309).
- Seguridad: la CSP propia de una respuesta no la pisa la global (#282).
- Instalación: `db:seed` deja cada rol con sus permisos en una base nueva (#304).

### Documentación

- Migración a Linux con Docker: imagen, compose, fase A y HTTPS de la red local para entrar sin internet (#281, #300).
- Decisión 0004 aceptada (#295), H3 y H8 de Hacienda 2.0 (#286), bitácoras viejas retiradas con lo vigente en decisiones (#311) y diagrama de arquitectura genérico (#312).

## [2026.11.08.3] - 2026-11-08

El servidor queda igual al repositorio, como preparación del paso a Linux. Entra la importación y auditoría de documentos enviados de Cobros, que estaba en el repositorio sin desplegar (con 1 migración).

### Agregado

- Cobros: `cobros:auditar-enviados` (solo lectura) y `cobros:importar-enviados` (en seco, salvo con `--aplicar`) traen al seguimiento los CCF y NC enviados desde la cuenta Gmail conectada con su JSON adjunto. Guardan de qué correo y adjunto salió cada documento y la relación NC→CCF que declara la nota, sin inferir ninguna. En los documentos que ya existen solo completan campos vacíos. Se corren a mano, piden cliente y rango de fechas, y no están en el programador. La migración `2026_09_25_120000` crea `cobro_documento_procedencias` y `cobro_documento_relaciones` sin tocar las tablas existentes.

### Cambiado

- Mejor contraste y colores en la ficha de Cobros, el aviso de contingencia, la invalidación oficial, las pantallas de contingencia y el plazo de las notas de crédito, y el ícono de Planilla en el menú.

## [2026.11.08.2] - 2026-11-08

Indemnización y prestación por renuncia como pago de una sola persona desde la baja (#271), y el lector de órdenes de compra ajustado al PDF real del EDI (#273). Sin migraciones.

### Agregado

- Personal: dar de baja pide el motivo (despido sin causa, renuncia voluntaria u otro), que queda en la bitácora de la baja (#271).
- Planilla › Calcular indemnización / Calcular prestación por renuncia, desde la ficha de quien está de baja: años trabajados, sueldo a la fecha de baja, salario diario, tope aplicado, días y monto, sin ISSS, AFP ni renta. Se paga como «Pago de indemnización de {nombre}» o «Prestación por renuncia de {nombre}», de una sola persona, con revisión, confirmar, pagar y anular, y recibo para firmar con el detalle del cálculo. Con motivo «otro» no calcula. Las reglas están en `config/planilla_prestaciones.php`, pendientes de confirmar con la contadora (#271).

### Cambiado

- Planilla: la misma relación laboral no se indemniza dos veces. Un borrador de una baja que se corrigió no se puede confirmar y se calcula de nuevo, y al reactivar a alguien con un pago vigente hay un aviso (#271).
- Planilla: «Cambiar sueldo» de quien está de baja se compara con el salario mínimo vigente a su fecha de baja (#271).
- Órdenes recibidas: cada sincronización vuelve a leer desde su PDF guardado las órdenes «Sin leer», una vez por versión del lector y sin tocar Gmail (#273).

### Corregido

- Órdenes recibidas: el lector entiende el PDF real del EDI. Toma el número, la sala, las fechas y las líneas por columnas, y controla las líneas contra el descuento general impreso. Lo que no cuadra, o una orden de más de una página, queda vacío en lugar de inventarse. Las órdenes que habían quedado «Sin leer» se leyeron solas después del despliegue (#273).

## [2026.11.08] - 2026-11-08

Rutas › Por entregar para los vendedores, sin armar salidas (#269), y las vacaciones como pago de una sola persona con su pantalla propia (#270, con 1 migración).

### Agregado

- Rutas › Por entregar: el vendedor ve en el celular todos los CCF pendientes de los últimos 45 días, agrupados por la ruta de su sala, con el PDF y los botones «Entregado» y «No se pudo entregar». Nadie arma salidas: al marcar se usa la salida en curso de esa ruta o se crea sola una con ese CCF. Un «No se pudo entregar» se puede volver a intentar. Las salas sin ruta muestran el PDF y piden que la oficina les asigne una (#269).
- Rutas: las salidas que se armaron solas se cierran solas al día siguiente, y las que quedaron vacías se cancelan. La oficina las termina con «Terminar ruta». El listado de salidas marca las que están «Por liquidar» y tiene un filtro para verlas, y el inicio de Rutas avisa cuántas hay (#269).
- Planilla › Pagar vacaciones: el enlace «Vacaciones por pagar» lleva a una pantalla propia con cada persona, su año de servicio, el bruto y el neto estimado, y un botón «Pagar vacaciones» que solo pide la fecha de pago (#270).

### Cambiado

- Planilla: las vacaciones son siempre el pago de una sola persona, y puede haber varios en el mismo mes. El formulario general ya no las genera. En el inicio, la revisión, los impresos, la ficha de Personal y Gastos dicen «Pago de vacaciones de {nombre}» y el año de servicio, sin período ni quincena (#270).
- Planilla: el año de servicio queda guardado en el pago al confirmarlo, y el recibo ya no cambia si después se corrige la fecha de ingreso. Un pago anulado se puede volver a hacer, y la fecha de pago no puede ser de un mes que todavía no llegó (#270).
- Planilla: «solo se puede borrar la última» cuenta solo las planillas que comparten alguna persona (#270).

### Corregido

- Rutas: la nota de una entrega admite hasta 300 caracteres en las tres pantallas, y una más larga ya no da error (#269).

## [2026.11.07] - 2026-11-07

Órdenes de compra leídas del correo e impresas con el CCF (#264, con 1 migración y la dependencia FPDI), la factura de Compras vista desde su JSON (#265) y la nota de crédito del pronto pago hecha desde la revisión del TXT (#267).

### Agregado

- Facturación › Órdenes recibidas: el sistema lee cada 10 minutos las órdenes de compra de la etiqueta de Gmail «Ordenes» y las lista como «Sin facturar», «Facturada» (con su CCF) o «Sin leer», con su PDF. Al hacer un CCF que exige orden, ofrece las órdenes de esa sala que todavía no tienen CCF y llena el campo; se puede seguir escribiendo a mano (#264).
- Ficha del CCF: «PDF + orden» une el CCF y su orden de compra en un solo PDF para imprimir, y «Ver orden de compra» la abre. El PDF normal y los correos no cambian (#264).
- Compras: «Ver» arma en pantalla la factura del proveedor desde su JSON, aunque no se haya guardado el PDF, con emisor, receptor, líneas, totales y el documento relacionado de las notas. Se imprime desde el navegador (#265).

### Cambiado

- Compras: la lista ya no tiene las columnas de adjuntos y de clasificación. Solo los documentos que no son un DTE válido llevan una etiqueta roja con el motivo, y «Abrir PDF» y «Abrir JSON» pasan al menú ⋮ (#265).
- Cobros › TXT de pago: al revisar el TXT, el ajuste de pronto pago trae «Hacer nota de crédito» sin aplicar el archivo. La nota abre lista, con el CCF del cliente cuyo saldo alcanza, y se genera sin avisos ni casilla de confirmación. Al aplicar el TXT después, reconoce la nota ya hecha (#267).

### Corregido

- Nota de crédito del pronto pago: el buscador de CCF ya no filtra por la sala de las notas, que no tiene CCF propios y lo dejaba vacío (#267).
- Si la nota del pronto pago se borró o se invalidó, el botón deja hacer la nueva en vez de llevar a la vieja (#267).
- La contraseña al azar del administrador inicial (`UsuarioAdminInicialSeeder`) cumple siempre las reglas de `config/security.php`: antes, cerca de 1 de cada 1000 salía sin mayúsculas o sin minúsculas. La suite de pruebas pasa a 1,5 GB de memoria, porque ya llegaba a 1,02 GB y moría en el tope de 1 GB.

## [2026.11.06.2] - 2026-11-06

Compras y paquete mensual sin la página de Ventas (#259), vacaciones anuales en Planilla (#261, con 1 migración) y el tablero para jefes en Rutas (#263).

### Agregado

- Planilla: vacaciones anuales, 15 días de salario más 30 % de recargo, con ISSS, AFP y renta para quien lleva descuentos de ley. Se pagan a quien cumplió aniversario y todavía no las cobró. El inicio de Planilla tiene un enlace discreto «Vacaciones por pagar (N)», y el recibo para firmar dice el puesto, el año de servicio y una línea para el período de goce, y lleva la firma de la empleadora. En la ficha de Personal, el campo «Vacaciones pagadas hasta (año)» registra las que se pagaron fuera del sistema (#261).
- Avisos de fallas: cuando termina el mes y su paquete mensual no se envió a contabilidad, llega un aviso (#259).
- Ficha de la factura: «Enviar a contabilidad» manda una venta sola, para quien trabaja enviando a diario (#259).
- Rutas: el inicio dice cuándo se visitó por última vez cada sala y cada ruta (último CCF, entrega o pedido sacado), cuáles están «Atrasada N días» o «Toca ir» según su ritmo calculado, y lo facturado en 30 días por ruta. En Vendedores se ve su última entrega (#263).

### Cambiado

- Compras abre en «Bandeja», con todas las compras del mes. Antes abría en «Pendientes contabilidad» y escondía las que ya se habían enviado en el paquete. Ya no muestra un aviso por cada compra sin enviar (#259).
- Contabilidad › Paquete abre en el mes anterior y actualiza el resumen al cambiar mes, año o casillas, sin «Ver resumen» (#259).

### Quitado

- La página Ventas (reporte de la contadora). Las ventas siguen yendo en el paquete mensual (#259).

### Corregido

- Paquete: una casilla desmarcada ya no se toma como «incluir» (#259).
- Ficha de la factura: un envío a contabilidad ya no cuenta como correo enviado al cliente (#259).

## [2026.11.06] - 2026-11-06

Pedidos de sala en Rutas y su pedido estimado (#252, #253), con 3 migraciones. Cobros avisa lo entregado sin albarán y el albarán con la orden casi igual (#255, #260). Llegan el aviso de Gmail desconectado (#256), la orden de compra de 13 a 15 dígitos (#257) y la pantalla del TXT de pagos simplificada (#258).

### Agregado

- Rutas › Pedidos: el vendedor saca el pedido de cada sala desde su salida, con las cantidades y la orden de compra opcional, y la oficina la agrega después. Las salidas pueden ser para entregar o para sacar pedido. Permisos nuevos `rutas.pedidos.registrar` y `rutas.pedidos.ver` (#253).
- Rutas: el pedido estimado de cada sala, calculado con lo facturado. Todavía no se muestra en pantalla (#252).
- Avisos de fallas: «Gmail está desconectado» cuando la integración está prendida y la cuenta perdió el permiso. Sin cuenta conectada no entran los albaranes ni las respuestas de cobros (#256).

### Cambiado

- Cobros › Seguimiento: lo que el vendedor marcó entregado en Rutas y todavía no tiene albarán sale como «Entregado · falta albarán», con quién y cuándo, en su propia pestaña (#255).
- Cobros › Seguimiento: si un CCF no tiene albarán con su orden exacta pero hay uno libre de la misma sala con la orden a 1 o 2 dígitos, queda en «Revisar albarán», con el motivo y un botón para enlazarlo. Nunca se enlaza solo (#260).
- Cobros › TXT de pago: la pantalla muestra solo el PPQ que paga el archivo, el ajuste de pronto pago con «Crear nota de crédito» a la vista al aplicar y lo que no cuadró de ese PPQ. El estado de cobro de todo el historial queda en el Excel (#258).
- Orden de compra: se aceptan de 13 a 15 dígitos, porque el correlativo de Calleja crece. Se avisa cuando la orden trae el código de otra sala (#257).

## [2026.11.05.2] - 2026-11-05

Las opciones de cada módulo en Configuración, el segundo buzón de compras y los datos de la empresa en un solo lugar (#249), y un arreglo de Planilla con MySQL estricto (#250), sin migraciones.

### Agregado

- Configuración › Módulos: una página de opciones por módulo (Pronto pago, Cobros, Rutas, Avisos de fallas, Gastos, Planilla y Exportaciones), con lo que antes solo se cambiaba en el `.env`: plazos, correos de aviso, horario del lector, datos del patrono para los contratos y tareas automáticas. Lo que toca dinero, planilla o avisos pide confirmar con el antes y el después. Sin nada guardado, cada opción sigue con el valor del servidor (#249).
- Configuración: el botón «Usar el valor del servidor» en cada ajuste guardado, para volver al `.env`. Queda en la auditoría (#249).
- Configuración › Segundo buzón: un segundo buzón de compras, con su contraseña cifrada y su prueba de conexión (#249).

### Cambiado

- Los contratos y documentos de Planilla toman el nombre de la empresa solo de Configuración › Empresa emisora (#249).
- El Resumen de Configuración lee Gmail y el buzón como el resto del sistema y muestra el usuario del buzón tapado (#249).

### Corregido

- Planilla: una fecha de pago vacía se guarda como vacía y ya no falla en MySQL estricto (#250).

## [2026.11.05] - 2026-11-05

Configuración como apartado propio, con los módulos que se prenden y apagan desde la pantalla, y las tarjetas de entregas parejas en el celular (#246, #247), sin migraciones.

### Agregado

- Configuración › Módulos: Gastos, Producción, Asistencia, Planilla y Pagos de planilla se prenden y apagan desde la pantalla. Apagar uno pide confirmar y avisa qué deja de verse; los datos no se borran. Sin nada guardado, cada módulo sigue como lo dice el `.env` del servidor (#247).

### Cambiado

- Configuración tiene su propio botón arriba, junto al usuario, para quien tiene el permiso `configuracion.gestionar`, y ya no está dentro de Facturación (#247).
- Auditoría, Importaciones y Salud del sistema pasan de la barra de Facturación a Configuración. Contabilidad sigue entrando a Auditoría desde el menú de su usuario (#247).

### Corregido

- Rutas: en el celular, las tarjetas de entregas quedan del mismo tamaño aunque el nombre de quien entregó sea largo (#246).

## [2026.11.04.4] - 2026-11-04

Un solo nombre por persona y el acceso al sistema solo desde la ficha de Personal (#245), sin migraciones.

### Agregado

- Personal: el comando `personal:nombres-distintos` lista a las personas cuyo nombre en Asistencia, Rutas o el usuario no coincide con la ficha; con `--aplicar` los copia de la ficha (#245).
- Personal › Agregar acceso: se puede enlazar un registro de Asistencia que ya existía, en vez de crear otro (#245).

### Cambiado

- El nombre de cada persona sale de su ficha de Personal: al darla de alta, al enlazar su ficha de vendedor o al darle acceso, se copia a Asistencia, Rutas y su usuario (#245).
- Perfil: quien tiene ficha en Personal ya no cambia su nombre ahí; el sistema le indica que se cambia en su ficha (#245).
- Asistencia: editar un empleado lleva a su ficha de Personal (#245).
- Personal › Accesos: «Agregar acceso» queda solo para cuentas externas, con el rol Contabilidad; el acceso de los empleados se da desde su ficha (#245).
- Rutas › Personal: solo lo ven quienes pueden ver Planilla. Jefe de vendedores, Jefatura y Facturación ya no lo ven (#245).

### Corregido

- Rutas: enlazar la ficha de un vendedor ya no lo une con otra persona solo porque tiene el mismo primer nombre (#245).

## [2026.11.04.3] - 2026-11-04

Rutas con el CCF nuevo que entra solo y la liquidación con los entregados, el acceso del jefe de vendedores desde su ficha y la renta según la contadora (#239 al #243), sin migraciones.

### Agregado

- Rutas: la liquidación en PDF trae los documentos entregados, con su cantidad y monto (#239).
- Rutas: el CCF que se factura mientras la salida está en camino entra solo a la salida al abrirla, con un aviso. Si ese día ya se terminó, entra al día siguiente (#242).

### Cambiado

- Rutas: el vendedor tiene a mano «Seguir marcando entregas», y «Terminar ruta» pregunta antes si ya terminaron toda la ruta; para cerrar solo el día está «Terminar día» (#239).
- Rutas: sale el formulario «Facturados después de entregar», porque el CCF nuevo entra solo. Los registros viejos se siguen viendo y se pueden deshacer (#242).
- Rutas: una salida programada para otro día dice «Sale el …» y no se puede empezar antes de esa fecha (#243).
- Planilla: la deducción de $1,600 del Tramo II va solo en el recálculo de diciembre, comparada con lo gravado; la quincena y junio ya no la avisan (#241).
- El logo se ve sobre un fondo claro en modo oscuro (#243).

### Corregido

- Personal: dar acceso de Jefe de vendedores a quien ya tenía ficha de Rutas usa esa ficha en vez de fallar con «El usuario ya tiene otra ficha de Rutas» (#240).
- Personal › Accesos: nadie puede cambiarse el rol, desactivarse ni eliminarse a sí mismo (#243).

## [2026.11.04.2] - 2026-11-04

El CCF de Rutas se descarga (#236), sin migraciones.

### Cambiado

- Rutas: al tocar un CCF en la hoja de la salida, en «Mi salida» o en «Facturados después de entregar», el PDF se descarga al celular en vez de abrirse en el navegador. Es un pedido de los vendedores (#236).

## [2026.11.04] - 2026-11-04

Rutas para los jefes de vendedores (armar y terminar salidas, «Tu próxima salida», CCF facturado después de entregar y arreglos en el celular), y el acceso al sistema en un solo lugar dentro de Personal (#228, #230 al #235), con una migración.

### Agregado

- Rutas: «Entregado antes de facturar» en la hoja de la salida, para el CCF que se factura después de entregar. Queda entregado ese día y por esa persona, sin dinero: no suma al cierre ni a la liquidación. Se puede deshacer desde la oficina (#230).
- Rutas: «Armar salida» para hoy o para otro día, con quién la encabeza. La de otro día queda programada. El Jefe de vendedores la arma con su permiso propio, `rutas.salidas.armar` (#231).
- Rutas: el Jefe de vendedores termina días y rutas de cualquier salida, aunque no haya ido (`rutas.salidas.terminar`). Elige quién entrega el dinero, la hoja dice «Recibe: Oficina» y reabrir días sigue siendo de la oficina (#232).
- Rutas: «Tu próxima salida» en el celular del vendedor: ruta, día, compañeros, salas que tocan pedido y CCF que lleva. Solo se mira hasta que toca «Empezar ruta» ese día, que además carga los CCF facturados después de armarla (#233, #234).
- Personal › Accesos: la lista de quién entra al sistema y la cuenta externa de la contadora, que no es empleada y solo lleva el rol Contabilidad (#228, #235).

### Cambiado

- El acceso al sistema se maneja desde la ficha de Personal: dar acceso, cambiar rol, correo o contraseña, activar o desactivar y ver el historial. «Usuarios» sale del menú de Facturación y sus direcciones viejas llevan a Personal (#235).
- Rutas en el celular: el logo de la empresa arriba; «En camino» y «Programadas» separadas; una ruta con salida armada ya no sale atrasada; «A (encabeza), B y C»; tarjetas de «Mi salida» más cortas; «Volver al tablero» para el jefe; en «Armar salida» la fecha solo aparece con «Otro día», y el teléfono de la ficha del vendedor se toca para llamar (#234).

### Corregido

- Rutas: «1 no entregado» en singular, y los botones de filtro ya no se cortan en el celular (#234).

## [2026.11.03.6] - 2026-11-03

Planilla: renta antes del sistema y recálculo de junio y diciembre al generar (#226), con una migración.

### Agregado

- Planilla › «Renta antes del sistema»: lo gravado y la renta retenida de cada persona en los meses del año que no están en el sistema, con una propuesta a partir del sueldo habitual que una persona revisa y confirma. Pide `planilla.gestionar` y `planilla.salarios` (#226).

### Cambiado

- Planilla: la última quincena de junio y de diciembre calcula la renta con el recálculo del año (Decreto Ejecutivo 10). Si a alguien le falta la cifra confirmada o hay quincenas sin contar, la planilla no se confirma y dice a quién le falta (#226).

### Corregido

- Personal: un Jefe de vendedores dado de alta con «Sale a rutas» queda enlazado a su ficha de campo como un vendedor. Antes el alta se rechazaba (#226).

## [2026.11.03.5] - 2026-11-03

Tablero nuevo de Rutas con ritmo de compra y vendedores, rol Jefe de vendedores, PDF del CCF desde la salida, hoja de firmas sin página en blanco y el cálculo del recálculo de renta (#218 al #225), sin migraciones.

### Agregado

- Rutas: ritmo de compra por sala y por ruta, calculado con los CCF de los últimos 12 meses. Dice si va al día, si toca pronto, si está atrasada o si «¿dejó de comprar?» (#219).
- Rutas: rol Jefe de vendedores. Ve el tablero y las fichas de campo, y en sus salidas trabaja desde «Mi salida» como un vendedor. No arma ni termina salidas, y no entra a Facturación, Cobros, Gastos, Planilla ni Personal (#221).
- Rutas: el inicio es un tablero con resumen (rutas y salas atrasadas, salas que tocan esta semana, salidas en camino), rutas, salas que tocan y una sección Vendedores con teléfono, salida actual o última y sus rutas (#222, #223).
- Rutas: al tocar un CCF en la hoja de la salida o en «Mi salida» se abre su PDF, el mismo de Facturación. Solo los CCF de esa salida; en «Mi salida», solo para quien va en ella (#225).
- Planilla: cálculo del recálculo de renta del último pago de junio y de diciembre (Decreto Ejecutivo 10), todavía sin aplicar al generar (#224).

### Corregido

- Planilla: la hoja de firmas ya no sale con una página en blanco al imprimir. Cada hoja lleva los renglones que caben y el total va una sola vez, al final (#220).
- Cuatro vistas usaban clases que no existen en el CSS de producción: el aviso de la ficha de Personal en modo oscuro, los botones de Planilla en el celular y las pastillas de la salida (#218).

## [2026.11.03.4] - 2026-11-03

Rutas con una tarjeta por CCF y quién lo entregó, Planilla en un solo paso con borrado de la última, y Rutas › Personal en la ficha (#213 al #216), sin migraciones.

### Agregado

- Plan del tablero de Rutas para el jefe de vendedores en `docs/PLAN_TABLERO_RUTAS.md`, sin código (#216).
- Planilla: la última planilla se puede borrar con todo lo que creó, y los anticipos recuperan su saldo. No se borra una anterior ni una con pago, documento firmado o ajuste hecho a mano en Gastos (#214).

### Cambiado

- Rutas: cada CCF de la salida tiene su tarjeta con «¿Quién lo entregó?» y filtros «Faltan · Entregados · Todos». Ya no hay caja por sala ni «Todo entregado» (#213).
- Planilla: se genera en un solo paso, con una confirmación que muestra cuánto recibe cada persona y lleva directo a la hoja para imprimir. Los borradores de antes se terminan o se borran (#214).
- Rutas › Personal: quien entra a Personal edita el teléfono, las notas y las funciones de rutas en la ficha de Personal. Jefatura y Facturación conservan la pantalla de Rutas, sin «Nueva persona» (#215).

### Corregido

- Rutas: el CCF con albarán de Calleja cuenta como entregado en la lista de salidas, el detalle, Mi salida y el tablero, y solo pide quién lo entregó. Antes la lista mostraba «0 / 26» (#213).

## [2026.11.03.3] - 2026-11-03

Personal, Usuarios, Asistencia y Rutas como una sola cosa, todo el sistema en castellano, PPQ con NC rechazadas y Compras solo con CCF y notas (#203 al #211), sin migraciones.

### Agregado

- Personal › «Posibles repetidos»: una lista de solo lectura de personas que pueden estar cargadas dos veces, de cuando cada módulo daba su propia alta. No enlaza ni borra nada (#208).
- La ficha de Personal tiene el bloque «Acceso y módulos», con usuario, asistencia y rutas en ese orden y un enlace a cada parte. Lo que la persona no tiene se dice: «Sin usuario», «No marca», «No sale a rutas» (#209).
- Guía única de pantallas en `docs/GUIA_PANTALLAS.md`, que pasa a ser regla para todo cambio en `AGENTS.md` y en la plantilla de PR (#203, #205).

### Cambiado

- Una persona se carga una sola vez, en Personal. Usuarios › Nuevo elige a alguien de Personal que todavía no tiene usuario y el nombre sale de su ficha. En la ficha se puede crear un usuario o enlazar uno que ya existe. Usuarios muestra la ficha de cada cuenta y avisa cuál no tiene, sin dejar a nadie afuera (#204).
- Asistencia › Nuevo empleado y Rutas › Nueva persona de campo ya no vuelven a cargar a la persona: llevan a su ficha en Personal, y el servidor rechaza el alta repetida. Rutas y Usuarios vuelven a la ficha y se ven igual que Personal, también en modo oscuro (#208, #209).
- Todo el sistema en castellano: paginación, mensajes de validación, inicio de sesión y fechas. El idioma por defecto pasa a `es` (#206).
- Compras guarda solo los CCF y las notas de crédito y débito de proveedores (`tipos_compra`). Las facturas comunes, las retenciones y los demás DTE que llegan al correo ya no se guardan. Lo que ya estaba guardado no se toca (#211).

### Corregido

- PPQ: una NC que Calleja no registró sale del lote y queda para el siguiente PPQ, aunque su CCF sí haya entrado. Antes quedaba adentro y el lote no coincidía con el caso. Si el reporte no trae ninguna NC, las notas siguen a su CCF (#210).
- Cobros: al sincronizar, la fecha de vinculación de un albarán ya no se mueve cuando los candidatos no cambiaron. MySQL guarda el JSON con las claves en otro orden (#179, #207).
- Las pruebas pasan también en MySQL estricto (#207).

## [2026.11.03.2] - 2026-11-03

Rutas de varios días con «Terminar ruta», Planilla sin seguimiento de pagos, aviso de orden de compra y modo oscuro (#195 al #201). Trae una migración.

### Agregado

- Aviso al generar un CCF de un cliente que exige orden de compra (#169): si la orden no tiene 14 números (año y mes, un 0 y 9 números más, del mes del CCF o uno antes o después), o si la sala no tiene su código, pide confirmar; confirmado, genera igual y queda en la bitácora. Auditoría › «Órdenes de compra para revisar» lista los CCF cuya orden no cuadra, solo lectura.
- Rutas: «Terminar ruta» liquida la salida completa. Lo que sobró lleva su motivo, los días con entregas o gastos tienen que estar terminados, y se suma lo cobrado en todos los días menos los gastos de todos los días. Ahí se elige quién entrega el dinero y sale el PDF con los días, los gastos y lo que no se entregó. La pueden terminar la oficina o el vendedor que va en la salida. Después ya no se cambian sus días, entregas ni gastos. Trae migración: 3 columnas nuevas en `salidas_ruta`.
- Planilla: botón «Imprimir» en la hoja para firmas y los recibos. Al imprimir sale solo la hoja, sin el menú ni la cabecera de la app.
- Planilla: interruptor `PLANILLA_PAGOS_ENABLED` para apagar el seguimiento de pagos (pagos, desembolsos y estado de cobro) mientras Gastos no se use. Con el interruptor apagado, el impreso sale con el total a pagar de cada persona.

### Cambiado

- Rutas: «Cerrar el día» pasa a ser «Terminar día». Guarda lo entregado, lo cobrado y los gastos de ese día, pero ya no pide quién entrega el dinero ni lo da por entregado: en las salidas de varios días (San Miguel, Santa Ana) el dinero se entrega todo junto al terminar la ruta. Su PDF pasa a ser el resumen del día.
- Rutas, «Mi salida»: el vendedor elige quién entregó cada CCF entre los que van en la salida, como ya podía la oficina. Si no elige, queda él. Alguien que no va en la salida se rechaza.
- Rutas: cada entrega toma la forma de pago del cliente sin preguntar. Si esa vez pagó distinto, se toca «cambiar» y se elige efectivo, cheque, transferencia o sin cobro (quedan). El cambio vale solo para esa entrega, no toca la ficha del cliente y el cierre del día cuenta lo elegido.
- Rutas › Personal: el nombre de quien está en Personal ya no se cambia desde Rutas; se edita en su ficha de Personal, que lo pasa solo a Rutas. Quien solo está en Rutas lo sigue editando ahí.
- Los PR ya no tocan `CHANGELOG.md`. La coordinación lo escribe al desplegar, para que los PR no choquen entre sí (#201).

### Corregido

- Rutas: al tocar «atrás» después de marcar una entrega, cerrar el día o anotar un gasto, el celular ya no muestra la pantalla vieja como si nada se hubiera hecho. Las pantallas de Rutas no se guardan en el navegador y «Mi salida» se vuelve a cargar al regresar.
- Modo oscuro: los textos de Personal, Asistencia y otras 80 vistas usaban `paper-200` y `paper-400`, tonos que no existen en la paleta, y se veían con el color base. Pasan a `paper-100` y `paper-300`, como las vistas vecinas, y una prueba falla si vuelve a aparecer un tono de `paper` o `ink` que no esté en `tailwind.config.js` (#194).

## [2026.11.03] - 2026-11-03

Alertas por correo (apagadas), ficha del CCF en Seguimiento, fecha de albarán y Personal en un solo lugar (#184 al #192), sin migraciones.

### Agregado

- Avisos por correo cuando algo falla (#163): trabajos de la cola fallidos, DTE rechazados, contingencia con el plazo vencido, respaldo de la base que falla o no está, lector de asistencia sin señal en horario laboral, errores 500, tareas programadas con error y lo que marque `/salud`. Cada aviso dice qué falló, desde cuándo y qué hacer; los repetidos van juntos, hay un tope diario por tipo y llega un «ya se normalizó» al arreglarse. Apagado de fábrica (`ALERTAS_ENABLED`).
- Ruta pública `/salud` para un vigilante de afuera: responde 200 si andan la base, la cola, los firmadores, el disco y la hora, y 503 con el nombre de lo que cayó, sin datos del servidor.

### Cambiado

- Personal: la ficha de cada persona tiene un solo «Editar datos» (nombre, documento, cargo e ingreso), que llega solo a Asistencia y Rutas, y «Agregar acceso o módulos» para que, después del alta, marque con huella, salga a rutas o entre al sistema con un rol. Vendedor sale a rutas.
- Cobros › Seguimiento: al tocar un CCF se ve como su ficha del documento (datos, líneas y totales) y, en el mismo formato, todo su cobro: albarán, presentación (quedan), PPQ, pagos de los TXT, cobrado, saldo y estado (#167).
- Personal: un solo nombre por persona. Corregirlo en Asistencia, o en Planilla para quien no marca, lo cambia también en Planilla y Rutas; las quincenas confirmadas conservan el nombre con que se pagaron. Abrir quincena viene con pago quincenal y los otros tipos quedan a un clic.
- Planilla: pantallas más simples, con menos explicaciones, los avisos de cada persona en un solo renglón y sin elegir moneda cuando hay una sola.
- Personal: textos más cortos en Jornadas, Marcaciones y Hoy, y el contrato vuelve a la ficha de la persona.
- Personal: se quita la pantalla «Formatos», una muestra con datos inventados. La hoja de firmas y el recibo reales siguen saliendo desde cada quincena.

### Corregido

- Notas de crédito: la fecha del albarán ya no puede ser posterior a hoy, ni al registrarla ni al generar la nota. Una fecha futura (día y mes invertidos o mes mal escrito) hacía que el portal de Calleja no encontrara el albarán en la carga masiva.
- Planilla: la lista y la pantalla para editar una quincena llevan a su ficha, donde están Impresos y Confirmar. Antes un borrador no tenía cómo llegar a ellos.

## [2026.11.02.3] - 2026-11-02

Más espacio de firma en el contrato (#182), sin migraciones.

### Cambiado

- Planilla: el contrato de trabajo deja más espacio para las firmas, las huellas y la firma a ruego, y sigue saliendo en 2 páginas.

## [2026.11.02.2] - 2026-11-02

Planilla y área Personal (#173, #175, #177 y #180), con 8 migraciones y el módulo de Gastos apagado.

### Agregado

- Personal: Asistencia y Planilla quedan en una sola área, con un menú único y una lista de empleados en la que cada persona aparece una vez. Su ficha junta datos, huellas, quincenas, sueldo y contrato, y cada bloque sigue con su permiso y su interruptor. Las direcciones viejas de la lista y la ficha redirigen. Las rutas del lector no cambian. Sin migraciones.
- Planilla: aguinaldo y Quincena 25 como planillas propias, que se confirman, pagan e imprimen como las demás. Calculan el monto de cada persona según su antigüedad y sueldo, con parámetros y fuentes en `config/planilla_prestaciones.php`, con y sin descuentos de ley y sin ISSS ni AFP. Solo abren dentro del plazo de ley. Sin fecha de ingreso frenan esa línea.
- Planilla: alta única de empleado (#165). Una sola pantalla registra a la persona una vez y, según lo que se marque, crea y enlaza su usuario, su ficha de Asistencia y su ficha de Rutas. Siempre queda en planilla, con o sin descuentos de ley. Valida documento y coincidencias por nombre y apellido para no duplicar a nadie. La baja apaga todos los módulos en un solo lugar, sin borrar nada, y protege al último administrador. Trae migración.
- Planilla: ISSS, AFP y renta se calculan solos para quien va con descuentos, en la quincena regular, con parámetros y fuentes en `config/planilla_descuentos.php`. Son una propuesta: se pueden corregir a mano y queda constancia. Avisa lo que no calcula: la deducción de $1,600 del Tramo II, el recálculo de junio y diciembre y la renta de pagos extraordinarios.
- Planilla: salario mínimo por sector con vigencia. El sueldo no puede quedar por debajo si va con descuentos; sin descuentos hay que confirmarlo. La lista de personas muestra quién queda por debajo cuando cambia el mínimo, y el sueldo se cambia desde ahí con fecha.
- Planilla: el contrato sale con el modelo que corresponde según la persona: Ventas si tiene rol Vendedor o sale a rutas, Producción si no. Llena cargo, funciones, lugar de trabajo y herramientas si están vacíos, y se puede corregir a mano.
- Planilla: contrato de trabajo en PDF para quien va con descuentos, con la fecha del día y el sueldo vigente ese día. Los datos del patrono van en el `.env`, y sin ellos no se genera.
- Planilla: `personal:cargar` carga personal desde un CSV privado. Por defecto solo muestra lo que haría, sin nombres ni montos, y con `--aplicar` carga todo o nada.

### Corregido

- Planilla: una quincena anulada ya no muestra «Pagado» en cada persona ni «No cuadra»: dice «Anulada», sin avance de pago ni desembolso. Además, sus estados se leen bien en modo oscuro.

## [2026.11.02] - 2026-11-02

Arreglo de «Hacer NC» y de la conciliación de las notas de devolución (#174), sin migraciones. Después se corrió `ppq:corregir-monto-ac04`: una AC04 corregida.

### Corregido

- Cobros: conciliación AC04 desde la base del CCF con descuento, IVA y retención; gravado sin IVA separado del total de la NC, lectura por filas y columnas y aviso único de gravados distintos; tarjetas e insignias coherentes. Al desplegar, revisar `php artisan ppq:corregir-monto-ac04` y ejecutar con `--aplicar` para corregir montos antiguos desde sus PDF. #172

## [2026.10.29.4] - 2026-10-29

De la nota de devolución a la NC con un clic (#171), sin migraciones.

### Agregado

- Cobros: indicador y filtro de AC04 sin su NC, con precarga de devolución desde el PDF en el formulario normal y protección contra duplicados, incluso sin AC01. #170

## [2026.10.29.3] - 2026-10-29

Notas de devolución AC04 de Calleja (#168), sin migraciones. Después se recuperaron los albaranes desde el 01/09.

### Agregado

- Cobros: lectura del PDF AC04 (número, fecha, sala, referencia al CCF y total con IVA), vinculación por referencia u OC y sala, conciliación neta, estado de su NC, notas sin vincular y avisos de pedir nota y de albarán reciente durante 3 días desde la entrega o la última devolución. No emite NC ni inventa una OC ausente. #57

### Corregido

- PPQ: se procesan todos los PDF de cada correo y se deduplica por mensaje y número de albarán, para no perder el AC01 que llega después de un AC04. #57

## [2026.10.29.2] - 2026-10-29

Personal en el menú de Rutas y ficha del vendedor enlazada a su usuario (#166), sin migraciones.

### Cambiado

- Rutas: el personal tiene puerta propia, «Personal», en la barra de Rutas, para llegar rápido a cada ficha y enlazarle su usuario. «Configurar rutas» ya no lleva la lista de vendedores ni el alta en línea; los avisos «Agregá un vendedor» llevan a Personal.
- Rutas: crear un usuario con rol Vendedor le arma su ficha de Personal, ya enlazada y con la función Vendedor; si había una ficha sin usuario con su nombre (o solo su primer nombre, y una sola), se usa esa. Desactivar al usuario o cambiarle el rol desactiva la ficha, sin borrarla.

## [2026.10.29] - 2026-10-29

Despliegue del servidor de las marcas sin red del lector (#161), sin migraciones ni cambios en el `.env`. Las rutas del lector no cambiaron. El firmware nuevo del lector se carga aparte.

### Agregado

- Asistencia: el lector puede mandar marcas hechas sin red. `api/asistencia/marcar` acepta el campo opcional `marcado_en` (epoch UTC) con la hora real de la marca: se guarda con origen «diferida» («Lector (sin red)» en el historial), el reenvío del mismo segundo no duplica (`repetida: true`) y una hora más de 5 min en el futuro o de más de `ASISTENCIA_DIFERIDAS_MAX_DIAS` (31) días atrás se rechaza con `hora_invalida`. Sin el campo, todo sigue igual: es compatible con el firmware actual. Sin migraciones. #160

## [2026.10.28.2] - 2026-10-28

Segundo despliegue del día, en dos pasos. Paso A (17:20): Rutas nuevo (#44 y la parte de Rutas de #127), rol Vendedor con «Mi salida» (#150), cierre del día con PDF (#152), gastos con foto (#153) y Ventas (#149, #155 y #156). Trae 6 migraciones (`2026_09_26_100000`, que borra las tablas de custodia, vacías; `2026_09_27_100000`; `2026_10_28_180001` a `180003` y `2026_10_28_190001`), permisos y el rol `vendedor` con un script propio (sin `RolesSeeder`), y `RUTAS_ENTREGAS_DESDE` en el `.env`. Paso B (21:54): Asistencia simple (#158), sin migraciones; las rutas del lector no cambiaron.

### Agregado

- Rutas › Ventas: selector «Nacional | Exportación», que nunca se suman. Exportación (FEX) por cliente de exportación y presentación, con sus comparaciones, Excel y PDF; las facturas (FE) entran en nacional con la venta sin IVA y, sin sala, como «Consumidor final». La barra lateral de Rutas ya no muestra Cobros Calleja, que sigue en la de Facturación. #156
- Rutas: gastos del día (parqueo, gasolina, viáticos u otro) con foto del recibo tomada con el celular, guardada en privado; se restan del efectivo a entregar en el cierre y salen en la liquidación. Un gasto sin foto queda marcado «Sin comprobante». Trae migración. #153
- Rutas: cierre del día. El cliente dice si «cobra en la entrega» (efectivo, cheque o transferencia); al cerrar el día se corrige solo lo que salió distinto, se elige quién entrega el dinero y sale el PDF de liquidación con efectivo, cheques y transferencias por separado y el efectivo a entregar. Un día cerrado ya no se modifica sin que la oficina lo reabra con motivo. Trae 3 migraciones. #152
- Rutas › Ventas: comparación con el mismo período del año anterior, tendencia de 12 meses, pestaña «Devoluciones» (NC por producto y sala con su % sobre lo vendido; las de pronto pago no cuentan), ficha de la sala con última compra, frecuencia, compra promedio y oportunidades de su ruta, y PDF del resumen mensual. #155
- Rutas: «Ventas nacionales» por producto, sala y ruta (CCF − NC, sin IVA, solo documentos reales; la NC resta en el período del CCF que corrige), comparadas con el período anterior, con los productos que más se venden, lo que sube y baja, las salas que compraron 30 % menos o nada, y Excel. Permiso nuevo `rutas.ventas.ver` para Administrador, Jefatura y Facturación. #149
- Rutas: rol Vendedor aislado con «Mi salida» en el celular: marca Entregado / No entregado solo en sus salidas en curso, «Todo entregado» por sala y deshacer lo propio; quién entregó lo pone el servidor. El número de control se ve por su final («…0907») en el celular. Permiso nuevo `rutas.entregas.registrar`. #150

### Cambiado

- Asistencia simple: el menú queda en «Hoy» (quién marcó, su entrada y salida, y quién todavía no marcó, con el día de El Salvador), «Personal» (ficha con «Guardar huella», «Huella 1 / Huella 2» con «Quitar», aviso de no cancelar mientras el lector pide el dedo y lo técnico dentro de «Avanzado») y «Reporte» (días y horas por persona en un rango de fechas, con Excel). Los lectores de huella pasan a Configuración › Integraciones, solo para el administrador; las direcciones viejas del listado y de editar redirigen a las nuevas. Las rutas del lector ES3C28P no cambian y una prueba las fija. Sin migraciones. #87

## [2026.10.28] - 2026-10-28

Despliegue en dos pasos con punto de control entre ellos. Paso 1: numeración anual (#125 y #146), con la migración `2026_10_20_000001`. Paso 2: Cobros, con la búsqueda de TXT en el correo y el formulario único (#145, #147 y #151); sin migraciones, y con `COBROS_TXT_REMITENTE` en el `.env`. El arreglo de ubicaciones (#148) ya estaba en el servidor: ahora también queda en el repositorio.

### Agregado

- Cobros: «Buscar TXT en el correo» trae del buzón de Compras (solo lectura) los TXT de pago de Calleja, los muestra en «Solo revisar» y se aplican con un clic, verificando la huella de cada copia. Se activa con `COBROS_TXT_REMITENTE` en el `.env`; vacía, queda apagada. #145
- El correlativo del número de control vuelve a 1 con el primer DTE de cada ejercicio (Normativa 2.0, regla 7.1), con la columna `ejercicio` en `dtes` y bloqueo para que dos documentos del 01/01 no repitan número. Trae migración. #125

### Cambiado

- Cobros: un solo formulario para subir uno o varios TXT de pago. Primero muestra la revisión, sin aplicar nada, con el detalle de cada archivo, y después «Aplicar los N». Solo se aplican los TXT revisados por el mismo usuario y para el mismo cliente, una sola vez. La fecha del pago se puede indicar solo con un archivo. Se retiran «Cargar pagos», la casilla «Solo revisar» y sus rutas; el botón del correo usa el mismo paso de aplicar. #151

### Corregido

- La migración del correlativo anual (#125) busca el índice único viejo de `dtes` por sus columnas y no por su nombre, y se puede volver a correr si se corta a la mitad; la reversa se niega antes de tocar el esquema si ya hay números repetidos entre ejercicios. También vuelve a 1 una serie con números tomados pero sin DTE propio en el sistema: esos números cuentan como de 2026. #146
- Ubicaciones: toda agrupación municipal 2024 sin fila en `municipios` (San Salvador Norte, Santa Ana Este, Chalatenango Norte, San Vicente Norte y Morazán Norte) recibe la suya, así sus distritos se pueden elegir en el formulario. Lo hacen los seeders, `distritos:vincular-municipio` y una migración re-ejecutable; `ubicaciones:auditar` avisa si queda alguna. Era un arreglo que solo estaba en el servidor y ahora queda en el repositorio.
- Cobros: «Buscar TXT en el correo» abre su propia carpeta del buzón (`COBROS_TXT_CARPETA`, INBOX por defecto) en vez de la de Compras, donde no llegan los TXT. Compras sigue con la suya. #147

## [2026.10.25.4] - 2026-10-25

Cuarto despliegue del día. Incluye #143 y #144. No trae migraciones. Después se corrió `cobros:recalcular-pagos` para Calleja: dos CCF pasaron de «Diferencia» a «Pagada».

### Agregado

- Cobros: en el estado de cobro y en los pendientes del TXT, lo que ya no se cobra (CCF invalidado sin cobro, anulado con nota, del ambiente de pruebas, y sus NC) va aparte en «No aplican», con el motivo, y no se ofrece para volver a presentar. #144

### Corregido

- Cobros: la NC de pronto pago (el QD de un PPQ, atada a un solo CCF) ya no se resta de lo que se cobra de ese CCF, que por eso quedaba «Pagado con diferencia». El saldo fiscal para emitir NC no cambia. #143

## [2026.10.25.3] - 2026-10-25

Tercer despliegue del día. Incluye #127 (con su migración `2026_10_21_120000`), #139, #140 y #141. Queda afuera #125, que se despliega antes del 31/12 junto con el Rutas nuevo.

### Agregado

- Cobros: al cargar el TXT de pagos se ven los CCF del PPQ que no vinieron pagados, los pagados de menos (con aviso de posible devolución AC04) y las NC no descontadas, y con un botón quedan listos para el próximo PPQ. #140
- Cobros: puesta al día con varios TXT de pago a la vez, con modo «Solo revisar» que no guarda nada, y estado de cobro de cada CCF y NC desde el inicio del seguimiento, en pantalla y en Excel. #141
- Cobros y PPQ identifican cada documento por número de control y ejercicio. Los TXT, Excel y correos de Calleja que traen solo el número se resuelven por fecha, y lo ambiguo queda para revisión. Trae migración. #127

### Corregido

- Las NC de pronto pago ya no se recomiendan ni entran en el PPQ, y no bloquean ni salen en el archivo de quedan. El comando `ppq:quitar-nc-pronto-pago` las saca de los PPQ armados que todavía no se presentaron, salvo las conciliadas. #139

## [2026.10.25.2] - 2026-10-25

Segundo despliegue del día. Incluye #115, #135, #136 y #137. No trae migraciones.

### Agregado

- Facturación: el buscador del listado encuentra las notas de crédito por el número de su albarán (completo, solo el número o el nombre del PDF), con coincidencia exacta. Si varias salas tienen ese número, aparecen todas. #137
- Reporte de la contadora y paquete de contabilidad: las ventas emitidas en contingencia se marcan en la columna S. Las que todavía no tienen sello no suman, salen en amarillo, con su monto en la columna T, y se listan aparte en el LEEME. #136

### Corregido

- Productos → Exportación: desmarcar un cliente en «Clientes» lo quita de la presentación. #115
- Scripts de Windows del worker y del respaldo diario: usan la carpeta de PHP más nueva, o `PHP_BIN_DTE` si está definida, en vez de caer siempre al `php` del PATH. #135

## [2026.10.25] - 2026-10-25

Incluye #133. No trae migraciones.

### Corregido

- NC v4: si el prorrateo del descuento global deja alguna línea con venta negativa, la generación se frena con un mensaje que indica la línea, en vez de mandar a Hacienda un documento que rechazaría. #133

## [2026.10.24.2] - 2026-10-24

Segundo despliegue del día. Incluye #132. No trae migraciones.

### Agregado

- Nota de crédito versión 4 ACTIVADA (`DTE_NC_VERSION=4`). El descuento global del CCF se prorratea en el `montoDescu` de cada ítem, por categoría y sobre las ventas netas de línea, y el último ítem absorbe los centavos. Se validó en el ambiente de pruebas del MH con 7 casos con un descuento global del 10 %. #132

## [2026.10.24] - 2026-10-24

Paquete de Hacienda 2.0. Incluye #58 (sin activar), #113, #116, #119, #120, #123, #124, #128 y #129. No trae migraciones. Quedan afuera #125 y #127.

### Agregado

- Nota de crédito versión 4 de Hacienda 2.0, con la versión fijada por documento. Llega apagada (`DTE_NC_VERSION=3`) hasta que admita el descuento global. #58
- Contingencia: los documentos emitidos fuera de la ventana de entrada automática quedan para revisión manual, visibles para el administrador. #113 #116
- NC fuera del plazo de 3 meses desde su CCF: el sistema avisa y pide confirmar la excepción con un motivo, que queda en la auditoría. #123
- Comando de solo lectura `dte:catalogos --verificar`, que compara los catálogos cargados con el Excel oficial. #124

### Cambiado

- El PDF y el evento de invalidación usan los datos fiscales del JSON emitido, no los actuales del cliente o del emisor. #120
- `resumen.pagos` según la Normativa 2.0: FE y FEX al contado informan la forma de pago, y el CCF a crédito lleva plazo y período. #119 #129
- NC: topes de exento, no sujeto e IVA retenido contra el saldo del CCF. La FEX de servicios queda bloqueada, porque solo se exportan bienes. #123
- FE: `totalIva` es la suma de los IVA por ítem menos el IVA del descuento global. La base gravada de las FE nuevas puede variar unos centavos; el total no cambia. #124

### Corregido

- CCF y NC sin correo del receptor se frenan antes de generar el JSON. En la FE, el NIT o DUI del receptor se envía sin guiones. #119
- FE con descuento global: `totalGravada` es la suma de las ventas gravadas de los ítems. Hacienda la rechazaba. #128
- Contingencia: el inicio retrocede como máximo 10 minutos hasta la emisión del documento que la dispara. #113

## [2026.10.20] - 2026-10-20

Incluye #111 y #112. No trae migraciones.

### Corregido

- Consulta al MH: el HTTP 400 con código 999 («no se encontró ningún registro») se interpreta como documento no encontrado. Así funcionan la entrada automática a contingencia y el reenvío tras un corte. #111
- Contingencia: el inicio retrocede hasta la emisión del documento que la dispara, porque Hacienda lo rechazaba por quedar antes del inicio. #112

## [2026.10.17] - 2026-10-17

Contingencia de Hacienda 2.0 instalada y apagada (`DTE_CONTINGENCIA_ENABLED=false`). Incluye #99, #101, #104, #105 y #106. Trae dos migraciones: `contingencias`, `contingencia_eventos` y `lotes_dte`, más sus columnas en `dtes`.

### Agregado

- Modo contingencia: documentos transitorios firmados sin transmitir, evento de contingencia, envío por lotes y consulta de lotes, entrada automática tras agotar los reintentos, reconexión y cierre, y aviso «Sin internet» con service worker que lleva a la dirección del local. #99 #101 #104 #105 #106

## [2026.10.14] - 2026-10-14

Incluye #107 y #108. No trae migraciones.

### Agregado

- Paquete de contabilidad: incluye las ventas invalidadas ante Hacienda (CCF, factura, NC y FEX). En el Excel de ventas salen con estado «INVALIDADO», la fila en rojo claro y los montos en 0, más la fecha, el código del evento y el monto original. El ZIP trae su PDF y la evidencia del evento. Los totales cuentan solo los vigentes y las invalidadas se informan aparte. #108

### Corregido

- PPQ: al cargar el reporte del caso de Calleja, los CCF devueltos salen del lote junto con sus NC, y el lote queda con el mismo total que el caso. Las observaciones del lote y la bitácora registran cada devuelto. Volver a subir el mismo reporte no cambia nada. #107

## [2026.10.10.2] - 2026-10-10

Segundo despliegue del día. Incluye #103. No trae migraciones.

### Corregido

- Archivo de quedan: el mes y el año de las filas de NC (AC02/AC04) salen de la fecha del albarán que se registró en la NC, que es la que usa Calleja, y las filas se ordenan AC01, AC02 y AC04 por fecha del albarán. #103

## [2026.10.10] - 2026-10-10

Incluye #100. No trae migraciones.

### Cambiado

- Lote PPQ: queda un solo botón, «Generar formato quedan». El archivo de NC se genera antes desde Documentos fiscales. #100

### Corregido

- Archivo de quedan: las NC que estuvieron en un lote PPQ borrado vuelven a salir en el quedan del lote nuevo. #100

## [2026.10.09] - 2026-10-09

Incluye #79, #94 y #97. No trae migraciones.

### Agregado

- Compras: se puede leer un segundo buzón mientras dure un cambio de correo (`DOCUMENTOS_RECIBIDOS_MAIL2_*` en `.env`, `compras:sincronizar --buzon=principal|adicional|todos`). Cada buzón lleva su propio progreso, y un mismo DTE llegado a los dos queda una sola vez. #97
- Invalidación: el formulario pide quién solicita la anulación (nombre, tipo y número de documento) y valida los documentos de responsable y solicitante según CAT-022. #79

### Corregido

- Compras: un UID de IMAP repetido (otro buzón o una carpeta reconstruida) ya no hace rechazar el correo por la columna única `gmail_message_id`. #97
- Paquete de contabilidad: cuando falla la subida a Drive, queda registrado el motivo técnico saneado. #94

## [2026.10.07] - 2026-10-07

Incluye #73, #74, #76, #77 y #78. No trae migraciones.

### Agregado

- Paquete de contabilidad: «Enviar a contabilidad» sube el ZIP a Google Drive y manda un correo con el enlace, compartido solo con el correo de contabilidad. Hay que autorizar Drive en Configuración → Integraciones. #74
- Seguimiento de CCF: explica cuántos CCF no se pueden seleccionar y por qué. #73
- Comando `cobros:recalcular-pagos` (con `--dry-run` y `--cliente`), que vuelve a calcular el estado de pago a partir de los eventos. #76

### Corregido

- Un CCF pagado por su total, con la NC descontada en una línea aparte del TXT, ya figura como pagado. En producción se recalcularon 14 CCF: 10 pasaron a pagados, y 4 cuya NC nunca se descontó pasaron a «Diferencia». #76
- Desarrollo y CI usan la hora de El Salvador, igual que producción. Asistencia guarda la hora de la marcación sin desfase. #77
- Evento de invalidación: los códigos de establecimiento y punto de venta del MH salen del número de control del DTE, con validación de su formato. #78

## [2026.10.06.6] - 2026-10-06

Sexto despliegue del día. Incluye #69 y #71. No trae migraciones.

### Agregado

- Seguimiento de CCF: avisos «Albarán reciente» (registrado hace menos de `COBROS_DIAS_ALBARAN_RECIENTE` días, 5 por defecto, que quizá todavía no esté en el portal de Calleja) y «Posible duplicado» (otro documento ya cobró con ese albarán), y botón «Quitar los de albarán reciente» de la selección. #69

### Corregido

- Archivo de quedan: si el albarán de un CCF se eligió a mano en el Seguimiento, su sala vale como confirmada y ya no hace falta anotarla en `PPQ_QUEDAN_SALAS_CONFIRMADAS`. #71

## [2026.10.06.5] - 2026-10-06

Quinto despliegue del día. Incluye #68. No trae migraciones.

### Agregado

- Una NC aceptada después de armar un PPQ entra sola al lote de su CCF, si el lote sigue «Armado». La ficha del lote ofrece «Agregar NC nuevas» para las anteriores al cambio. Si el lote ya se presentó, avisa «NC posterior a la presentación». #68
- Las NC aceptadas después de presentar el lote de su CCF se suman solas al próximo PPQ del cliente, con aviso en el Seguimiento y en la confirmación. #68
- Ficha del lote: «Marcar como presentado» con fecha, para los lotes que se subieron al portal sin cargar el reporte de caso. #68

### Corregido

- Un CCF ya no puede quedar en dos lotes vigentes. Un «va en el siguiente PPQ» de un caso solo libera el item del lote al que pertenece ese caso. #68

## [2026.10.06.4] - 2026-10-06

Cuarto despliegue del día. Incluye #67. No trae migraciones.

### Corregido

- Archivo de quedan: la fecha del albarán se lee de su PDF como la fecha de creación del albarán, y ya no la del pedido de compras. Los albaranes creados en un mes distinto al del pedido salían con el mes equivocado y el portal no los encontraba. El comando `ppq:recalcular-fecha-albaranes` (con `--dry-run` y `--desde`) corrige los ya guardados; en producción cambió 42 fechas, 17 de ellas de septiembre a octubre. #67

## [2026.10.06.3] - 2026-10-06

Tercer despliegue del día. Incluye #64 y #65. No trae migraciones. La nota de crédito versión 4 (#58) queda en el código, pero no se desplegó.

### Agregado

- Seguimiento de CCF: botón «Seleccionar todas las pendientes» (respeta el filtro, hasta 500 CCF por PPQ). La selección se conserva al cambiar de página, y antes de crear el PPQ se confirma la cantidad y el monto. #64
- Comandos de reparación idempotentes: `ppq:liberar-lotes-borrados` (devuelve a «por presentar» los CCF de un lote que se borró antes del arreglo) y `ppq:completar-cliente-lotes` (completa el cliente de los lotes que no lo tienen). Los dos admiten `--dry-run`. #64 #65

### Cambiado

- Historial de PPQ: el estado de cada lote se calcula a partir de sus CCF en el Seguimiento (pagado, con diferencias, en cobro, presentado, armado) y ya no depende de la columna guardada. #65

### Corregido

- Borrar un PPQ devuelve sus CCF a «por presentar», salvo los que tienen pago, van en una solicitud, siguen en otro PPQ vigente o figuran en un caso de Calleja. Un doble clic ya no crea dos lotes. #64

## [2026.10.06.2] - 2026-10-06

Segundo despliegue del día. Incluye #62. No trae migraciones.

### Cambiado

- El PDF del DTE incluye solo los caracteres usados de cada fuente y usa un logo reducido. Una factura bajó a unos 100 KB, y el paquete mensual de contabilidad pasó de 240 MB a 36 MB. #62

## [2026.10.06] - 2026-10-06

Incluye #37, #38, #47, #48, #50, #55 y #56. No trae migraciones. También entra la matriz de invalidación de Hacienda (documento sustituto y notas vigentes), que es la base de #38 y #50 y todavía no estaba en producción. El código de #44 (Rutas) queda en el repositorio, pero no se desplegó: depende de la reorganización de Rutas, que necesita migraciones pendientes.

### Agregado

- Archivo del DTE con firma y sello: el correo al cliente, la descarga del JSON, el reporte de la contadora y el ZIP de contabilidad entregan el documento con `firmaElectronica` y `selloRecibido`, sin recodificar el original. Botón «Descargar JSON con firma y sello» en los documentos aceptados, y comando de solo lectura `dte:entrega-check`. #48
- Plazo para invalidar según el manual funcional: CCF, NC y ND hasta el 10.º día hábil del mes siguiente al sello; factura y exportación, 3 meses. Se vence a las 23:59:59 hora de El Salvador. Fuera de plazo, el documento se detiene antes de firmar o transmitir, y la ficha muestra el límite. #50
- Paquete mensual de contabilidad en segundo plano: la pantalla muestra «Generando…» y luego ofrece «Descargar», sin el corte de Cloudflare. #56

### Cambiado

- Invalidación: matriz documento × motivo de Hacienda, documento sustituto verificado y de un solo uso, y bloqueo cuando hay notas de crédito o débito vigentes o en trámite (ya no se puede confirmar para saltarlo). Durante la transmisión se toma un candado por documento. #38
- Una sola regla de saldo del CCF para las notas de crédito: las rechazadas y los borradores ya no reservan saldo, y al generar se vuelve a medir bajo bloqueo. #38
- Hora de negocio única (`HoraNegocio`) para «hoy», la fecha y la hora de emisión, y la hora del evento de invalidación. #47 #55
- Laravel 12.69.3 y dependencias PHP sin avisos de seguridad; se quitó Livewire, que no se usaba. #37

### Problemas conocidos

- «Enviar a contabilidad» no puede mandar el ZIP mensual por correo: pesa más que el límite de Gmail. Mientras se resuelve en #60, se descarga y se comparte a mano.

## [2026.10.02.2] - 2026-10-02

Segundo despliegue del día. Incluye #31, #34 y #35. No trae migraciones. El cambio de Gastos del #31 queda en el código, pero el módulo de Gastos todavía no está en producción.

### Agregado

- Ficha del CCF: botón «Elegir albarán» / «Vincular con otro albarán» para corregir un CCF cuya orden de compra no encuentra su albarán. Sugiere hasta 10 albaranes de entrega puntuados por monto, OC, sala parecida y fecha, con buscador por número y vista previa antes de confirmar. Cada corrección queda en el historial del CCF y en la bitácora; no se puede mover el albarán de un CCF que ya está en una solicitud o tiene pagos. #35

### Cambiado

- Seguimiento de CCF: un CCF figura como pagado cuando lo cobrado coincide con su total menos las NC aceptadas y sin invalidar. Los pagos que no cuadran (faltante o diferencia) pasan a la pestaña nueva «Pagos con diferencia». #34

### Seguridad

- Gastos: la cuenta de un proveedor ya no muestra obligaciones protegidas (sueldos de planilla) a quien no tiene permiso de verlas. Aplica la misma protección que el resto de las consultas del módulo. #31
- Las acciones que escribían por GET ahora van por POST con CSRF: preparar el archivo de NC de un lote PPQ, descargar un formato de NC y descargar el archivo de una solicitud de cobro (las dos descargas quedan contadas en la bitácora). Un GET a la auditoría de vinculación de albaranes es siempre el ensayo en seco. #31
- Conexión OAuth de Gmail: el regreso exige un `state` aleatorio ligado a la sesión que inició la conexión, y el error ya no muestra el mensaje técnico en pantalla. #31

## [2026.10.02] - 2026-10-02

Primer despliegue con etiqueta. Incluye #1, #2, #29 y #30. No trae migraciones.

### Seguridad

- Los datos reales de la empresa salen del código: el código de proveedor de los TXT de pagos, los datos del exportador y el host de Cloudflare Access se leen del entorno (`PPQ_CODIGO_PROVEEDOR`, `EXPORTACIONES_*`, `CLOUDFLARE_ACCESS_ALLOWED_HOST`), sin valores operativos por defecto. Si falta el código de proveedor, el TXT se rechaza con un mensaje que lo dice. El seeder del administrador inicial ya no trae una contraseña fija. #2
- Los datos que llegan a Alpine y a `confirm()` se escapan como literal de JavaScript (`@js`), y las fechas de los filtros de Facturación e Invalidaciones solo aceptan `AAAA-MM-DD` válidas. #29
- Un usuario desactivado pierde sus sesiones abiertas en la petición siguiente. La política de contraseñas de `config/security.php` se aplica también al cambio desde el perfil y al restablecimiento por correo. Los inicios y cierres de sesión, los intentos fallidos, los bloqueos y los restablecimientos quedan en Auditoría (módulo «Acceso») con la IP real del cliente. Se agrega un techo de intentos de inicio de sesión por IP (`LOGIN_MAX_ATTEMPTS_POR_IP`). #30

### Agregado

- Integración continua en GitHub Actions con PHPUnit, un job de PHPUnit con MySQL estricto (en cada push desde #1, todavía no bloqueante) y Pint sobre los archivos cambiados.
- Plantillas de pull requests e issues para documentar cambios, pruebas y criterios de aceptación.
- Política de reporte privado de vulnerabilidades en `SECURITY.md`.
- Registro de decisiones del proyecto y primera decisión sobre ramas y pull requests.
- Decisión 0002, en propuesta: cómo aplicar las migraciones pendientes y las destructivas en producción. Relacionado con #5.
- `README.md` como portada del proyecto: qué hace el sistema explicado sin tecnicismos, capturas tomadas sobre una base desechable con datos inventados (`docs/img/`), tecnología, arquitectura, calidad y seguridad.
- `LICENSE` con todos los derechos reservados: el código es público como portafolio, no de uso libre (`composer.json` pasa de `MIT` a `proprietary`).

### Cambiado

- El candado de base de datos de la suite admite una única excepción: la MySQL desechable del job de la CI, que debe pedirse de forma explícita y solo pasa si la base se llama `testing` y está en el runner.

### Corregido

- Cobros: los textos libres que genera el sistema (motivos, notas, asuntos) se recortan al largo de su columna. Con MySQL estricto, un motivo demasiado largo revertía la aplicación completa de un TXT de pagos. Además, un correo que falla ya no detiene la lectura del buzón: se registra, se cuenta y se reintenta. #1 cierra #4.
- Las pruebas del diagnóstico del sistema (Salud del sistema, Dashboard y `DiagnosticoSistemaService`) ya no dependen de que exista `public/storage` en la máquina: fallaban en todo checkout nuevo y en la CI. Se agregan pruebas del chequeo del enlace, que no tenía ninguna.

- `NavigationTest` actualizado al menú vigente de Cobros con el seguimiento de CCF.
