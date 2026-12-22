<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Authorization;

/**
 * The module's permissions, as the core stores them (`<module>:<name>`). None is suggested for
 * any role: an administrator gives them to the roles of the board in the role editor.
 */
final class TreasuryPermissions
{
    /** See the treasury; export and print it */
    public const string VIEW_ANY = 'treasury:treasury.view_any';

    /** Daily work: write the ledger, open fiscal years with their opening balances, manage accounts, categories and settings */
    public const string MANAGE = 'treasury:treasury.manage';

    /** Close, reopen and approve fiscal years */
    public const string CLOSE = 'treasury:treasury.close';

    /** Any of them sees the ledger, the fiscal years, the accounts and the categories */
    public const array ANY = [self::VIEW_ANY, self::MANAGE, self::CLOSE];
}
