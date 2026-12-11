<?php

declare(strict_types=1);

namespace Datamoll\Provider;

/**
 * A downloaded dispute screenshot. Show it to buyers only as a picture, never
 * as HTML: send it with its own Content-Type and `X-Content-Type-Options:
 * nosniff`.
 */
final class DatamollDisputeEvidenceFile
{
    /**
     * image/png, image/jpeg or image/webp, checked against the file itself.
     *
     * @readonly
     */
    public string $contentType;

    /**
     * The picture's bytes.
     *
     * @readonly
     */
    public string $content;

    public function __construct(string $contentType, string $content)
    {
        $this->contentType = $contentType;
        $this->content = $content;
    }
}
