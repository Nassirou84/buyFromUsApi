<?php

declare(strict_types=1);

namespace App\Enumeration;

use function is_float;
use function is_int;
use function is_string;

/**
 * Kind of size a product is sold in, set by the admin when Product::sizeSupport is on.
 * Clothing and pants sizes follow US conventions (catalog sourced from US retailers); shoe sizes show EU and US.
 * Values are stored in Product::sizeType (20 characters at most).
 */
enum SizeTypeEnum: string
{
    case CLOTHING = 'clothing';
    case PANTS = 'pants';
    case SHOE = 'shoe';
    case BABY_CLOTHING = 'baby_clothing';
    case KIDS_CLOTHING = 'kids_clothing';
    case KIDS_SHOE = 'kids_shoe';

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
            // Newborn, then age in months
            self::BABY_CLOTHING => ['NB', '0-3M', '3-6M', '6-9M', '9-12M', '12-18M', '18-24M'],
            // US toddler sizes (2T = 2 years), then kids sizes (about the age, up to 16)
            self::KIDS_CLOTHING => ['2T', '3T', '4T', '5T', '6', '7', '8', '10', '12', '14', '16'],
            // EU size with its US kids equivalent: C = toddler/little kid, Y = youth, e.g. "28EU/11C"
            self::KIDS_SHOE => array_map(
                static fn (int $eu, string $us): string => $eu . 'EU/' . $us,
                array_keys(self::KIDS_SHOE_EU_TO_US),
                self::KIDS_SHOE_EU_TO_US,
            ),
        };
    }

    /**
     * EU kids shoe size => US kids equivalent (usual retailer chart; brands vary by half a size).
     */
    private const KIDS_SHOE_EU_TO_US = [
        16 => '1C',
        17 => '2C',
        18 => '3C',
        19 => '4C',
        20 => '5C',
        21 => '5.5C',
        22 => '6.5C',
        23 => '7C',
        24 => '8C',
        25 => '8.5C',
        26 => '9.5C',
        27 => '10C',
        28 => '11C',
        29 => '11.5C',
        30 => '12.5C',
        31 => '13C',
        32 => '1Y',
        33 => '2Y',
        34 => '2.5Y',
        35 => '3.5Y',
    ];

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
