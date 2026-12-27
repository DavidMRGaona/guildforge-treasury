{{-- The account of a grant on paper, in the order of the article 75.2 of the RD 887/2006: the report, the
     expenses by category, the deviations, the other funds of the activity, and what came in and was given back --}}
@php
    use Modules\Treasury\Filament\Support\GrantAccountTexts;
    use Modules\Treasury\Filament\Support\TreasuryTexts;
    use Modules\Treasury\Domain\Enums\CategoryType;
    use Modules\Treasury\Domain\ValueObjects\Money;

    $text = GrantAccountTexts::text(...);
    $money = static fn (?Money $amount): string => $amount === null ? '—' : TreasuryTexts::money($amount);
    $said = static fn (mixed $value): string => match (true) {
        $value instanceof Money => TreasuryTexts::money($value),
        $value instanceof DateTimeInterface => $value->format('d/m/Y'),
        default => (string) $value,
    };
    $settlement = $account->settlement;
    $otherFunds = GrantAccountTexts::otherFunds($account);
@endphp
<div>
    @if ($impersonation !== null)
        <p class="impersonation" role="status">{{ $impersonation }}</p>
    @endif

    <div class="toolbar">
        <p>{{ __('treasury::messages.print.hint') }}</p>
        <nav aria-label="{{ __('treasury::messages.print.actions') }}">
            <a href="{{ $backUrl }}">{{ $text('back') }}</a>
            <button type="button" class="print" onclick="window.print()">{{ __('treasury::messages.print.print') }}</button>
        </nav>
    </div>

    <main class="stage">
        <article class="sheet">
            <header>
                <h1>{{ $text('title') }}</h1>
            </header>

            <dl class="facts">
                @foreach ($facts as [$label, $value])
                    <dt>{{ $label }}</dt>
                    <dd>{{ $said($value) }}</dd>
                @endforeach
            </dl>

            <h2>1. {{ $text('parts.report') }}</h2>
            <p class="text">{{ $account->grant->report ?? $text('no_report') }}</p>

            <h2>2. {{ $text('parts.expenses') }}</h2>
            @if ($groups === [])
                <p class="empty">{{ $text('no_expenses') }}</p>
            @else
                <div class="scroll" role="region" tabindex="0" aria-label="{{ $text('parts.expenses') }}"><table>
                    <thead>
                        <tr>
                            <th scope="col">{{ $text('columns.creditor') }}</th>
                            <th scope="col">{{ $text('columns.document') }}</th>
                            <th scope="col">{{ $text('columns.paid_on') }}</th>
                            <th scope="col" class="number">{{ $text('columns.amount') }}</th>
                            <th scope="col" class="number">{{ $text('columns.shared') }}</th>
                        </tr>
                    </thead>
                    @foreach ($groups as $group)
                        <tbody class="category">
                            <tr>
                                <th scope="rowgroup" colspan="5">{{ $group['category'] }}</th>
                            </tr>
                            @foreach ($group['expenses'] as $expense)
                                <tr>
                                    <td>
                                        {{ $expense->creditor ?? GrantAccountTexts::noCreditor($expense) }}
                                        <span class="small">{{ $expense->concept }}</span>
                                        @unless ($expense->isOfActivity)
                                            <span class="small">{{ $text('only_shared') }}</span>
                                        @endunless
                                    </td>
                                    <td>
                                        @forelse ($expense->vouchers->vouchers as $voucher)
                                            <div class="document">
                                                {{ $voucher->documentNumber ?? $text('unsaid') }}
                                                <span class="small">{{ $voucher->issuedOn?->format('d/m/Y') ?? $text('no_day') }}</span>
                                                <span class="small">{{ $text('tax_id', ['id' => $voucher->issuerTaxId ?? $text('unsaid')]) }}</span>
                                            </div>
                                        @empty
                                            {{ GrantAccountTexts::noVoucher($expense) }}
                                        @endforelse
                                    </td>
                                    <td class="day">{{ $expense->paidOn->format('d/m/Y') }}</td>
                                    <td class="number">
                                        {{ $money($expense->amount) }}
                                    </td>
                                    <td class="number">{{ $money($expense->shared) }}</td>
                                </tr>
                            @endforeach
                            <tr class="subtotal">
                                <td colspan="3">{{ $text('subtotal', ['category' => $group['category']]) }}</td>
                                <td class="number">{{ $money($group['cost']) }}</td>
                                <td class="number">{{ $money($group['shared']) }}</td>
                            </tr>
                        </tbody>
                    @endforeach
                    <tfoot>
                        <tr>
                            <td colspan="3">{{ $text('total') }}</td>
                            <td class="number">{{ $money($account->cost()) }}</td>
                            <td class="number">{{ $money($account->shared()) }}</td>
                        </tr>
                    </tfoot>
                </table></div>
            @endif
            @if (GrantAccountTexts::spentBefore($account) !== null)
                <p class="text">{{ GrantAccountTexts::spentBefore($account) }}</p>
            @endif

            <h2>3. {{ $text('parts.deviations') }}</h2>
            @if ($settlement->budget === null)
                <p class="empty">{{ $text('no_budget') }}</p>
            @else
                <div class="scroll" role="region" tabindex="0" aria-label="{{ $text('parts.deviations') }}"><table>
                    <thead>
                        <tr>
                            <th scope="col">{{ $text('columns.category') }}</th>
                            <th scope="col" class="number">{{ $text('columns.planned') }}</th>
                            <th scope="col" class="number">{{ $text('columns.actual') }}</th>
                            <th scope="col" class="number">{{ $text('columns.difference') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ([CategoryType::Income, CategoryType::Expense] as $type)
                            @foreach ($settlement->of($type) as $line)
                                <tr>
                                    <td>{{ $line->name }}</td>
                                    <td class="number">{{ $money($line->planned) }}</td>
                                    <td class="number">{{ $money($line->actual) }}</td>
                                    <td class="number">{{ TreasuryTexts::signedMoney($line->difference()) }}</td>
                                </tr>
                            @endforeach
                            <tr class="subtotal">
                                <td>{{ $text('totals.'.$type->value) }}</td>
                                <td class="number">{{ $money($settlement->planned($type)) }}</td>
                                <td class="number">{{ $money($settlement->actual($type)) }}</td>
                                <td class="number">{{ TreasuryTexts::signedMoney($settlement->actual($type)->minus($settlement->planned($type) ?? Money::zero())) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table></div>
            @endif

            <h2>4. {{ $text('parts.other_funds') }}</h2>
            @if ($otherFunds === [])
                <p class="empty">{{ $text('no_other_funds') }}</p>
            @else
                <div class="scroll" role="region" tabindex="0" aria-label="{{ $text('parts.other_funds') }}"><table>
                    <thead>
                        <tr>
                            <th scope="col">{{ $text('columns.source') }}</th>
                            <th scope="col" class="number">{{ $text('columns.granted') }}</th>
                            <th scope="col" class="number">{{ $text('columns.received') }}</th>
                            <th scope="col" class="number">{{ $text('columns.repaid') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($otherFunds as [$source, $granted, $received, $repaid])
                            <tr>
                                <td>{{ $source }}</td>
                                <td class="number">{{ $money($granted) }}</td>
                                <td class="number">{{ $money($received) }}</td>
                                <td class="number">{{ $money($repaid) }}</td>
                            </tr>
                        @endforeach
                        <tr class="subtotal">
                            <td>{{ $text('total') }}</td>
                            @foreach (GrantAccountTexts::otherFundsTotal($account) as $sum)
                                <td class="number">{{ $money($sum) }}</td>
                            @endforeach
                        </tr>
                    </tbody>
                </table></div>
            @endif

            <h2>5. {{ $text('parts.movements') }}</h2>
            @if ($account->movements !== [])
                <div class="scroll" role="region" tabindex="0" aria-label="{{ $text('parts.movements') }}"><table>
                    <thead>
                        <tr>
                            <th scope="col">{{ $text('columns.on') }}</th>
                            <th scope="col">{{ $text('columns.kind') }}</th>
                            <th scope="col">{{ $text('columns.concept') }}</th>
                            <th scope="col" class="number">{{ $text('columns.amount') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach (GrantAccountTexts::movements($account) as [$on, $kind, $concept, $amount])
                            <tr>
                                <td class="day">{{ $on?->format('d/m/Y') ?? '—' }}</td>
                                <td>{{ $kind }}</td>
                                <td>{{ $concept }}</td>
                                <td class="number">{{ $money($amount) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table></div>
            @endif
            <dl class="facts">
                @foreach (['received' => $account->figures->received, 'pending' => $account->figures->pending(), 'spent' => $account->figures->spent, 'repaid' => $account->figures->repaid, 'left' => $account->figures->left()] as $figure => $amount)
                    <dt>{{ __('treasury::messages.grants.fields.'.$figure) }}</dt>
                    <dd>{{ $money($amount) }}</dd>
                @endforeach
            </dl>

            @if (GrantAccountTexts::unshared($account) !== null)
                <p class="text">{{ GrantAccountTexts::unshared($account) }}</p>
            @endif

            <section class="signatures" aria-label="{{ __('treasury::messages.print.signatures') }}">
                <div>
                    <p>{{ __('treasury::messages.print.treasurer') }}</p>
                    <p class="line">{{ __('treasury::messages.print.signature') }}</p>
                </div>
                <div>
                    <p>{{ __('treasury::messages.print.president') }}</p>
                    <p class="line">{{ __('treasury::messages.print.signature') }}</p>
                </div>
            </section>
        </article>
    </main>
</div>
