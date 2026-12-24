<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use App\Domain\PrivateFiles\PrivateFileKind;
use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;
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

    public function test_it_has_a_file_a_link_or_both(): void
    {
        $this->assertNull(new Voucher(null, ' ', file: $this->file())->url);
        $this->assertNull(new Voucher(null, 'https://example.com')->file);
        $this->assertSame('https://example.com', new Voucher(null, 'https://example.com', file: $this->file())->url);

        // A link that is not one is not left out for having a file
        $this->expectException(InvalidArgumentException::class);
        new Voucher(null, 'http://example.com', file: $this->file());
    }

    public function test_a_file_is_one_of_the_folder_and_of_its_kinds(): void
    {
        $this->assertSame('pdf 2048', $this->file()->told());

        foreach ([
            ['other/folder/0193f0e8-0000-7000-8000-000000000001', PrivateFileKind::Pdf, 1],
            ['treasury/vouchers/factura.pdf', PrivateFileKind::Pdf, 1],
            ['treasury/vouchers/0193f0e8-0000-7000-8000-000000000001', PrivateFileKind::Xlsx, 1],
            ['treasury/vouchers/0193f0e8-0000-7000-8000-000000000001', PrivateFileKind::Pdf, 0],
        ] as $wrong) {
            try {
                new VoucherFile(...$wrong);
                $this->fail('Taken: '.$wrong[0].' '.$wrong[1]->value);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_list_tells_the_kind_and_size_of_a_file_and_never_where_it_is(): void
    {
        $link = new VoucherList([new Voucher('a', 'https://example.com')]);
        $file = new VoucherList([new Voucher('a', null, file: $this->file())]);
        $another = new VoucherList([new Voucher('a', null, file: new VoucherFile('treasury/vouchers/0193f0e8-0000-7000-8000-000000000002', PrivateFileKind::Jpeg, 10))]);
        $told = static fn (VoucherList $from, VoucherList $to): array => array_map(static fn (FieldChange $change): array => [$change->field, $change->from, $change->to], $from->changesTo($to));

        $this->assertSame([['voucher_file', null, 'pdf 2048'], ['voucher_url', 'https://example.com', null]], $told($link, $file));
        $this->assertSame([['voucher_file', 'pdf 2048', 'jpeg 10 other']], $told($file, $another));
        $this->assertNotSame($file->fingerprint(), $another->fingerprint());
    }

    public function test_a_list_says_which_files_it_has_and_others_do_not(): void
    {
        $file = $this->file();
        $list = new VoucherList([new Voucher('a', null, file: $file), new Voucher('b', 'https://example.com')]);

        $this->assertSame([$file], $list->filesNotIn(new VoucherList));
        $this->assertSame([], $list->filesNotIn(new VoucherList([new Voucher('a', 'https://example.com/a', file: $file)])));
    }

    private function file(): VoucherFile
    {
        return new VoucherFile('treasury/vouchers/0193f0e8-0000-7000-8000-000000000001', PrivateFileKind::Pdf, 2_048);
    }

    public function test_a_list_has_a_cap(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new VoucherList(array_fill(0, 21, new Voucher(null, 'https://example.com')));
    }
}
