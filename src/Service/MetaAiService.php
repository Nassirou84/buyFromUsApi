<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\MetaAiException;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

use function array_slice;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function sprintf;

/**
 * All catalog image generation, through the Meta Model API (model `muse-image-1.0`).
 * Every call is an image edit: the product photo(s) go in, one catalog image comes out (JPEG).
 *
 * @see https://dev.meta.ai/docs/api-reference/images
 */
class MetaAiService
{
    public const API_KEY_SECRET = 'meta_ai_api_key';
    private const BASE_URL = 'https://api.meta.ai/v1';
    private const IMAGE_MODEL = 'muse-image-1.0';
    private const TIMEOUT_SECONDS = 120;

    public const IMAGE_ASPECT_RATIOS = ['1:1', '3:4', '4:3', '9:16', '16:9'];

    /** Meta only takes a size, which sets the aspect ratio of the output. */
    private const SIZES = [
        '1:1' => '1024x1024',
        '3:4' => '768x1024',
        '4:3' => '1024x768',
        '9:16' => '1024x1792',
        '16:9' => '1792x1024',
    ];

    /** `polish` cleans up the source photo into the main image; `showcase` stages the product in a new shot. */
    public const IMAGE_MODE_POLISH = 'polish';
    public const IMAGE_MODE_SHOWCASE = 'showcase';
    public const IMAGE_MODES = [self::IMAGE_MODE_POLISH, self::IMAGE_MODE_SHOWCASE];

    /** Extra photos of the product (other views) a showcase shot may get besides its source photo. */
    public const MAX_REFERENCE_IMAGES = 3;

    private const MAX_CALLOUT_SPECS = 6;
    private const MAX_FACT_SPECS = 12;
    private const MAX_FACT_FEATURES = 6;
    private const MAX_DESCRIPTION_LENGTH = 800;

    /** Category words that mark a product as worn on the body (French or English). */
    private const APPAREL_PATTERN = '/\b(v[êe]tements?|chaussures?|habillement|mode|fashion|clothing|clothes|apparel|shoes?|sneakers?|bottes?|robes?|chemises?|pantalons?|vestes?)\b/iu';

    private const APPAREL_DIRECTION = 'Show one person wearing the product, in the style of a leading sportswear '
        . 'brand\'s online store: a plain light grey studio backdrop, soft even light and a relaxed, confident pose. Frame '
        . 'the shot around the product so it fills the picture and is the sharp focus, cropping out what is not needed. '
        . 'Everything else worn, shoes included when they are not the product, stays plain and understated. Add no logos '
        . 'or text. Do not show the face in close-up. For children\'s or baby items, use a mannequin instead of a person.';

    /** For a product whose category doesn't say it is fashion: the image model judges from the photos. */
    private const FASHION_CHECK = 'Check the photos first: is this a fashion item (clothing, shoes, bags, watches, '
        . 'jewelry, eyewear, hats, belts or any other wearable accessory)? If it is NOT, ignore this paragraph. If it is, '
        . 'it overrides the Shot above, and add no text, specifications, labels, callouts or graphics of any kind. '
        . self::APPAREL_DIRECTION;

    /** Words in the product name or category that mark a gaming laptop (French or English, and the gaming ranges). */
    private const GAMING_PATTERN = '/\\b(gaming|gamer|jeux?\\s+vid[ée]o|rog|tuf|legion|predator|nitro|omen|victus|alienware|aorus|'
        . 'razer\\s+blade|msi\\s+(katana|raider|stealth|titan|cyborg|crosshair|vector|pulse|sword))\\b/iu';

    /** Well-known games whose key art becomes a gaming laptop's wallpaper; one is picked at random. */
    public const GAMING_WALLPAPERS = [
        'Cyberpunk 2077', 'Elden Ring', 'Call of Duty', 'Fortnite', 'Valorant', 'League of Legends', 'Apex Legends',
        'God of War', 'Halo', 'Forza Horizon', 'The Witcher 3', 'Assassin\'s Creed', 'Red Dead Redemption 2',
    ];

    /** Spec names that carry the processor or the graphics card, for the stickers of an edited wallpaper. */
    private const CHIP_SPEC_PATTERN = '/(processeur|processor|cpu|chip|puce|graphi|gpu|vid[ée]o)/iu';

    /** Closes the list of polish changes when the laptop edit is on. */
    private const LAPTOP_ONLY_NOTE = 'The screen wallpaper, text and sticker changes are for laptops only. If the product is not '
        . 'a laptop, skip them and leave its text, stickers and screen exactly as they are. If it is a laptop, skip the '
        . 'wallpaper only when no part of the screen can be seen at all (a closed lid, or a view of the back).';

    /** Lines a variant card may list. */
    public const MAX_VARIANT_SPECS = 4;

    private const NUMBER_WORDS = [3 => 'three', 4 => 'four', 5 => 'five', 6 => 'six'];

    private const MODEL_DEFAULT = 'Any person or mannequin shown has dark Black skin, unless the additional instructions '
        . 'ask otherwise.';

    /** Showcase shot types, each with its art direction. `auto` picks one from the product's category. */
    public const IMAGE_STYLE_AUTO = 'auto';
    public const IMAGE_STYLES = [
        self::IMAGE_STYLE_AUTO => '',
        'worn' => 'Show a person naturally wearing or using the product, as a fashion or lifestyle model would. '
            . 'The product is the hero of the shot: in focus, clearly visible and well lit. Do not show the face in close-up.',
        'specs' => 'Create a clean product infographic: the product on a plain light background with a few tidy callouts '
            . 'or icons highlighting its key specifications listed below. Use short, legible French labels and nothing else.',
        'lifestyle' => 'Place the product in a realistic, attractive real-life setting where it is typically used, '
            . 'with natural light and a tasteful, uncluttered background.',
        'studio' => 'Shoot the product on a seamless white or very light studio background, from a slightly different '
            . 'angle than the main reference photo but only showing sides visible in the reference photos, '
            . 'with soft even lighting and a subtle natural shadow.',
        'detail' => 'Zoom right in on the product to show its quality: a close-up macro shot of its material, finish, '
            . 'stitching or build, using a detail clearly visible in the reference photos, with shallow depth of field.',
        'back' => 'Turn the product around and show its other side (the back). If it is something worn, show it worn, '
            . 'seen from behind.',
        'side' => 'Show the product from the side, in profile. If it is something worn, show it worn, seen from the side.',
        'ports' => 'Take a sharp close-up of the product\'s ports, buttons and connectors as visible in the reference photos.',
    ];

    // The images API has no system message: this brief opens every prompt.
    private const PHOTOGRAPHER_BRIEF = <<<TEXT
You are a senior e-commerce product photographer and retoucher working for an online store.
You produce clean, realistic, high-resolution catalog images that make customers want to buy.
The attached photo shows the real product: always keep it exactly as it is (shape, proportions, colours,
materials, logos printed on the product itself, buttons, ports, stitching). Never invent features, never change
the model or colour, never add extra products. Output exactly one image.
The image must be lightweight for a fast web page (180 KB at most): keep backgrounds clean and simple, without
grain, noise or busy textures that are not part of the product.
TEXT;

    public function __construct(
        private readonly SecretManagerService $secretManager,
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    /**
     * Turns a product photo into catalog imagery, briefed as a professional e-commerce photographer.
     *
     * @param array{title?: string|null, brand?: string|null, category?: string|null, subcategory?: string|null, description?: string|null, features?: list<string>, style?: string|null, specs?: list<string>, instructions?: string|null, editWallpaper?: bool, variantSpecs?: list<string>} $context
     * @param list<Image>                                                                                                                                                                                                                   $references other photos of the same product (showcase only), so the model copies the real
     *                                                                                                                                                                                                                                                  product instead of drawing it from memory
     *
     * @return array{image: array{mimeType: string, data: string}|null, text: string|null} base64 image data; null (with
     *                                                                                     Meta's reason) when the request was blocked by its content policy
     *
     * @throws MetaAiException when Meta AI cannot be reached or rejects the request
     */
    public function generateProductImage(string $mode, Image $source, array $context = [], ?string $aspectRatio = null, array $references = []): array
    {
        $references = self::IMAGE_MODE_POLISH === $mode ? [] : array_slice($references, 0, self::MAX_REFERENCE_IMAGES);
        $context['referenceCount'] = count($references);

        $body = [
            'model' => self::IMAGE_MODEL,
            // Polishing has its own short, complete brief: the photographer's one is only for new shots.
            'prompt' => (self::IMAGE_MODE_POLISH === $mode ? '' : self::PHOTOGRAPHER_BRIEF . "\n\n")
                . self::buildProductImagePrompt($mode, $context),
            // The source photo first: the prompt calls it the main reference.
            'images' => array_map(
                static fn (Image $image): array => ['image_url' => $image->asDataUrl()],
                [$source, ...$references],
            ),
            'n' => 1,
            'response_format' => 'b64_json',
            // Meta has no size or quality option: JPEG is its lightest format the catalog stores. The controller
            // then brings anything still heavier than ImageFormatConverter::MAX_OUTPUT_BYTES under it.
            'output_format' => 'jpeg',
        ];
        // A polished image keeps the source framing, so a forced aspect ratio (which would recrop it) only applies to showcase shots.
        if (self::IMAGE_MODE_POLISH !== $mode && null !== $aspectRatio && isset(self::SIZES[$aspectRatio])) {
            $body['size'] = self::SIZES[$aspectRatio];
        }

        try {
            $response = $this->httpClient->request('POST', self::BASE_URL . '/images/edits', [
                'auth_bearer' => trim($this->secretManager->getSecret(self::API_KEY_SECRET)),
                'json' => $body,
                'timeout' => self::TIMEOUT_SECONDS,
            ]);
            $status = $response->getStatusCode();
            $data = $response->toArray(false);
        } catch (HttpClientException $e) {
            throw new MetaAiException('Meta AI could not be reached: ' . $e->getMessage(), 0, $e);
        } catch (Throwable $e) {
            // Secret Manager failures (missing secret, credentials).
            throw new MetaAiException('Meta AI is not available: ' . $e->getMessage(), 0, $e);
        }

        $error = is_array($data['error'] ?? null) ? $data['error'] : null;
        if (200 !== $status || null !== $error) {
            $message = is_string($error['message'] ?? null) ? $error['message'] : 'HTTP ' . $status;
            if ('content_policy_violation' === ($error['code'] ?? null)) {
                return ['image' => null, 'text' => $message];
            }

            throw new MetaAiException('Meta AI rejected the request: ' . $message, $status);
        }

        $base64 = $data['data'][0]['b64_json'] ?? null;
        if (!is_string($base64) || '' === $base64) {
            $revised = $data['data'][0]['revised_prompt'] ?? null;

            return ['image' => null, 'text' => is_string($revised) ? $revised : null];
        }

        $format = is_string($data['output_format'] ?? null) ? strtolower($data['output_format']) : 'jpeg';

        return [
            'image' => ['mimeType' => 'jpg' === $format ? 'image/jpeg' : 'image/' . $format, 'data' => $base64],
            'text' => null,
        ];
    }

    /**
     * @param array{title?: string|null, brand?: string|null, category?: string|null, subcategory?: string|null, description?: string|null, features?: list<string>, style?: string|null, specs?: list<string>, instructions?: string|null, editWallpaper?: bool, variantSpecs?: list<string>, referenceCount?: int} $context
     */
    public static function buildProductImagePrompt(string $mode, array $context): string
    {
        $lines = [];
        $product = trim((string) ($context['title'] ?? ''));
        if ('' !== $product) {
            $lines[] = 'Product: ' . $product;
        }
        $brand = trim((string) ($context['brand'] ?? ''));
        if ('' !== $brand) {
            $lines[] = 'Brand: ' . $brand;
        }
        $category = implode(' > ', array_filter([trim((string) ($context['category'] ?? '')), trim((string) ($context['subcategory'] ?? ''))]));
        if ('' !== $category) {
            $lines[] = 'Category: ' . $category;
        }

        if (self::IMAGE_MODE_POLISH === $mode) {
            // The main image must stay the source photo: only its resolution, its shadows and the language of its
            // text change. The store sells in French, so any visible text is rewritten in French, in the store's font.
            $wallpaper = true === ($context['editWallpaper'] ?? false);
            // A variant's own specs (electronics), shown on a small card: the one text the polish adds.
            $variantSpecs = array_slice(self::cleanList($context['variantSpecs'] ?? []), 0, self::MAX_VARIANT_SPECS);
            $changes = 3 + ($wallpaper ? 2 : 0) + ([] !== $variantSpecs ? 1 : 0);
            $lines[] = 'Task: enhance the attached photo for use as the main catalog image. Make ONLY these '
                . self::NUMBER_WORDS[$changes] . ' changes:';
            $lines[] = '- Resolution: upscale it and make it sharper and cleaner (remove blur, noise, pixelation and compression artifacts).';
            $lines[] = '- Shadows: reduce harsh or dark shadows so the product is evenly lit.';
            if ($wallpaper) {
                // Laptop edit: strict, the only writing left is the chip stickers (and what is printed on the laptop itself).
                array_push($lines, ...self::wallpaperChanges($context));
            } else {
                $lines[] = '- Text: if the image shows any written text (labels, callouts, captions, badges, specification names and '
                    . 'values, units), translate every word of it into French and rewrite it in the Montserrat typeface, in the same '
                    . 'place, size, colour and weight. Keep brand names, model names, logos and numbers exactly as they are. If the '
                    . 'image has no text, do not add any' . ([] !== $variantSpecs ? ' apart from the variant card below.' : '.');
            }
            if ([] !== $variantSpecs) {
                $lines[] = '- Variant card: add one small, compact spec card at the bottom of the image, like the spec badges of a '
                    . 'premium electronics store: a rounded white or light grey card, centred, with a subtle shadow, never covering '
                    . 'the product, taking at most a fifth of the image height. Inside, show each specification below as one item: '
                    . 'a small, simple line icon matching it (a memory chip for RAM, a drive for storage, a processor for a CPU, a '
                    . 'screen for a display size, a battery for capacity, a plug or lightning bolt for power, a colour dot for a '
                    . 'colour, a generic tag otherwise) followed by its short text. Lay the items out side by side in one row (two '
                    . 'rows if they do not fit), evenly spaced, with the icons in one accent colour. The text is small (clearly '
                    . 'smaller than any heading, but legible), medium weight, dark grey, translated into French and written in the '
                    . 'Montserrat typeface. No title, no plain paragraph of text. Keep numbers, units, brand and model names exactly '
                    . 'as they are. Show only these items, nothing else:';
                foreach ($variantSpecs as $spec) {
                    $lines[] = '  - ' . $spec;
                }
            }
            if ($wallpaper) {
                $lines[] = self::LAPTOP_ONLY_NOTE;
            }
            $lines[] = $wallpaper
                ? 'Change NOTHING else: keep exactly the same product, background, framing, crop, camera angle, composition '
                    . 'and colours (the screen excepted). Apart from the screen wallpaper' . ([] !== $variantSpecs ? ', the stickers and the variant card' : ' and the stickers')
                    . ' above, do not remove, add, move or restyle anything.'
                : 'Change NOTHING else: keep exactly the same product, background, framing, crop, camera angle, composition, colours, '
                    . 'tags and labels. Do not remove, add, move or restyle anything' . ([] !== $variantSpecs ? ' apart from adding the variant card.' : '.');
        } else {
            $style = $context['style'] ?? null;
            $isApparel = 1 === preg_match(self::APPAREL_PATTERN, '' !== $category ? $category : $product);
            // Fashion is shown, never annotated.
            if ($isApparel && 'specs' === $style) {
                $style = self::IMAGE_STYLE_AUTO;
            }
            $direction = match (true) {
                $isApparel && in_array($style, [self::IMAGE_STYLE_AUTO, 'worn'], true) => self::APPAREL_DIRECTION,
                self::IMAGE_STYLE_AUTO === $style => self::IMAGE_STYLES['studio'],
                default => self::IMAGE_STYLES[$style] ?? self::IMAGE_STYLES['lifestyle'],
            };
            $lines[] = 'Task: create a new showcase photo of this exact product, styled for its category' . ('' !== $category ? ' (' . $category . ')' : '') . '.';
            $lines[] = 'Shot: ' . $direction;
            $lines[] = 'Model: ' . self::MODEL_DEFAULT;
            if ($isApparel) {
                $lines[] = 'Add no text, specifications, labels, callouts or graphics of any kind.';
            } elseif (!in_array($style, ['detail', 'back', 'side', 'ports'], true)) {
                // The check overrides the shot, so it is left out when a particular view was asked for.
                $lines[] = self::FASHION_CHECK;
            }
            // New models (e.g. a phone released recently) are often drawn as an older, better known one from the same
            // range: the photos, not the name, define what the product looks like.
            $references = (int) ($context['referenceCount'] ?? 0);
            if ($references > 0) {
                $lines[] = sprintf('The first attached image is the main reference photo; the %d other(s) show other views of the same product.', $references);
            }
            $lines[] = 'Product identity (most important): the attached photo(s) are the only truth about how this product looks. '
                . 'Use the product name to recognise what the item is and how it is used. For how it looks, the photos win: '
                . 'do NOT draw the product from your memory of that name or of similar or '
                . 'previous models of the same range. Copy exactly the design visible in the photos: shape, proportions, camera '
                . 'module and lens layout, buttons, ports, logos, colour and finish.';
            $lines[] = 'back' === $style
                ? 'For the back, copy a reference photo that shows it. Only if none does, draw it as this exact product, '
                    . 'recognised from its name, is made, keeping it plain: no invented logos, ports or features.'
                : 'Only show sides and details of the product that are visible in the photos; never invent a side, back or detail you cannot see.';
            $specs = self::cleanList($context['specs'] ?? []);
            if ('specs' === $style && [] !== $specs) {
                $lines[] = 'Key specifications to highlight:';
                foreach (array_slice($specs, 0, self::MAX_CALLOUT_SPECS) as $spec) {
                    $lines[] = '- ' . $spec;
                }
            }
            array_push($lines, ...self::productFacts($context, 'specs' === $style ? [] : $specs));
            // The store sells in French: whatever text the model draws must be French, whatever the source language.
            $lines[] = 'Language: every word written in the image (labels, callouts, specification names and values, units, '
                . 'badges, captions) must be in French. Translate the specifications and product facts above into French '
                . 'before writing them, and write them in the Montserrat typeface. Keep brand names, model names and numbers exactly as they are.';
            $lines[] = 'No price, no watermark, no store logo.';
        }

        $instructions = trim((string) ($context['instructions'] ?? ''));
        if ('' !== $instructions) {
            $lines[] = 'Additional instructions from the store: ' . $instructions;
        }

        return implode("\n", $lines);
    }

    /**
     * Polish with "Edit wallpaper", strict and for laptops only: every text on the image is removed, the screen gets its
     * operating system's default wallpaper (a well-known game's key art on a gaming laptop), and the only stickers left
     * are the processor and graphics card ones, added when missing but only for a chip the store named, so the photo
     * never claims hardware it doesn't have.
     *
     * @param array{title?: string|null, category?: string|null, subcategory?: string|null, specs?: list<string>} $context
     *
     * @return list<string> prompt lines
     */
    private static function wallpaperChanges(array $context): array
    {
        $title = trim((string) ($context['title'] ?? ''));
        $gaming = 1 === preg_match(
            self::GAMING_PATTERN,
            implode(' ', [$title, (string) ($context['category'] ?? ''), (string) ($context['subcategory'] ?? '')]),
        );
        $chips = array_values(array_filter(
            self::cleanList($context['specs'] ?? []),
            static fn (string $spec): bool => 1 === preg_match(self::CHIP_SPEC_PATTERN, explode(':', $spec, 2)[0]),
        ));

        // The screen comes first: it is the change the model most often skips, keeping what the photo shows on it.
        $replace = ' This change is required: replace whatever the screen shows now (a picture, an app, a marketing visual, a '
            . 'black or switched-off screen) so the screen shows only this wallpaper, edge to edge inside the bezel, bright, sharp '
            . 'and seen at the screen\'s own angle, with no desktop icons, taskbar, windows or text.';
        $lines = [];
        $lines[] = $gaming
            ? sprintf('- Screen wallpaper: this is a gaming laptop. Show the official key art of the game %s as its desktop '
                . 'wallpaper, without the game\'s title or logo.', self::GAMING_WALLPAPERS[random_int(0, count(self::GAMING_WALLPAPERS) - 1)]) . $replace
            : '- Screen wallpaper: show ' . self::defaultWallpaper($context) . $replace;
        $lines[] = '- Text: remove ALL written text from the image: callouts, captions, badges, banners, specification lists, '
            . 'prices, watermarks, store names and any text overlaid on or around the laptop. The only writing allowed to remain '
            . 'is the processor and graphics card stickers described below, plus the brand logo and keyboard key labels printed on '
            . 'the laptop itself, and the variant card when one is asked for. Fill removed areas with the surrounding background so no '
            . 'trace is left. Do not add any other text.';
        $lines[] = '- Stickers: remove every sticker on the laptop body (energy labels, promotional, store, Windows, feature or '
            . 'any other stickers) except the processor sticker (Intel, AMD, Apple chip…) and the graphics card sticker (NVIDIA GeForce, '
            . 'AMD Radeon…). Keep those exactly as they are. If the processor or graphics card sticker is missing, add it on the '
            . 'palm rest beside the touchpad, as a small official-looking factory sticker, but ONLY for a chip named in the product '
            . 'name or the specifications below; never invent a chip.';
        if ([] !== $chips) {
            $lines[] = 'Processor and graphics card specifications:';
            foreach (array_slice($chips, 0, 4) as $chip) {
                $lines[] = '  - ' . $chip;
            }
        }

        return $lines;
    }

    /**
     * The default wallpaper of the laptop's operating system, described so the model can draw it: a MacBook runs macOS,
     * a Chromebook ChromeOS, any other laptop Windows 11.
     *
     * @param array{title?: string|null, brand?: string|null} $context
     */
    private static function defaultWallpaper(array $context): string
    {
        $name = trim((string) ($context['brand'] ?? '')) . ' ' . trim((string) ($context['title'] ?? ''));

        return match (true) {
            1 === preg_match('/\\b(macbook|apple)\\b/i', $name) => 'the default macOS desktop wallpaper of a MacBook: a vivid abstract '
                . 'image of smooth, flowing waves of colour.',
            1 === preg_match('/\\bchromebook\\b/i', $name) => 'the default ChromeOS desktop wallpaper of a Chromebook: soft, '
                . 'abstract rounded shapes in pastel colours.',
            default => 'the default Windows 11 desktop wallpaper ("Bloom"): a large, soft, translucent blue flower-like '
                . 'ribbon shape with layered petals, on a light blue background.',
        };
    }

    /**
     * What the store knows about the product (when the admin filled it in before generating), so the model gets the
     * exact model, colour, material and size right. Facts only: the photos still decide how the product looks.
     *
     * @param array{description?: string|null, features?: list<string>} $context
     * @param list<string>                                              $specs
     *
     * @return list<string> prompt lines; none when nothing is known
     */
    private static function productFacts(array $context, array $specs): array
    {
        $facts = [];
        $description = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($context['description'] ?? ''))));
        if ('' !== $description) {
            $facts[] = 'Description: ' . mb_substr($description, 0, self::MAX_DESCRIPTION_LENGTH);
        }
        foreach (array_slice(self::cleanList($context['features'] ?? []), 0, self::MAX_FACT_FEATURES) as $feature) {
            $facts[] = 'Feature: ' . $feature;
        }
        foreach (array_slice($specs, 0, self::MAX_FACT_SPECS) as $spec) {
            $facts[] = 'Specification: ' . $spec;
        }
        if ([] === $facts) {
            return [];
        }

        return [
            'Product facts (use them to get the exact model, variant, colour, material and size right; they never override what the photos show):',
            ...array_map(static fn (string $fact): string => '- ' . $fact, $facts),
        ];
    }

    /**
     * @param array<mixed> $items
     *
     * @return list<string>
     */
    private static function cleanList(array $items): array
    {
        return array_values(array_filter(
            array_map(static fn (mixed $item): string => is_string($item) ? trim($item) : '', $items),
            static fn (string $item): bool => '' !== $item,
        ));
    }
}
