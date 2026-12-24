<?php

declare(strict_types=1);

return [
    'actions' => [
        'label' => 'Lo que has hecho en la tesorería',
        'category' => 'Entradas, cierres y otras acciones hechas en la tesorería',
        'purpose' => 'Saber quién hizo cada cosa en las cuentas de la asociación',
        'year' => 'En :year',
        'no_date' => 'Sin fecha',
        'kinds' => [
            'entries_added' => 'Entradas apuntadas en el libro',
            'pendings_given_up' => 'Pendientes dados de baja',
            'years_opened' => 'Ejercicios abiertos',
            'budgets_decided' => 'Presupuestos aprobados o fijados',
            'balances_checked' => 'Comprobaciones de saldo',
            'deleted_checks' => 'Comprobaciones de saldo que después se borraron',
            'years_closed' => 'Ejercicios cerrados',
            'years_approved' => 'Cuentas aprobadas',
            'payments_activated' => 'Orígenes de cobros automáticos activados',
            'statements_imported' => 'Extractos del banco importados',
            'lines_discarded' => 'Líneas del banco descartadas',
            'lines_matched' => 'Líneas del banco emparejadas o apuntadas',
            'changes_made' => 'Cambios anotados en el historial',
        ],
    ],

    'names' => [
        'label' => 'Textos de la tesorería que pueden nombrarte',
        'category' => 'Nombres en conceptos, notas, justificantes y cuentas',
        'purpose' => 'Llevar las cuentas de la asociación. La web solo reconoce tu nombre completo y tu correo. Si un texto te nombra de otra forma, o un justificante lleva tus datos, díselo a la asociación',
        'record' => 'Textos por revisar',
        'where' => 'Dónde',
        'notice' => 'Aviso',
        'copy' => 'Hay textos con tu nombre completo o tu correo. La web no puede saber si hablan de ti o de otra persona que se llama igual, así que no los incluye. Pide a la asociación que los mire.',
        'erasure' => 'Hay textos con el nombre completo o el correo de esta cuenta: :places. La web no puede saber si hablan de esta persona, así que no los cambia. La administración puede mirarlos y quitar el nombre en Asociación → Tesorería → Quitar un nombre. Conviene hacerlo antes de borrar la cuenta, porque después la web ya no sabe qué nombre buscar. La fecha es la que hay para contestar.',
        'place' => ':area (:count)',
    ],

    'areas' => [
        'catalogue' => 'cuentas y partidas',
        'activities' => 'actividades',
        'ledger' => 'entradas del libro',
        'vouchers' => 'justificantes',
        'pendings' => 'pendientes',
        'budgets' => 'presupuestos',
        'checks' => 'comprobaciones de saldo',
        'grants' => 'subvenciones',
        'closings' => 'cierres de ejercicio',
        'statements' => 'extractos del banco',
        'history' => 'historial de cambios',
    ],
];
