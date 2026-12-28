---
id: treasury.panel.closing
title: Cerrar el ejercicio y aprobar las cuentas
summary: Qué repasar antes de cerrar, cómo se cierra, qué se lleva a la asamblea y qué pasa cuando las aprueba.
category: association
audience: panel
order: 56
keywords: [cerrar, cierre, cerrar ejercicio, cuentas anuales, balance, resultado, excedente, asamblea, acta, aprobar cuentas, reabrir, pendiente, pendientes, factura sin pagar, por cobrar, dar de baja, memoria, imprimir, firmar, publicar cuentas, desfasado, transparencia]
related: [treasury.panel.treasury, treasury.panel.ledger, treasury.panel.statements, treasury.panel.budgets, treasury.panel.grants]
conditions:
  permissions:
    any: ['treasury:treasury.view_any', 'treasury:treasury.manage', 'treasury:treasury.close']
---
La asamblea general aprueba las cuentas cada año (artículo 14.3 de la Ley Orgánica 1/2002). Cerrar el ejercicio guarda una copia de las cuentas para llevársela, y aprobarlas aquí es anotar que la asamblea ya lo ha hecho.

| Tarea | Permiso |
|---|---|
| Añadir pendientes, darlos de baja y escribir la memoria | **Gestionar la tesorería** |
| Cerrar, reabrir y aprobar | **Cerrar y aprobar ejercicios y presupuestos** |
| Imprimir y exportar | **Ver la tesorería** |

## Antes de cerrar

En **Ejercicios**, abre el que ha terminado y pulsa **Preparar el cierre**. Se ve cómo quedarían las cuentas y, en **Antes de cerrar**, lo que conviene mirar. Nada de eso impide cerrar, pero después ya no se podrá apuntar nada en ese ejercicio.

1. **Resuelve las líneas del banco** hasta el último día.
2. **Comprueba el saldo de cada cuenta** ese último día.
3. **Añade los pendientes**: facturas sin pagar y dinero sin cobrar.
4. **Imputa los gastos de cada subvención.** Con el ejercicio aprobado ya no se puede.
5. **Escribe la memoria**: qué ha hecho la asociación en el año y lo que haga falta explicar de las cifras.

### Los pendientes

La factura de la luz de diciembre que se paga en enero es un gasto de diciembre. Para que cuente en su año, en **Tesorería**, abre **Pendientes** y pulsa **Añadir un pendiente**.

Al pagarla en enero, apunta el gasto como siempre y elige ese pendiente en **Cobra o paga un pendiente**. Así no cuenta dos veces. Si se paga menos, queda el resto, o puedes darla por saldada. Si se paga más, la diferencia cuenta en el año en que se paga. Una línea del banco también puede saldar un pendiente al apuntarla.

> [!IMPORTANT]
> Las cuotas automáticas entran solas al cobrarse, pero no saldan el pendiente que hubiera. Si has añadido cuotas sin cobrar, cuando lleguen elige el pendiente en la entrada, o ábrelo y pulsa **Vincular entradas**, antes de cerrar el ejercicio en que se cobran. Si no, cuentan como ingreso en los dos años.

Si ya no se va a cobrar o a pagar, usa **Dar de baja**. Cuenta en un ejercicio abierto y no mueve dinero.

No hace falta añadir los préstamos, las fianzas, ni lo que falta de una subvención: se calculan solos.

### Por qué una subvención no cuenta como lo cobrado

En las cuentas, el ingreso de una subvención es lo que se ha gastado de ella, no lo que ha llegado al banco. Lo cobrado y sin gastar sale como deuda, porque todavía habría que devolverlo. Lo gastado y sin cobrar sale como pendiente de cobro. Por eso importa imputar los gastos antes de cerrar.

Si una subvención se pasa a **Cerrada** con dinero sin gastar ni devolver, deja de ser deuda y cuenta como ingreso en el primer ejercicio que siga abierto. Los avisos del cierre dicen cuáles son, por si faltaba imputar algo. También salen si das de baja un pago pendiente de una ya cerrada, porque ese dinero ya no se va a gastar.

Lo que llegó de ella antes del primer ejercicio, o quedó en la apertura como pendiente de cobro, no vuelve a contar como ingreso: ya está en el fondo social. Si lo escribes en la ficha con un ejercicio ya aprobado, sus cuentas no cambian y la diferencia cuenta en el que esté abierto. Si das de baja ese pendiente y al final llega el dinero, impútalo a la subvención como cualquier otro cobro. Lo que ya se hubiera gastado de él cuenta entonces como ingreso.

Lo que das de baja no vuelve a salir por cobrar aunque sigas gastando de esa subvención, así que el balance puede decir de menos hasta que llegue el dinero. Un ejemplo con una de 1.000 €:

1. En 2026 das de baja los 400 € que quedaban en la apertura. Cuentan como pérdida.
2. En 2027 llegan esos 400 € y gastas otros 600 €. Faltan 600 € por llegar, pero el balance dice 200 € por cobrar: los otros 400 € ya se dieron por perdidos una vez y no se dan por seguros.
3. En 2028 llegan los 600 €. Los 400 € que faltaban cuentan como ingreso ese año, y el total queda bien.

## Cerrar

1. En la página del cierre, repasa las pestañas.
2. Pulsa **Cerrar el ejercicio** y confirma.

Solo se puede cuando ha pasado su último día y los anteriores están aprobados. Se guarda una copia de todo, con los nombres de ese momento, y desde entonces la página enseña esa copia.

Mientras la asamblea no las apruebe, **Reabrir el ejercicio** está en el menú **⋯**. Borra la copia y deja volver a apuntar. Los pendientes y la memoria se conservan.

Si después de cerrar cambia una cuota, el ejercicio queda como **Cerrado, desfasado**: reábrelo y ciérralo otra vez.

## Llevarlas a la asamblea

1. Repasa la memoria. Sale tal como la escribiste.
2. En la página del cierre, abre **Imprimir o exportar** y pulsa **Ver e imprimir**.
3. Imprímela, o guárdala como PDF desde el navegador.

La hoja lleva la cuenta de resultados, el balance, el presupuesto comparado con lo que ha habido, las actividades, las subvenciones y la memoria. Con el ejercicio cerrado o aprobado tiene sitio para las firmas. Mientras esté abierto dice **PROVISIONAL** y no lo tiene, y tampoco si está desfasado.

Desde el segundo ejercicio, la cuenta de resultados y el balance llevan al lado una columna con las cifras del anterior. Salen de la copia que se guardó al cerrarlo, así que no cambian aunque cambie el libro.

- Se comparan las líneas del modelo, los apartados del balance y los totales. Las partidas y las cuentas van debajo, sin cifra del año anterior, porque pueden cambiar de nombre.
- Lo que solo hubo un año sale con 0,00 € en el otro.
- Si la asamblea no ha aprobado todavía el ejercicio anterior, la hoja lo dice en **Ejercicio anterior**.
- Si sigue abierto o está desfasado, no hay columna y ahí mismo dice por qué.
- Si no se puede leer su copia, tampoco hay columna. Y si además el ejercicio que miras está abierto, no salen ni la hoja ni la descarga.

El Excel y el CSV llevan las mismas cifras. En el CSV van al final, como "Importe de 2026".

| Quieres… | Usa |
|---|---|
| Llevarla a la asamblea, firmarla o publicarla | **Ver e imprimir** |
| Trabajar con las cifras o pasárselas a la gestoría | **Excel (.xlsx)** |
| Llevarlas a otro programa | **CSV** |

> [!WARNING]
> El Excel no es para publicar: lleva los conceptos de los pendientes, que pueden nombrar a personas. Para publicar las cuentas, guarda la hoja como PDF.

## Aprobar las cuentas

Después de la asamblea:

1. En la página del cierre, pulsa **Aprobar las cuentas**.
2. Escribe la **Fecha de la asamblea** y el **Acta**, por ejemplo "Acta 1/2027".
3. Marca **Entiendo que una vez aprobadas no se pueden cambiar ni reabrir** y confirma.

> [!WARNING]
> No tiene vuelta atrás. Hazlo solo cuando la asamblea las haya votado, y comprueba que son las mismas cifras.

Desde entonces nada del ejercicio cambia. Se pueden seguir añadiendo justificantes, y cambiar el estado y la memoria de una subvención, sin que se muevan las cuentas.

Ese día empieza a contar también el plazo en que se guardan los proveedores, las notas y los justificantes del ejercicio. La pestaña del resumen dice hasta cuándo, en **Proveedores y justificantes**. Mientras un ejercicio no se aprueba, los de sus entradas no se borran. El historial de una entrada que ya se borró del libro va aparte: lo explica la guía de la tesorería, en "Guardar los justificantes".

Si después aparece un error, se corrige con un **Contraasiento** en el ejercicio abierto. Es la forma de hacerlo de esta tesorería: la norma contable lleva los errores de años anteriores a las reservas. Está explicado en la guía del libro, en "Corregir un error".

## Si la asociación recibe mucho dinero público

Al cerrar puede salir un aviso sobre la Ley 19/2013, de transparencia. Afecta a las entidades que reciben en un año más de 100.000 € en ayudas públicas. También a aquellas en las que esas ayudas son al menos el 40 % de sus ingresos, si suman 5000 € como mínimo (artículo 3). Tendrían que publicar cierta información. Consúltalo.

## Si algo no sale bien

- **"El ejercicio no ha terminado"**: se puede cerrar desde el día siguiente al último.
- **"Antes hay que aprobar los ejercicios anteriores"**: aprueba antes el del año pasado.
- **"El ejercicio está desfasado"**: reábrelo y ciérralo otra vez.
- **"Las cuentas no cuadran"**: es un fallo de la web, no de lo apuntado. Avisa a quien la mantiene.
- **"No se puede leer la copia de las cuentas"**: si no está aprobado, reábrelo y ciérralo. Si lo está, avisa a quien mantiene la web.
- **No ves Cerrar, Reabrir ni Aprobar**: te falta el permiso, o el ejercicio no está en el estado que hace falta.

[[action:filament.admin.resources.ejercicios-de-tesoreria.index|Ver los ejercicios]]
[[action:filament.admin.resources.pendientes-de-tesoreria.index|Ver los pendientes]]
