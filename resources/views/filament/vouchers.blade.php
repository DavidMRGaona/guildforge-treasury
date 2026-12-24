@use('Modules\Treasury\Filament\Support\VoucherFields')
{{-- The vouchers of an entry. The site hands over each file itself; each link leads out of the site, which
     never opens it by itself --}}
<div class="text-sm">
    @if ($vouchers->isEmpty())
        <p class="text-gray-500 dark:text-gray-400">{{ __('treasury::messages.vouchers.empty') }}</p>
    @else
        <ol class="space-y-3">
            @foreach ($vouchers as $voucher)
                <li class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                    @if ($voucher->file() !== null)
                        <p class="font-medium text-gray-950 dark:text-white">
                            <a href="{{ route('treasury.vouchers.file', ['voucher' => $voucher->id]) }}" target="_blank" rel="noopener" class="underline">{{ __('treasury::messages.vouchers.open') }}</a>
                            <span class="font-normal text-gray-500 dark:text-gray-400">{{ VoucherFields::told($voucher->file()) }}</span>
                        </p>
                    @endif
                    @if ($voucher->url !== null)
                        <p class="break-words font-medium text-gray-950 dark:text-white">
                            <a href="{{ $voucher->url }}" target="_blank" rel="noopener noreferrer nofollow" class="underline">{{ $voucher->url }}</a>
                        </p>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('treasury::messages.vouchers.outside') }}</p>
                    @endif
                    @if ($voucher->document_number !== null)
                        <p class="mt-1 text-gray-700 dark:text-gray-200">{{ __('treasury::messages.vouchers.fields.document_number') }}: {{ $voucher->document_number }}</p>
                    @endif
                    @if ($voucher->issued_on !== null)
                        <p class="mt-1 text-gray-700 dark:text-gray-200">{{ __('treasury::messages.vouchers.fields.issued_on') }}: {{ $voucher->issued_on->format('d/m/Y') }}</p>
                    @endif
                    @if ($voucher->issuer_tax_id !== null)
                        <p class="mt-1 text-gray-700 dark:text-gray-200">{{ __('treasury::messages.vouchers.fields.issuer_tax_id') }}: {{ $voucher->issuer_tax_id }}</p>
                    @endif
                </li>
            @endforeach
        </ol>
    @endif
</div>
