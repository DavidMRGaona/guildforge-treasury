<?php

declare(strict_types=1);

return [
    'title' => 'Treasury',

    'permissions' => [
        'view_any' => 'See the treasury',
        'view_any_description' => 'Look at the fiscal years, the accounts and what is entered in them, and export and print it.',
        'manage' => 'Manage the treasury',
        'manage_description' => 'Open fiscal years with their opening balances, and manage the treasury accounts, the categories and the settings.',
        'close' => 'Close and approve fiscal years',
        'close_description' => 'Close a fiscal year, reopen it while it is not approved and mark it as approved by the general assembly.',
    ],

    'common' => [
        'money' => ':amount €',
        'decimal_separator' => '.',
        'thousands_separator' => ',',
        'period' => 'From :from to :to',
        'nobody' => 'No author on record',
        'nameless' => 'Account without a public name',
        'updated_at' => 'Last changed',
        'delete_confirmation' => 'I understand this cannot be undone',
    ],

    'validation' => [
        'amount' => 'Write an amount in euros with two decimals at most, for example 1234.56.',
        'amount_positive' => 'Write an amount above zero.',
        'blank' => 'Write some text.',
        'not_saved' => 'Nothing was saved: something is not valid. Check it and try again.',
    ],

    'months' => [
        1 => 'January',
        2 => 'February',
        3 => 'March',
        4 => 'April',
        5 => 'May',
        6 => 'June',
        7 => 'July',
        8 => 'August',
        9 => 'September',
        10 => 'October',
        11 => 'November',
        12 => 'December',
    ],

    'years' => [
        'navigation' => 'Treasury',
        'model' => [
            'singular' => 'fiscal year',
            'plural' => 'fiscal years',
        ],
        'title' => 'Fiscal years',
        'view_title' => 'Fiscal year :label',
        'empty' => [
            'heading' => 'There are no fiscal years yet',
            'description' => 'Add the treasury accounts first, and open the first fiscal year with what the association had and owed that day.',
        ],
        'fields' => [
            'label' => 'Fiscal year',
            'period' => 'Period',
            'status' => 'Status',
            'opened_by' => 'Opened by',
        ],
        'statuses' => [
            'open' => 'Open',
            'closed' => 'Closed, not approved',
            'approved' => 'Approved',
        ],
        'sections' => [
            'year' => 'Fiscal year',
            'later' => 'Opening balances',
            'later_description' => 'This fiscal year starts with what the previous one left.',
        ],
        'open_first' => [
            'label' => 'Open the first fiscal year',
            'submit' => 'Open the fiscal year',
            'done' => 'First fiscal year opened',
            'accounts_first' => 'Add the treasury accounts first',
            'accounts_first_body' => 'The first fiscal year asks what there was in each one: cash box, bank…',
        ],
        'open_next' => [
            'label' => 'Open the next fiscal year',
            'heading' => 'Open the fiscal year :label?',
            'description' => 'It goes from :from to :to. The previous one may still be open or waiting for the general assembly.',
            'submit' => 'Open',
            'done' => 'Fiscal year :label opened',
        ],
        'delete' => [
            'heading' => 'Delete the fiscal year :label?',
            'description' => 'Only for a fiscal year opened by mistake.',
            'description_first' => 'Only for a fiscal year opened by mistake. Its opening goes too: the opening balances, what was left of the loans, deposits and money held for others, and what was pending. The categories stay in Catalogues → Treasury categories.',
            'done' => 'Fiscal year deleted',
        ],
        'refusals' => [
            'already_started' => 'There is already a first fiscal year.',
            'not_started' => 'There is no fiscal year yet.',
            'start_not_offered' => 'The fiscal year cannot start on that day. Reload the page: the starting month may have changed in the settings.',
            'last_not_under_way' => 'The last fiscal year has not started yet.',
            'earlier_not_approved' => 'The earlier fiscal years have to be approved first.',
            'not_open' => 'The fiscal year is not open any more.',
            'not_closed' => 'The fiscal year is not closed and waiting for approval.',
            'approved' => 'The fiscal year is approved and does not change any more.',
            'not_last' => 'Only the last fiscal year can be deleted.',
        ],
    ],

    'opening' => [
        'title' => 'Opening of the fiscal year :label',
        'edit' => 'Correct the opening',
        'saved' => 'Opening saved',
        'sections' => [
            'start' => 'Fiscal year',
            'balances' => 'Opening balances',
            'balances_description' => 'What there was in each account when the first day started. Write 0 when there was nothing; an overdrawn bank account takes a minus in front.',
            'equity' => 'Loans, deposits and money held for others',
            'equity_description' => 'Optional: those still alive that day, with what was left to pay back, recover or hand over. When one is taken out of here, its category stays in Catalogues → Treasury categories.',
            'pendings' => 'To be collected and paid',
            'pendings_description' => 'Optional: what was still to be collected or paid from before. It will not count as income or expense when it is.',
            'fund' => 'Opening social fund',
            'fund_description' => 'What there is less what is owed. It works itself out.',
        ],
        'fields' => [
            'starts_on' => 'Year',
            'kind' => 'Kind',
            'name' => 'Name',
            'left' => 'Left',
            'direction' => 'Kind',
            'concept' => 'Concept',
            'amount' => 'Amount',
            'assets' => 'There is',
            'debts' => 'Owed',
            'social_fund' => 'Social fund',
        ],
        'helpers' => [
            'starts_on' => 'Twelve months in a row. The starting month is chosen in Settings → Treasury, before opening the first one.',
            'name' => 'For example, “Loan from the federation” or “Deposit for the premises”. Do not write names of people: the history keeps them.',
            'concept' => 'Do not write names of people: the history keeps them.',
        ],
        'kinds' => [
            'loan' => 'Loan to pay back',
            'deposit' => 'Deposit to recover',
            'third_party' => 'Money of others to hand over',
        ],
        'directions' => [
            'receivable' => 'To be collected',
            'payable' => 'To be paid',
        ],
        'add_equity' => 'Add a loan, a deposit or a fund',
        'add_pending' => 'Add something pending',
        'fund_unknown' => 'Fill in the amounts to work it out',
        'refusals' => [
            'no_accounts' => 'Add the treasury accounts first.',
            'balance_missing' => 'The balance of an account is missing. Reload the page: one may have been added.',
            'account_unknown' => 'An account does not exist or is not active any more. Reload the page.',
            'cash_overdrawn' => 'A cash box cannot start below zero.',
            'category_inactive' => 'There is already a category of that kind and name, but it is switched off. Switch it on first in Catalogues → Treasury categories, or use another name.',
            'name_taken' => 'Two of them have the same name, or there is already a category called that.',
            'changed_meanwhile' => 'Somebody changed the opening while you had the page open and nothing was saved. Reload it to see how it is now.',
        ],
    ],

    'accounts' => [
        'navigation' => 'Treasury accounts',
        'model' => [
            'singular' => 'treasury account',
            'plural' => 'treasury accounts',
        ],
        'fields' => [
            'name' => 'Name',
            'type' => 'Kind',
            'iban' => 'IBAN',
            'is_active' => 'Active',
        ],
        'types' => [
            'cash' => 'Cash box',
            'bank' => 'Bank',
        ],
        'helpers' => [
            'iban' => 'Optional, only to look it up. Lists show its last four digits.',
            'is_active' => 'An account no longer used is switched off: it keeps its history and is not offered any more.',
        ],
        'validation' => [
            'iban' => 'It is not a valid IBAN. Check the digits.',
        ],
        'refusals' => [
            'name_taken' => 'There is another account with this name.',
            'has_opening_balance' => 'It cannot be deleted: the first fiscal year opened with money in it. Switch it off.',
            'in_settings' => 'It is used in Settings → Treasury. Choose another account there first.',
            'opening_overdrawn' => 'The first fiscal year opened with this account below zero, and a cash box cannot be.',
            'changed_meanwhile' => 'Somebody changed the account while you had the page open and nothing was saved. Reload it to see how it is now.',
        ],
        'gone' => 'The account is no longer there: somebody has deleted it.',
        'delete_description' => 'The account will be deleted for good.',
    ],

    'categories' => [
        'navigation' => 'Treasury categories',
        'model' => [
            'singular' => 'treasury category',
            'plural' => 'treasury categories',
        ],
        'fields' => [
            'name' => 'Name',
            'type' => 'Kind',
            'model_line' => 'Line of the annual accounts',
            'equity_kind' => 'What it is',
            'is_prize' => 'Prizes',
            'is_active' => 'Active',
        ],
        'types' => [
            'income' => 'Income',
            'expense' => 'Expense',
            'equity' => 'Equity',
        ],
        'equity_kinds' => [
            'loan' => 'Loan received',
            'deposit' => 'Deposit given',
            'third_party' => 'Money held for others',
        ],
        // The income statement of the Resolution of 26 March 2013 (BOE-A-2013-3736), translated
        'lines' => [
            'membership_fees' => 'Fees of members and affiliates',
            'user_contributions' => 'Contributions of users',
            'sponsorship' => 'Income from promotions, sponsors and collaborations',
            'grants_and_donations' => 'Grants, donations and bequests taken to the surplus of the year',
            'recovered_aid' => 'Aid and allowances paid back',
            'trading' => 'Sales and other trading income',
            'monetary_aid' => 'Monetary aid',
            'non_monetary_aid' => 'Non-monetary aid',
            'collaboration_and_board' => 'Costs of collaborations and of the governing body',
            'repaid_grants' => 'Grants, donations and bequests paid back',
            'supplies' => 'Supplies',
            'other_income' => 'Other income of the activity',
            'staff' => 'Staff costs',
            'other_costs' => 'Other costs of the activity',
            'asset_disposals' => 'Impairment and result of disposals of fixed assets',
            'exceptional' => 'Other results (exceptional, such as fines or damage)',
            'financial_income' => 'Financial income',
            'financial_costs' => 'Financial costs',
            'profit_tax' => 'Tax on profits',
        ],
        'helpers' => [
            'model_line' => 'Where it will show in the accounts presented to the general assembly, following the official model for non-profit entities.',
            'is_prize' => 'Entering a prize above 300 € will remind you of the income tax withholding.',
            'is_active' => 'A category no longer used is switched off: it keeps its history and is not offered any more.',
        ],
        'fixed' => [
            'reserved' => 'The treasury files money in this category by itself: only its name can be changed.',
            'in_opening' => 'The first fiscal year opened with it: its kind is changed in the opening.',
        ],
        'refusals' => [
            'name_taken' => 'There is another category with this name.',
            'reserved' => 'The treasury files money in this category by itself: only its name can be changed.',
            'in_opening' => 'The first fiscal year opened with this category: it cannot be deleted, and its kind is changed in the opening.',
            'changed_meanwhile' => 'Somebody changed the category while you had the page open and nothing was saved. Reload it to see how it is now.',
        ],
        'gone' => 'The category is no longer there: somebody has deleted it.',
        'delete_description' => 'The category will be deleted for good.',
    ],

    'history' => [
        'opening' => 'History of the opening',
        'close' => 'Close',
        'by' => ':who · :when',
        'change' => ':field: :from → :to',
        'nothing' => 'nothing',
        'actions' => [
            'opening' => [
                'created' => 'Opening saved for the first time',
                'updated' => 'Opening corrected',
                'deleted' => 'Fiscal year deleted with its opening',
            ],
        ],
        'fields' => [
            'balance' => 'Opening balance of “:name”',
            'equity_name' => 'Name of “:name”',
            'equity_kind' => 'Kind of “:name”',
            'equity_amount' => 'What was left of “:name”',
            'pending_concept' => 'Concept of the pending “:name”',
            'pending_direction' => 'Kind of the pending “:name”',
            'pending_amount' => 'Amount of the pending “:name”',
        ],
    ],

    'settings' => [
        'navigation' => 'Treasury',
        'title' => 'Treasury settings',
        'saved' => 'Settings saved',
        'sections' => [
            'year' => 'Fiscal year',
            'payments' => 'Accounts of the automatic payments',
            'payments_description' => 'Which account each payment that comes from another module goes to, such as membership fees.',
        ],
        'fields' => [
            'fiscal_year_start_month' => 'Month fiscal years start in',
            'cash' => 'Cash',
            'transfer' => 'Transfer',
            'card' => 'Card',
            'unclassified_account' => 'Waiting to be classified',
        ],
        'helpers' => [
            'fiscal_year_start_month' => 'January, or the one the statutes set. It cannot change once there is a fiscal year.',
            'fiscal_year_start_month_fixed' => 'It cannot change because there are fiscal years.',
            'unclassified_account' => 'An account only for this: it takes the payments made any other way, or by a method with no account chosen, until they are reviewed.',
        ],
        'placeholder' => 'Not chosen',
        'refusals' => [
            'start_month_fixed' => 'The starting month cannot change any more: there are fiscal years.',
            'unclassified_account_shared' => 'Choose an account that no payment method uses.',
            'account_unavailable' => 'An account chosen does not exist or is not active any more. Reload the page.',
            'changed_meanwhile' => 'Somebody changed the settings while you had the page open and nothing was saved. Reload it to see how they are now.',
        ],
    ],
];
