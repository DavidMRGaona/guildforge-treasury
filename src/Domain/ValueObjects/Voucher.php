<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use App\Domain\SiteBlocks\LinkTargetRule;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * What proves an entry (an invoice, a receipt, a ticket): its file, a link to where it is kept, or
 * both, with the details a grant is justified with. The site never opens the link nor downloads
 * what it leads to.
 */
final readonly class Voucher
{
    public const int DOCUMENT_NUMBER_MAX_LENGTH = 60;

    public const int TAX_ID_MAX_LENGTH = 20;

    public ?string $url;

    public ?string $documentNumber;

    /** Of whoever issued it, in capitals and without spaces, dots or hyphens */
    public ?string $issuerTaxId;

    /**
     * @param  string|null  $id  null while it is not stored
     *
     * @throws InvalidArgumentException when it has neither a file nor a link, the link is not one, or a detail is not valid
     */
    public function __construct(
        public ?string $id,
        ?string $url,
        ?string $documentNumber = null,
        public ?DateTimeImmutable $issuedOn = null,
        ?string $issuerTaxId = null,
        public ?VoucherFile $file = null,
    ) {
        $isLinkless = $file instanceof VoucherFile && trim((string) $url) === '';
        $this->url = $isLinkless ? null : self::link($url) ?? throw new InvalidArgumentException('A voucher has a file or an https link');
        $number = CatalogueName::normalise((string) $documentNumber);
        $taxId = self::taxId((string) $issuerTaxId);

        if (mb_strlen($number) > self::DOCUMENT_NUMBER_MAX_LENGTH) {
            throw new InvalidArgumentException('The number of the document is too long');
        }

        if ($taxId === null) {
            throw new InvalidArgumentException('A tax number has letters and digits');
        }

        $this->documentNumber = $number === '' ? null : $number;
        $this->issuerTaxId = $taxId === '' ? null : $taxId;
    }

    /**
     * The link as it can be used, or null: the core's rule, and only an https address of another
     * place (its rule also takes paths of this site)
     */
    public static function link(mixed $url): ?string
    {
        $link = LinkTargetRule::normalize($url);

        return $link !== null && $link[0] !== '/' ? $link : null;
    }

    /**
     * The tax number as it is stored, blank for none; null when it cannot be one. Its control
     * character is not checked: it may be of any country
     */
    public static function taxId(string $typed): ?string
    {
        $taxId = mb_strtoupper((string) preg_replace('/[\s.\-]+/u', '', $typed));

        return preg_match('/^[A-Z0-9]{0,'.self::TAX_ID_MAX_LENGTH.'}$/D', $taxId) === 1 ? $taxId : null;
    }
}
