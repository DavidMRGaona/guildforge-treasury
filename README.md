# Tesorería

Tesorería de la asociación en la plataforma GuildForge: libro de caja y bancos, presupuesto del ejercicio y de cada actividad, subvenciones con su justificación, importación de extractos bancarios y cuentas anuales que se presentan a la asamblea.

Ayuda a cumplir la obligación de llevar una contabilidad que refleje la imagen fiel del patrimonio, del resultado y de la situación financiera de la asociación, y de someter las cuentas a la aprobación anual de la asamblea (artículo 14 de la Ley Orgánica 1/2002, reguladora del Derecho de Asociación). El cierre sigue el formato del modelo para microentidades del plan de contabilidad de entidades sin fines lucrativos.

## Qué hace

- **Ejercicios** de doce meses, en *Asociación → Tesorería*: abierto, cerrado sin aprobar y aprobado. El primero se abre con lo que tenía y debía la asociación (saldos de cada cuenta; préstamos, fianzas y fondos de terceros; pendientes de cobro y de pago), y el fondo social se calcula solo. Por ahora se abren; cerrarlos y aprobarlos llegará con las cuentas anuales.
- **Cuentas de tesorería** (cajas y bancos), en *Catálogos*.
- **Partidas** (en qué se ingresa y se gasta), en *Catálogos*. Cada una va a una línea de la cuenta de resultados del plan de contabilidad de pequeñas y medianas entidades sin fines lucrativos (Resolución del ICAC de 26 de marzo de 2013). El módulo trae las habituales, y todas se pueden cambiar o borrar menos dos que usa por su cuenta: la de las cuotas y la de las subvenciones, que solo se renombran.
- **Historial de la apertura**: quién la guardó o corrigió, cuándo y qué cambió.
- **Ajustes**, en *Configuración → Tesorería*: el mes en que empieza el ejercicio y la cuenta a la que va cada forma de pago.

Ningún rol recibe los permisos solo: `treasury.view_any` (ver), `treasury.manage` (abrir ejercicios, cuentas, partidas y ajustes) y `treasury.close` (cerrar, reabrir y aprobar) se dan desde el editor de roles.

En desarrollo: el trabajo se sigue en las issues de este repositorio.
