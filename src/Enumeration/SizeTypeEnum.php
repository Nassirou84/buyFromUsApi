<?php

declare(strict_types=1);

namespace App\Enumeration;

/**
 * Kind of size a product is sold in, set by the admin when Product::sizeSupport is on.
 * Clothing and pants sizes follow US conventions (catalog sourced from US retailers); shoe sizes show EU and US.
 */
enum SizeTypeEnum: string
{
    case CLOTHING = 'clothing';
    case PANTS = 'pants';
    case SHOE = 'shoe';

    /**
     * The sizes a customer can pick for this type, in display order.
     *
     * @return list<string>
     */
    public function sizes(): array
    {
        return match ($this) {
            self::CLOTHING => ['XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', '3XL', '4XL'],
            // Waist size in inches
            self::PANTS => array_map('strval', range(24, 44)),
            // EU size with its US (men's) equivalent, e.g. "42EU/9US"
            self::SHOE => array_map(
                static fn (int $eu, string $us): string => $eu . 'EU/' . $us . 'US',
                array_keys(self::SHOE_EU_TO_US),
                self::SHOE_EU_TO_US,
            ),
        };
    }

    /**
     * EU shoe size => US men's equivalent.
     */
    private const SHOE_EU_TO_US = [
        36 => '4',
        37 => '4.5',
        38 => '5.5',
        39 => '6',
        40 => '7',
        41 => '8',
        42 => '9',
        43 => '10',
        44 => '11',
        45 => '12',
        46 => '13',
        47 => '14',
        48 => '15',
        49 => '16',
    ];

    /**
     * The canonical spelling of $size for this type (case and surrounding spaces ignored), or null when it isn't one.
     */
    public function normalizeSize(mixed $size): ?string
    {
        if (!is_string($size) && !is_int($size) && !is_float($size)) {
            return null;
        }
        // Spaces ignored too, so "42 EU / 9 US" matches "42EU/9US"
        $needle = mb_strtoupper(preg_replace('/\s+/', '', (string) $size) ?? '');
        foreach ($this->sizes() as $candidate) {
            if (mb_strtoupper($candidate) === $needle) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $type): string => $type->value, self::cases());
    }
}
