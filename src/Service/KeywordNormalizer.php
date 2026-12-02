<?php

declare(strict_types=1);

namespace App\Service;

use function count;
use function is_array;
use function is_float;
use function is_int;
use function is_string;

/**
 * Cleans a keyword (tag) list for a subcategory or a product: trimmed, inner spaces collapsed, empty and duplicate
 * entries dropped (case-insensitive, the first spelling wins), each cut to MAX_LENGTH and at most MAX_COUNT of them.
 */
final class KeywordNormalizer
{
    public const MAX_COUNT = 30;
    public const MAX_LENGTH = 50;

    /**
     * @return list<string>
     */
    public static function normalize(mixed $keywords): array
    {
        if (!is_array($keywords)) {
            return [];
        }

        $clean = [];
        foreach ($keywords as $keyword) {
            if (!is_string($keyword) && !is_int($keyword) && !is_float($keyword)) {
                continue;
            }
            $keyword = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $keyword)), 0, self::MAX_LENGTH);
            $keyword = rtrim($keyword);
            $key = mb_strtolower($keyword);
            if ('' === $keyword || isset($clean[$key])) {
                continue;
            }
            $clean[$key] = $keyword;
            if (count($clean) >= self::MAX_COUNT) {
                break;
            }
        }

        return array_values($clean);
    }
}
