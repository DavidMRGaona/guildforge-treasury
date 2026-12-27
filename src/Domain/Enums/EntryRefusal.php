<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Why a change to the ledger is refused
 */
enum EntryRefusal: string
{
    /** Nothing is entered before it happens */
    case FutureDate = 'future_date';

    /** No fiscal year has that day: it is before the first one, or the year is not open yet */
    case NoFiscalYear = 'no_fiscal_year';

    /** The year of that day, or the one the entry is in, is closed waiting for approval */
    case YearClosed = 'year_closed';

    /** The year of that day, or the one the entry is in, is approved: corrected with a reversal */
    case YearApproved = 'year_approved';

    /** The account does not exist or is switched off */
    case AccountUnavailable = 'account_unavailable';

    /** The category does not exist, is switched off or is not for this kind of entry */
    case CategoryUnavailable = 'category_unavailable';

    /** The activity does not exist or is archived */
    case ActivityUnavailable = 'activity_unavailable';

    /** More of it is shared among grants than there is */
    case SharedTooMuch = 'shared_too_much';
    /** A grant is not there, or its status does not take that share, nor changing or taking out the one there was */
    case GrantUnavailable = 'grant_unavailable';
    /** What comes in of a grant goes to its own category */
    case GrantCategory = 'grant_category';
    /** It is shared among as many grants as there may be */
    case TooManyGrants = 'too_many_grants';

    /** What a reversal undoes of a grant is not of the entry, or leaves more shared than is left of it */
    case UndoneShares = 'undone_shares';
    /** Only an entry of an approved year is reversed: any other is corrected or deleted */
    case NotApproved = 'not_approved';

    /** A reversal is not reversed: what it undid is entered again */
    case IsReversal = 'is_reversal';

    /** Reversals of an entry never add up to more than it */
    case ReversedTooMuch = 'reversed_too_much';

    /** Its reversals undo it whole already */
    case NothingLeft = 'nothing_left';

    /** A reversal goes to the oldest open fiscal year */
    case NotInOldestOpenYear = 'not_in_oldest_open_year';

    /** Somebody changed it since it was read: saving would undo what they did */
    case ChangedMeanwhile = 'changed_meanwhile';

    /** It comes from another module: it is corrected there, and never deleted nor undone by hand */
    case FollowsItsSource = 'follows_its_source';

    /** It goes with a line of the bank: how much, where and what it is stay until that is undone */
    case Matched = 'matched';

    /** What is shared among grants is written by hand: one that follows its source changes by itself */
    case AutomaticInGrants = 'automatic_in_grants';

    /** What it would settle is not there, or is not for an entry of its kind */
    case PendingUnavailable = 'pending_unavailable';

    /** What a year leaves pending is settled in another one after it */
    case PendingNotYet = 'pending_not_yet';

    /** Nothing is left of what it would settle: another entry did, or it was given up */
    case PendingSettled = 'pending_settled';

    /** Its suppliers and vouchers went at the end of their period: it takes no more */
    case Forgotten = 'forgotten';

    /** What came in of a grant is not settled as something pending */
    case SettlesAndShares = 'settles_and_shares';

    /** Giving back money of a grant settles only what the opening had to be paid */
    case RepaysNotOfOpening = 'repays_not_of_opening';

    /** Giving back money of several grants, or besides paying with another, does not say whose the pending was */
    case RepaysSeveral = 'repays_several';

    /** Nothing is left there of the grant that is given back: what is pending is of something else */
    case RepaysNothingLeft = 'repays_nothing_left';

    /** Undoing less of an entry would settle, for a grant that gave money back, more than was left of it: the rest is of something else */
    case SettlesOfOthers = 'settles_of_others';
}
