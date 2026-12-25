---
id: treasury.panel.budgets
title: Presupuestos y actividades de la tesorería
summary: Cómo preparar el presupuesto del ejercicio, anotar que la asamblea lo ha aprobado, y saber cuánto cuesta cada actividad.
category: association
audience: panel
order: 54
keywords: [presupuesto, presupuestos, previsión, previsto, borrador, aprobar presupuesto, asamblea, acta, versión, modificar presupuesto, liquidación, desviación, actividad, actividades, jornadas, torneo, cuánto cuesta, archivar, fijar]
related: [treasury.panel.treasury, treasury.panel.grants, treasury.panel.closing, treasury.panel.ledger]
conditions:
  permissions:
    any: ['treasury:treasury.view_any', 'treasury:treasury.manage', 'treasury:treasury.close']
---
Hay dos presupuestos distintos:

| | El del ejercicio | El de una actividad |
|---|---|---|
| **Para qué** | Todo lo que la asociación espera ingresar y gastar ese año | Lo que se espera de unas jornadas, un torneo… |
| **Cuánto dura** | Un ejercicio | Toda la actividad, aunque cruce de año |
| **Quién lo decide** | La asamblea | Quien gestiona la tesorería |
| **Dónde está** | **Tesorería**, **Presupuestos** | En la página de cada actividad |

## El presupuesto del ejercicio

Prepararlo necesita **Gestionar la tesorería**. Anotar su aprobación, **Cerrar y aprobar ejercicios y presupuestos**.

1. En **Presupuestos**, abre el ejercicio y pulsa **Preparar un borrador**.
2. Elige con qué empezar: en blanco, con la versión vigente o con el presupuesto aprobado del ejercicio anterior. El borrador se abre para escribirlo.
3. Escribe lo previsto en cada partida y guárdalo. Deja en blanco las que no entran. Para seguir otro día, pulsa **Cambiar el borrador**.
4. Llévalo a la asamblea.
5. Cuando lo haya aprobado, pulsa **Aprobar el presupuesto**, escribe la **Fecha de la asamblea** y el **Acta**, marca la casilla y confirma.

> [!WARNING]
> Un presupuesto aprobado no se puede cambiar. Para modificarlo se prepara otra versión, que la asamblea aprueba igual.

Las versiones anteriores se conservan en **Versiones**. Vale siempre la última que se haya aprobado aquí, aunque la fecha de su asamblea sea anterior.

Lo previsto se compara con lo que dice el libro en **Previsto y real**. Una partida con movimientos que nadie previó sale como **Sin presupuestar**. Sin ninguna versión aprobada se ve lo que ha habido, sin compararlo con nada.

Con el ejercicio cerrado, su presupuesto ya no cambia.

## Actividades

Una actividad junta los ingresos y los gastos de algo concreto, en todos los ejercicios que dure.

1. En **Tesorería**, abre **Actividades** y pulsa **Añadir una actividad**.
2. Ponle un nombre. Si se repite cada año, añade el año: "Jornadas 2027".
3. Si está en la web, enlázala con su evento, su torneo o su mesa.
4. Pulsa **Crear**.

Desde entonces, elígela en **Actividad** al apuntar cada ingreso y cada gasto. Un gasto común, como el alquiler, puede quedarse sin actividad.

En su página se ve cuánto ha ingresado, cuánto ha costado y el resultado, también por ejercicio.

### Su presupuesto

Se prepara igual que el del ejercicio, desde el botón **Presupuesto** de la actividad, pero no pasa por la asamblea: cuando esté listo, pulsa **Fijar el presupuesto**. Desde entonces la actividad se compara con él. Si después hace falta otro, se prepara una versión nueva.

> [!TIP]
> Si una subvención paga la actividad, fija el presupuesto que presentaste al pedirla. La cuenta justificativa explica las desviaciones frente a él.

### Archivarla

Una actividad con entradas, presupuesto, pendientes o subvenciones no se borra. **Archivar** la quita de las entradas nuevas y conserva todo lo suyo, y **Recuperar** la devuelve. Si tiene subvenciones, tienen que estar cerradas o denegadas.

## Exportar

**Exportar** descarga el presupuesto en Excel, con una hoja por versión, o en CSV, solo con la comparación. Hace falta **Ver la tesorería**.

## Si algo no sale bien

- **"Ya hay un borrador"**: cámbialo o bórralo antes de preparar otro.
- **"El borrador está vacío"**: escribe lo previsto en alguna partida.
- **No ves Aprobar el presupuesto**: te falta el permiso, o no hay ningún borrador.
- **"No se han copiado estas partidas"**: están desactivadas. Actívalas en **Partidas de tesorería** si las necesitas.
- **"La asamblea no puede ser posterior a hoy"**: el presupuesto se aprueba aquí después de la asamblea.

[[action:filament.admin.resources.presupuestos-de-tesoreria.index|Ver los presupuestos]]
[[action:filament.admin.resources.actividades-de-tesoreria.index|Ver las actividades]]
