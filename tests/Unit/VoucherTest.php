<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VoucherTest extends TestCase
{
    public function test_its_details_are_optional_and_tidied(): void
    {
        $voucher = new Voucher(null, ' https://example.com/factura.pdf?id=1 ', ' F-12 ', new DateTimeImmutable('2026-03-02'), ' b-12.345 678 ');

        $this->assertSame(['https://example.com/factura.pdf?id=1', 'F-12', 'B12345678'], [$voucher->url, $voucher->documentNumber, $voucher->issuerTaxId]);

        $bare = new Voucher(null, 'https://example.com', ' ', null, ' ');
        $this->assertSame([null, null, null], [$bare->documentNumber, $bare->issuedOn, $bare->issuerTaxId]);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function noLinks(): array
    {
        return array_map(static fn (mixed $url): array => [$url], [
            'nothing' => '', 'http' => 'http://example.com/a', 'a path of this site' => '/admin', 'another host' => '//example.com', 'a script' => 'javascript:alert(1)',
            'a file' => 'file:///etc/passwd', 'with a user' => 'https://user@example.com', 'with spaces' => 'https://example.com/a b', 'no host' => 'https://', 'too long' => 'https://example.com/'.str_repeat('a', 2_048), 'no text' => null,
        ]);
    }

    #[DataProvider('noLinks')]
    public function test_only_an_https_address_is_a_link(mixed $url): void
    {
        $this->assertNull(Voucher::link($url));
        $this->expectException(InvalidArgumentException::class);

        new Voucher(null, (string) $url);
    }

    public function test_a_detail_that_cannot_be_one_is_refused(): void
    {
        $this->assertNull(Voucher::taxId('<b>'));
        $this->assertNull(Voucher::taxId(str_repeat('1', 21)));

        $this->expectException(InvalidArgumentException::class);
        new Voucher(null, 'https://example.com', str_repeat('1', 61));
    }

    public function test_a_list_says_what_changes_in_each(): void
    {
        $before = new VoucherList([new Voucher('a', 'https://example.com/a', 'F-1'), new Voucher('b', 'https://example.com/b')]);
        $after = new VoucherList([new Voucher('a', 'https://example.com/a', 'F-2'), new Voucher('c', 'https://example.com/c')]);

        $this->assertSame([
            ['voucher_document_number', '1', 'F-1', 'F-2'],
            ['voucher_url', '2', 'https://example.com/b', null],
            ['voucher_url', '3', null, 'https://example.com/c'],
        ], array_map(static fn (FieldChange $change): array => [$change->field, $change->name, $change->from, $change->to], $before->changesTo($after)));
        $this->assertNotSame($before->fingerprint(), $after->fingerprint());
        $this->assertSame([], $before->changesTo($before));
    }

    public function test_a_list_has_a_cap(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new VoucherList(array_fill(0, 21, new Voucher(null, 'https://example.com')));
    }
}
