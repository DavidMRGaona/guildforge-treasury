{{-- The annual accounts on paper: how they stand, the income statement by the lines of the official model, the
     balance sheet, the budget, the activities, the grants, the report and room to sign. Nothing pending, lent or
     deposited goes by its concept: this is also the sheet that is published --}}
@php
    use Modules\Treasury\Domain\Enums\CategoryType;
    use Modules\Treasury\Domain\ValueObjects\Money;
    use Modules\Treasury\Filament\Support\AnnualAccountsTexts;
    use Modules\Treasury\Filament\Support\TreasuryTexts;

    $text = AnnualAccountsTexts::text(...);
    $money = static fn (?Money $amount): string => $amount === null ? '—' : TreasuryTexts::money($amount);
    $closingText = static fn (string $key, array $replace = []): string => TreasuryTexts::text('closing.'.$key, $replace);
@endphp
<div>
    @if ($impersonation !== null)
        <p class="impersonation" role="status">{{ $impersonation }}</p>
    @endif

    <div class="toolbar">
        <p>{{ __('treasury::messages.print.hint') }} {{ $closing === null ? '' : $text('hint') }}</p>
        <nav aria-label="{{ __('treasury::messages.print.actions') }}">
            <a href="{{ $backUrl }}">{{ $text('back') }}</a>
            @if ($closing !== null)
                <button type="button" class="print" onclick="window.print()">{{ __('treasury::messages.print.print') }}</button>
            @endif
        </nav>
    </div>

    <main class="stage">
        <article class="sheet">
            <header>
                <p class="site">{{ $site }}</p>
                <h1>{{ $title }}</h1>
            </header>

            @if ($closing === null)
                <p class="notice" role="alert"><strong>{{ $closingText('unreadable.title') }}</strong> {{ $closingText('unreadable.see') }}</p>
            @else
                @php
                    $accounts = $closing->accounts;
                    $result = $accounts->result;
                    $balance = $accounts->balance;
                    $years = $previous === null ? [$text('columns.amount')] : [$accounts->year, $previous->year];
                    $grants = AnnualAccountsTexts::grants($accounts->grants);
                    $activities = array_filter($accounts->activities, static fn ($activity): bool => $activity->isOfYear());
                @endphp

                @if ($standing === AnnualAccountsTexts::PROVISIONAL)
                    <p class="watermark" aria-hidden="true">{{ $text('watermark') }}</p>
                @endif
                @if (in_array($standing, [AnnualAccountsTexts::PROVISIONAL, AnnualAccountsTexts::OUTDATED], true))
                    <p class="notice">{{ $text('notices.'.$standing) }}</p>
                @endif

                <dl class="facts">
                    @foreach ($facts as [$label, $value])
                        <dt>{{ $label }}</dt>
                        <dd>{{ $value instanceof DateTimeInterface ? $value->format('d/m/Y') : $value }}</dd>
                    @endforeach
                </dl>

                <h2>1. {{ $text('parts.result') }}</h2>
                <div @if ($previous !== null) class="scroll compared" role="region" tabindex="0" aria-label="{{ $text('parts.result') }}" @endif><table>
                    <thead>
                        <tr>
                            <th scope="col">{{ $text('columns.line') }}</th>
                            @foreach ($years as $year)
                                <th scope="col" class="number">{{ $year }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    @foreach (AnnualAccountsTexts::result($result, $previous?->result) as $line)
                        <tbody>
                            <tr class="line">
                                <th scope="rowgroup">{{ $line['line'] }}</th>
                                <td class="number">{{ $money($line['amount']) }}</td>
                                @if ($previous !== null)
                                    <td class="number">{{ $money($line['previous']) }}</td>
                                @endif
                            </tr>
                            @foreach ($line['categories'] as [$name, $amount])
                                <tr class="part">
                                    <td>{{ $name }}</td>
                                    <td class="number">{{ $money($amount) }}</td>
                                    @if ($previous !== null)
                                        <td></td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                    <tfoot>
                        <tr>
                            <td>{{ $closingText('totals.surplus') }}</td>
                            <td class="number">{{ $money($result->surplus()) }}</td>
                            @if ($previous !== null)
                                <td class="number">{{ $money($previous->result->surplus()) }}</td>
                            @endif
                        </tr>
                    </tfoot>
                </table></div>

                <h2>2. {{ $text('parts.balance') }}</h2>
                <div @if ($previous !== null) class="scroll compared" role="region" tabindex="0" aria-label="{{ $text('parts.balance') }}" @endif><table>
                    <thead>
                        <tr>
                            <th scope="col">{{ $text('columns.section') }}</th>
                            @foreach ($years as $year)
                                <th scope="col" class="number">{{ $year }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    @foreach (AnnualAccountsTexts::balance($balance, $previous?->balance) as $side)
                        <tbody class="whole">
                            @foreach ($side['rows'] as $row)
                                <tr @class(['part' => $row['section'] !== null])>
                                    <td>{{ $row['name'] }}</td>
                                    <td class="number">{{ $money($row['amount']) }}</td>
                                    @if ($previous !== null)
                                        <td class="number">{{ $row['previous'] === null ? '' : $money($row['previous']) }}</td>
                                    @endif
                                </tr>
                            @endforeach
                            <tr class="subtotal">
                                <td>{{ $side['total'] }}</td>
                                <td class="number">{{ $money($side['amount']) }}</td>
                                @if ($previous !== null)
                                    <td class="number">{{ $money($side['previous']) }}</td>
                                @endif
                            </tr>
                        </tbody>
                    @endforeach
                </table></div>

                <h2>3. {{ $text('parts.budget') }}</h2>
                <p class="text">{{ AnnualAccountsTexts::budget($accounts->budget) }}</p>
                <div class="scroll" role="region" tabindex="0" aria-label="{{ $text('parts.budget') }}"><table>
                    <thead>
                        <tr>
                            <th scope="col">{{ $text('columns.category') }}</th>
                            @if ($accounts->budget->version !== null)
                                <th scope="col" class="number">{{ $text('columns.planned') }}</th>
                            @endif
                            <th scope="col" class="number">{{ $text('columns.actual') }}</th>
                            @if ($accounts->budget->version !== null)
                                <th scope="col" class="number">{{ $text('columns.difference') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach (AnnualAccountsTexts::budgetRows($accounts->budget) as $row)
                            <tr @class(['subtotal' => $row['isTotal']])>
                                <td>{{ $row['name'] }}</td>
                                @if ($accounts->budget->version !== null)
                                    <td class="number">{{ $money($row['planned']) }}</td>
                                @endif
                                <td class="number">{{ $money($row['actual']) }}</td>
                                @if ($accounts->budget->version !== null)
                                    <td class="number">{{ $row['difference'] === null ? '—' : TreasuryTexts::signedMoney($row['difference']) }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table></div>

                <h2>4. {{ $text('parts.activities') }}</h2>
                @if ($activities === [])
                    <p class="empty">{{ $closingText('activities.none') }}</p>
                @else
                    <div class="scroll" role="region" tabindex="0" aria-label="{{ $text('parts.activities') }}"><table>
                        <thead>
                            <tr>
                                <th scope="col">{{ $closingText('activities.name') }}</th>
                                <th scope="col" class="number">{{ $closingText('columns.income') }}</th>
                                <th scope="col" class="number">{{ $closingText('columns.expense') }}</th>
                                <th scope="col" class="number">{{ $closingText('columns.result') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($activities as $activity)
                                <tr>
                                    <td>{{ $activity->name }}</td>
                                    <td class="number">{{ $money($activity->outcome->inYear(CategoryType::Income)) }}</td>
                                    <td class="number">{{ $money($activity->outcome->inYear(CategoryType::Expense)) }}</td>
                                    <td class="number">{{ $money($activity->outcome->inYear(CategoryType::Income)->minus($activity->outcome->inYear(CategoryType::Expense))) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table></div>
                @endif

                <h2>5. {{ $text('parts.grants') }}</h2>
                @if ($grants === [])
                    <p class="empty">{{ $text('no_grants') }}</p>
                @else
                    <div class="scroll" role="region" tabindex="0" aria-label="{{ $text('parts.grants') }}"><table>
                        <thead>
                            <tr>
                                <th scope="col">{{ $closingText('grants.name') }}</th>
                                <th scope="col" class="number">{{ $closingText('columns.received') }}</th>
                                <th scope="col" class="number">{{ $closingText('columns.spent') }}</th>
                                <th scope="col" class="number">{{ $closingText('columns.repaid') }}</th>
                                <th scope="col" class="number">{{ $closingText('columns.grant_income') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($grants as $grant)
                                <tr>
                                    <td>
                                        {{ $grant->label() }}
                                        <span class="small">{{ $grant->activity }}</span>
                                        @if ($grant->position->cents !== 0)
                                            <span class="small">{{ $closingText($grant->position->isNegative() ? 'grants.unspent' : 'grants.receivable', ['amount' => $money($grant->position->isNegative() ? Money::zero()->minus($grant->position) : $grant->position)]) }}</span>
                                        @endif
                                    </td>
                                    <td class="number">{{ $money($grant->received) }}</td>
                                    <td class="number">{{ $money($grant->spent) }}</td>
                                    <td class="number">{{ $money($grant->repaid) }}</td>
                                    <td class="number">{{ $money($grant->income) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table></div>
                @endif

                <h2>6. {{ $text('parts.report') }}</h2>
                <p class="text">{{ $closing->report->text ?? $text('no_report') }}</p>
                @if ($closing->report->inventoryValue !== null)
                    <p class="text">{{ $text($closing->report->inventoryReference === null ? 'inventory' : 'inventory_from', ['amount' => $money($closing->report->inventoryValue), 'reference' => (string) $closing->report->inventoryReference]) }}</p>
                @endif

                @if (AnnualAccountsTexts::areSigned($closing->year))
                    <section class="signatures" aria-label="{{ __('treasury::messages.print.signatures') }}">
                        @foreach (['secretary', 'president'] as $who)
                            <div>
                                <p>{{ __('treasury::messages.print.'.$who) }}</p>
                                <p class="line">{{ __('treasury::messages.print.signature') }}</p>
                            </div>
                        @endforeach
                    </section>
                @endif
            @endif
        </article>
    </main>
</div>
