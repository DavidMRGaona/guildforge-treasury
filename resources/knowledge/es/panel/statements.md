---
id: treasury.panel.statements
title: Extractos del banco y saldos
summary: Cómo importar el extracto del banco, emparejarlo con el libro o apuntar lo que falta, y comprobar que los saldos cuadran.
category: association
audience: panel
order: 53
keywords: [extracto, extractos, banco, importar, norma 43, cuaderno 43, n43, excel del banco, csv, conciliar, conciliación, punteo, emparejar, cuadrar, no cuadra, saldo, comprobar saldo, arqueo, contar la caja, descartar, repetida, deshacer importación]
related: [treasury.panel.ledger, treasury.panel.payments, treasury.panel.closing, treasury.panel.treasury]
conditions:
  permissions:
    all: ['treasury:treasury.manage']
---
Un extracto es lo que dice el banco. Al importarlo, cada movimiento queda en una bandeja aparte del libro, y nada de ella cuenta en los saldos hasta que lo resuelves. Está en **Tesorería**, **Extractos**.

## Qué fichero descargar

- **Norma 43** (o cuaderno 43): el mejor, si tu banco lo ofrece. No hay que elegir columnas y trae el saldo final.
- **Excel `.xlsx` o `.csv`**: también valen. Si tu banco da un `.xls` antiguo, ábrelo y guárdalo como `.xlsx`.

Como máximo, 5000 movimientos y 5 MB. No importa que un extracto se solape con el anterior: lo que ya estaba no entra otra vez.

## Importar

1. Pulsa **Importar extracto**, elige la **Cuenta** y sube el fichero.
2. Si es una hoja, elige qué hay en cada columna: la fecha de la operación, hasta tres columnas de texto, y el importe con su signo o el cargo y el abono por separado. Se recuerda para la próxima vez.
3. Mira la **Vista previa**: cuántas líneas son nuevas, cuáles ya estaban y cuáles no entran.
4. Pulsa **Importar**.

El fichero se borra al terminar. Si una sola fila no se entiende, o el fichero no cuadra con sus propios totales, no se importa nada y se dice por qué.

> [!TIP]
> Escribe el IBAN de cada banco en **Cuentas de tesorería**. Así la importación comprueba sola que el fichero es de esa cuenta. En un Excel o un CSV solo puede hacerlo si el banco escribe el IBAN dentro. Si no, compruébalo tú.

## Resolver las líneas

En **Por resolver** están las que faltan. Con cada una puedes:

- **Emparejar**: ya está en el libro. Elige la entrada, o varias si suman lo mismo. Se sugieren las del mismo importe a 15 días como mucho.
- **Apuntar en el libro**: no estaba. El día, el importe y la cuenta los pone el banco. Tú eliges la partida y escribes el concepto. Si lo has apuntado antes desde otra línea igual, se propone lo mismo mientras esa línea conserve su texto.
- **Descartar**: no hace falta apuntarla. Pide un motivo y se puede recuperar.

Si marcas varias, puedes apuntarlas de una vez o **Aceptar sugerencias**. Las que pueden estar ya en el libro se dejan aparte para que las mires.

> [!IMPORTANT]
> El texto del banco suele llevar nombres de personas. Antes de marcar **Usar el texto del banco**, piensa que el concepto sale en el libro y en lo que se exporta.

Un traspaso entre dos cuentas de la asociación es una sola entrada, que casa con una línea de cada extracto.

### Las cuotas por transferencia

Casan solas con su cobro automático cuando no puede ser otra cosa: el mismo importe, 5 días de diferencia como mucho y nada más que se le parezca. Se mira al importar y cada noche. Si deshaces la pareja, no se vuelve a hacer sola.

## Deshacer

- **Una línea**: en **Resueltas**, pulsa **Deshacer**. Si la entrada se apuntó desde esa línea, se borra del libro con sus justificantes y sus ficheros, para siempre. Si ya estaba, se queda.
- **Una importación entera**: en **Importaciones**, pulsa **Deshacer la importación**. Se borran sus líneas y las entradas que se apuntaron desde ella, con sus justificantes y sus ficheros, para siempre. No se puede si alguna línea es de un ejercicio aprobado, o casa con el libro en uno cerrado.

## Comprobar un saldo

Comprobar es comparar lo que hay de verdad con lo que dice el libro. No apunta nada.

**Con el extracto**: en **Extractos**, pulsa **Comparar el saldo**. Usa el saldo final del último importado y dice cuánto explican las líneas por resolver.

**A mano**, para la caja o si no hay extracto:

1. En **Catálogos**, abre **Cuentas de tesorería**.
2. En el menú **⋯** de la cuenta, pulsa **Comprobar saldo**.
3. Elige el día y escribe el **Saldo real**: el efectivo contado o lo que da el banco al acabar ese día.
4. Pulsa **Guardar la comprobación**.

Cuenta siempre la diferencia con el libro de ahora: si después apuntas la entrada que faltaba, la comprobación pasa a cuadrar. Haz una de cada cuenta el último día del ejercicio, porque sale en las cuentas anuales.

Si no cuadra:

- Busca en el libro con el aviso **Sin línea del banco**: son entradas que el banco no trae.
- Mira si has descartado alguna línea que sí movió dinero.
- Puede faltar un extracto de en medio, o que lo descargaras a mitad del día.
- Si la diferencia es real, como un error al dar el cambio, apúntala como ingreso o gasto.

## Qué pasa con los textos del banco

Solo los ve quien gestiona la tesorería. Los números de cuenta y de tarjeta se guardan tapados. Los textos de las líneas resueltas se borran la noche después de aprobar su ejercicio, y los de las que nadie resolvió, al aprobar el siguiente. Un ejercicio que no se aprueba nunca los conserva.

## Si algo no sale bien

- **"El fichero está cortado"** o **"Los movimientos no suman lo que dice el banco"**: vuelve a descargarlo.
- **"No hay nada nuevo que importar"**: todo lo del fichero ya estaba, o es de fechas que no entran.
- **"Puede estar repetida"**: hay otra línea del mismo día e importe. Si es la misma, descártala. Si son dos movimientos, resuélvelas las dos.
- **"Lo elegido no suma lo mismo que la línea del banco"**: falta o sobra alguna entrada.
- **Una línea resuelta vuelve a Por resolver**: su entrada se ha borrado o ha cambiado de importe.
- **"Su ejercicio está cerrado"**: hay que reabrirlo para resolverla.

[[action:filament.admin.resources.extractos-de-tesoreria.index|Ver los extractos]]
[[action:filament.admin.resources.cuentas-de-tesoreria.index|Ver las cuentas]]
