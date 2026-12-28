<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\GeminiService;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Test\InMemoryPlatform;

/**
 * Variant clean-up when regenerating product content: size-only variants merged, carrier-locked phones
 * and warranty bundles dropped, and the kept variants rebuilt from the originals.
 */
final class GeminiVariantCleanupTest extends TestCase
{
    public function testCarrierAndWarrantyTitlesAreExcluded(): void
    {
        foreach ([
            'iPhone 15 128GB - Verizon',
            'Galaxy S24 AT&T',
            'Pixel 8 (T-Mobile)',
            'Locked to Cricket Wireless',
            'Boost Mobile - 256GB',
            'iPhone 15 + AppleCare+',
            'With 2-Year Protection Plan',
            'Laptop + 3 Year Warranty',
            'Asurion 2-Year Accident Protection',
        ] as $title) {
            self::assertTrue(GeminiService::isExcludedVariantTitle($title), $title);
        }

        foreach ([
            'iPhone 15 128GB - Unlocked',
            'Unlocked (works with AT&T, T-Mobile, Verizon)',
            'Débloqué - 256 Go',
            'Midnight Black / 256GB',
            'Bass Boost Edition',
            'Red / M',
        ] as $title) {
            self::assertFalse(GeminiService::isExcludedVariantTitle($title), $title);
        }
    }

    public function testRebuildKeepsTheOriginalFieldsAndIgnoresBadIndexes(): void
    {
        $source = [
            ['title' => 'Red / S', 'price' => 20, 'image' => 'red.jpg'],
            ['title' => 'Red / M', 'price' => 22, 'image' => 'red.jpg'],
            ['title' => 'Blue / S', 'price' => 20, 'image' => 'blue.jpg'],
            ['title' => 'Blue + Warranty', 'price' => 30],
        ];

        $rebuilt = GeminiService::rebuildVariants([
            ['index' => 0, 'title' => 'Rouge', 'price' => 999],
            ['index' => 0, 'title' => 'Duplicate'],
            ['index' => 3, 'title' => 'Bleu + garantie'], // excluded before the AI, must not come back
            ['index' => 42, 'title' => 'Invented'],
            ['index' => '2', 'title' => 'Not an int'],
            ['index' => 2, 'title' => '  Bleu '],
        ], $source);

        self::assertSame([
            ['sourceIndex' => 0, 'title' => 'Rouge', 'price' => 20, 'image' => 'red.jpg'],
            ['sourceIndex' => 2, 'title' => 'Bleu', 'price' => 20, 'image' => 'blue.jpg'],
        ], $rebuilt);
    }

    public function testRebuildFallsBackToTheAllowedOriginalsWhenTheAiReturnsNoList(): void
    {
        $source = [['name' => 'Unlocked 128GB', 'price' => 500], ['name' => 'Verizon 128GB', 'price' => 480]];

        self::assertSame([['sourceIndex' => 0, 'name' => 'Unlocked 128GB', 'price' => 500]], GeminiService::rebuildVariants(null, $source));
        self::assertSame([], GeminiService::rebuildVariants([], $source), 'an empty list from the AI (all sizes merged) is kept');
    }

    public function testMergingSizesNeverLosesAPicture(): void
    {
        $source = [
            ['title' => 'Red / S', 'price' => 20],
            ['title' => 'Red / M', 'price' => 22, 'image' => 'red.jpg'],
            ['title' => 'Blue / S', 'price' => 21, 'image' => 'blue.jpg'],
        ];

        self::assertSame([
            ['sourceIndex' => 1, 'title' => 'Rouge', 'price' => 22, 'image' => 'red.jpg'],
            ['sourceIndex' => 2, 'title' => 'Blue / S', 'price' => 21, 'image' => 'blue.jpg'],
        ], GeminiService::rebuildVariants([['index' => 0, 'title' => 'Rouge', 'merged' => [1]]], $source));
        self::assertCount(2, GeminiService::rebuildVariants([], $source), 'sizes only, but with pictures');
    }

    public function testGenerateProductContentCleansTheVariants(): void
    {
        // generateProductContentFor makes two calls: the big rewrite, then a focused title/details translation
        // follow-up (see GeminiService::enforceTitleAndDetailsTranslation). Only the first one sees the variants.
        $sentToAi = [];
        $platform = new InMemoryPlatform(static function ($model, MessageBag $input) use (&$sentToAi): string {
            $sentToAi[] = (string) $input->getUserMessage()?->asText();

            return (string) json_encode([
                'title' => 'Chemise',
                'variants' => [['index' => 0, 'title' => 'Rouge'], ['index' => 3, 'title' => 'Bleu']],
                'sizeType' => 'clothing',
                'isApparel' => true,
            ]);
        });

        $product = (new GeminiService($platform))->generateProductContentFor([
            'title' => 'Shirt',
            'variants' => [
                ['title' => 'Red / S', 'price' => 20],
                ['title' => 'Red / M', 'price' => 20],
                ['title' => 'Red / M + Protection Plan', 'price' => 25],
                ['title' => 'Blue / S', 'price' => 21],
            ],
        ]);

        self::assertStringContainsString('"index": 3', (string) $sentToAi[0]);
        self::assertStringNotContainsString('Protection Plan', (string) $sentToAi[0], 'warranty variants never reach the AI');
        self::assertSame([
            ['sourceIndex' => 0, 'title' => 'Rouge', 'price' => 20],
            ['sourceIndex' => 3, 'title' => 'Bleu', 'price' => 21],
        ], $product['variants']);
        self::assertSame('clothing', $product['sizeType']);
    }

    public function testUnknownSizeTypeBecomesNull(): void
    {
        $platform = new InMemoryPlatform('{"title": "TV", "variants": [], "sizeType": "hat"}');

        $product = (new GeminiService($platform))->generateProductContentFor(['title' => 'TV', 'variants' => []]);

        self::assertNull($product['sizeType']);
        self::assertSame([], $product['variants']);
    }

    public function testOnlyTextFieldsComeFromTheAi(): void
    {
        $platform = new InMemoryPlatform((string) json_encode([
            'title' => 'Téléviseur',
            'usdPrice' => 1,
            'description' => '',
            'details' => [['type' => 'Résolution', 'value' => '4K']],
            'invented' => 'x',
        ]));

        $product = (new GeminiService($platform))->generateProductContentFor([
            'title' => 'TV',
            'usdPrice' => 300,
            'description' => 'A TV',
            'details' => [['type' => 'Resolution', 'value' => '4K'], ['type' => 'Rank', 'value' => '#1']],
        ]);

        self::assertSame('Téléviseur', $product['title']);
        self::assertSame(300, $product['usdPrice']);
        self::assertSame('A TV', $product['description'], 'an empty answer keeps the original');
        self::assertSame([['type' => 'Résolution', 'value' => '4K']], $product['details']);
        self::assertArrayNotHasKey('invented', $product);
    }

    public function testTitleAndDetailsTranslationFollowUpOverridesTheBigRewrite(): void
    {
        // The big rewrite call left the title and a detail untranslated; the focused follow-up call fixes both.
        $calls = 0;
        $platform = new InMemoryPlatform(static function () use (&$calls): string {
            ++$calls;

            return 1 === $calls
                ? (string) json_encode(['title' => 'TV', 'details' => [['type' => 'Resolution', 'value' => '4K']]])
                : (string) json_encode(['title' => 'Télé', 'details' => [['type' => 'Résolution', 'value' => '4K']]]);
        });

        $product = (new GeminiService($platform))->generateProductContentFor([
            'title' => 'TV',
            'details' => [['type' => 'Resolution', 'value' => '4K']],
        ]);

        self::assertSame(2, $calls);
        self::assertSame('Télé', $product['title']);
        self::assertSame([['type' => 'Résolution', 'value' => '4K']], $product['details']);
    }

    public function testTitleAndDetailsTranslationFollowUpIsIgnoredWhenItDropsAnEntry(): void
    {
        // The follow-up came back with fewer details than it was given: not trusted, the big rewrite's answer stands.
        $calls = 0;
        $platform = new InMemoryPlatform(static function () use (&$calls): string {
            ++$calls;

            return 1 === $calls
                ? (string) json_encode(['title' => 'Télévision', 'details' => [['type' => 'Résolution', 'value' => '4K'], ['type' => 'Marque', 'value' => 'Acme']]])
                : (string) json_encode(['title' => 'Télévision', 'details' => [['type' => 'Résolution', 'value' => '4K']]]);
        });

        $product = (new GeminiService($platform))->generateProductContentFor([
            'title' => 'TV',
            'details' => [['type' => 'Resolution', 'value' => '4K'], ['type' => 'Brand', 'value' => 'Acme']],
        ]);

        self::assertSame(
            [['type' => 'Résolution', 'value' => '4K'], ['type' => 'Marque', 'value' => 'Acme']],
            $product['details'],
        );
    }

    public function testNonApparelKeepsEverySize(): void
    {
        $source = [['title' => '55 inch'], ['title' => '65 inch']];

        self::assertSame(
            [['sourceIndex' => 0, 'title' => '55 inch'], ['sourceIndex' => 1, 'title' => '65 pouces']],
            GeminiService::rebuildVariants([['index' => 1, 'title' => '65 pouces']], $source, true),
        );
    }
}
