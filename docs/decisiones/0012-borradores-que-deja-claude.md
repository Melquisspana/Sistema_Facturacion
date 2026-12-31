# 0012. Borradores que deja Claude

## Estado

Aceptada

## Fecha

2026-12-22 (decisión de Melqui; complementa la 0008, no la reemplaza)

## Contexto

Melqui le escribe a Claude desde el celular, en un servicio aparte que está siempre prendido («Consultas»), y quiere pedirle un crédito fiscal con sus palabras: cliente, sala, productos, cantidades y, si ese cliente la pide, la orden de compra. El documento tiene que quedar igual que si lo hiciera la oficina en la pantalla, y emitirlo sigue siendo de una persona.

Un programa que lee correos y PDF se puede equivocar o lo pueden engañar. Por eso importa menos lo que Claude entiende que lo que el sistema le deja hacer.

## Decisión

- **Claude deja, una persona emite.** Hay una sola ruta, `POST /api/claude/borradores`, y solo crea un CCF (03) en borrador. Ahí no se agrega nada que edite, borre, duplique, genere, firme, transmita ni invalide: no es «para después», no va. Lo puede emitir cualquiera con ese permiso, con los candados de siempre (0008).
- **Completo o nada.** Si falta algo o algo no calza, no queda ni una línea guardada y la respuesta dice qué preguntar, todo junto.
- **Decide el sistema, no Claude.** Claude manda las palabras de Melqui y el servidor busca al cliente, la sala y los productos. Si no queda exactamente uno, pregunta con hasta 6 opciones; lo que solo se parece (una palabra que empieza igual, un nombre que comparte alguna) se ofrece y nunca se elige. El precio, el descuento, la condición, la retención y el emisor los pone el sistema, por el mismo camino que la pantalla (`DteBorradorService`). Un precio dicho solo se compara, con todos sus decimales; nunca se guarda.
- **Frenos contra facturar dos veces, sin atajo.** No se crea, y se da el enlace para resolverlo, si:
  1. la orden de compra ya está en otro CCF, también en borrador y aunque esté escrita distinto («OC-77» y «OC 77»; en el mismo cliente, también con un cero de más o de menos después de la sala), o no tiene la forma esperada. Donde la orden se exige, los espacios y los guiones entre sus partes no cuentan: se busca y se guarda solo el número. Si después del número viene algo más («…990/1»), pregunta;
  2. ese cliente y esa sala ya tienen un CCF en borrador, de quien sea, salvo que los dos lleven órdenes distintas;
  3. hay un CCF rechazado de esa sala, sin archivar y sin una copia hecha con «Duplicar»: se duplica o, si ya se volvió a facturar de otra forma, se archiva;
  4. la sala tiene mercadería de la fábrica sin facturar: va por «Llegó de pedidos».

  No hay campo para decir «hacelo igual»: lo podría llenar Claude solo al reintentar. Esos casos van por la pantalla. Si la sala tiene un pedido que la fábrica todavía no mandó, ese día ya salió otro CCF o hay otro borrador con los mismos productos y cantidades y otra orden, no frena: lo avisa en la respuesta, porque puede ser otra venta.
- **La orden contra la del correo.** Con el borrador ya hecho, la respuesta avisa, sin frenar:
  - si esa orden llegó por correo y no trae los mismos productos (por código de barras), cantidades o precios: los nombra uno por uno, con los dos montos. Es la misma comparación que después la pantalla hace confirmar para generar o emitir;
  - si llegó pero no se pudieron leer sus productos, y su total no es el **subtotal** del CCF. Los dos son la suma de los renglones, sin IVA y antes del descuento; el total a pagar no sirve para comparar. Se perdona medio centavo por renglón, por el redondeo, y siempre menos que media unidad del producto más barato;
  - si no está entre las que se pudieron leer del correo y la sala tiene otras sin facturar: nombra la que más se le parece. Si la sala no tiene ninguna, no dice nada.
- **Los avisos llegan a quien emite.** Quedan en la bitácora con el borrador: los muestran la ficha y el editor mientras sea borrador, y vuelven a salir si se repite el pedido.
- **El mismo pedido no se duplica.** El servidor calcula una huella (cliente, sala, orden y productos con cantidad) y, en las 24 horas siguientes, devuelve el mismo documento o, si Hacienda lo rechazó y se duplicó, la copia que vale. Si ese borrador se eliminó, se puede volver a pedir.
- **Tope.** Hasta 5 borradores de Claude sin emitir a la vez, 10 pedidos por minuto y 60 por día.
- **Sin usuario inventado.** `created_by` queda vacío, como en la 0011. Quién lo dejó, qué se le pidió, los productos y el total van en la bitácora con el nombre `claude`, escritos en la misma transacción que el borrador.
- **La bitácora `claude` no se depura.** De ahí salen la huella, el tope, el aviso y la etiqueta. Quien agregue una limpieza de `activity_log` tiene que excluirla.
- **Se ve que fue Claude.** La ficha y el editor abren con «Lo dejó Claude el…», lo que se pidió y qué revisar; la lista lo marca «De Claude» mientras sea borrador. La ficha de un borrador avisa además si la orden ya se usó y dice si es contado o crédito, porque desde ahí se emite.
- **La puerta.** Nace apagada y se prende en Configuración › Módulos («Borradores de Claude»). Contesta 404 a todo lo que no venga de la IP exacta del puente, mirando la conexión y no las cabeceras, y 401 sin su clave. En el servidor queda solo el SHA-256 de la clave; en claro vive solo en el puente, donde Claude no la puede leer.
- **Las redes.** El puente vive en su propio compose y se une a dos redes internas de `compose.yaml`: `claude`, donde solo está la web, y `consultas`, donde solo está MySQL. En la base tiene que entrar con un usuario de solo lectura que no vea los ajustes, los usuarios, las sesiones ni la caché: eso no lo hace este repositorio y se comprueba antes de prenderlo. El contenedor de Claude no entra en ninguna. Ver [3.2 Redes](../MIGRACION_LINUX_DOCKER.md#32-redes).
- **Cliente, sala, producto o precio nuevos** se cargan por la pantalla. Claude dice qué falta y dónde.

## Contrato con el puente

Pedido, en JSON y con `Authorization: Bearer <clave>`:

```json
{
  "mensaje": "haceme un CCF para Súper Ejemplo Centro, 24 de leche a 1.05 y 12 de coco",
  "cliente": "súper ejemplo",
  "sala": "centro",
  "orden_compra": "26120960001726",
  "productos": [
    { "producto": "dulce de leche", "cantidad": 24, "precio": "1.05" },
    { "producto": "coco", "cantidad": 12 }
  ]
}
```

- `mensaje` (hasta 3000 letras): la frase de Melqui tal cual. Se muestra en la ficha.
- `cliente`, `sala` y `producto` (hasta 200): sus palabras, un código (NIT, NRC, código de sala, código o código de barras) o la referencia de una opción, como `sala:34`.
- `sala`, `orden_compra` (hasta 50) y `precio` son opcionales. Si hacen falta, se preguntan.
- `productos`: de 1 a 60, con cantidad entera de 1 a 999999.
- `precio` solo se compara. Si Melqui acepta el del sistema, el pedido se manda de nuevo **sin** `precio`: con el que dijo, vuelve la misma pregunta.
- Cualquier otro campo se ignora.

Respuesta, siempre en JSON:

| Código | Qué pasó | Qué hace el puente |
| --- | --- | --- |
| 201 `hecho` | Quedó el borrador | Mostrar `texto` y `enlace` tal cual |
| 200 `ya_estaba` | Ya se había hecho; no se creó otro | Igual |
| 422 `falta` | No se creó nada | Mostrar las `preguntas` juntas y el `enlace`, si viene; volver a mandar el pedido completo con lo que contestó Melqui |
| 401, 404 | Sin clave, apagado o sin configurar | Decirlo y parar |
| 429 | Pasó el límite | Esperar lo que diga `Retry-After` |
| Corte o 5xx | No se sabe | Mandar exactamente lo mismo, hasta 2 veces: no duplica |

En `hecho` y `ya_estaba`, `texto` trae un dato y un producto por renglón, separados por un salto de línea (`\n`), y los avisos («Ojo: …») van antes del resumen. Hay que mostrarlo con esos saltos: en Markdown, uno solo se pierde.

Las tres primeras traen `estado`, `texto`, `enlace` (o `null`) y `preguntas`. Cada pregunta trae `campo`, `pregunta` y `opciones`; de la opción elegida se manda su `valor` en ese mismo campo.

`campo` es `cliente`, `sala`, `orden_compra`, `productos.N` (desde 0), `duplicado`, `fabrica`, `datos` o `sistema`. Los cuatro últimos no se contestan: se resuelven en el sistema, donde lleva el `enlace`, y después se vuelve a pedir.

## Consecuencias

Melqui deja un crédito fiscal listo para revisar sin abrir la computadora, y lo peor que puede pasar si Claude se equivoca o lo engañan son 5 borradores marcados que nadie emitió: no toman número, no van a Hacienda y se eliminan con un toque.

A cambio, Claude frena de más en los casos raros (un cliente sin algún dato que Hacienda pide, un envío viejo sin facturar, una orden mal escrita) y esos se resuelven en la pantalla. Si se dictó 24 en vez de 12, solo se nota cuando la orden llegó por correo, y es un aviso; si de ella solo se leyó el total, que cuadre no dice que los productos sean los mismos. Eso lo frena la revisión de quien emite.

Si se quiere quitar un freno o que Claude haga algo más, se cambia esta decisión, no el código a escondidas.
