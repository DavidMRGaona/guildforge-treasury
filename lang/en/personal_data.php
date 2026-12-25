<?php

declare(strict_types=1);

return [
    'actions' => [
        'label' => 'What you have done in the treasury',
        'category' => 'Entries, closings and other actions made in the treasury',
        'purpose' => 'Knowing who did each thing in the accounts of the association',
        'year' => 'In :year',
        'no_date' => 'No date',
        'kinds' => [
            'entries_added' => 'Entries added to the ledger',
            'pendings_given_up' => 'Pending items written off',
            'years_opened' => 'Fiscal years opened',
            'budgets_decided' => 'Budgets approved or set',
            'balances_checked' => 'Balance checks',
            'deleted_checks' => 'Balance checks that were deleted later',
            'years_closed' => 'Fiscal years closed',
            'years_approved' => 'Annual accounts approved',
            'payments_activated' => 'Automatic payment sources turned on',
            'statements_imported' => 'Bank statements imported',
            'lines_discarded' => 'Bank lines discarded',
            'lines_matched' => 'Bank lines matched or added',
            'changes_made' => 'Changes in the history',
        ],
    ],

    'names' => [
        'label' => 'Treasury texts that may name you',
        'category' => 'Names in concepts, notes, vouchers and accounts',
        'purpose' => 'Keeping the accounts of the association. The site only looks for your verified email here. If a text or a voucher holds your name or other details of yours, it cannot recognise them. Ask the administration to look at it',
        'record' => 'Treasury texts',
        'your_name' => 'Your name',
        'by_name' => 'The treasury may name you in concepts, notes or vouchers. The site does not check it, because two people may have the same name. If you want to know, or your name to be removed, ask the administration.',
        'notice' => 'Notice',
        'copy' => 'There are texts with your email. The site cannot tell whether they are only about you, so they are not included. Ask the administration to look at them.',
        'erasure' => 'There are treasury texts with the email of this account. The site cannot tell whether they are only about the same person, so it does not change them on its own. The administration looks at them and removes what it should on the "Remove a name" page of the Treasury. The date is the last day to answer.',
    ],
];
