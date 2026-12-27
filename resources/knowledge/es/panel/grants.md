---
id: treasury.panel.grants
title: Llevar una subvención
summary: Qué gastos cuentan, qué plazos hay, qué hay que anunciar y cómo sale la cuenta justificativa, desde que se pide hasta que se justifica.
category: association
audience: panel
order: 55
keywords: [transparencia, portal de transparencia, publicar, subvención, subvencion, subvenciones, ayuda, ayudas, ayuntamiento, convocatoria, bases, justificar, justificación, cuenta justificativa, memoria de actuación, plazo, prórroga, imputar, remanente, reintegro, devolver, publicidad, logotipo, cartel, premio, nif, factura, justificantes, zip, descargar]
related: [treasury.panel.budgets, treasury.panel.ledger, treasury.panel.closing, treasury.panel.treasury]
conditions:
  permissions:
    any: ['treasury:treasury.view_any', 'treasury:treasury.manage', 'treasury:treasury.close']
---
Una subvención paga una actividad concreta, dentro de unos plazos, y hay que demostrar en qué se gastó. La tesorería guarda sus datos, suma lo que se le imputa y prepara la cuenta justificativa. Lo que manda siempre son **las bases de la convocatoria**: léelas antes de gastar.

Para cambiar algo hace falta **Gestionar la tesorería**. Para imprimir o descargar la cuenta justificativa y los justificantes, **Ver la tesorería**.

## Los pasos

1. **Al pedirla**: crea la actividad y pulsa **Añadir una subvención** en **Subvenciones**. Escribe el organismo, la convocatoria y lo solicitado, en estado **Solicitada**.
2. **Al concederla**: pásala a **Concedida**, con el importe, la fecha y los plazos. Fija el presupuesto de la actividad con el que presentaste.
3. **Al cobrarla**: apunta el ingreso en la partida de subvenciones y di en la entrada de cuál es.
4. **Al gastar**: apunta cada gasto con su actividad, adjunta el justificante e impútalo a la subvención.
5. **Al justificar**: escribe la **Memoria de actuación**, revisa los **Avisos**, descarga la **Cuenta justificativa** y preséntala. Después pásala a **Justificada**.
6. **Al terminar**: cuando no se espere nada más, pásala a **Cerrada**.

## Qué se puede hacer en cada estado

| Estado | Qué admite |
|---|---|
| **Solicitada** | Nada todavía |
| **Concedida** | Cobros, gastos y reintegros |
| **Justificada** | Cobros y reintegros. Sus gastos ya no cambian |
| **Cerrada** | Nada |
| **Denegada** | Nada |

El estado se puede volver atrás para corregir algo, con dos límites:

- Con cobros, gastos o pendientes suyos ya no puede ser **Solicitada** ni **Denegada**. Quítaselos antes.
- Una **Cerrada** o **Denegada** no se reabre si su actividad está archivada. Recupera antes la actividad.

## Imputar un gasto

Imputar es decir qué parte de un gasto paga la subvención. Puede ser todo, una parte, o repartirse entre varias, sin pasar del importe.

- **En la entrada**: en **Subvenciones**, pulsa **Imputar a una subvención** y escribe el importe.
- **Varios a la vez**: en la ficha de la subvención, pulsa **Imputar gastos**. Salen los de su actividad que no están imputados del todo.

Las cuotas y los demás cobros automáticos no se imputan a ninguna.

## Los plazos

Hay dos, y los dos están en las bases o en la resolución:

- **El de ejecución**: cuándo tiene que hacerse la actividad.
- **El de justificación**: el último día para presentar la cuenta. Salvo que las bases digan otra cosa, solo cuentan los gastos pagados antes de que acabe (artículo 31.2 de la Ley 38/2003, General de Subvenciones).

A 30 y a 7 días del final, quien gestiona la tesorería recibe un aviso y un correo. Si os dan una prórroga, cambia la fecha en la ficha. Pasado el plazo no llega ningún aviso más, pero la subvención sigue en el **Escritorio** hasta que la marques como **Justificada**.

## Lo que se cobra no puede superar lo que cuesta

La suma de las subvenciones y los demás ingresos de la actividad no puede pasar de su coste (artículo 19.3 de la misma ley). Si pasa, puede tocar devolver la diferencia.

La ficha lo avisa. Mientras dura el plazo de ejecución compara con el presupuesto de la actividad, así que sin presupuesto no dice nada. Después compara con lo gastado de verdad. En una subvención **Cerrada** ya no avisa.

## Anunciar quién la paga

Si el dinero es público, los carteles, la web y el material de la actividad tienen que decirlo (artículo 18.4). Las bases explican cómo, por ejemplo con un logotipo. Guarda una muestra o una foto: te la pueden pedir.

## La cuenta justificativa

Es la **simplificada** (artículo 75 del Real Decreto 887/2006). Vale para subvenciones de menos de 60.000 € y solo si las bases la admiten. Si piden otra cosa, los datos del Excel te sirven de partida.

Lleva la memoria, la relación de todos los gastos de la actividad, las desviaciones frente al presupuesto, los demás ingresos y los cobros con lo que ha sobrado. Para que salga completa, cada gasto necesita proveedor, y cada justificante su número, su fecha de emisión y el NIF.

En la ficha, abre **Cuenta justificativa** y elige **Ver e imprimir** o **Descargar en Excel**. Guarda una copia de lo que presentes, porque la web no la conserva. No lleva los justificantes: se descargan aparte.

## Descargar los justificantes

Si os piden las facturas y los tiques, abre **Cuenta justificativa** en la ficha y elige **Descargar los justificantes**.

1. Mira cuántos ficheros hay y si falta alguno. Los justificantes que son solo un enlace no van en el ZIP.
2. Pulsa **Preparar el ZIP**. Puedes cerrar la ventana: te llega un aviso a la campana cuando está listo.
3. Pulsa **Descargar el ZIP**.

- **Qué lleva**: los ficheros de los gastos imputados a la subvención, numerados en el orden de la cuenta justificativa. Los gastos anulados con un contraasiento no van.
- **La relación de justificantes**: una hoja de cálculo dentro del ZIP que dice de qué gasto es cada fichero, y qué gastos tienen solo un enlace o no tienen nada.
- **Cuánto dura**: tres días. Se borra antes si cambia algo de lo que lleva, por ejemplo un concepto o un justificante. Siempre puedes preparar otro.
- **Quién lo descarga**: cualquiera con **Ver la tesorería**. Solo recibe el aviso quien lo ha pedido.
- **El máximo** son 200 MB entre todos los ficheros. Si os pasáis, descárgalos uno a uno desde cada entrada.

El ZIP lleva los datos de las personas que salen en las facturas. Entrégalo solo a quien concede la subvención y borra tu copia cuando ya no la necesites: la web no puede borrarla por ti.

## Si sobra dinero

El **Remanente** es lo cobrado que no se ha gastado ni devuelto. Al devolverlo, apunta un gasto en la partida "Reintegro de subvenciones" e impútalo como **Reintegro**. La Administración puede pedir además intereses.

## Enseñarla en el portal de transparencia

Si la web tiene el portal de transparencia, quien lo lleva puede publicar allí las subvenciones **Concedida**, **Justificada** o **Cerrada**. **Ninguna sale sola**: esa persona las elige una a una y revisa antes el organismo, la finalidad y el año.

- **Lo que ve de cada una**, aunque no tenga permiso para la tesorería: el organismo, la convocatoria, la finalidad, la fecha de concesión y los importes concedido, cobrado y reintegrado. Las solicitadas y las denegadas, no.
- **Lo que no sale nunca de aquí**: las notas, la memoria de actuación, los gastos, los proveedores y los justificantes.
- **Una vez publicada**, los importes se ponen al día solos. Los textos no: si corriges aquí el organismo o la finalidad, avisa a quien lleva el portal para que lo cambie también allí.
- **Si deja de estar concedida**, porque la vuelves a **Solicitada** o **Denegada** o porque la borras, el portal deja de enseñarla. Vuelve a salir si la pones otra vez en **Concedida**.
- **Lo cobrado es lo que tiene imputado aquí.** No cuenta lo que se cobró antes del primer ejercicio, ni el ingreso que salda un pendiente de la apertura. Si es el caso de alguna, díselo a quien lleva el portal.

No escribas nombres de personas en la finalidad.

## Los avisos

La ficha avisa de lo que conviene mirar antes de justificar: gastos fuera de plazo, facturas emitidas fuera de la ejecución, datos que faltan, justificantes que son solo un enlace, premios de más de 250 €… No impiden guardar nada.

## Si algo no sale bien

- **No puedes elegir la subvención en una entrada**: tiene que estar **Concedida**, o **Justificada** para un cobro o un reintegro. Un ingreso, además, tiene que estar en la partida de subvenciones.
- **"Cobros de subvenciones sin imputar"**: hay un ingreso que no dice de cuál es. Ábrelo en el libro y dilo.
- **No sale un gasto en Imputar gastos**: comprueba que tenga puesta la actividad y que su ejercicio esté abierto.
- **"No se ha podido preparar"**: si dice qué fichero falla, ábrelo desde su entrada. Si tampoco se abre allí, quítalo y vuelve a adjuntarlo. Si dice que ahora no se pueden leer los ficheros guardados, espera un rato antes de quitar nada. Mientras falle uno no hay ZIP, para que no presentes uno al que le falta algo.
- **No puedes borrarla**: tiene cobros, gastos o pendientes imputados. Quítaselos antes o déjala en **Cerrada**.
- **No puedes cambiar su actividad**: tiene entradas de un ejercicio aprobado.

[[action:filament.admin.resources.subvenciones-de-tesoreria.index|Ver las subvenciones]]
[[action:filament.admin.resources.subvenciones-de-tesoreria.create|Añadir una subvención|if=treasury:treasury.manage]]
