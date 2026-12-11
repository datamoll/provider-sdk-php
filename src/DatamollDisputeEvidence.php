<?php

declare(strict_types=1);

namespace Datamoll\Provider;

use Datamoll\Provider\Internal\Evidence;
use InvalidArgumentException;

/**
 * Dispute screenshots for `evidence` of createDispute() and forwardDispute().
 *
 * Up to 3 pictures go with a dispute: PNG, JPEG or WebP, at most 2 MiB each.
 * Datamoll also refuses a side above 10000 px (`422 evidence_invalid`).
 */
final class DatamollDisputeEvidence
{
    public const MAX_SCREENSHOTS = Evidence::MAX_EVIDENCE;
    public const MAX_BYTES = Evidence::MAX_BYTES;

    /**
     * One screenshot from the picture file's bytes, for example
     * `DatamollDisputeEvidence::fromBytes(file_get_contents($path))`.
     *
     * @return array{content_type:string,data:string}
     * @throws InvalidArgumentException when the file is empty, larger than
     *   2 MiB, or not a PNG, JPEG or WebP picture
     */
    public static function fromBytes(string $bytes): array
    {
        return Evidence::fromBytes($bytes);
    }
}
