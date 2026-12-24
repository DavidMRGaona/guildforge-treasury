<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Why a change to the fiscal years is refused
 */
enum FiscalYearRefusal: string
{
    /** There is already a fiscal year: the first one is opened once */
    case AlreadyStarted = 'already_started';

    /** There is no fiscal year yet: the first one comes with its opening balances */
    case NotStarted = 'not_started';

    /** The first year starts on the month of the settings, from five years back to the next one */
    case StartNotOffered = 'start_not_offered';

    /** The last year has not started yet: there is no need for one more */
    case LastNotUnderWay = 'last_not_under_way';

    /** It is closed once its last day has gone by */
    case NotOver = 'not_over';

    /** Years are closed in order: every earlier one is approved first */
    case EarlierNotApproved = 'earlier_not_approved';

    /** The year is closed, or approved */
    case NotOpen = 'not_open';

    /** The year is not closed waiting for approval */
    case NotClosed = 'not_closed';

    /** The year is approved: nothing in it changes again */
    case Approved = 'approved';

    /** Only the last year may be deleted, so they stay one after another */
    case NotLast = 'not_last';

    /** The ledger has entries in it written by hand, or that undo others: those that only follow a payment may go */
    case HasEntries = 'has_entries';

    /** The balance of some account has been checked on one of its days */
    case HasBalanceChecks = 'has_balance_checks';

    /** It has a budget, or a draft of one */
    case HasBudget = 'has_budget';

    /** It leaves something pending, or something was given up in it */
    case HasPendings = 'has_pendings';

    /** Payments of other modules changed its figures once closed: it is closed again first */
    case Outdated = 'outdated';

    /** What it has less what it owes is not what is its own: the treasury has something wrong */
    case DoesNotBalance = 'does_not_balance';

    /** What a year has done is approved once it is over */
    case AssemblyBeforeEnd = 'assembly_before_end';

    /** The general assembly has not been held yet */
    case AssemblyInFuture = 'assembly_in_future';

    /** Its accounts or its report are not the ones that were read */
    case ChangedMeanwhile = 'changed_meanwhile';
}
