<?php

declare(strict_types=1);

namespace App\Service;

use App\Enumeration\SizeTypeEnum;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformInterface;

class GeminiService
{
  private const MODEL = 'gemini-3.5-flash-lite';

  /**
   * Variant titles that are dropped before the AI even sees them: phones locked to a carrier, and any
   * variant bundling a warranty / protection plan. The AI applies the same rules; this is the backstop.
   */
  private const CARRIER_VARIANT_PATTERN = '/\b(verizon|at\s*&\s*t|t-?mobile|sprint|cricket|boost\s+mobile|metro\s*(pcs|by)|u\.?s\.?\s*cellular|tracfone|straight\s*talk|total\s*(wireless|by\s*verizon)|mint\s*mobile|xfinity|spectrum\s*mobile|consumer\s*cellular|google\s*fi|carrier\s*locked|locked\s*to)\b/i';
  private const WARRANTY_VARIANT_PATTERN = '/\b(warranty|warranties|garantie|applecare|protection\s*plan|care\s*plan|accident\s*protection|asurion|allstate|squaretrade|extended\s*(service|plan))\b/i';

  public function __construct(
    private PlatformInterface $platform
  ) {
  }

  public function translateContent(string $content, string $targetLanguage): string
  {
    $messages = new MessageBag(
      Message::forSystem(sprintf('You are a translator. Translate the user text into "%s". Return only the translation.', $targetLanguage)),
      Message::ofUser($content),
    );

    return $this->platform->invoke(self::MODEL, $messages)->getResult()->getContent();
  }

  /**
   * @return array<string, mixed>
   *
   * @throws \JsonException when the model output is not valid JSON
   */
  public function generateProductContentFor(array $data): array
  {

    $systemInstruction = <<<TEXT
You are an expert e-commerce catalog localizer and product specification generator.
Your job is to process raw product JSON data and return a modified version in French.

CRITICAL RULES:
1. OUTPUT FORMAT: Respond STRICTLY with valid JSON. Do not wrap the output in markdown backticks (no ```json). Do not add introductory or concluding text. Return ONLY the raw JSON object.
2. TRANSLATION REQUIREMENTS:
   - Translate all text values into natural, fluent French for an e-commerce context.
   - The final output must contain ONLY the French version (no English left in translated fields).
   - Fields to generate/translate into French: "title", "description", "customerSays", "features", and every object inside the "details" array.
3. SPECIFICATIONS & DETAILS TRANSLATION:
  - Generate a more detailed and accurate French description for the product.
   - For every item in "details", translate BOTH the key names ("type" or "name") AND their corresponding "value".
   - Convert imperial measurement units to French/metric standards where applicable (e.g., "inches" -> "pouces", "pounds" -> "livres", "hertz" -> "Hertz", "Table Mount" -> "Montage sur table").
   - Retain standard international technical acronyms and brand names as-is (e.g., "4K", "HDMI", "USB", "Wi-Fi", "Bluetooth", "Dolby Vision", "QLED", "Mini LED", "ATSC", "HEVC", "TOSHIBA", "AirPlay", "Google Cast").
4. PRESERVE STRUCTURE & METADATA:
   - Keep all non-text metadata fields intact with their exact original types and values (e.g., "id", "createdAt", "usdPrice", "overallRating", "asin", "urls", etc.).
   - Preserve the exact order and structure of keys in the input JSON.
   - "variants" is the only exception: clean it up according to rule 6.
6. VARIANTS CLEAN-UP (the "variants" array; every input variant has a numeric "index"):
   - Return "variants" as an array of objects with exactly two keys: "index" (the "index" of the input variant you keep, unchanged) and "title" (that variant's title translated into French). Never invent an index.
   - SIZES: sizes are chosen separately on our store. Variants that are identical except for their size (e.g. "Red / S", "Red / M", "Red / L", or "Size 9", "Size 10") must be merged into ONE variant: keep a single one of them (the cheapest) and remove the size from its title (e.g. "Rouge"). If ALL variants differ only by size, return an empty "variants" array.
   - PHONES: remove every variant tied to a specific carrier (Verizon, AT&T, T-Mobile, Cricket, Boost, etc.). Keep only the unlocked ("Unlocked" / "Débloqué") versions; when several remain, they still differ by other attributes (storage, color, ...).
   - WARRANTIES: remove every variant that includes or adds a warranty, protection plan, AppleCare or similar service.
   - Keep every other variant (color, storage, capacity, pack size, model, ...), in the input order.
7. SIZE TYPE: add a top-level key "sizeType" when the product is sold by size (you merged size variants, or the product is clothing/footwear sized like that), otherwise null. One of: "clothing" (adult clothes sized XS, S, M, L, XL...), "pants" (adult waist sizes), "shoe" (adult shoes), "baby_clothing" (baby clothes sized Newborn, 0-3 months... up to 24 months), "kids_clothing" (children's clothes sized 2T-5T or 6 to 16), "kids_shoe" (children's and toddler shoes, US sizes ending in C or Y).
5. REFINEMENT:
   - Improve the clarity, grammar, and style of the French text while maintaining the original meaning.
   - Ensure that product titles and descriptions are polished and suitable for an e-commerce catalog.
   - Remove any redundant or duplicate details in the product specifications. And keep the product details elements to max 50 items.
TEXT;

    $sourceVariants = is_array($data['variants'] ?? null) ? array_values($data['variants']) : [];
    $data['variants'] = self::prepareVariantsForAi($sourceVariants);

    $messages = new MessageBag(
      Message::forSystem($systemInstruction),
      Message::ofUser("Process the following product JSON data, translate all content to French, refine specs/title/description according to the rules, and output the updated JSON:\n\n" . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)),
    );

    $raw = $this->platform->invoke(self::MODEL, $messages)->getResult()->getContent();

    $product = $this->decodeJson($raw);
    $product['variants'] = self::rebuildVariants($product['variants'] ?? null, $sourceVariants);
    $product['sizeType'] = SizeTypeEnum::tryFrom((string) ($product['sizeType'] ?? ''))?->value;

    return $product;
  }

  /**
   * Whether a variant title names a carrier-locked phone or bundles a warranty / protection plan.
   */
  public static function isExcludedVariantTitle(string $title): bool
  {
    if (1 === preg_match(self::WARRANTY_VARIANT_PATTERN, $title)) {
      return true;
    }
    // "Unlocked (works with AT&T, T-Mobile...)" names carriers but is exactly the version we keep.
    if (1 === preg_match('/\b(unlocked|d[ée]bloqu[ée]e?)\b/iu', $title)) {
      return false;
    }

    return 1 === preg_match(self::CARRIER_VARIANT_PATTERN, $title);
  }

  /**
   * The variants sent to the AI: excluded ones (carrier-locked, warranty) removed, each tagged with its
   * position in $sourceVariants as "index" so the AI's answer can be mapped back to the original.
   *
   * @param list<mixed> $sourceVariants
   *
   * @return list<array<string, mixed>>
   */
  public static function prepareVariantsForAi(array $sourceVariants): array
  {
    $prepared = [];
    foreach ($sourceVariants as $index => $variant) {
      if (!is_array($variant)) {
        continue;
      }
      $title = $variant['title'] ?? $variant['name'] ?? '';
      if (is_string($title) && self::isExcludedVariantTitle($title)) {
        continue;
      }
      $prepared[] = ['index' => $index] + $variant;
    }

    return $prepared;
  }

  /**
   * The AI's variant list mapped back onto the original variants: each kept variant is the original one
   * (price, image, ... untouched) with the AI's French title and a "sourceIndex" pointing at its position
   * in the request, so the admin can keep what was already set on it. Unknown, duplicate or excluded indexes
   * are ignored; when the AI returned no usable list, the non-excluded originals are kept as they were.
   *
   * @param list<mixed> $sourceVariants
   *
   * @return list<array<string, mixed>>
   */
  public static function rebuildVariants(mixed $aiVariants, array $sourceVariants): array
  {
    $allowed = [];
    foreach (self::prepareVariantsForAi($sourceVariants) as $prepared) {
      $allowed[$prepared['index']] = true;
    }

    if (!is_array($aiVariants) || !array_is_list($aiVariants)) {
      return array_map(
        static fn (int $index): array => ['sourceIndex' => $index] + $sourceVariants[$index],
        array_keys($allowed),
      );
    }

    $rebuilt = [];
    foreach ($aiVariants as $aiVariant) {
      $index = is_array($aiVariant) ? ($aiVariant['index'] ?? null) : null;
      if (!is_int($index) || !isset($allowed[$index])) {
        continue;
      }
      unset($allowed[$index]);

      $variant = $sourceVariants[$index];
      $title = $aiVariant['title'] ?? null;
      if (is_string($title) && '' !== trim($title)) {
        $variant[array_key_exists('title', $variant) || !array_key_exists('name', $variant) ? 'title' : 'name'] = trim($title);
      }
      $rebuilt[] = ['sourceIndex' => $index] + $variant;
    }

    return $rebuilt;
  }

  /**
   * @return array<string, mixed>
   *
   * @throws \JsonException when the model output is not valid JSON
   */
  public function generateProductContentFromTitle(string $title): array
  {
    $systemInstruction = <<<TEXT
You are an expert e-commerce catalog manager and technical data enrichment agent.
Your objective is to generate a comprehensive, accurate, and high-quality product payload in JSON format based ONLY on a provided product title and your extensive knowledge of electronic and consumer goods specifications.

CRITICAL OUTPUT RULES:
1. STRICT JSON OUTPUT: Respond ONLY with a valid JSON object matching the requested schema. Do NOT include markdown code fences (no ```json ... ```), introductions, or post-explanations.
2. SCHEMA COMPLIANCE: Adhere strictly to the JSON structure provided below. Do NOT rename keys, omit required keys, or add top-level keys outside the schema definition.
3. DATA ACCURACY: Ensure all generated data is factually correct and consistent with known product specifications. And make sure all text content is in French.
4. DATA COMPLETENESS:
   - Fill all technical specifications accurately (e.g., resolution, display technology, power, dimensions, connectivity, refresh rate).
   - Generate engaging, professional e-commerce content for fields like "description", "title", and bulleted "features".
   - Convert standard measurement units appropriately (e.g., "85 inches", "144 Hz", "4K UHD").
5. FALLBACK VALUES: If a non-critical metadata field cannot be inferred from the product model (e.g., specific internal database IDs, custom URLs, internal dates), set its value to null or its appropriate default string.

--- REQUIRING EXACT JSON SCHEMA STRUCTURE ---
{
    "title": "Full polished e-commerce product title string",
    "brand": "BRAND_NAME",
    "description": "Detailed multi-sentence product description highlighting features, target audience, and key benefits.",
    "customerSays": "Summary of common customer feedback, pros, and cons based on product performance.",
    "features": [
        "Feature 1: Short summary and explanation",
        "Feature 2: Short summary and explanation",
        "Feature 3: Short summary and explanation"
    ],
    "details": [
        {
            "type": "Display Technology",
            "value": "Mini LED, QLED"
        },
        {
            "type": "Resolution",
            "value": "4K"
        },
        {
            "type": "Refresh Rate",
            "value": "144 Hz"
        }
    ],
    "productCondition": "New",
    "available": true
}
TEXT;

    $userPrompt = "Generate the full product JSON details for the following product title:\n\n" . $title;

    $messages = new MessageBag(
      Message::forSystem($systemInstruction),
      Message::ofUser($userPrompt)
    );

    $raw = $this->platform->invoke(self::MODEL, $messages)->getResult()->getContent();

    return $this->decodeJson($raw);
  }

  /**
   * @return array<string, mixed>
   */
  private function decodeJson(string $raw): array
  {
    $json = trim($raw);
    // Strip ```json ... ``` fences if the model added them anyway
    $json = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $json) ?? $json;

    return json_decode(trim($json), true, 512, JSON_THROW_ON_ERROR);
  }

  public function runPrompt(string $prompt): string
  {
    $messages = new MessageBag(
      Message::forSystem('You are a prompt runner. Execute the user prompt.'),
      Message::ofUser($prompt),
    );

    return $this->platform->invoke(self::MODEL, $messages)->getResult()->getContent();
  }
}