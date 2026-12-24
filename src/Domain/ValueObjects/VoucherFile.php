<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use App\Domain\PrivateFiles\PrivateFileKind;
use App\Domain\PrivateFiles\PrivateFileRules;
use InvalidArgumentException;

/**
 * The file of a voucher, kept in the core's private store. Its original name is not kept, and its
 * path never leaves the server.
 */
final readonly class VoucherFile
{
    /** Claimed by VoucherMediaSource: never rename it */
    public const string FOLDER = 'treasury/vouchers/';

    public const int MAX_BYTES = PrivateFileRules::MAX_BYTES;

    /** @var list<PrivateFileKind> */
    public const array KINDS = [PrivateFileKind::Pdf, PrivateFileKind::Jpeg, PrivateFileKind::Png, PrivateFileKind::Webp];

    /**
     * @throws InvalidArgumentException when it is not a file the store gave for this folder
     */
    public function __construct(
        public string $path,
        public PrivateFileKind $kind,
        public int $bytes,
    ) {
        if (! str_starts_with($path, self::FOLDER) || ! PrivateFileRules::isPath($path) || ! in_array($kind, self::KINDS, true) || $bytes < 1) {
            throw new InvalidArgumentException('Not a file of a voucher');
        }
    }

    /**
     * What the history keeps of it: its kind and its size, which tell nobody where it is
     */
    public function told(): string
    {
        return $this->kind->value.' '.$this->bytes;
    }

    /**
     * The same of one that takes the place of another, marked: both may be of one kind and size
     */
    public function toldAfter(?self $before): string
    {
        return $this->told().($before instanceof self && $before->path !== $this->path ? ' other' : '');
    }
}
