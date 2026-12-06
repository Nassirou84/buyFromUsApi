<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CarCompatibility;
use App\Entity\Product;
use DateTimeInterface;

use function is_array;
use function is_scalar;
use function is_string;

use const ENT_HTML5;
use const ENT_QUOTES;

/**
 * The Elasticsearch document of a product, identified by its uid. It holds everything the storefront product card
 * renders (no join needed: cover image, prices, condition, category titles...) plus the text a shopper may search
 * for (description, brand, keywords, features, specifications, variants, compatible cars).
 *
 * Field names follow the API's product:read payload (productCondition, lastPrice, isAvailable...) so the storefront
 * can render a search hit with its existing ProductCard.
 */
class ProductSearchDocumentBuilder
{
    /**
     * Index settings: French text (the catalog is in French), accent- and case-insensitive.
     */
    public const SETTINGS = [
        'analysis' => [
            'filter' => [
                'french_elision' => [
                    'type' => 'elision',
                    'articles_case' => true,
                    'articles' => ['l', 'm', 't', 'qu', 'n', 's', 'j', 'd', 'c', 'jusqu', 'quoiqu', 'lorsqu', 'puisqu'],
                ],
                'french_stop' => ['type' => 'stop', 'stopwords' => '_french_'],
                'french_stemmer' => ['type' => 'stemmer', 'language' => 'light_french'],
            ],
            'analyzer' => [
                'french_folded' => [
                    'tokenizer' => 'standard',
                    'filter' => ['french_elision', 'lowercase', 'asciifolding', 'french_stop', 'french_stemmer'],
                ],
                // Brands, keywords, model names: no stemming, only case and accents.
                'folded' => ['tokenizer' => 'standard', 'filter' => ['lowercase', 'asciifolding']],
            ],
            'normalizer' => [
                'folded' => ['type' => 'custom', 'filter' => ['lowercase', 'asciifolding']],
            ],
        ],
    ];

    private const KEYWORD = ['type' => 'keyword'];
    private const FOLDED_KEYWORD = ['type' => 'keyword', 'normalizer' => 'folded'];
    private const NOT_INDEXED = ['type' => 'keyword', 'index' => false];
    // Filtered case/accent-free, shown as written (the search filters list the exact values).
    private const FOLDED_KEYWORD_WITH_EXACT = ['type' => 'keyword', 'normalizer' => 'folded', 'fields' => ['exact' => self::KEYWORD]];

    public const MAPPINGS = [
        'dynamic' => 'strict',
        'properties' => [
            // Identity and links
            'uid' => self::KEYWORD,
            'id' => ['type' => 'integer'],
            'iri' => self::NOT_INDEXED,
            'slug' => self::KEYWORD,

            // Product card
            'title' => [
                'type' => 'text',
                'analyzer' => 'french_folded',
                'fields' => [
                    'raw' => self::FOLDED_KEYWORD,
                    // Search-as-you-type for the search box.
                    'autocomplete' => ['type' => 'search_as_you_type', 'analyzer' => 'folded'],
                ],
            ],
            'coverImage' => self::NOT_INDEXED,
            'actualPrice' => ['type' => 'double'],
            'lastPrice' => ['type' => 'double'],
            'latestPrice' => ['type' => 'double'],
            'amountSaved' => ['type' => 'double'],
            // The price while a deal is live (null otherwise); effectivePrice is what the shopper pays (dealPrice or
            // actualPrice): price filters, statistics and sorting use it.
            'dealPrice' => ['type' => 'double'],
            'effectivePrice' => ['type' => 'double'],
            // Variants the customer can pick ("3 options" on the card) and the lowest price among them ("From ...").
            'variantCount' => ['type' => 'integer'],
            'fromPrice' => ['type' => 'double'],
            'productCondition' => self::FOLDED_KEYWORD,
            'sellerChoice' => ['type' => 'boolean'],

            // Search text
            'description' => ['type' => 'text', 'analyzer' => 'french_folded'],
            // raw: case/accent-free (filters, prefix); exact: as written (shown in the search predictions).
            'brand' => ['type' => 'text', 'analyzer' => 'folded', 'fields' => ['raw' => self::FOLDED_KEYWORD, 'exact' => self::KEYWORD]],
            'keywords' => ['type' => 'text', 'analyzer' => 'french_folded', 'fields' => ['raw' => self::FOLDED_KEYWORD, 'exact' => self::KEYWORD]],
            'features' => ['type' => 'text', 'analyzer' => 'french_folded'],
            'specifications' => ['type' => 'text', 'analyzer' => 'french_folded'],
            'variants' => ['type' => 'text', 'analyzer' => 'french_folded'],
            'compatibleCars' => ['type' => 'text', 'analyzer' => 'folded'],

            // Filters, facets and sorting
            'category' => ['properties' => ['id' => ['type' => 'integer'], 'title' => self::FOLDED_KEYWORD_WITH_EXACT]],
            'subcategory' => ['properties' => ['id' => ['type' => 'integer'], 'title' => self::FOLDED_KEYWORD_WITH_EXACT]],
            'seller' => self::FOLDED_KEYWORD,
            'isAvailable' => ['type' => 'boolean'],
            // The live deal when indexed; re-indexed when the deal starts, ends, changes or sells out.
            'onDeal' => ['type' => 'boolean'],
            'dealPercent' => ['type' => 'integer'],
            'dealEndsAt' => ['type' => 'date'],
            'dealCampaign' => ['properties' => ['id' => ['type' => 'integer'], 'slug' => self::KEYWORD, 'title' => self::NOT_INDEXED]],
            'primeDelivery' => ['type' => 'boolean'],
            'acceptReturn' => ['type' => 'boolean'],
            'extendedWarranty' => ['type' => 'boolean'],
            'sizeSupport' => ['type' => 'boolean'],
            'sizeType' => self::KEYWORD,
            'sizeOptions' => self::KEYWORD,
            'overallRating' => ['type' => 'float'],
            'overallRatingsCounts' => ['type' => 'integer'],
            'productRate' => ['type' => 'integer'],
            'totalRates' => ['type' => 'integer'],
            'numberOfOrder' => ['type' => 'integer'],
            'createdAt' => ['type' => 'date'],
            'updatedAt' => ['type' => 'date'],
        ],
    ];

    /**
     * Product fields the document is built from: an update touching none of them does not re-index the product.
     */
    public const INDEXED_FIELDS = [
        'uid', 'slug', 'title', 'description', 'usdPrice', 'fullPrice', 'latestPrice', 'productCondition', 'sellerChoice',
        'brand', 'keywords', 'features', 'details', 'variants', 'category', 'subcategory', 'seller', 'isAvailable',
        'primeDelivery', 'acceptReturn', 'extendedWarranty', 'sizeSupport', 'sizeType', 'overallRating', 'overallRatingsCounts',
        'productRate', 'totalRates', 'numberOfOrder', 'createdAt',
    ];

    private const MAX_DESCRIPTION_LENGTH = 10000;

    /**
     * @return array<string, mixed>
     */
    public function build(Product $product): array
    {
        $category = $product->getCategory();
        $subcategory = $product->getSubcategory();
        $actualPrice = $product->getActualPrice();
        $deal = $product->getActiveDealItem();
        $dealPrice = null !== $deal && null !== $actualPrice ? $deal->apply($actualPrice) : null;

        return [
            'uid' => $product->getUid(),
            'id' => $product->getId(),
            'iri' => null !== $product->getId() ? '/api/products/' . $product->getId() : null,
            'slug' => $product->getSlug(),

            'title' => $product->getTitle(),
            'coverImage' => $product->getCoverImage(),
            'actualPrice' => $actualPrice,
            'lastPrice' => $product->getLastPrice(),
            'latestPrice' => $product->getLatestPrice(),
            'amountSaved' => null !== $product->getLastPrice() ? $product->getAmountSaved() : null,
            'dealPrice' => $dealPrice,
            'effectivePrice' => $dealPrice ?? $actualPrice,
            'variantCount' => $product->getVariantCount(),
            'fromPrice' => $product->getFromPrice(),
            'productCondition' => $product->getProductCondition(),
            'sellerChoice' => (bool) $product->isSellerChoice(),

            'description' => self::plainText($product->getDescription()),
            'brand' => $product->getBrand(),
            'keywords' => $product->getKeywords(),
            'features' => self::strings($product->getFeatures()),
            'specifications' => self::specifications($product->getDetails()),
            'variants' => self::variantTitles($product->getVariants()),
            'compatibleCars' => array_values(array_filter(array_map(
                static fn (CarCompatibility $c): ?string => self::carLabel($c),
                $product->getCarCompatibilities()->toArray(),
            ))),

            'category' => null !== $category ? ['id' => $category->getId(), 'title' => $category->getTitle()] : null,
            'subcategory' => null !== $subcategory ? ['id' => $subcategory->getId(), 'title' => $subcategory->getTitle()] : null,
            'seller' => $product->getSeller(),
            'isAvailable' => (bool) $product->isAvailable(),
            'onDeal' => null !== $deal,
            'dealPercent' => $deal?->getDiscountPercent(),
            'dealEndsAt' => $deal?->getCampaign()->getEndsAt()?->format(DateTimeInterface::ATOM),
            'dealCampaign' => null !== $deal ? [
                'id' => $deal->getCampaign()->getId(),
                'slug' => $deal->getCampaign()->getSlug(),
                'title' => $deal->getCampaign()->getTitle(),
            ] : null,
            'primeDelivery' => (bool) $product->isPrimeDelivery(),
            'acceptReturn' => (bool) $product->isAcceptReturn(),
            'extendedWarranty' => (bool) $product->isExtendedWarranty(),
            'sizeSupport' => (bool) $product->isSizeSupport(),
            'sizeType' => $product->getSizeType(),
            'sizeOptions' => $product->getSizeOptions(),
            'overallRating' => $product->getOverallRating(),
            'overallRatingsCounts' => $product->getOverallRatingsCounts(),
            'productRate' => $product->getProductRate(),
            'totalRates' => $product->getTotalRates(),
            'numberOfOrder' => $product->getNumberOfOrder(),
            'createdAt' => $product->getCreatedAt()?->format(DateTimeInterface::ATOM),
            'updatedAt' => $product->getUpdatedAt()?->format(DateTimeInterface::ATOM),
        ];
    }

    private static function plainText(?string $html): ?string
    {
        if (null === $html) {
            return null;
        }
        $text = html_entity_decode(strip_tags(str_replace(['<br', '</p>', '</li>'], ["\n<br", "</p>\n", "</li>\n"], $html)), ENT_QUOTES | ENT_HTML5);
        $text = trim((string) preg_replace('/[ \t]+/u', ' ', $text));

        return '' === $text ? null : mb_substr($text, 0, self::MAX_DESCRIPTION_LENGTH);
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $item): string => is_scalar($item) ? trim((string) $item) : '', $items),
            static fn (string $item): bool => '' !== $item,
        ));
    }

    /**
     * "Name: value" lines from the product details.
     *
     * @return list<string>
     */
    private static function specifications(?array $details): array
    {
        $lines = [];
        foreach ($details ?? [] as $detail) {
            if (!is_array($detail)) {
                continue;
            }
            $name = is_scalar($detail['name'] ?? null) ? trim((string) $detail['name']) : '';
            $value = is_scalar($detail['value'] ?? null) ? trim((string) $detail['value']) : '';
            if ('' !== $value) {
                $lines[] = '' !== $name ? $name . ': ' . $value : $value;
            }
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private static function variantTitles(?array $variants): array
    {
        $titles = [];
        foreach ($variants ?? [] as $variant) {
            $title = is_array($variant) ? ($variant['title'] ?? $variant['name'] ?? null) : null;
            if (is_string($title) && '' !== trim($title)) {
                $titles[] = trim($title);
            }
        }

        return array_values(array_unique($titles));
    }

    private static function carLabel(CarCompatibility $compatibility): ?string
    {
        $car = $compatibility->getAutomobile();
        if (null === $car) {
            return null;
        }
        $label = implode(' ', array_filter([
            $car->getBrand(),
            $car->getModel(),
            $car->getTrim(),
            null !== $car->getYear() ? (string) $car->getYear() : null,
        ], static fn (?string $part): bool => null !== $part && '' !== trim($part)));

        return '' === $label ? null : $label;
    }
}
