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
        'purpose' => 'Keeping the accounts of the association. The site only recognises your full name and your email. If a text names you some other way, or a voucher holds your details, tell the association',
        'record' => 'Texts to be reviewed',
        'where' => 'Where',
        'notice' => 'Notice',
        'copy' => 'There are texts with your full name or your email. The site cannot tell whether they are about you or about somebody else with the same name, so they are not included. Ask the association to look at them.',
        'erasure' => 'There are texts with the full name or the email of this account: :places. The site cannot tell whether they are about this person, so it does not change them. The administration can look at them and remove the name in Association → Treasury → Remove a name. It is better to do it before deleting the account, because afterwards the site no longer knows which name to look for. The date is the last day to answer.',
        'place' => ':area (:count)',
    ],

    'areas' => [
        'catalogue' => 'accounts and categories',
        'activities' => 'activities',
        'ledger' => 'ledger entries',
        'vouchers' => 'vouchers',
        'pendings' => 'pending items',
        'budgets' => 'budgets',
        'checks' => 'balance checks',
        'grants' => 'grants',
        'closings' => 'year closings',
        'statements' => 'bank statements',
        'history' => 'change history',
    ],
];
