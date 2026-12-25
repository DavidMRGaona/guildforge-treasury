# Tesorería

Tesorería de la asociación en la plataforma GuildForge: libro de caja y bancos, presupuesto del ejercicio y de cada actividad, subvenciones con su justificación, importación de extractos bancarios y cuentas anuales que se presentan a la asamblea.

Ayuda a cumplir la obligación de llevar una contabilidad que refleje la imagen fiel del patrimonio, del resultado y de la situación financiera de la asociación, y de someter las cuentas a la aprobación anual de la asamblea (artículo 14 de la Ley Orgánica 1/2002, reguladora del Derecho de Asociación). El cierre sigue el formato del modelo para microentidades del plan de contabilidad de entidades sin fines lucrativos.

## Qué hace

- **Libro de caja y bancos**, en *Asociación → Tesorería*: ingresos, gastos, traspasos entre cuentas, y préstamos, fianzas y fondos de terceros, cada uno en el ejercicio de su fecha.
  - Filtros por ejercicio, cuenta, partida, actividad, origen y avisos, con lo que suman las entradas que se ven.
  - Con el ejercicio abierto, una entrada se corrige o se borra. Cerrado, hay que reabrirlo. Aprobado, no cambia: se deshace con un contraasiento, entero o en parte, en el ejercicio abierto más antiguo.
  - El historial guarda quién la apuntó, cambió o borró, cuándo y qué decía.
  - Una caja que se queda en negativo, o un préstamo o una fianza de los que sale más de lo que había, se avisa y no se impide: a menudo falta otra entrada por apuntar.
  - Un premio de más de 250 € recuerda la retención del IRPF. No la calcula. Hasta 300 € no la hay (artículo 75.3.f del Real Decreto 439/2007). Avisa desde antes por cautela: el ingreso a cuenta de un premio que es un objeto se calcula sobre lo que costó más un 20 % (artículo 105.1), y la norma no aclara si el límite se mira sobre esa cantidad.
  - Se **exporta** en Excel o en CSV lo que enseña la lista, con sus filtros, su búsqueda y su orden. Los importes van como números, los traspasos en su propia columna y el Excel dice además qué filtros se usaron y cuánto suman las entradas.
    - No lleva quién pagó cada cobro automático, ni las notas, ni quién apuntó cada entrada. Los conceptos y los proveedores salen tal como se escribieron.
    - Un texto que empieza como una fórmula se escribe con una comilla delante, para que ningún programa la ejecute. En el CSV, también lo que va detrás de una coma, un punto y coma, un tabulador o un salto de línea, porque hay programas que cortan ahí la columna: `Luz, -5 €` sale como `Luz, '-5 €`. Los importes son números y no llevan comilla.
- **Cobros automáticos**, en *Asociación → Tesorería → Cobros automáticos*: lo que cobran otros módulos, como las cuotas de socios, entra solo en el libro, una entrada por cobro.
  - No entra nada hasta que alguien lo pide. Antes se ve cuántos cobros son, cuánto suman y a qué cuenta van. Llegan desde el primer día del primer ejercicio: los anteriores ya están en los saldos iniciales.
  - Avisa de los que son de un ejercicio que ya no está abierto, y no lo impide. Los de ejercicios aprobados se apuntan el primer día del ejercicio abierto más antiguo, y si ya estaban a mano cada uno necesita después un contraasiento. Los del ejercicio cerrado sin aprobar entran en él, que habrá que reabrir y volver a cerrar. Si hay tantos cobros que no se cuentan todos, dice "al menos".
  - Si mientras se lee alguien cambia los ejercicios o las cuentas de los ajustes, no entra nada y hay que volver a abrir el diálogo.
  - Cada entrada sigue a su origen: el importe, la fecha y el concepto se corrigen allí. Aquí se cambian la cuenta, la partida (menos a la de subvenciones), la actividad, las notas y los justificantes. No se borra a mano.
  - La cuenta sale de los ajustes, por forma de pago. Sin una elegida, va a la de los pendientes de clasificar y la fila lo dice.
  - Con el ejercicio cerrado sin aprobar, el cobro entra igual y el ejercicio queda desfasado: no se puede aprobar hasta reabrirlo y cerrarlo otra vez. Aprobado, no cambia: lo que haga falta se deshace y se vuelve a apuntar en el ejercicio abierto más antiguo.
  - Los que todavía no pueden entrar (sin ejercicio, con fecha futura, sin cuenta) se ven en la misma página con su motivo, y entran solos después.
  - Si el origen deja de tener un cobro sin avisar de que se anuló, la entrada se queda y se marca "Origen no disponible". Alguien decide si se conserva o se anula.
  - Todas las noches se compara el libro con los orígenes, por si algún aviso no llegó.
  - Quién pagó no se guarda: se pregunta al origen cada vez, y solo lo ve quien puede verlo allí.
- **Justificantes** de cada entrada (facturas, tiques, recibos): el fichero, un enlace `https` a otro sitio, o los dos, con número de documento, fecha de emisión y NIF del emisor. Se cambian también con el ejercicio cerrado o aprobado.
  - El fichero es un PDF, JPEG, PNG o WebP de 10 MB como máximo. A las fotos se les quitan los datos ocultos, como el sitio donde se hicieron. Se guardan 5 ficheros nuevos cada vez, y 20 justificantes por entrada.
  - Va al almacén privado de la plataforma, sin su nombre original. Lo entrega la web, solo a quien ve la tesorería y comprobándolo cada vez: no hay ninguna dirección que funcione fuera. Al descargarlo se llama como su entrada: el día, el concepto y el número de documento.
  - Quitar un fichero, cambiarlo por otro o borrar su justificante o su entrada lo borra para siempre, y pide confirmarlo. El historial dice qué tipo de fichero era y cuánto ocupaba.
  - En la biblioteca de medios solo se ve que es el justificante de una entrada, sin decir de cuál.
  - Si un cobro automático sale del libro porque espera a su ejercicio, sus justificantes esperan con él y vuelven a su entrada. Si su origen lo anula, se borran, y el historial de la entrada que tuvo lo dice. Con el ejercicio aprobado no se borran: se quedan con la entrada aprobada.
  - Mientras esperan se ven en *Cobros automáticos*, que dice cuántos guarda cada cobro. Se abren desde allí y se pueden borrar todos a la vez, con confirmación.
  - Mientras se impersona a otra persona los ficheros se pueden abrir, pero no se sube ni se borra ninguno.
  - La web nunca abre ni descarga los enlaces.
- **Actividades**, en *Asociación → Tesorería → Actividades*: unas jornadas, un torneo… Los ingresos y gastos del libro se asignan a una de forma optativa, y así se sabe cuánto cuesta cada una, en todos los ejercicios.
  - Se puede enlazar a un evento, un torneo o una mesa de la web. Solo se guarda cuál es: el título se lee al mostrarlo, para quien puede verlo.
  - Puede tener su propio presupuesto, para toda la actividad aunque dure más de un ejercicio. Lo fija quien gestiona la tesorería, sin pasar por la asamblea, y se compara con todo lo que ha habido.
  - Una actividad con entradas, presupuesto o subvenciones no se borra: se archiva, cuando todas sus subvenciones estén cerradas o denegadas. Archivada, no cambia ni se ofrece en entradas nuevas hasta que se recupera.
- **Subvenciones**, en *Asociación → Tesorería → Subvenciones*: las que se piden y se conceden, con su organismo, su convocatoria, la actividad que pagan, los importes, los plazos, la memoria de actuación y el estado (solicitada, concedida, justificada, cerrada o denegada).
  - Una entrada del libro se imputa a una o varias subvenciones, entera o en parte y sin pasar de su importe. Los cobros, desde la partida de subvenciones. Los gastos, como gasto o como reintegro de lo que sobró. Desde la ficha se imputan de una vez los gastos de la actividad.
  - La ficha dice lo cobrado, lo pendiente de cobro, lo aplicado, lo reintegrado y el remanente. El libro se filtra por subvención y encuentra los cobros sin imputar.
  - Con la subvención justificada ya no cambian sus gastos. Cerrada o denegada, no cambia nada. El estado se puede volver atrás para corregir.
  - Un contraasiento deshace también su parte de cada subvención: la propone en proporción y se puede cambiar.
  - La ficha avisa de lo que conviene mirar antes de justificar: plazo pasado o sin poner, más gasto imputado que lo concedido, la actividad recibe más de lo que cuesta (artículo 19.3 de la Ley 38/2003), gastos pagados fuera de plazo, facturas emitidas fuera del periodo de ejecución, gastos de otra actividad, datos o justificantes que faltan, justificantes sin su fichero (también en la entrada), premios de más de 250 €, subvenciones de 60.000 € o más y cobros de subvenciones sin imputar. No impide guardar nada.
  - Mientras dura la ejecución, lo que cuesta la actividad es lo que dice su presupuesto fijado, y sin presupuesto no se avisa. Al acabar, es lo gastado.
  - La cuenta justificativa simplificada (artículo 75.2 del Real Decreto 887/2006) se imprime o se guarda como PDF desde el navegador, y se descarga en Excel con una hoja por apartado: memoria, relación de todos los gastos de la actividad con lo imputado, desviaciones, otros ingresos y cobros con el remanente. No se guarda copia de lo que se presentó.
  - A 30 y a 7 días del fin del plazo de una subvención concedida, quien gestiona la tesorería recibe un aviso y un correo. Los manda la tarea programada `treasury:remind-grants`, una vez al día.
  - Con entradas de un ejercicio aprobado, su actividad ya no cambia. Los plazos, el importe concedido, la memoria, el estado y las notas sí.
- **Presupuestos** de cada ejercicio, en *Asociación → Tesorería → Presupuestos*: lo previsto por partida, frente a lo que dice el libro.
  - Se prepara como borrador: en blanco, desde la versión vigente o copiando el aprobado del ejercicio anterior. Aprobarlo pide la fecha de la asamblea y el acta, y desde entonces no cambia, tampoco los nombres de sus partidas. Para modificarlo se aprueba otra versión, y las anteriores se conservan. Vale siempre la última versión aprobada, por su número. Su asamblea puede ser anterior a la de la vigente, para corregir una fecha mal puesta, y el diálogo lo avisa.
  - Sin ninguno aprobado se ve lo que ha habido, sin compararlo con ceros. Una partida con movimientos que no estaba prevista sale como "Sin presupuestar".
  - Con el ejercicio cerrado o aprobado, su presupuesto no cambia.
  - El de un ejercicio y el de una actividad se exportan: en Excel, lo previsto frente a lo real y una hoja por cada versión. En CSV, solo la comparación.
- **Pendientes** de cobro y de pago, en *Asociación → Tesorería → Pendientes*: lo que un ejercicio deja por cobrar o por pagar cuando termina, con su partida y, si hace falta, su actividad y la subvención que lo paga. Ahí están también los de la apertura.
  - Al apuntar el cobro o el pago se dice qué pendiente salda, y así no cuenta otra vez en el ejercicio en que se cobra o se paga. Si es por menos, queda el resto pendiente o se da por saldado y cuenta la diferencia. Si es por más, cuenta lo que sobra.
  - Un cobro automático también puede saldar uno, y si cambia en su origen el pendiente se ajusta solo.
  - Al apuntar una línea del banco también se puede decir qué pendiente salda. Deshacer la línea lo deja abierto otra vez. Al apuntar varias a la vez no se salda ninguno.
  - Lo que ya no se va a cobrar o a pagar se da de baja en un ejercicio abierto, con su motivo y su partida, y se puede deshacer mientras ese ejercicio siga abierto.
- **Ejercicios** de doce meses, en *Asociación → Tesorería → Ejercicios*: abierto, cerrado sin aprobar y aprobado. El primero se abre con lo que tenía y debía la asociación (saldos de cada cuenta; préstamos, fianzas y fondos de terceros; pendientes de cobro y de pago), y el fondo social se calcula solo.
- **Cierre del ejercicio**, desde *Asociación → Tesorería → Ejercicios*: el resumen, el resultado por partidas y por líneas del modelo oficial, el balance, el presupuesto comparado con lo que ha habido, las actividades, las subvenciones y la memoria.
  - Con el ejercicio abierto se ve cómo quedarían las cuentas, con lo que conviene mirar antes: saldos sin comprobar el último día, líneas del banco sin resolver, cobros sin clasificar o sin apuntar, subvenciones sin imputar o con remanente, presupuesto sin aprobar… Nada de eso impide cerrar.
  - Se puede cerrar cuando ha pasado su último día y están aprobados los anteriores. Lo que se tiene menos lo que se debe se calcula aparte del resultado, y si no coinciden no se cierra.
  - Lo pendiente de cobro y de pago cuenta en el ejercicio que lo deja. De una subvención cuenta como ingreso lo que se ha gastado de ella, hasta lo concedido: lo cobrado de más es una deuda, y lo gastado que falta por cobrar, un derecho de cobro.
  - Al cerrar se guarda una copia de todo, con los nombres de ese día, y desde entonces solo se enseña esa copia. Hasta que la asamblea la apruebe se puede reabrir: se borra la copia y se conservan los pendientes y la memoria.
  - **Aprobar las cuentas** pide la fecha de la asamblea, el acta y marcar una casilla. Desde entonces nada del ejercicio cambia: un error se deshace con un contraasiento en el ejercicio abierto. Se siguen pudiendo cambiar los justificantes, el nombre de una partida o los datos de una subvención, sin que se muevan las cuentas aprobadas.
  - Si una subvención cambia después de cerrar, se avisa antes de aprobar y la diferencia cuenta en el ejercicio siguiente.
  - Cada ejercicio enseña con qué empieza: el balance que dejó el anterior.
  - La **hoja de las cuentas anuales** se imprime o se guarda como PDF desde el navegador, para firmarla, llevarla a la asamblea o publicarla: cuenta de resultados con las líneas del modelo oficial y sus partidas, balance, liquidación del presupuesto, actividades, subvenciones y memoria.
    - Dice siempre cómo están las cuentas. Con el ejercicio abierto, "Provisional" en todas las páginas y sin huecos para firmar. Si el libro ha cambiado después de cerrar, también lo dice y tampoco se firma.
    - No lleva conceptos de pendientes ni nombres de préstamos, fianzas o fondos: esas cantidades salen sumadas por apartado y año. La memoria y las actas salen tal como se escribieron.
    - Todo sale de la copia guardada al cerrar. Si no se puede leer, se dice y no se calcula nada en su lugar.
  - Las cuentas se exportan en Excel, con una hoja por apartado y otra con el detalle del balance, que sí lleva los conceptos y no es para publicar, y en CSV, solo con cifras.
- **Cuentas de tesorería** (cajas y bancos), en *Catálogos*, con su saldo y el último día en que se comprobó sin diferencia.
- **Comprobar saldo**, en cada cuenta: se escribe lo que hay de verdad al acabar un día (el efectivo contado o lo que da el banco) y se compara con el libro.
  - Se guarda quién la hizo, la nota y lo que decía el libro. No apunta nada: una diferencia se enseña y lleva a las entradas de esa cuenta.
  - Cuenta la diferencia con el libro de ahora. Si después se apunta la entrada que faltaba, la comprobación cuadra. Si cambia una anterior, deja de cuadrar. La de entonces se ve al lado cuando es otra.
  - De varias del mismo día vale la última. No se editan. Se borran solo con el ejercicio abierto, y queda qué decían, quién las hizo, quién las borró y cuándo.
- **Extractos** del banco, en *Asociación → Tesorería → Extractos*: se importa el fichero que da el banco y cada movimiento queda en una bandeja, aparte del libro. Nada de ella cuenta en los saldos.
  - Lee la Norma 43 (cuaderno 43 de la banca española), `.xlsx` y `.csv`, con 5000 movimientos y 5 MB como máximo. En una hoja se elige una vez por cuenta qué hay en cada columna, y se vuelve a preguntar si el banco cambia los títulos.
  - Antes de importar se ve qué entra y qué no. Un fichero con una sola fila que no se entiende, o que no cuadra con sus propios totales, no se importa.
  - Una línea ya importada no entra otra vez, aunque los extractos se solapen. Dos movimientos iguales del mismo día son dos. Si puede ser la misma contada de otra forma, entra con un aviso.
  - Cada línea se **empareja** con una entrada del libro, o con varias que suman lo mismo, o se **apunta** en el libro con su día, su importe y su cuenta. Lo que ya se apuntó de otra línea igual se propone. Se sugieren las entradas del mismo importe a 15 días como mucho, y al apuntar varias a la vez se dejan aparte las que pueden estar ya en el libro.
  - Una **cuota pagada por transferencia** casa sola con su cobro si no puede ser otra cosa: el mismo importe, 5 días como mucho y ninguna otra línea ni entrada que se le parezca. Se mira al importar y cada noche. Si alguien deshace la pareja, no se vuelve a hacer sola.
  - Un traspaso entre cuentas de la asociación es una sola entrada, que casa con una línea de cada extracto.
  - A una entrada emparejada no se le cambia el tipo, el importe ni la cuenta sin deshacer antes la pareja. Si se borra, o si su cuota cambia de importe, la línea vuelve a quedar por resolver.
  - El **saldo final** del banco se compara con el del libro ese día, y se guarda como una comprobación más de la cuenta. El libro enseña también las entradas que el banco no trae.
  - Lo que no hace falta apuntar se descarta con un motivo, y se puede recuperar. Una importación entera se deshace, con las entradas que se apuntaron desde ella, mientras nada de ella case con el libro en un ejercicio cerrado o aprobado.
  - Solo lo ve quien escribe en el libro. Quien lo consulta ve qué entradas casan con el banco, sin el texto. El fichero se borra al terminar, y los números de cuenta y de tarjeta se guardan tapados. Las líneas repetidas se reconocen con una huella hecha con la clave de la aplicación (`APP_KEY`): si cambia, los extractos ya importados vuelven a parecer nuevos. El texto de las líneas resueltas y la nota de las descartadas se borran la noche siguiente a aprobar su ejercicio. El de las que nadie resolvió, al aprobar el siguiente.
- **Partidas** (en qué se ingresa y se gasta), en *Catálogos*. Cada una va a una línea de la cuenta de resultados del plan de contabilidad de pequeñas y medianas entidades sin fines lucrativos (Resolución del ICAC de 26 de marzo de 2013). El módulo trae las habituales, y todas se pueden cambiar o borrar menos dos que usa por su cuenta: la de las cuotas y la de las subvenciones, que solo se renombran.
- **Datos personales**, para la copia de los datos de una persona y para borrar su cuenta:
  - De quien usa la tesorería se guarda quién hizo cada cosa. Su copia dice cuántas, de qué tipo y cuándo, sin lo que ponían, que puede hablar de otros. Al borrar su cuenta nada de las cuentas cambia: se lee el nombre que la web da a las cuentas borradas.
  - Los conceptos, las notas, los justificantes, el historial y las cuentas cerradas pueden nombrar a alguien. La web busca ahí el correo verificado de la persona. Si aparece, ni entrega ni borra esos textos: avisa de que alguien tiene que mirarlos.
  - **Los nombres no los busca sola.** Cada persona elige el suyo, y con la respuesta se podría averiguar qué dice la tesorería de otra. A todo el mundo se le dice lo mismo: que la tesorería puede nombrarle y que se lo pida a la administración. Quien atienda una petición tiene que buscar el nombre a mano, y si es una baja, antes de que se borre la cuenta: después la web ya no dice cómo se llamaba.
  - Tampoco mira dentro de los ficheros. Quién pagó una cuota lo responde el módulo de socios.
  - **Quitar un nombre**, en *Asociación → Tesorería → Quitar un nombre*, solo para la administración (`privacy.manage`): se busca un nombre, un correo o un NIF en todos los textos, también en el historial y en las cuentas cerradas y aprobadas, y se marca de cuáles se quita. En su lugar queda "[nombre retirado]", o "[…]" si no cabe: nunca se pierde otra parte del texto. Pide confirmarlo con una casilla y no se puede deshacer.
    - Se busca por palabras enteras y en el orden en que se escriben. Conviene probar también con los apellidos delante, como los pone el banco, y con un apodo. Se ven todos los que hay, por páginas, y se pueden filtrar por el sitio donde están.
    - Ninguna cifra cambia. Las cuentas cerradas o aprobadas dicen el día en que se les retiró un nombre, sin decir cuál, en la página, en la hoja impresa y en el Excel. El historial de cada cosa dice que se retiró un nombre, tampoco cuál. Las cuentas de tesorería, las partidas y los cobros que esperan no tienen historial.
    - Avisa de lo que conviene pensar antes, como un pendiente sin saldar o un préstamo sin devolver, y no lo impide. Si algún texto elegido ha cambiado mientras tanto, no se quita nada.
    - Si una subvención se llamaba así, se borran sus avisos y los correos guardados para el resumen diario, y el del plazo se vuelve a mandar sin el nombre. Quien la tenía silenciada tiene que silenciarla otra vez.
    - Los enlaces de los justificantes se cambian a mano en su entrada. No mira dentro de los ficheros, ni en lo que ya se imprimió o se descargó. El concepto de un cobro automático vuelve si su origen lo sigue diciendo.
  - El **historial** se borra solo cada noche, con el plazo de los registros internos de *Configuración → Privacidad*. Lo que ha pasado desde la última aprobación de cuentas se conserva siempre. Mientras no haya cuentas aprobadas, el plazo esté quitado o no se pueda leer, no se borra nada.
- **Historial de la apertura**: quién la guardó o corrigió, cuándo y qué cambió.
- **Escritorio** del panel, con dos piezas que solo ve quien puede ver la tesorería (`treasury.view_any`). Cada una se quita o se ordena en *Configuración → Escritorio*.
  - **Saldos de tesorería**: lo que hay en cada cuenta y en total, y el último día en que se comprobó sin diferencia. Si la última comprobación no cuadra, dice en su lugar la diferencia y su día. Una cuenta desactivada, y la de los cobros sin clasificar, solo salen si tienen algo. Aparece al abrir el primer ejercicio.
  - **Subvenciones por justificar**: las concedidas a las que les quedan 30 días o menos de plazo, y las que lo han pasado, de las que ya no llega ningún aviso. Si no hay ninguna al cargar el escritorio, no aparece.
- **Ayuda** en el panel, en la categoría *Asociación*: ocho guías, una por tarea, que se abren desde cada página. La de los extractos es para quien escribe en el libro, y la de quitar un nombre, para la administración.
- **Ajustes**, en *Configuración → Tesorería*: el mes en que empieza el ejercicio y la cuenta a la que va cada forma de pago.

Ningún rol recibe los permisos solo: `treasury.view_any` (ver, exportar e imprimir), `treasury.manage` (apuntar en el libro, comprobar saldos, importar extractos, abrir ejercicios, actividades, subvenciones, borradores de los presupuestos, cuentas, partidas y ajustes) y `treasury.close` (cerrar, reabrir y aprobar ejercicios, y aprobar sus presupuestos) se dan desde el editor de roles.

En desarrollo: el trabajo se sigue en las issues de este repositorio.
