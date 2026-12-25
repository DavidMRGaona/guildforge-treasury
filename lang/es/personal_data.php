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
        'purpose' => 'Llevar las cuentas de la asociación. La web solo busca aquí tu correo verificado. Si un texto o un justificante lleva tu nombre u otros datos tuyos, no puede reconocerlos. Pide a la administración que lo mire',
        'record' => 'Textos de la tesorería',
        'your_name' => 'Tu nombre',
        'by_name' => 'La tesorería puede nombrarte en conceptos, notas o justificantes. La web no lo comprueba, porque puede haber dos personas con el mismo nombre. Si quieres saberlo o que se quite tu nombre, pídeselo a la administración.',
        'notice' => 'Aviso',
        'copy' => 'Hay textos con tu correo. La web no puede saber si hablan solo de ti, así que no los incluye. Pide a la administración que los mire.',
        'erasure' => 'Hay textos de la tesorería con el correo de esta cuenta. La web no puede saber si hablan solo de la misma persona, así que no los cambia sola. La administración los mira y quita lo que corresponda en la página "Quitar un nombre" de Tesorería. La fecha es la que hay para contestar.',
    ],
];
