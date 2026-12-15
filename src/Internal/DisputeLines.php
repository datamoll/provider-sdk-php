<?php

declare(strict_types=1);

namespace Datamoll\Provider\Internal;

/**
 * Line rules shared by the dispute helpers.
 *
 * @internal
 */
final class DisputeLines
{
    /** Datamoll keeps this many characters of a submitted line (`submitted_preview`). */
    private const PREVIEW_LIMIT = 140;
    /**
     * Whitespace exactly as Datamoll's Python `str.split()` sees it; PCRE's
     * `\s` would miss U+001C..U+001F.
     */
    public const WHITESPACE = '[\x{09}-\x{0D}\x{1C}-\x{20}\x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]';

    /**
     * Comparison key that survives the usual storefront reformatting: spaces,
     * line breaks and the separator between fields (`:`, `|`, `;`, `,`, tab or
     * a run of dashes such as `----`). Letter case is kept: passwords are case
     * sensitive.
     */
    public static function key(string $line): string
    {
        $key = preg_replace('/' . self::WHITESPACE . '+|[:|;,]+|-{2,}/u', "", $line);

        // Not UTF-8: it can only equal itself, and no Datamoll line is like that.
        return $key === null ? $line : $key;
    }

    /**
     * Blank as Datamoll sees it: nothing but whitespace by Python's
     * `str.strip()`, so a line of U+3000 is blank and "\0" is not.
     */
    public static function isBlank(string $line): bool
    {
        $match = preg_match('/^' . self::WHITESPACE . '*$/uD', $line);

        return $match === false ? trim($line) === "" : $match === 1;
    }

    /** The text without surrounding whitespace, as Python's `str.strip()` does it. */
    public static function strip(string $text): string
    {
        $stripped = preg_replace('/^' . self::WHITESPACE . '+|' . self::WHITESPACE . '+$/uD', "", $text);

        return $stripped === null ? trim($text) : $stripped;
    }

    /**
     * Bytes a line takes in a request body, counted the same way in every
     * Datamoll SDK: its JSON string with everything outside printable ASCII
     * escaped (Python's `json.dumps`), plus one separator. PHP's own
     * encoding differs only in leaving U+007F unescaped.
     */
    public static function encodedSize(string $line): int
    {
        return strlen((string) json_encode($line, JSON_UNESCAPED_SLASHES))
            + 5 * substr_count($line, "\x7f")
            + 1;
    }

    /**
     * Previews and keys of one order's lines, for linesForPreview().
     *
     * @param list<string> $orderLines
     * @return array{preview:array<string, list<string>>,key:array<string, list<string>>}
     */
    public static function index(array $orderLines): array
    {
        $index = ["preview" => [], "key" => []];
        foreach ($orderLines as $line) {
            $index["preview"][self::preview($line)][] = $line;
            $index["key"][self::key($line)][] = $line;
        }

        return $index;
    }

    /**
     * The order lines a stored `submitted_preview` can stand for: the lines
     * with exactly this preview, otherwise those equal to it after key() or,
     * for a preview cut with "...", starting with it.
     *
     * @param array{preview:array<string, list<string>>,key:array<string, list<string>>} $index
     * @return list<string>
     */
    public static function linesForPreview(string $preview, array $index): array
    {
        if (isset($index["preview"][$preview])) {
            return $index["preview"][$preview];
        }
        if (substr($preview, -3) !== "...") {
            $key = self::key($preview);

            return $key !== "" ? ($index["key"][$key] ?? []) : [];
        }

        $prefix = self::key(substr($preview, 0, -3));
        if ($prefix === "") {
            return [];
        }
        $lines = [];
        foreach ($index["key"] as $key => $keyLines) {
            if (strpos((string) $key, $prefix) === 0) {
                array_push($lines, ...$keyLines);
            }
        }

        return $lines;
    }

    /**
     * Whether a stored preview can be this line: same text, same key, or a
     * key starting with the key of a preview cut with "...".
     */
    public static function previewMatches(string $preview, string $line): bool
    {
        if ($preview === self::preview($line)) {
            return true;
        }
        if (substr($preview, -3) !== "...") {
            $key = self::key($preview);

            return $key !== "" && $key === self::key($line);
        }
        $prefix = self::key(substr($preview, 0, -3));

        return $prefix !== "" && strpos(self::key($line), $prefix) === 0;
    }

    /**
     * Matches submitted lines to the exact lines of one Datamoll order.
     *
     * @param list<string> $lines
     * @param list<string> $orderLines
     * @return list<array{line:string,status:string,matched:?string}>
     *   status: matched, not_in_order, ambiguous or duplicate_line
     */
    public static function match(array $lines, array $orderLines): array
    {
        $exact = [];
        $byKey = [];
        foreach ($orderLines as $orderLine) {
            $exact[$orderLine] = true;
            $byKey[self::key($orderLine)][$orderLine] = true;
        }

        $used = [];
        $report = [];
        foreach ($lines as $line) {
            $matched = null;
            $status = "not_in_order";
            if (isset($exact[$line])) {
                $matched = $line;
            } else {
                $candidates = array_keys($byKey[self::key($line)] ?? []);
                if (count($candidates) === 1) {
                    $matched = (string) $candidates[0];
                } elseif (count($candidates) > 1) {
                    $status = "ambiguous";
                }
            }

            if ($matched !== null) {
                if (isset($used[$matched])) {
                    $status = "duplicate_line";
                    $matched = null;
                } else {
                    $used[$matched] = true;
                    $status = "matched";
                }
            }

            $report[] = ["line" => $line, "status" => $status, "matched" => $matched];
        }

        return $report;
    }

    /**
     * Deterministic dispute id for one set of lines of one partner ticket, so a
     * repeated forward replays the same dispute and a different set gets its own.
     *
     * @param list<string> $lines
     */
    public static function disputeId(string $ticketId, array $lines): string
    {
        sort($lines, SORT_STRING);

        return $ticketId . ":" . substr(hash("sha256", implode("\n", $lines)), 0, 16);
    }

    /**
     * The `submitted_preview` Datamoll stores for a line: surrounding and
     * repeated whitespace collapsed, cut to 140 characters with "...".
     */
    public static function preview(string $line): string
    {
        $parts = preg_split('/' . self::WHITESPACE . '+/u', $line, -1, PREG_SPLIT_NO_EMPTY);
        $text = implode(" ", $parts === false ? [trim($line)] : $parts);

        preg_match_all('/./us', $text, $characters);
        $characters = $characters[0];
        if (count($characters) <= self::PREVIEW_LIMIT) {
            return $text;
        }

        return implode("", array_slice($characters, 0, self::PREVIEW_LIMIT - 1)) . "...";
    }
}
