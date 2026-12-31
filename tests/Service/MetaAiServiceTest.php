<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Exception\MetaAiException;
use App\Service\MetaAiService;
use App\Service\SecretManagerService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Image generation through the Meta Model API. Meta is never called: the HTTP client is mocked.
 */
final class MetaAiServiceTest extends TestCase
{
    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $requests = [];

    /**
     * @param list<JsonMockResponse> $responses
     */
    private function service(array $responses = []): MetaAiService
    {
        $this->requests = [];
        $responses = [] === $responses ? [self::imageResponse()] : $responses;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): JsonMockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($responses) ?? self::imageResponse();
        });

        $secrets = $this->createStub(SecretManagerService::class);
        $secrets->method('getSecret')->willReturnCallback(
            static fn (string $name): string => 'meta_ai_api_key' === $name ? "LLM_test_key\n" : throw new RuntimeException('Unexpected secret ' . $name),
        );

        return new MetaAiService($secrets, $client);
    }

    private static function imageResponse(): JsonMockResponse
    {
        return new JsonMockResponse(['created' => 1, 'data' => [['b64_json' => base64_encode('jpeg-bytes')]], 'output_format' => 'jpeg']);
    }

    private static function image(): Image
    {
        return Image::fromDataUrl('data:image/png;base64,' . base64_encode('png'));
    }

    /** @return array<string, mixed> */
    private function sentBody(int $request = 0): array
    {
        return json_decode((string) $this->requests[$request]['options']['body'], true);
    }

    public function testEditsThePhotoWithTheKeyFromSecretManager(): void
    {
        $result = $this->service()->generateProductImage('polish', self::image(), ['title' => 'Nike Air Max 90']);

        self::assertSame(['image' => ['mimeType' => 'image/jpeg', 'data' => base64_encode('jpeg-bytes')], 'text' => null], $result);
        self::assertSame('POST', $this->requests[0]['method']);
        self::assertSame('https://api.meta.ai/v1/images/edits', $this->requests[0]['url']);
        self::assertContains('Authorization: Bearer LLM_test_key', $this->requests[0]['options']['headers']);

        $body = $this->sentBody();
        self::assertSame('muse-image-1.0', $body['model']);
        self::assertSame(1, $body['n']);
        self::assertSame('b64_json', $body['response_format']);
        self::assertSame('jpeg', $body['output_format'], 'the lightest format the catalog stores');
        self::assertSame([['image_url' => 'data:image/png;base64,' . base64_encode('png')]], $body['images']);
        self::assertStringNotContainsString('photographer', $body['prompt'], 'polish keeps its prompt short');
        self::assertStringContainsString('Product: Nike Air Max 90', $body['prompt']);
    }

    public function testPolishIgnoresTheAspectRatio(): void
    {
        $service = $this->service([self::imageResponse(), self::imageResponse()]);

        $service->generateProductImage('polish', self::image(), [], '16:9');
        self::assertArrayNotHasKey('size', $this->sentBody(0), 'polish keeps the source framing');

        $service->generateProductImage('showcase', self::image(), ['style' => 'studio'], '16:9');
        self::assertSame('1792x1024', $this->sentBody(1)['size']);
    }

    public function testShowcaseSendsTheReferencePhotosButPolishDoesNot(): void
    {
        $service = $this->service([self::imageResponse(), self::imageResponse()]);
        $references = [self::image(), self::image(), self::image(), self::image()];

        $service->generateProductImage('showcase', self::image(), ['style' => 'studio'], null, $references);
        self::assertCount(1 + MetaAiService::MAX_REFERENCE_IMAGES, $this->sentBody(0)['images'], 'source + at most 3 references');
        self::assertStringContainsString('the 3 other(s) show other views', $this->sentBody(0)['prompt']);

        $service->generateProductImage('polish', self::image(), [], null, $references);
        self::assertCount(1, $this->sentBody(1)['images'], 'polish only works on its source photo');
    }

    public function testAContentPolicyBlockIsReportedAsText(): void
    {
        $service = $this->service([new JsonMockResponse(
            ['error' => ['type' => 'invalid_request_error', 'code' => 'content_policy_violation', 'param' => 'prompt', 'message' => 'Blocked by policy.']],
            ['http_code' => 400],
        )]);

        self::assertSame(['image' => null, 'text' => 'Blocked by policy.'], $service->generateProductImage('polish', self::image()));
    }

    public function testAnApiErrorThrows(): void
    {
        $service = $this->service([new JsonMockResponse(['error' => ['type' => 'server_error', 'message' => 'Try again']], ['http_code' => 503])]);

        $this->expectException(MetaAiException::class);
        $this->expectExceptionMessage('Try again');
        $service->generateProductImage('polish', self::image());
    }

    public function testAMissingSecretThrows(): void
    {
        $secrets = $this->createStub(SecretManagerService::class);
        $secrets->method('getSecret')->willThrowException(new RuntimeException('NOT_FOUND'));
        $service = new MetaAiService($secrets, new MockHttpClient());

        $this->expectException(MetaAiException::class);
        $service->generateProductImage('polish', self::image());
    }

    public function testPolishOnlyFixesResolutionShadowsAndTextLanguage(): void
    {
        $prompt = MetaAiService::buildProductImagePrompt('polish', [
            'title' => 'Nike Air Max 90',
            'category' => 'Mode',
            'subcategory' => 'Chaussures',
            'style' => 'worn',
        ]);

        self::assertStringContainsString('Product: Nike Air Max 90', $prompt);
        self::assertStringContainsString('Category: Mode > Chaussures', $prompt);
        self::assertStringContainsString('Make ONLY these three changes', $prompt);
        self::assertStringContainsString('- Resolution: upscale it', $prompt);
        self::assertStringContainsString('- Shadows: reduce harsh or dark shadows', $prompt);
        self::assertStringContainsString('Change NOTHING else', $prompt);
        self::assertStringNotContainsString('Remove every tag', $prompt);
        self::assertStringNotContainsString('white seamless background', $prompt);
        // A style only applies to showcase shots.
        self::assertStringNotContainsString(MetaAiService::IMAGE_STYLES['worn'], $prompt);
    }

    public function testShowcaseFollowsTheStyleAndSubcategory(): void
    {
        $prompt = MetaAiService::buildProductImagePrompt('showcase', [
            'subcategory' => 'Chaussures',
            'style' => 'worn',
            'specs' => ['Weight: 300 g'],
        ]);

        self::assertStringContainsString('styled for its category (Chaussures)', $prompt);
        self::assertStringContainsString('Shot: Show one person wearing the product', $prompt);
        // Outside the specs display, specs are facts for precision, not callouts to draw.
        self::assertStringNotContainsString('Key specifications to highlight', $prompt);
        self::assertStringContainsString('- Specification: Weight: 300 g', $prompt);
    }

    public function testFashionNeverGetsASpecGraphic(): void
    {
        $prompt = MetaAiService::buildProductImagePrompt('showcase', ['category' => 'Mode Homme', 'subcategory' => 'Montres et Bijoux', 'style' => 'specs']);

        self::assertStringNotContainsString(MetaAiService::IMAGE_STYLES['specs'], $prompt);
        self::assertStringContainsString('Add no text, specifications', $prompt);
    }

    public function testTheModelIsAskedToSpotFashionWhenTheCategoryDoesNot(): void
    {
        $unknown = MetaAiService::buildProductImagePrompt('showcase', ['title' => 'Casio F-91W', 'style' => 'specs']);
        $fashion = MetaAiService::buildProductImagePrompt('showcase', ['category' => 'Mode Homme', 'style' => 'worn']);

        self::assertStringContainsString('is this a fashion item', $unknown);
        self::assertStringNotContainsString('is this a fashion item', $fashion);
    }

    public function testTheBackViewMayShowWhatThePhotosDoNot(): void
    {
        $back = MetaAiService::buildProductImagePrompt('showcase', ['title' => 'Casio F-91W', 'style' => 'back']);

        self::assertStringContainsString('Only if none does', $back);
        self::assertStringNotContainsString('never invent a side', $back);
        self::assertStringNotContainsString('is this a fashion item', $back);
    }

    public function testAutoStyleShowsOtherProductsOnTheirOwn(): void
    {
        $prompt = MetaAiService::buildProductImagePrompt('showcase', ['category' => 'Electronique', 'style' => 'auto']);

        self::assertStringContainsString('Shot: ' . MetaAiService::IMAGE_STYLES['studio'], $prompt);
    }

    public function testShowcaseUsesTheKnownProductDetailsForPrecision(): void
    {
        $prompt = MetaAiService::buildProductImagePrompt('showcase', [
            'title' => 'Google Pixel 10 Pro XL',
            'brand' => 'Google',
            'description' => '<p>The <b>Pixel 10 Pro XL</b>   in Moonstone,</p><p>with a 6.8" screen.</p>',
            'features' => ['Tensor G5 chip', '  ', 'Triple rear camera'],
            'specs' => ['Colour: Moonstone'],
            'style' => 'lifestyle',
        ]);

        self::assertStringContainsString('Brand: Google', $prompt);
        self::assertStringContainsString('Product facts (use them to get the exact model, variant, colour, material and size right', $prompt);
        self::assertStringContainsString('- Description: The Pixel 10 Pro XL in Moonstone,with a 6.8" screen.', $prompt, 'HTML is stripped');
        self::assertStringContainsString("- Feature: Tensor G5 chip\n- Feature: Triple rear camera\n- Specification: Colour: Moonstone", $prompt);
    }

    public function testShowcaseWithoutDetailsHasNoFactsSection(): void
    {
        self::assertStringNotContainsString('Product facts', MetaAiService::buildProductImagePrompt('showcase', ['style' => 'studio', 'features' => [' ']]));
    }

    public function testEveryTextOnAShowcaseImageIsFrench(): void
    {
        foreach (array_keys(MetaAiService::IMAGE_STYLES) as $style) {
            $prompt = MetaAiService::buildProductImagePrompt('showcase', ['style' => $style, 'specs' => ['Weight: 300 g']]);

            self::assertStringContainsString('every word written in the image', $prompt, $style);
            self::assertStringContainsString('must be in French', $prompt, $style);
            self::assertStringContainsString('Keep brand names, model names and numbers exactly as they are', $prompt, $style);
        }
        self::assertStringContainsString('short, legible French labels', MetaAiService::IMAGE_STYLES['specs']);
    }

    public function testPolishLeavesTheWallpaperAndStickersAloneByDefault(): void
    {
        $prompt = MetaAiService::buildProductImagePrompt('polish', ['title' => 'ASUS ROG Strix G16']);

        self::assertStringContainsString('Make ONLY these three changes', $prompt);
        self::assertStringNotContainsString('wallpaper', $prompt);
        self::assertStringNotContainsString('sticker', $prompt);
    }

    public function testEditWallpaperGivesALaptopItsSystemWallpaperAndOnlyItsChipStickers(): void
    {
        $prompt = MetaAiService::buildProductImagePrompt('polish', [
            'title' => 'HP Pavilion 15 Intel Core i5',
            'category' => 'Ordinateurs',
            'subcategory' => 'PC portables',
            'specs' => ['Processeur: Intel Core i5-1335U', 'Carte graphique: Intel Iris Xe', 'RAM: 16 Go'],
            'editWallpaper' => true,
        ]);

        self::assertStringContainsString('Make ONLY these five changes', $prompt);
        self::assertStringContainsString('- Screen wallpaper: show the default Windows 11 desktop wallpaper ("Bloom")', $prompt);
        self::assertStringContainsString('This change is required: replace whatever the screen shows now', $prompt);
        self::assertStringContainsString('except the processor sticker', $prompt);
        self::assertStringContainsString('ONLY for a chip named in the product name or the specifications below; never invent a chip', $prompt);
        self::assertStringContainsString('- Processeur: Intel Core i5-1335U', $prompt);
        self::assertStringContainsString('- Carte graphique: Intel Iris Xe', $prompt);
        // Only the chip specifications go along.
        self::assertStringNotContainsString('RAM: 16 Go', $prompt);
        self::assertStringNotContainsString('key art', $prompt);
        self::assertStringContainsString('Apart from the screen wallpaper and the stickers above', $prompt);
        self::assertStringContainsString('The screen wallpaper, text and sticker changes are for laptops only. If the product is not a laptop, skip them', $prompt);
        self::assertStringContainsString('skip the wallpaper only when no part of the screen can be seen at all', $prompt);
        // The changes are one list: the screen first, the laptop-only note after the last change.
        self::assertLessThan(strpos($prompt, '- Text: remove ALL'), strpos($prompt, '- Screen wallpaper'));
        self::assertGreaterThan(strpos($prompt, '- Stickers'), strpos($prompt, 'for laptops only'));
        // Strict: every text goes, nothing is translated.
        self::assertStringContainsString('- Text: remove ALL written text from the image', $prompt);
        self::assertStringContainsString('The only writing allowed to remain is the processor and graphics card stickers', $prompt);
        self::assertStringNotContainsString('translate every word', $prompt);
    }

    /**
     * @return iterable<string, array{array{title: string, subcategory?: string}}>
     */
    public static function gamingLaptops(): iterable
    {
        yield 'gaming in the name' => [['title' => 'Lenovo IdeaPad Gaming 3']];
        yield 'gaming range' => [['title' => 'ASUS ROG Strix G16 RTX 4060']];
        yield 'msi range' => [['title' => 'MSI Katana 15']];
        yield 'gaming subcategory' => [['title' => 'Laptop 15"', 'subcategory' => 'PC portables gamer']];
    }

    /**
     * @param array{title: string, subcategory?: string} $product
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('gamingLaptops')]
    public function testEditWallpaperPutsAWellKnownGameOnAGamingLaptop(array $product): void
    {
        $prompt = MetaAiService::buildProductImagePrompt('polish', [...$product, 'editWallpaper' => true]);

        self::assertStringContainsString('this is a gaming laptop', $prompt);
        self::assertStringContainsString("without the game's title or logo", $prompt);
        self::assertStringContainsString('This change is required', $prompt);
        $games = array_filter(MetaAiService::GAMING_WALLPAPERS, static fn (string $game): bool => str_contains($prompt, 'key art of the game ' . $game . ' as its desktop wallpaper'));
        self::assertCount(1, $games);
        self::assertStringNotContainsString('default desktop wallpaper', $prompt);
    }

    public function testAVariantWithSpecsGetsASmallSpecCard(): void
    {
        $prompt = MetaAiService::buildProductImagePrompt('polish', [
            'title' => 'Samsung Galaxy S24 - 256GB / Black',
            'variantSpecs' => ['256GB', ' ', 'Black', 'A', 'B', 'too many'],
        ]);

        self::assertStringContainsString('Make ONLY these four changes', $prompt);
        self::assertStringContainsString('- Variant card: add one small, compact spec card at the bottom of the image', $prompt);
        // Icon and text items, small text: not a plain block of text.
        self::assertStringContainsString('a small, simple line icon matching it', $prompt);
        self::assertStringContainsString('side by side in one row', $prompt);
        self::assertStringContainsString('The text is small', $prompt);
        self::assertStringContainsString('No title, no plain paragraph of text', $prompt);
        self::assertStringContainsString("  - 256GB\n  - Black\n  - A\n  - B", $prompt);
        self::assertStringNotContainsString('too many', $prompt);
        self::assertStringContainsString('do not add any apart from the variant card below', $prompt);
        self::assertStringContainsString('Do not remove, add, move or restyle anything apart from adding the variant card.', $prompt);
    }

    public function testTheVariantCardSurvivesTheLaptopTextRemoval(): void
    {
        $prompt = MetaAiService::buildProductImagePrompt('polish', [
            'title' => 'HP Pavilion 15 - 16GB / 512GB',
            'variantSpecs' => ['16GB', '512GB'],
            'editWallpaper' => true,
        ]);

        self::assertStringContainsString('Make ONLY these six changes', $prompt);
        self::assertStringContainsString('and the variant card when one is asked for', $prompt);
        self::assertStringContainsString('Apart from the screen wallpaper, the stickers and the variant card above', $prompt);
    }

    public function testNoVariantCardWithoutSpecs(): void
    {
        $prompt = MetaAiService::buildProductImagePrompt('polish', ['title' => 'Phone', 'variantSpecs' => []]);

        self::assertStringNotContainsString('Variant card', $prompt);
        self::assertStringContainsString('If the image has no text, do not add any.', $prompt);
    }

    /**
     * @return iterable<string, array{array{title: string, brand?: string}, string}>
     */
    public static function laptopSystems(): iterable
    {
        yield 'windows laptop' => [['title' => 'Dell XPS 13'], 'default Windows 11 desktop wallpaper ("Bloom")'];
        yield 'macbook' => [['title' => 'MacBook Air M3'], 'default macOS desktop wallpaper of a MacBook'];
        yield 'apple brand' => [['title' => 'Air 13 M3', 'brand' => 'Apple'], 'default macOS desktop wallpaper'];
        yield 'chromebook' => [['title' => 'Acer Chromebook 314'], 'default ChromeOS desktop wallpaper of a Chromebook'];
    }

    /**
     * @param array{title: string, brand?: string} $product
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('laptopSystems')]
    public function testTheWallpaperIsTheOneOfTheLaptopsSystem(array $product, string $wallpaper): void
    {
        $prompt = MetaAiService::buildProductImagePrompt('polish', [...$product, 'editWallpaper' => true]);

        self::assertStringContainsString('- Screen wallpaper: show the ' . $wallpaper, $prompt);
    }

    public function testShowcaseIgnoresEditWallpaper(): void
    {
        $prompt = MetaAiService::buildProductImagePrompt('showcase', ['title' => 'MSI Katana 15', 'style' => 'studio', 'editWallpaper' => true]);

        self::assertStringNotContainsString('wallpaper', $prompt);
    }

    public function testPolishGetsNoFactsAndAddsNoText(): void
    {
        $prompt = MetaAiService::buildProductImagePrompt('polish', [
            'title' => 'Shirt',
            'brand' => 'Uniqlo',
            'description' => 'Cotton shirt',
            'features' => ['Slim fit'],
            'specs' => ['Material: cotton'],
        ]);

        self::assertStringContainsString('Brand: Uniqlo', $prompt);
        self::assertStringNotContainsString('Product facts', $prompt);
        self::assertStringContainsString('If the image has no text, do not add any', $prompt);
        self::assertStringContainsString('Do not remove, add, move or restyle anything', $prompt);
    }

    public function testTextIsFrenchInMontserratOnPolishAndShowcase(): void
    {
        $prompt = MetaAiService::buildProductImagePrompt('polish', ['title' => 'Shirt']);

        self::assertStringContainsString('translate every word of it into French', $prompt);
        self::assertStringContainsString('in the Montserrat typeface', $prompt);
        self::assertStringContainsString('Keep brand names, model names, logos and numbers exactly as they are', $prompt);
        // Showcase shots write their text in the same typeface.
        self::assertStringContainsString('in the Montserrat typeface', MetaAiService::buildProductImagePrompt('showcase', ['title' => 'Shirt', 'style' => 'specs']));
    }

    public function testSpecsDisplayListsAtMostSixSpecs(): void
    {
        $specs = array_map(static fn (int $i): string => 'Spec ' . $i, range(1, 8));

        $prompt = MetaAiService::buildProductImagePrompt('showcase', ['style' => 'specs', 'specs' => $specs]);

        self::assertStringContainsString("Key specifications to highlight:\n- Spec 1", $prompt);
        self::assertStringContainsString('- Spec 6', $prompt);
        self::assertStringNotContainsString('Spec 7', $prompt);
    }

    public function testAddsTheStoreInstructions(): void
    {
        $prompt = MetaAiService::buildProductImagePrompt('showcase', ['style' => 'studio', 'instructions' => 'Use a dark background']);

        self::assertStringEndsWith('Additional instructions from the store: Use a dark background', $prompt);
    }

    public function testShowcaseCopiesThePhotosNotTheModelsMemory(): void
    {
        $prompt = MetaAiService::buildProductImagePrompt('showcase', ['title' => 'Google Pixel 10 Pro XL', 'style' => 'studio', 'referenceCount' => 2]);

        self::assertStringContainsString('the 2 other(s) show other views of the same product', $prompt);
        self::assertStringContainsString('do NOT draw the product from your memory of that name', $prompt);
        self::assertStringContainsString('never invent a side, back or detail you cannot see', $prompt);

        $withoutReferences = MetaAiService::buildProductImagePrompt('showcase', ['style' => 'studio']);
        self::assertStringNotContainsString('other views', $withoutReferences);
    }
}
