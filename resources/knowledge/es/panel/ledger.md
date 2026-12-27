---
id: treasury.panel.ledger
title: Apuntar en el libro de tesorería
summary: Cómo apuntar ingresos, gastos, traspasos, préstamos y fianzas, adjuntar justificantes, corregir un error y exportar el libro.
category: association
audience: panel
order: 51
keywords: [apuntar, anotar, ingreso, gasto, cobro, pago, traspaso, transferencia entre cuentas, sacar dinero del banco, préstamo, prestamo, fianza, dinero de terceros, pedido conjunto, factura, tique, ticket, recibo, justificante, adjuntar, contraasiento, corregir, borrar entrada, premio, irpf, retención, sorteo, rifa, papeletas, exportar, excel]
related: [treasury.panel.treasury, treasury.panel.statements, treasury.panel.payments, treasury.panel.grants, treasury.panel.closing]
conditions:
  permissions:
    any: ['treasury:treasury.view_any', 'treasury:treasury.manage', 'treasury:treasury.close']
---
El libro tiene una entrada por cada cobro, cada pago y cada movimiento entre cuentas. Para verlo basta cualquier permiso de tesorería. Para apuntar hace falta **Gestionar la tesorería**.

## Apuntar una entrada

1. Abre **Tesorería** y pulsa **Apuntar una entrada**.
2. Elige el **Tipo** y la **Fecha**: el día en que se cobró o se pagó, no el de la factura.
3. Escribe el **Importe**, siempre en positivo y con el IVA incluido.
4. Elige la **Cuenta** y la **Partida**.
5. Escribe el **Concepto**.
6. Si te sirve, añade la **Actividad**, el **Proveedor o pagador** y las **Notas**.
7. Adjunta el justificante y pulsa **Crear**.

La entrada va sola al ejercicio de su fecha, que tiene que estar abierto. **Proveedor o pagador** está pensado para empresas: no escribas ahí datos de socios.

## Qué tipo elegir

| Tipo | Cuándo |
|---|---|
| **Ingreso** | Entra dinero que es de la asociación: cuotas, donativos, ventas, subvenciones |
| **Gasto** | Sale dinero que se gasta: alquiler, material, premios. Comprar mobiliario o juegos también es un gasto |
| **Traspaso entre cuentas** | El dinero solo cambia de sitio, como sacar efectivo del banco para la caja. Es una sola entrada y no cuenta como ingreso ni gasto |
| **Préstamo, fianza o fondos de terceros** | Entra o sale dinero que hay que devolver, o que os devolverán |

Comprar mobiliario o juegos cuenta entero como gasto el día en que se paga. Es la forma de hacerlo de esta tesorería, que no reparte el coste entre los años que dura. El plan de contabilidad de pequeñas y medianas entidades sin fines lucrativos sí trata aparte esos bienes (norma 2.ª). Si es una compra grande, consúltalo con la gestoría.

El último tipo no cuenta en el resultado, pero sí en lo que se tiene y se debe:

- **Préstamo**: "Préstamo recibido" cuando llega y "Devolución de un préstamo" cuando se paga. Los intereses se apuntan aparte, como gasto. Entre las partidas que vienen no hay ninguna para ellos: crea una en la línea de gastos financieros.
- **Fianza**: "Fianza entregada" al darla y "Fianza recuperada" cuando vuelve.
- **Fondos de terceros**: dinero que pasa por la asociación y no es suyo, como un pedido conjunto de juegos. "Fondos de terceros cobrados" al recogerlo y "Fondos de terceros entregados" al pagarlo.

Cada préstamo, fianza o fondo necesita antes su partida, en **Catálogos**, **Partidas de tesorería**, con el tipo **Patrimonio**. Ahí se ve cuánto queda de cada uno.

Si una caja se queda en negativo, o de un préstamo o una fianza sale más de lo que había, se avisa y la entrada se guarda igual. Suele faltar otra por apuntar.

## Justificantes

Una entrada admite varios, 20 como máximo. Cada uno es un fichero, un enlace a otro sitio o las dos cosas.

- **Mejor el fichero que el enlace.** Un enlace se rompe cuando alguien ordena sus carpetas. La web nunca abre ni guarda lo que hay en él.
- **Vale una foto hecha con el móvil.** Se admiten PDF, JPEG, PNG y WebP de hasta 10 MB, y 5 ficheros nuevos cada vez que se guarda. A las fotos se les quitan los datos ocultos, como el sitio donde se hicieron.
- **Rellena también el número, la fecha y el NIF** si el gasto lo paga una subvención. La cuenta justificativa sale de esos campos, no de lo que ponga el fichero.
- **Solo se abren desde la web** y con permiso para ver la tesorería. Un enlace copiado no le sirve a nadie de fuera.
- Al descargarlo, el fichero se llama como el día y el concepto de su entrada.

Para añadir o cambiar justificantes después, abre la entrada y pulsa **Justificantes**. Se puede también con el ejercicio cerrado o aprobado, hasta que acabe el plazo en que se guardan. Lo explica la guía de la tesorería, en "Guardar los justificantes".

> [!WARNING]
> Quitar un fichero o cambiarlo por otro lo borra para siempre, también en un ejercicio aprobado. Al borrar una entrada se borran también los suyos.

## Corregir un error

Depende de cómo esté el ejercicio de la entrada:

- **Abierto**: edita la entrada o bórrala. El historial guarda qué decía, quién la cambió y cuándo.
- **Cerrado sin aprobar**: hay que reabrirlo antes.
- **Aprobado**: ya no cambia. Abre la entrada y pulsa **Contraasiento**. Se apunta lo contrario, entero o en parte, en el ejercicio abierto más antiguo. Después, si hace falta, apunta la entrada correcta.

> [!IMPORTANT]
> Corregir un ejercicio aprobado en el siguiente es la forma de hacerlo de esta tesorería, para no tocar lo que votó la asamblea. La norma contable lleva los errores de años anteriores a las reservas, sin pasar por el resultado del año (norma 23.ª del plan de contabilidad de pequeñas y medianas entidades sin fines lucrativos, Resolución del ICAC de 26 de marzo de 2013). Explica siempre la corrección en la memoria: lo pide la misma norma. Si el importe es grande, consúltalo antes con la gestoría.

Hay entradas que no se corrigen igual:

- Las que llegan solas de otro módulo, como las cuotas, siguen a su origen: el importe, la fecha y el concepto se corrigen allí.
- A las que casan con una línea del banco no se les cambia el tipo, el importe ni la cuenta. Deshaz antes la pareja en **Extractos**. Cuidado: si la entrada se apuntó desde esa línea, al deshacerla se borra con sus justificantes y sus ficheros, para siempre.

## Premios

Al apuntar un premio de más de 250 € sale un aviso, porque puede llevar retención o ingreso a cuenta del IRPF (artículo 75 del Real Decreto 439/2007). Hasta 300 € no la hay. Si el premio es un objeto, el ingreso a cuenta se calcula sobre lo que costó más un 20 % (artículo 105), y la norma no aclara si el límite se mira sobre esa cantidad: por eso el aviso sale antes. La tesorería solo avisa: consúltalo con la gestoría antes de entregarlo.

El aviso sale en las partidas marcadas como **Premios**.

## Sorteos con papeletas

Vender papeletas para un sorteo puede considerarse juego, y necesitar una autorización de la comunidad autónoma y el pago de una tasa. Pregunta antes de ponerlas a la venta.

## Buscar y exportar

La lista empieza con el ejercicio de hoy. Los filtros la reducen por cuenta, partida, actividad, subvención, origen o avisos, y arriba se ve cuánto suman las entradas que quedan.

**Exportar** descarga lo que enseña la lista, con sus filtros y su búsqueda:

- **Excel (.xlsx)**: las entradas y otra hoja con los filtros usados y los totales.
- **CSV**: solo las entradas, para otros programas.

No lleva las notas, ni quién apuntó cada entrada, ni quién pagó cada cuota. Los conceptos y los proveedores salen como se escribieron: cuida a quién se lo pasas. Hace falta **Ver la tesorería**.

## Si algo no sale bien

- **"No hay ningún ejercicio abierto para esa fecha"**: ábrelo en **Ejercicios**, o comprueba el año.
- **"El ejercicio está cerrado y a la espera de la asamblea"**: quien puede cerrar ejercicios tiene que reabrirlo.
- **No encuentras una entrada**: quita el filtro del ejercicio.
- **No aparece una actividad**: puede estar archivada.
- **No se puede abrir un justificante**: vuelve a intentarlo más tarde. El fichero sigue guardado.

[[action:filament.admin.resources.tesoreria.index|Ver el libro]]
[[action:filament.admin.resources.tesoreria.create|Apuntar una entrada|if=treasury:treasury.manage]]
[[action:filament.admin.resources.partidas-de-tesoreria.index|Ver las partidas]]
