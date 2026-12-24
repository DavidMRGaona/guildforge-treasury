<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * What is told about a grant and its expenses, in this order. None of it keeps anything from being
 * saved: the rules of each grant, and whoever decides on it, have the last word.
 */
enum GrantNotice: string
{
    /** Its deadline to be justified is over and it is not */
    case DeadlinePassed = 'deadline_passed';
    /** Nobody wrote down until when it can be justified, so nobody is reminded */
    case NoDeadline = 'no_deadline';
    /** From 60.000 € on, the simplified account is not enough (article 75.1 of the RD 887/2006) */
    case TooBig = 'too_big';
    /** More was spent on it than it gives */
    case OverGranted = 'over_granted';
    /** With everything else that came in for the activity it is more than the activity costs (article 19.3 of the Ley 38/2003) */
    case OverCost = 'over_cost';
    /** Income of the activity in the category of the grants that nobody has said which one it is of */
    case UnsharedIncome = 'unshared_income';
    /** Paid after the deadline to justify it: it does not count as spent (article 31.2) */
    case PaidLate = 'paid_late';
    /** A voucher issued before or after what it pays for may be done */
    case IssuedOutside = 'issued_outside';
    /** An expense of another activity, or of none */
    case OtherActivity = 'other_activity';
    /** No voucher, or some detail its account has to say is missing */
    case Incomplete = 'incomplete';
    /** Some of its vouchers is only a link to somewhere else, where it may be lost */
    case OnlyLinks = 'only_links';
    /** A prize of more than 300 €, subject to withholding */
    case BigPrize = 'big_prize';
}
