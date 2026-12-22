<?php

declare(strict_types=1);

return [
    'title' => 'Tesorería',

    'permissions' => [
        'view_any' => 'Ver la tesorería',
        'view_any_description' => 'Consultar los ejercicios, las cuentas y lo que se apunte en ellos, y exportarlo e imprimirlo.',
        'manage' => 'Gestionar la tesorería',
        'manage_description' => 'Abrir ejercicios con sus saldos iniciales y gestionar las cuentas y partidas de tesorería y los ajustes.',
        'close' => 'Cerrar y aprobar ejercicios',
        'close_description' => 'Cerrar un ejercicio, reabrirlo mientras no esté aprobado y marcarlo como aprobado en asamblea.',
    ],

    'common' => [
        'money' => ':amount €',
        'decimal_separator' => ',',
        'thousands_separator' => '.',
        'period' => 'Del :from al :to',
        'nobody' => 'Sin autor registrado',
        'nameless' => 'Cuenta sin nombre público',
        'updated_at' => 'Última modificación',
        'delete_confirmation' => 'Entiendo que no se puede deshacer',
    ],

    'validation' => [
        'amount' => 'Escribe un importe en euros con dos decimales como máximo, por ejemplo 1234,56.',
        'amount_positive' => 'Escribe un importe mayor que cero.',
        'blank' => 'Escribe un texto.',
        'not_saved' => 'No se ha guardado: algún dato no es válido. Revísalo y vuelve a intentarlo.',
    ],

    'months' => [
        1 => 'Enero',
        2 => 'Febrero',
        3 => 'Marzo',
        4 => 'Abril',
        5 => 'Mayo',
        6 => 'Junio',
        7 => 'Julio',
        8 => 'Agosto',
        9 => 'Septiembre',
        10 => 'Octubre',
        11 => 'Noviembre',
        12 => 'Diciembre',
    ],

    'years' => [
        'navigation' => 'Tesorería',
        'model' => [
            'singular' => 'ejercicio',
            'plural' => 'ejercicios',
        ],
        'title' => 'Ejercicios',
        'view_title' => 'Ejercicio :label',
        'empty' => [
            'heading' => 'Todavía no hay ejercicios',
            'description' => 'Crea antes las cuentas de tesorería y abre el primer ejercicio con lo que tenía y debía la asociación ese día.',
        ],
        'fields' => [
            'label' => 'Ejercicio',
            'period' => 'Periodo',
            'status' => 'Estado',
            'opened_by' => 'Abierto por',
        ],
        'statuses' => [
            'open' => 'Abierto',
            'closed' => 'Cerrado sin aprobar',
            'approved' => 'Aprobado',
        ],
        'sections' => [
            'year' => 'Ejercicio',
            'later' => 'Saldos iniciales',
            'later_description' => 'Este ejercicio empieza con lo que dejó el anterior.',
        ],
        'open_first' => [
            'label' => 'Abrir el primer ejercicio',
            'submit' => 'Abrir el ejercicio',
            'done' => 'Primer ejercicio abierto',
            'accounts_first' => 'Crea antes las cuentas de tesorería',
            'accounts_first_body' => 'El primer ejercicio pide lo que había en cada una: caja, banco…',
        ],
        'open_next' => [
            'label' => 'Abrir el ejercicio siguiente',
            'heading' => '¿Abrir el ejercicio :label?',
            'description' => 'Irá del :from al :to. El anterior puede seguir abierto o esperando a la asamblea.',
            'submit' => 'Abrir',
            'done' => 'Ejercicio :label abierto',
        ],
        'delete' => [
            'heading' => '¿Eliminar el ejercicio :label?',
            'description' => 'Solo para un ejercicio abierto por error.',
            'description_first' => 'Solo para un ejercicio abierto por error. Se borrará también su apertura: los saldos iniciales, lo que quedaba de los préstamos, fianzas y fondos de terceros, y los pendientes de cobro y pago. Las partidas siguen en Catálogos → Partidas de tesorería.',
            'done' => 'Ejercicio eliminado',
        ],
        'refusals' => [
            'already_started' => 'Ya hay un primer ejercicio abierto.',
            'not_started' => 'Todavía no hay ningún ejercicio.',
            'start_not_offered' => 'El ejercicio no puede empezar ese día. Recarga la página: puede que haya cambiado el mes de inicio en los ajustes.',
            'last_not_under_way' => 'El último ejercicio aún no ha empezado.',
            'earlier_not_approved' => 'Antes hay que aprobar los ejercicios anteriores.',
            'not_open' => 'El ejercicio ya no está abierto.',
            'not_closed' => 'El ejercicio no está cerrado y pendiente de aprobar.',
            'approved' => 'El ejercicio está aprobado y ya no cambia.',
            'not_last' => 'Solo se puede eliminar el último ejercicio.',
        ],
    ],

    'opening' => [
        'title' => 'Apertura del ejercicio :label',
        'edit' => 'Corregir la apertura',
        'saved' => 'Apertura guardada',
        'sections' => [
            'start' => 'Ejercicio',
            'balances' => 'Saldos iniciales',
            'balances_description' => 'Lo que había en cada cuenta al empezar el primer día. Escribe 0 si no había nada; un banco en descubierto va con un menos delante.',
            'equity' => 'Préstamos, fianzas y fondos de terceros',
            'equity_description' => 'Opcional: los que seguían vivos ese día, con lo que quedaba por devolver, recuperar o entregar. Al quitar uno de aquí, su partida sigue en Catálogos → Partidas de tesorería.',
            'pendings' => 'Pendientes de cobro y de pago',
            'pendings_description' => 'Opcional: lo que quedaba por cobrar o por pagar de antes. No contará como ingreso ni gasto cuando se cobre o se pague.',
            'fund' => 'Fondo social inicial',
            'fund_description' => 'Lo que se tiene menos lo que se debe. Se calcula solo.',
        ],
        'fields' => [
            'starts_on' => 'Año',
            'kind' => 'Tipo',
            'name' => 'Nombre',
            'left' => 'Queda',
            'direction' => 'Tipo',
            'concept' => 'Concepto',
            'amount' => 'Importe',
            'assets' => 'Se tiene',
            'debts' => 'Se debe',
            'social_fund' => 'Fondo social',
        ],
        'helpers' => [
            'starts_on' => 'Son doce meses seguidos. El mes de inicio se elige en Configuración → Tesorería, antes de abrir el primero.',
            'name' => 'Por ejemplo, «Préstamo de la federación» o «Fianza del local». No escribas nombres de personas: el historial los guarda.',
            'concept' => 'No escribas nombres de personas: el historial los guarda.',
        ],
        'kinds' => [
            'loan' => 'Préstamo por devolver',
            'deposit' => 'Fianza por recuperar',
            'third_party' => 'Fondos de terceros por entregar',
        ],
        'directions' => [
            'receivable' => 'Por cobrar',
            'payable' => 'Por pagar',
        ],
        'add_equity' => 'Añadir préstamo, fianza o fondo',
        'add_pending' => 'Añadir pendiente',
        'fund_unknown' => 'Completa los importes para calcularlo',
        'refusals' => [
            'no_accounts' => 'Crea antes las cuentas de tesorería.',
            'balance_missing' => 'Falta el saldo de alguna cuenta. Recarga la página: puede que se haya añadido una.',
            'account_unknown' => 'Alguna cuenta ya no existe o no está activa. Recarga la página.',
            'cash_overdrawn' => 'Una caja no puede empezar en negativo.',
            'category_inactive' => 'Ya hay una partida de ese tipo y nombre, pero está desactivada. Actívala antes en Catálogos → Partidas de tesorería, o usa otro nombre.',
            'name_taken' => 'Hay dos con el mismo nombre, o ya existe una partida que se llama así.',
            'changed_meanwhile' => 'Alguien ha cambiado la apertura mientras tenías la página abierta y no se ha guardado nada. Recárgala para ver cómo está.',
        ],
    ],

    'accounts' => [
        'navigation' => 'Cuentas de tesorería',
        'model' => [
            'singular' => 'cuenta de tesorería',
            'plural' => 'cuentas de tesorería',
        ],
        'fields' => [
            'name' => 'Nombre',
            'type' => 'Tipo',
            'iban' => 'IBAN',
            'is_active' => 'Activa',
        ],
        'types' => [
            'cash' => 'Caja',
            'bank' => 'Banco',
        ],
        'helpers' => [
            'iban' => 'Opcional y solo para consultarlo. En las listas se ven las cuatro últimas cifras.',
            'is_active' => 'Una cuenta que ya no se usa se desactiva: conserva su historia y deja de ofrecerse.',
        ],
        'validation' => [
            'iban' => 'No es un IBAN válido. Repasa las cifras.',
        ],
        'refusals' => [
            'name_taken' => 'Ya hay otra cuenta con este nombre.',
            'has_opening_balance' => 'No se puede borrar: el primer ejercicio se abrió con dinero en ella. Desactívala.',
            'in_settings' => 'Se usa en Configuración → Tesorería. Elige antes otra cuenta allí.',
            'opening_overdrawn' => 'El primer ejercicio se abrió con esta cuenta en negativo, y una caja no puede estarlo.',
            'changed_meanwhile' => 'Alguien ha cambiado la cuenta mientras tenías la página abierta y no se ha guardado nada. Recárgala para ver cómo está.',
        ],
        'gone' => 'La cuenta ya no existe: alguien la ha borrado.',
        'delete_description' => 'La cuenta se borrará para siempre.',
    ],

    'categories' => [
        'navigation' => 'Partidas de tesorería',
        'model' => [
            'singular' => 'partida de tesorería',
            'plural' => 'partidas de tesorería',
        ],
        'fields' => [
            'name' => 'Nombre',
            'type' => 'Tipo',
            'model_line' => 'Línea de las cuentas anuales',
            'equity_kind' => 'Qué es',
            'is_prize' => 'Premios',
            'is_active' => 'Activa',
        ],
        'types' => [
            'income' => 'Ingreso',
            'expense' => 'Gasto',
            'equity' => 'Patrimonio',
        ],
        'equity_kinds' => [
            'loan' => 'Préstamo recibido',
            'deposit' => 'Fianza entregada',
            'third_party' => 'Fondos de terceros',
        ],
        // Named as in the income statement of the Resolution of 26 March 2013 (BOE-A-2013-3736)
        'lines' => [
            'membership_fees' => 'Cuotas de asociados y afiliados',
            'user_contributions' => 'Aportaciones de usuarios',
            'sponsorship' => 'Ingresos de promociones, patrocinadores y colaboraciones',
            'grants_and_donations' => 'Subvenciones, donaciones y legados imputados al excedente del ejercicio',
            'recovered_aid' => 'Reintegro de ayudas y asignaciones',
            'trading' => 'Ventas y otros ingresos de la actividad mercantil',
            'monetary_aid' => 'Ayudas monetarias',
            'non_monetary_aid' => 'Ayudas no monetarias',
            'collaboration_and_board' => 'Gastos por colaboraciones y del órgano de gobierno',
            'repaid_grants' => 'Reintegro de subvenciones, donaciones y legados',
            'supplies' => 'Aprovisionamientos',
            'other_income' => 'Otros ingresos de la actividad',
            'staff' => 'Gastos de personal',
            'other_costs' => 'Otros gastos de la actividad',
            'asset_disposals' => 'Deterioro y resultado por enajenaciones del inmovilizado',
            'exceptional' => 'Otros resultados (excepcionales, como multas o siniestros)',
            'financial_income' => 'Ingresos financieros',
            'financial_costs' => 'Gastos financieros',
            'profit_tax' => 'Impuestos sobre beneficios',
        ],
        'helpers' => [
            'model_line' => 'Dónde saldrá en las cuentas que se presentan a la asamblea, según el modelo oficial para entidades sin fines lucrativos.',
            'is_prize' => 'Al apuntar un premio de más de 300 € se avisará de la retención del IRPF.',
            'is_active' => 'Una partida que ya no se usa se desactiva: conserva su historia y deja de ofrecerse.',
        ],
        'fixed' => [
            'reserved' => 'La tesorería usa esta partida por su cuenta: solo se le puede cambiar el nombre.',
            'in_opening' => 'El primer ejercicio se abrió con ella: el tipo se cambia en la apertura.',
        ],
        'refusals' => [
            'name_taken' => 'Ya hay otra partida con este nombre.',
            'reserved' => 'La tesorería usa esta partida por su cuenta: solo se le puede cambiar el nombre.',
            'in_opening' => 'El primer ejercicio se abrió con esta partida: no se puede borrar, y su tipo se cambia en la apertura.',
            'changed_meanwhile' => 'Alguien ha cambiado la partida mientras tenías la página abierta y no se ha guardado nada. Recárgala para ver cómo está.',
        ],
        'gone' => 'La partida ya no existe: alguien la ha borrado.',
        'delete_description' => 'La partida se borrará para siempre.',
    ],

    'history' => [
        'opening' => 'Historial de la apertura',
        'close' => 'Cerrar',
        'by' => ':who · :when',
        'change' => ':field: :from → :to',
        'nothing' => 'nada',
        'actions' => [
            'opening' => [
                'created' => 'Apertura guardada por primera vez',
                'updated' => 'Apertura corregida',
                'deleted' => 'Ejercicio eliminado con su apertura',
            ],
        ],
        'fields' => [
            'balance' => 'Saldo inicial de «:name»',
            'equity_name' => 'Nombre de «:name»',
            'equity_kind' => 'Tipo de «:name»',
            'equity_amount' => 'Lo que quedaba de «:name»',
            'pending_concept' => 'Concepto del pendiente «:name»',
            'pending_direction' => 'Tipo del pendiente «:name»',
            'pending_amount' => 'Importe del pendiente «:name»',
        ],
    ],

    'settings' => [
        'navigation' => 'Tesorería',
        'title' => 'Ajustes de tesorería',
        'saved' => 'Ajustes guardados',
        'sections' => [
            'year' => 'Ejercicio',
            'payments' => 'Cuentas de los cobros automáticos',
            'payments_description' => 'A qué cuenta va cada cobro que llega de otro módulo, como las cuotas de socios.',
        ],
        'fields' => [
            'fiscal_year_start_month' => 'Mes de inicio del ejercicio',
            'cash' => 'Efectivo',
            'transfer' => 'Transferencia',
            'card' => 'Tarjeta',
            'unclassified_account' => 'Pendiente de clasificar',
        ],
        'helpers' => [
            'fiscal_year_start_month' => 'Enero, o el que fijen los estatutos. No se podrá cambiar cuando haya algún ejercicio.',
            'fiscal_year_start_month_fixed' => 'No se puede cambiar porque ya hay ejercicios.',
            'unclassified_account' => 'Una cuenta solo para esto: recibe los cobros con otra forma de pago, o con una sin cuenta elegida, hasta que se revisen.',
        ],
        'placeholder' => 'Sin elegir',
        'refusals' => [
            'start_month_fixed' => 'El mes de inicio ya no se puede cambiar: hay ejercicios.',
            'unclassified_account_shared' => 'Elige una cuenta que no sea la de ninguna forma de pago.',
            'account_unavailable' => 'Alguna cuenta elegida ya no existe o no está activa. Recarga la página.',
            'changed_meanwhile' => 'Alguien ha cambiado los ajustes mientras tenías la página abierta y no se ha guardado nada. Recárgala para ver cómo están.',
        ],
    ],
];
