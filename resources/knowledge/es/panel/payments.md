---
id: treasury.panel.payments
title: Cobros automáticos en la tesorería
summary: Cómo traer al libro las cuotas que se cobran en otros módulos, qué mirar antes y qué hacer con las que esperan o ya no tienen origen.
category: association
audience: panel
order: 52
keywords: [cobros automáticos, cuotas, cuota de socio, traer los cobros, cargar cuotas, activar, duplicado, dos veces, pendiente de clasificar, origen no disponible, forma de pago, efectivo, transferencia, tarjeta, euros]
related: [treasury.panel.ledger, treasury.panel.statements, treasury.panel.treasury]
conditions:
  permissions:
    any: ['treasury:treasury.view_any', 'treasury:treasury.manage', 'treasury:treasury.close']
---
Las cuotas que se cobran en el módulo de socios se pueden apuntar solas en el libro, una entrada por cobro. Están en **Tesorería**, en el botón **Cobros automáticos**. No se apunta nada hasta que alguien los trae, y para eso hace falta **Gestionar la tesorería**.

> [!WARNING]
> Una vez activados no se pueden desactivar. Haz antes las comprobaciones de esta guía.

## Antes de traerlos

1. **El primer ejercicio.** Se traen todos los cobros desde su primer día. Lo anterior ya está en los saldos iniciales.
2. **La cuenta de cada forma de pago.** En **Configuración**, abre **Tesorería** y elige a qué cuenta van el efectivo, las transferencias y las tarjetas.
3. **La cuenta "Pendiente de clasificar".** Crea una cuenta solo para esto y elígela en la misma página. Recibe los cobros con otra forma de pago, o con una a la que no has dado cuenta, hasta que alguien los revise. Sin ella no se pueden traer.
4. **Las cuotas apuntadas a mano.** Si ya has apuntado alguna desde ese primer día, bórrala del libro. Si no, quedaría dos veces. Con el ejercicio cerrado sin aprobar, reábrelo antes.
5. **Los cobros que no están en euros.** No llegan, y la tesorería no puede decirte cuáles son. Búscalos en el módulo de socios.

> [!WARNING]
> **Tráelos antes de aprobar un ejercicio.** Los cobros de uno ya aprobado también entran: se apuntan el primer día del ejercicio abierto más antiguo y cuentan como ingresos de ese año. Si ya los habías apuntado a mano, el dinero queda dos veces, y esas entradas ya no se pueden borrar: haz un **Contraasiento** de cada una. El resumen que sale antes de confirmar dice cuántos son, cuánto suman, y en qué ejercicio y con qué fecha se apuntan.

## Traerlos

1. En **Cobros automáticos**, pulsa **Traer los cobros** del origen que quieras.
2. Lee el resumen: cuántos entran, cuánto suman y a qué cuenta va cada parte. Compáralo con lo que dice el módulo de socios. Si los hay, avisa aparte de dos grupos:
   - **Cobros de ejercicios aprobados**: "Los que ya estén apuntados a mano no se pueden borrar de un ejercicio aprobado, así que contarán dos veces: después hay que hacer un contraasiento de cada uno."
   - **Cobros del ejercicio cerrado sin aprobar**: "Se apuntan en él y sus cuentas dejan de estar al día. Para aprobarlo habrá que reabrirlo y volver a cerrarlo. Si alguno ya está apuntado a mano, reabre antes el ejercicio y bórralo."
3. Marca **He revisado las cuentas y no hay cobros apuntados a mano que se repitan**. Si hay cobros de ejercicios aprobados, o puede haberlos entre los que no se han contado, la casilla añade "salvo los de ejercicios aprobados".
4. Pulsa **Traer los cobros**.

Se apuntan en segundo plano, así que puedes cerrar la página. Desde entonces, cada cobro nuevo entra solo. Además, todas las noches se compara el libro con el origen. Con **Actualizar ahora** se compara en el momento.

### Las cuotas que ya estaban como pendientes

Si una cuota estaba en **Pendientes**, o como pendiente de cobro en la apertura, al cobrarse entra sola, pero no salda ese pendiente. Contaría dos veces. Díselo tú mientras el ejercicio del cobro siga abierto, de una de estas dos formas:

- Edita la entrada y elige el pendiente en **Cobra o paga un pendiente**.
- Abre el pendiente y pulsa **Vincular entradas**. Sirve para varias cuotas a la vez.

## Qué puedes cambiar

El importe, la fecha y el concepto se corrigen en el módulo de donde viene el cobro, y el libro lo sigue. En el libro puedes cambiar la cuenta, la partida, la actividad, las notas y los justificantes. Una entrada automática no se borra a mano ni se imputa a una subvención.

Si el cobro cambia o se anula en su módulo, depende de cómo esté el ejercicio:

- **Abierto**: el libro lo sigue. Si se anula, su entrada se borra con sus justificantes y sus ficheros, para siempre.
- **Cerrado sin aprobar**: el cambio entra y el ejercicio queda como **Cerrado, desfasado**. Hay que reabrirlo y cerrarlo otra vez para poder aprobarlo.
- **Aprobado**: no cambia. El cambio se apunta en el ejercicio abierto más antiguo.

## Los que están sin apuntar

Encima del libro se avisa de cuántos no están en él y, aparte, de cuántos tienen un cambio sin apuntar. La página enseña los que esperan y el motivo:

| Motivo | Qué hacer |
|---|---|
| **Pendiente de ejercicio** | Nada: entra al abrir el ejercicio de su fecha |
| **Pendiente de un ejercicio abierto** | Abre el ejercicio siguiente |
| **Cambio pendiente de un ejercicio abierto** | Abre el ejercicio siguiente. El cobro ya está en el libro, y lo que espera es el cambio |
| **Anulación pendiente de un ejercicio abierto** | Abre el ejercicio siguiente. El cobro sigue en el libro hasta entonces |
| **Con fecha futura** | Nada: entra cuando llegue el día |
| **Sin cuenta elegida en los ajustes** | Elige las cuentas en **Configuración**, **Tesorería** |
| **Por encima de 999.999,99 €** | Revisa el importe en su origen |

Si un cobro que tenía justificantes sale del libro mientras espera, los guarda y vuelven con él.

## Origen no disponible

Sale cuando el origen ya no tiene un cobro y no avisó de que se anulara. La entrada no se toca sola, porque el dinero pudo recibirse. Decide tú:

- **Conservar**: el dinero se recibió. La entrada se queda y el aviso desaparece.
- **Anular**: el cobro no existió. La entrada se borra con sus justificantes, o se deshace con un contraasiento si su ejercicio está aprobado.

## Quién pagó

La tesorería no guarda el nombre. Lo pide al módulo de socios cada vez, y solo lo ve quien puede verlo allí. A los demás les sale un texto sin nombre.

## Si algo no sale bien

- **No ves el botón Cobros automáticos**: ningún módulo activo ofrece cobros. Comprueba que el de socios lo esté.
- **No aparece Traer los cobros**: ya están activados, o te falta **Gestionar la tesorería**.
- **Un aviso empieza por "Al menos"**: hay tantos cobros que el resumen no los cuenta todos. Entran igual.
- **Dice que los ejercicios o los ajustes han cambiado**: alguien los cambió mientras leías el resumen, y no se ha apuntado nada. Cierra el diálogo y vuelve a abrirlo.
- **Un cobro no se ha podido leer**: revísalo en su origen. Los demás entran igual.
- **Hay entradas en "Pendiente de clasificar"**: edita cada una y elige la cuenta donde entró el dinero.

[[action:filament.admin.resources.tesoreria.payments|Ver los cobros automáticos]]
[[action:filament.admin.configuracion.pages.tesoreria|Elegir las cuentas|if=treasury:treasury.manage]]
