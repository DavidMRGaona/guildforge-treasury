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
6. **Al terminar**: cuando no se espere nada más, pásala a **Cerrada**. Si queda dinero, lee antes "Si sobra dinero".

## Qué se puede hacer en cada estado

| Estado | Qué admite |
|---|---|
| **Solicitada** | Nada todavía |
| **Concedida** | Cobros, gastos y reintegros |
| **Justificada** | Cobros y reintegros. Sus gastos ya no cambian |
| **Cerrada** | Nada |
| **Denegada** | Nada |

El estado se puede volver atrás para corregir algo, con dos límites:

- Con cobros, gastos o pendientes suyos, o con datos de antes de usar la tesorería, ya no puede ser **Solicitada** ni **Denegada**. Quítaselos antes.
- Una **Cerrada** o **Denegada** no se reabre si su actividad está archivada. Recupera antes la actividad.

## Imputar un gasto

Imputar es decir qué parte de un gasto paga la subvención. Puede ser todo, una parte, o repartirse entre varias, sin pasar del importe.

- **En la entrada**: en **Subvenciones**, pulsa **Imputar a una subvención** y escribe el importe.
- **Varios a la vez**: en la ficha de la subvención, pulsa **Imputar gastos**. Salen los de su actividad que no están imputados del todo.

Las cuotas y los demás cobros automáticos no se imputan a ninguna.

## Si ya estaba en marcha al abrir la tesorería

Con una subvención concedida antes del primer día del primer ejercicio, el formulario enseña el apartado **Antes de empezar a usar la tesorería**. Lo que escribas ahí cuenta en la ficha, pero no se apunta en el libro.

1. **Cobrado antes**: lo que había llegado hasta ese día. Ese dinero ya está en los saldos iniciales, así que no lo apuntes otra vez. Si devolvisteis algo, réstalo. Si fue porque rebajaron la ayuda, pon en el importe concedido lo que quedó.
2. **Gastado antes**: lo que ya se había gastado de ella. Si es más de lo cobrado y la apertura no tiene su cobro como pendiente, la diferencia cuenta como ingreso el primer año.
3. **Pendientes de cobro de la apertura**: si al abrir dejaste su cobro como pendiente, elígelo. Los ingresos que lo salden contarán solos, también los que ya estén apuntados. Si se te olvida, puede salir dos veces por cobrar. El cierre lo avisa cuando lo gastado antes es más que lo cobrado antes.
4. **Pendientes de pago de la apertura**: si al abrir dejaste como pendiente de pago lo que quedaba sin gastar, elígelo. Está explicado más abajo.

Los ingresos que saldan un pendiente no se imputan en la entrada: si llega más de lo que quedaba pendiente, el resto también cuenta como suyo. Lo que llegue sin ser de ningún pendiente se apunta y se imputa como siempre.

**Si rebajan la ayuda, antes o después de abrir la tesorería**, cambia el importe concedido. Lo que ya se había gastado de más y falta por devolver sale solo como deuda en las cuentas, mientras la subvención no esté **Cerrada**. Esa deuda no la apuntes como pendiente de pago, porque saldría dos veces. Lo que había sobrado no sale ahí: déjalo en la apertura como pendiente de pago y elígelo en la ficha. Lo que devuelvas cuenta primero como lo que había sobrado, y después como lo rebajado.

Si se elimina el primer ejercicio para abrirlo con otro año, los datos de este apartado se borran con su apertura. El historial de cada subvención guarda lo que decían. Escríbelos de nuevo cuando esté abierto el año bueno.

> [!TIP]
> En las cuentas anuales, lo de antes no vuelve a ser ingreso, porque ya está en el fondo social. Por eso gastarlo después baja el resultado. Si quedaba mucho por gastar, puedes evitarlo como se explica ahora.

### Si al abrir quedaba dinero sin gastar

Puedes dejarlo en la apertura como **pendiente de pago**. Así, gastarlo o devolverlo después no cambia el resultado.

1. **Al abrir**: apunta un pendiente por cada subvención, con lo que quedaba de ella. Es lo cobrado menos lo gastado antes. Si además tenía un cobro pendiente en la apertura, súmalo. Si una factura que ya debíais se iba a pagar con ella, súmala a lo gastado antes.
2. **En la ficha de la subvención**: elígelo en **Pendientes de pago de la apertura**. Se hace una sola vez, y así la web sabe de quién es ese dinero.
3. **Al gastarlo**: en cada gasto imputado a ella, elige el pendiente en **Cobra o paga un pendiente**. Al elegirlo, la imputación se rellena sola.
4. **Al devolverlo**: apúntalo como **Reintegro** y elige también el pendiente. Baja con cada devolución, aunque sea en años distintos.
5. **Si al final no hay que devolverlo todo**: usa **Dar de baja** en lo que quede y contará como ingreso.

- **El pendiente baja solo con lo imputado a su subvención.** Lo que pase de lo que quedaba, los intereses y lo que pagáis por otro lado no lo bajan.
- **Si una factura la pagan dos subvenciones** y las dos tienen un pendiente así, apunta una entrada por cada una. Cada entrada solo puede elegir un pendiente.
- **Si el pendiente lleva algo más**, como una factura o lo que sobraba de otra subvención, la ficha no lo admite. Sepáralo antes con **Corregir la apertura**. El cierre del primer ejercicio lo recuerda.
- **Si ese ejercicio ya está aprobado**, no se puede separar, y tampoco lo elijas en la ficha. Al gastar ese dinero, imputa el gasto como siempre y elige el pendiente, sin pasar de lo que sobraba. Al devolverlo, apunta el gasto en la partida "Reintegro de subvenciones" y elige el pendiente, pero no lo imputes. La ficha lo seguirá contando como remanente. Cuando acabes de devolverlo, cierra la subvención ese mismo año, o puede salir más deuda de la que hay.
- **Las facturas que ya debíais al abrir** no se eligen en la ficha. Si las paga la subvención, cuentan en **Gastado antes**. Al pagarlas, elige su pendiente y no imputes la entrada a la subvención, porque contaría dos veces.
- **Si el cobro que sumaste no va a llegar**, el orden importa. Gasta o devuelve primero lo que sí teníais, eligiendo el pendiente de pago. Después da de baja el cobro y lo que quede por pagar.
- **Para cambiar lo cobrado o lo gastado antes**, con el primer ejercicio abierto baja primero el pendiente en la apertura si ahora quedaba menos. Si alguna entrada ya saldaba más, quítaselo antes y vuelve a elegirlo después. Si ese ejercicio ya está cerrado o aprobado, cambia la ficha y da de baja lo que sobre en el pendiente.
- **Para quitar el pendiente de la ficha**, quítalo antes de las entradas que lo saldan. Si está dado de baja, deshaz la baja.
- **Si cambias o borras una entrada que lo saldaba**, el pendiente vuelve a subir. Puede que otra ya hubiera gastado ese dinero sin elegirlo. El cierre dice cuáles hay que revisar, con un enlace a cada una.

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

En la ficha, abre **Cuenta justificativa** y elige **Ver e imprimir** o **Descargar en Excel**. Si hubo gastos antes de usar la tesorería, sale solo el total: añade a mano su detalle. Guarda una copia de lo que presentes, porque la web no la conserva. No lleva los justificantes: se descargan aparte.

Los proveedores y los justificantes de la actividad se guardan hasta que la subvención esté **Cerrada** y acabe su plazo, que cuenta desde el último día para justificar. Después la cuenta sale sin ellos. Si vuelven a comprobarla antes, cambia su estado para que deje de estar cerrada y no se borrará nada suyo. Si su actividad está archivada, antes hay que recuperarla. El historial de un gasto que alguien borró del libro no espera a la subvención.

## Descargar los justificantes

Si os piden las facturas y los tiques, abre **Cuenta justificativa** en la ficha y elige **Descargar los justificantes**.

1. Mira cuántos ficheros hay y si falta alguno. Los justificantes que son solo un enlace no van en el ZIP.
2. Pulsa **Preparar el ZIP**. Puedes cerrar la ventana: te llega un aviso a la campana cuando está listo.
3. Pulsa **Descargar el ZIP**.

- **Qué lleva**: los ficheros de los gastos imputados a la subvención, numerados en el orden de la cuenta justificativa. Los gastos anulados con un contraasiento no van.
- **Lo gastado antes de usar la tesorería**: sus justificantes no están en la web, así que no van en el ZIP. Añádelos a mano.
- **La relación de justificantes**: una hoja de cálculo dentro del ZIP que dice de qué gasto es cada fichero, y qué gastos tienen solo un enlace o no tienen nada.
- **Cuánto dura**: tres días. Se borra antes si cambia algo de lo que lleva, por ejemplo un concepto o un justificante. Siempre puedes preparar otro.
- **Quién lo descarga**: cualquiera con **Ver la tesorería**. Solo recibe el aviso quien lo ha pedido.
- **El máximo** son 200 MB entre todos los ficheros. Si os pasáis, descárgalos uno a uno desde cada entrada.

El ZIP lleva los datos de las personas que salen en las facturas. Entrégalo solo a quien concede la subvención y borra tu copia cuando ya no la necesites: la web no puede borrarla por ti.

## Si sobra dinero

El **Remanente** es lo cobrado que no se ha gastado ni devuelto. Al devolverlo, apunta un gasto en la partida "Reintegro de subvenciones" e impútalo como **Reintegro**. Si lo dejaste en la apertura como pendiente de pago, elige también ese pendiente en la entrada. La Administración puede pedir además intereses.

Mientras la subvención no esté **Cerrada**, lo que queda sale como deuda en las cuentas. Si la cierras sin devolverlo, la web dice cuánto es y pide que lo confirmes. También lo pide si cambias algo de una ya cerrada y queda más que antes.

Esto es lo que pasa con ese dinero:

- **Deja de ser una deuda** y cuenta como ingreso en el primer ejercicio que siga abierto. Los ejercicios cerrados o aprobados no cambian. Lo mismo pasa con lo cobrado de más si os rebajaron la ayuda.
- **Lo pueden reclamar.** El Estado y los ayuntamientos tienen cuatro años (artículo 39 de la Ley 38/2003). Si es de una comunidad autónoma o de una entidad privada, mira sus normas o sus bases. Por lo general, el plazo cuenta desde que acaba el de justificarla, no desde que la cierras aquí, y vuelve a empezar si lo reclaman.
- **Lo que ya había al abrir la tesorería** no cambia al cerrarla. Está en el fondo social o, si lo dejaste en la apertura como pendiente de pago, sigue como deuda. Cuando sepas que no hay que devolverlo, usa **Dar de baja** en ese pendiente y contará como ingreso.
- **Lo que la apertura tenía por cobrar y no ha llegado** sale aparte, porque nadie puede reclamar un dinero que no tenéis. Aunque la cierres, sigue en las cuentas como pendiente de cobro. Si no va a llegar, usa **Dar de baja** en ese pendiente.

Un ejemplo: cobráis 1.000 €, gastáis 600 € y nadie pide el resto. En las cuentas salen 600 € de ingreso y 400 € de deuda. Al cerrar la subvención, los 400 € pasan a ser ingreso y la deuda desaparece.

Si al final lo reclaman, vuelve a ponerla en **Justificada** y apunta el reintegro. Al abrirla, lo que había contado como ingreso sale otra vez como deuda en el ejercicio abierto, y su resultado baja lo mismo.

## Enseñarla en el portal de transparencia

Si la web tiene el portal de transparencia, quien lo lleva puede publicar allí las subvenciones **Concedida**, **Justificada** o **Cerrada**. **Ninguna sale sola**: esa persona las elige una a una y revisa antes el organismo, la finalidad y el año.

- **Lo que ve de cada una**, aunque no tenga permiso para la tesorería: el organismo, la convocatoria, la finalidad, la fecha de concesión y los importes concedido, cobrado y reintegrado. Las solicitadas y las denegadas, no.
- **Lo que no sale nunca de aquí**: las notas, la memoria de actuación, los gastos, los proveedores y los justificantes.
- **Una vez publicada**, los importes se ponen al día solos. Los textos no: si corriges aquí el organismo o la finalidad, avisa a quien lleva el portal para que lo cambie también allí.
- **Si deja de estar concedida**, porque la vuelves a **Solicitada** o **Denegada** o porque la borras, el portal deja de enseñarla. Vuelve a salir si la pones otra vez en **Concedida**.
- **Lo cobrado es lo que dice la ficha.** Si la subvención ya estaba en marcha al abrir la tesorería, escribe antes lo que se había cobrado, o allí saldrá de menos.

No escribas nombres de personas en la finalidad.

## Los avisos

La ficha avisa de lo que conviene mirar antes de justificar: gastos fuera de plazo, facturas emitidas fuera de la ejecución, datos que faltan, justificantes que son solo un enlace, premios de más de 250 €… No impiden guardar nada.

## Si algo no sale bien

- **No puedes elegir la subvención en una entrada**: tiene que estar **Concedida**, o **Justificada** para un cobro o un reintegro. Un ingreso, además, tiene que estar en la partida de subvenciones.
- **"Cobros de subvenciones sin imputar"**: hay un ingreso que no dice de cuál es. Ábrelo en el libro y dilo.
- **No sale un gasto en Imputar gastos**: comprueba que tenga puesta la actividad y que su ejercicio esté abierto.
- **"No se ha podido preparar"**: si dice qué fichero falla, ábrelo desde su entrada. Si tampoco se abre allí, quítalo y vuelve a adjuntarlo. Si dice que ahora no se pueden leer los ficheros guardados, espera un rato antes de quitar nada. Mientras falle uno no hay ZIP, para que no presentes uno al que le falta algo.
- **No puedes borrarla**: tiene cobros, gastos o pendientes imputados, o datos de antes de usar la tesorería. Quítaselos antes o déjala en **Cerrada**. Si ya sale en unas cuentas cerradas o aprobadas, solo queda **Cerrada**.
- **No sale el apartado de lo de antes**: la **Fecha de concesión** tiene que ser anterior al primer ejercicio, y la subvención, estar **Concedida**, **Justificada** o **Cerrada**.
- **No puedes cambiar su actividad**: tiene entradas de un ejercicio aprobado.

[[action:filament.admin.resources.subvenciones-de-tesoreria.index|Ver las subvenciones]]
[[action:filament.admin.resources.subvenciones-de-tesoreria.create|Añadir una subvención|if=treasury:treasury.manage]]
