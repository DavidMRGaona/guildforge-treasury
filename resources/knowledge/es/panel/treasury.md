---
id: treasury.panel.treasury
title: 'Tesorería: cómo funciona'
summary: Para qué sirve la tesorería, quién puede hacer cada cosa, cómo empezar y dónde está cada parte.
category: association
audience: panel
order: 50
featured: true
keywords: [tesorería, tesoreria, contabilidad, cuentas, dinero, caja, banco, saldo, saldos, libro, ley de asociaciones, ley orgánica 1/2002, artículo 14, obligación legal, junta directiva, tesorero, tesorera, permisos, quién puede, primer ejercicio, abrir ejercicio, saldos iniciales, fondo social, partidas, empezar, justificantes, conservar facturas, escritorio]
related: [treasury.panel.ledger, treasury.panel.closing, treasury.panel.statements, treasury.panel.payments, treasury.panel.budgets, treasury.panel.grants, core.panel.roles-and-permissions]
conditions:
  permissions:
    any: ['treasury:treasury.view_any', 'treasury:treasury.manage', 'treasury:treasury.close']
---
La Ley Orgánica 1/2002, reguladora del Derecho de Asociación, obliga a toda asociación a llevar una contabilidad que dé la imagen fiel de su patrimonio, de su resultado y de su situación financiera, y a que la asamblea general apruebe las cuentas cada año (artículo 14). La tesorería de {{site_name}} sirve para las dos cosas: se apunta cada cobro y cada pago, y al terminar el ejercicio salen las cuentas que se llevan a la asamblea.

No hace falta saber contabilidad para el día a día. Tampoco sustituye a una gestoría: no calcula impuestos, IVA ni retenciones, y no presenta declaraciones.

## Las piezas

| Pieza | Qué es |
|---|---|
| **Libro** | Cada cobro, cada pago y cada traspaso, uno a uno. Es lo que se abre con **Tesorería**. |
| **Ejercicio** | Doce meses de cuentas. Está **Abierto**, **Cerrado sin aprobar** o **Aprobado**. |
| **Cuenta de tesorería** | Donde está el dinero: la caja, un banco… |
| **Partida** | En qué se ingresa o se gasta: cuotas, alquiler, premios… |
| **Actividad** | Unas jornadas, un torneo… Sirve para saber cuánto cuesta cada una. |
| **Presupuesto** | Lo que se espera ingresar y gastar, para compararlo con lo que pasa. |
| **Subvención** | Lo que se pide, se cobra, se gasta y se justifica de cada ayuda. |
| **Pendiente** | Lo que un ejercicio deja por cobrar o por pagar. |
| **Extracto** | Lo que dice el banco, línea a línea, para compararlo con el libro. |

## Quién hace qué

Ningún rol recibe estos permisos solo. La administración los da a cada rol en **Roles**, por ejemplo a los cargos de la junta directiva.

| Permiso | Qué permite |
|---|---|
| **Ver la tesorería** | Consultarlo todo menos los extractos del banco, exportar, imprimir y ver los saldos en el **Escritorio** |
| **Gestionar la tesorería** | Apuntar en el libro, importar extractos, comprobar saldos, abrir ejercicios, llevar presupuestos en borrador, actividades, subvenciones y pendientes, escribir la memoria y cambiar cuentas, partidas y ajustes |
| **Cerrar y aprobar ejercicios y presupuestos** | Cerrar un ejercicio, reabrirlo mientras no esté aprobado, y anotar que la asamblea ha aprobado las cuentas o el presupuesto |

> [!TIP]
> Da **Ver la tesorería** a todos los roles que trabajen con ella. Con solo uno de los otros dos permisos se ven las páginas, pero no se puede exportar ni imprimir.

## Empezar

Hace falta el permiso **Gestionar la tesorería**.

1. En **Configuración**, abre **Tesorería** y elige el **Mes de inicio del ejercicio**: enero, o el que digan los estatutos. Después de abrir el primer ejercicio ya no se puede cambiar.
2. En **Catálogos**, abre **Cuentas de tesorería** y crea una por cada caja y cada banco.
3. En **Catálogos**, abre **Partidas de tesorería** y repasa las que ya vienen. Puedes cambiarlas, borrarlas o añadir otras. A la de las cuotas y a la de las subvenciones solo se les puede cambiar el nombre.
4. En **Tesorería**, abre **Ejercicios** y pulsa **Abrir el primer ejercicio**.
5. Elige el **Año**, que después no se puede cambiar, y escribe lo que había en cada cuenta al empezar el primer día.
6. Si los había, añade los préstamos por devolver, las fianzas por recuperar, el dinero de terceros y lo que quedaba por cobrar o por pagar.
7. Pulsa **Abrir el ejercicio**.

El **Fondo social** se calcula solo: es lo que se tiene menos lo que se debe. Si alguna de esas cantidades estaba mal, usa **Corregir la apertura** mientras ese ejercicio siga abierto.

Si había subvenciones en marcha, añádelas después y rellena **Antes de empezar a usar la tesorería** en cada una. Está explicado en la guía de las subvenciones.

> [!IMPORTANT]
> **Elige bien el año.** Lo anterior a su primer día no se apunta, porque ya está en los saldos iniciales. **Corregir la apertura** no cambia el año: si te equivocas, hay que eliminar el ejercicio y abrirlo otra vez, escribiendo de nuevo los saldos y lo de antes de las subvenciones que estaban en marcha. Solo se puede mientras sea el último y no tenga entradas apuntadas a mano, presupuesto, pendientes añadidos después ni comprobaciones de saldo, así que compruébalo antes de empezar a apuntar.

Si al abrir dejas cuotas por cobrar y luego usas los cobros automáticos, mira en su guía cómo decir qué pendiente saldan. Si no, contarían también como ingreso.

Cada año, pulsa **Abrir el ejercicio siguiente** cuando lo necesites. No hace falta esperar a cerrar el anterior ni a la asamblea.

## Dónde está cada cosa

- **Tesorería**, en el grupo **Asociación**, abre el libro. Debajo están **Actividades**, **Presupuestos**, **Subvenciones**, **Extractos**, **Pendientes** y **Ejercicios**.
- **Cuentas de tesorería** y **Partidas de tesorería** están en **Catálogos**.
- El mes de inicio y la cuenta de cada forma de pago están en **Configuración**, en **Tesorería**.
- Con **Ver la tesorería**, el **Escritorio** enseña los **Saldos de tesorería** y, si hay alguna, las **Subvenciones por justificar**: las que tienen 30 días o menos de plazo y las que ya lo han pasado.

## Guardar los justificantes

Adjunta el fichero de cada factura, tique o recibo a su entrada: así no se pierde cuando cambia la junta.

**No se guardan para siempre.** Cuando pasa el plazo que la administración elige en **Privacidad**, contado desde que se aprueban las cuentas del ejercicio, la tesorería borra sola:

- quién cobró o pagó
- las notas de cada entrada
- los justificantes enteros, con su fichero, su enlace y su NIF

Los importes, las fechas, las partidas, los conceptos y las cuentas aprobadas no cambian. La entrada dice qué día se borraron y cuántos justificantes tenía, y ya no admite otros.

Algunas cosas esperan más:

- **Lo de una subvención**, con los demás gastos de su actividad, espera a que esté **Cerrada** y pase el mismo tiempo desde el fin de su plazo de justificación. Mientras no la cierres, no se borra.
- **Lo de un préstamo, una fianza o dinero de otras personas** espera a que no quede nada por devolver.

**Una entrada borrada del libro** ya no está en las cuentas, y solo queda su historial. Ahí se borran los mismos datos cuando pasa el plazo desde el día de cada cambio, aunque su ejercicio no esté aprobado o su subvención siga abierta. Solo espera lo escrito después de la última aprobación de cuentas, hasta la siguiente.

La página del cierre de cada ejercicio aprobado dice hasta qué día se guardan. Si hace falta conservarlos más, por ejemplo por una inspección, pide a la administración que alargue o desactive el plazo antes de ese día. Lo que se borra no se puede recuperar.

Pregunta a la gestoría cuánto tiempo conviene guardarlos. Los de una subvención se guardan mientras puedan comprobarla (artículo 14.1 de la Ley 38/2003, General de Subvenciones) y todo lo que pidan sus bases.

## Datos de personas

La tesorería trata de dinero, no de personas. No escribas nombres en conceptos, notas, pendientes, actas ni memorias: el historial y las cuentas aprobadas los conservan. Si hace falta decir quién, usa el cargo o el motivo, por ejemplo "Billetes del ponente".

- **Quién pagó cada cuota** no se guarda aquí. Se pregunta al módulo de socios cada vez y solo lo ve quien puede verlo allí.
- **Si alguien pide sus datos o que se borren**, pásaselo a la administración. Es la única que puede buscar un nombre en toda la tesorería y quitarlo, también de cuentas ya aprobadas. La web no busca nombres sola.
- **Si esa persona va a borrar su cuenta**, avisa cuanto antes. Cuando la cuenta se borra, la web ya no dice cómo se llamaba.

El historial de cambios se borra solo con el plazo de los registros internos de **Privacidad**. Lo que ha pasado desde la última aprobación de cuentas se conserva siempre. Mientras no haya cuentas aprobadas, no se borra nada. Quién cobró o pagó, las notas y los justificantes tienen su propio plazo, explicado en **Guardar los justificantes**. Al acabar, se borran también del historial.

## Si algo no sale bien

- **No ves Tesorería en el menú**: te falta alguno de los tres permisos. Pídeselo a la administración.
- **No ves Extractos**: hace falta **Gestionar la tesorería**, porque los textos del banco pueden nombrar a personas.
- **No ves Exportar ni Imprimir, ni los saldos en el Escritorio**: hace falta **Ver la tesorería**.
- **No puedes borrar una cuenta o una partida**: ya se ha usado. Desactívala y dejará de ofrecerse.
- **Has abierto un ejercicio por error**: solo se puede eliminar el último, y si no tiene entradas apuntadas a mano, presupuesto, pendientes ni comprobaciones de saldo.

[[action:filament.admin.resources.tesoreria.index|Ver el libro]]
[[action:filament.admin.resources.ejercicios-de-tesoreria.index|Ver los ejercicios]]
[[action:filament.admin.resources.cuentas-de-tesoreria.index|Ver las cuentas]]
[[action:filament.admin.configuracion.pages.tesoreria|Abrir los ajustes|if=treasury:treasury.manage]]
