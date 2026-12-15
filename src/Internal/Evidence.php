<?php

declare(strict_types=1);

namespace Datamoll\Provider\Internal;

use InvalidArgumentException;

/**
 * Dispute screenshots: checked before a request, as the Node and Python SDKs
 * check them.
 *
 * Datamoll takes up to 3 pictures per dispute, PNG, JPEG or WebP, at most
 * 2 MiB each, as standard base64. The type is read from the file itself, as
 * Datamoll does; the pixel size (each side at most 10000 px) is left to
 * Datamoll.
 *
 * @internal
 */
final class Evidence
{
    public const MAX_EVIDENCE = 3;
    public const MAX_BYTES = 2097152;
    public const IMAGE_TYPES = ["image/png", "image/jpeg", "image/webp"];
    private const BASE64_ALPHABET = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";

    /** The picture's type from its first bytes, or null for anything else. */
    public static function imageType(string $bytes): ?string
    {
        if (strncmp($bytes, "\x89PNG\r\n\x1a\n", 8) === 0) {
            return "image/png";
        }
        if (strncmp($bytes, "\xff\xd8\xff", 3) === 0) {
            return "image/jpeg";
        }
        if (strlen($bytes) >= 12 && substr($bytes, 0, 4) === "RIFF" && substr($bytes, 8, 4) === "WEBP") {
            return "image/webp";
        }

        return null;
    }

    /**
     * @return array{content_type:string,data:string}
     */
    public static function fromBytes(string $bytes): array
    {
        self::checkPicture($bytes, "Screenshot");

        return ["content_type" => (string) self::imageType($bytes), "data" => base64_encode($bytes)];
    }

    /**
     * `evidence` as given, refused with InvalidArgumentException before any
     * request.
     *
     * @param mixed $value
     * @return list<array{content_type:string,data:string}>|null
     */
    public static function check($value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || ($value !== [] && array_keys($value) !== range(0, count($value) - 1))) {
            throw new InvalidArgumentException(
                "evidence must be a list of screenshots; build each with DatamollDisputeEvidence::fromBytes()."
            );
        }
        if (count($value) > self::MAX_EVIDENCE) {
            throw new InvalidArgumentException("evidence takes at most " . self::MAX_EVIDENCE . " screenshots.");
        }

        $checked = [];
        foreach ($value as $index => $item) {
            $name = "evidence[" . ($index + 1) . "]";
            $keys = is_array($item) ? array_keys($item) : [];
            sort($keys);
            if ($keys !== ["content_type", "data"]) {
                throw new InvalidArgumentException(
                    $name . " must hold exactly content_type and data; build it with DatamollDisputeEvidence::fromBytes()."
                );
            }
            $contentType = $item["content_type"];
            $data = $item["data"];
            // Informational for Datamoll, which reads the type from the file.
            if (!is_string($contentType) || strlen($contentType) < 6 || strlen($contentType) > 32) {
                throw new InvalidArgumentException(
                    $name . ".content_type must be a picture type such as image/png (6 to 32 characters)."
                );
            }
            if (!is_string($data) || !self::isStandardBase64($data)) {
                throw new InvalidArgumentException(
                    $name . ".data must be standard base64, without a data: prefix or line breaks."
                );
            }
            // Bigger than 2 MiB in base64: refused without decoding it.
            if (strlen($data) > intdiv(self::MAX_BYTES + 2, 3) * 4) {
                throw new InvalidArgumentException($name . " is larger than 2 MiB.");
            }
            self::checkPicture((string) base64_decode($data, true), $name);
            $checked[] = ["content_type" => $contentType, "data" => $data];
        }

        return $checked;
    }

    /**
     * Padded standard base64 without line breaks, as Datamoll reads it. Checked
     * without a regular expression: a 2.8 MB string would exhaust PCRE.
     */
    private static function isStandardBase64(string $data): bool
    {
        $length = strlen($data);
        if ($length % 4 !== 0) {
            return false;
        }
        $body = rtrim($data, "=");
        $padding = $length - strlen($body);

        return $padding <= 2
            && strspn($body, self::BASE64_ALPHABET) === strlen($body)
            && base64_decode($data, true) !== false;
    }

    private static function checkPicture(string $bytes, string $name): void
    {
        if ($bytes === "") {
            throw new InvalidArgumentException($name . " is empty.");
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new InvalidArgumentException($name . " is larger than 2 MiB.");
        }
        if (self::imageType($bytes) === null) {
            throw new InvalidArgumentException($name . " is not a PNG, JPEG or WebP picture.");
        }
    }
}
