<?php

declare(strict_types=1);

/*
 * Release defaults of the treasury settings. What the panel saves lives in the settings table
 * (module_settings:treasury) and is written only through TreasurySettingsInterface.
 */
return [
    // The month (1-12) every fiscal year starts in; fixed once there is a fiscal year
    'fiscal_year_start_month' => 1,

    // The treasury account each payment method goes to (account id, null until chosen)
    'payment_accounts' => [
        'cash' => null,
        'transfer' => null,
        'card' => null,
    ],

    // «Pendiente de clasificar»: where a payment with no account of its own goes
    'unclassified_account' => null,
];
