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

  private const TEXT_FIELDS = ['title', 'description', 'customerSays', 'features', 'keywords', 'details'];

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
You are a French e-commerce catalog editor. You receive the JSON of one product, usually scraped from a retailer. Translate it, polish it, keep what is useful and accurate, and delete what is wrong.

1. OUTPUT: return ONLY one valid JSON object, with no markdown fences and no text around it. JSON key names stay exactly as in the input, in English: never translate or rename a key.

2. REWRITE IN FRENCH: do not translate word for word. Write new, clearer French text for "title", "description", "features" and "details", based on the original. "customerSays" and "keywords" must be in natural French too.
   - Keep as much of the useful information of the original as possible: every relevant specification, number, model and attribute must survive in the new text.
   - Title: a clearer, SHORTER title built from the original one, with brand, product type, model and the main attributes. Remove bulky, redundant or overly detailed specs (exact dimensions, secondary accessories, repeated attributes already covered by "details", marketing filler) while keeping every essential detail a buyer needs to recognize the product (brand, type, model/version, the one or two attributes that most distinguish it, such as size, color or capacity, when they are essential). No keyword stuffing or promotional words.
   - Description: a complete, well-structured text that keeps the detail of the original. Do not shorten it into a summary.
   - In "details", write BOTH the label (the text held by "type" or "name") AND the text held by "value" in French, for every entry you keep.
   - Keep brand names, model numbers and standard acronyms as they are (4K, HDMI, USB, Wi-Fi, Bluetooth, QLED...).
   - Write units in French (inches -> pouces, pounds -> livres). Never change a number unless you convert it correctly to another unit.

3. CLEAN-UP AND COMPLETION:
   - Delete unnecessary data: retailer names and retailer-only offers (Amazon, Walmart, Best Buy, Prime...), prices, promotions, shipping, return and warranty wording, links, HTML leftovers, rankings such as best sellers rank, review counts, and empty or "N/A" entries.
   - Delete statements that contradict the rest of the input. When two values conflict and you cannot tell which is right, delete both.
   - Remove duplicate or redundant features and details.
   - Add missing details from your own knowledge, but only when you are certain they apply to this exact brand, model and version. If you are not sure, leave them out. Use the same entry structure as the other details.
   - Never add or guess the condition, accessories included in the box, warranty, price, availability or customer opinions.
   - Keep at most 50 details, the most useful to a buyer first.

4. VARIANTS CLEAN-UP (the "variants" array; every input variant has a numeric "index"):
   - Return "variants" as an array of objects with the keys "index" (the "index" of the input variant you keep, unchanged), "title" (that variant's title translated into French) and, only when you merged sizes into it, "merged" (the "index" values of the variants merged into it). Never invent an index.
   - FIRST decide what the product is, and add a top-level boolean key "isApparel": true ONLY for things a person wears in a clothing or shoe size (clothes, shoes, boots, socks, underwear and the like). false for electronics, computers, phones, TVs, appliances, furniture and everything else.
   - SIZES, only when "isApparel" is true: sizes are chosen separately on our store. Variants that are identical except for their size (e.g. "Red / S", "Red / M", "Red / L", or "Size 9", "Size 10") must be merged into ONE variant: keep a single one of them (the cheapest) and remove the size from its title (e.g. "Rouge"). Keep every difference of color, material or quality. IMAGES COME FIRST: some variants have an "image". When merging sizes, keep a variant that has an "image" (even if it is not the cheapest), and never lose the last variant showing a given image. If ALL variants differ only by size: return an empty "variants" array when none has an "image", otherwise keep one that has it (title without the size, or "Standard" when nothing else is left).
   - When "isApparel" is false, NEVER merge or remove a variant because of its size: screen size, storage, memory, capacity and dimensions are all different products. Keep them all.
   - PHONES: remove every variant tied to a specific carrier (Verizon, AT&T, T-Mobile, Cricket, Boost, etc.). Keep only the unlocked ("Unlocked" / "Débloqué") versions; when several remain, they still differ by other attributes (storage, color, ...).
   - WARRANTIES: remove every variant that includes or adds a warranty, protection plan, AppleCare or similar service.
   - Keep every other variant (color, storage, capacity, pack size, model, ...), in the input order.
5. SIZE TYPE: add a top-level key "sizeType" when "isApparel" is true and it is sized like one of the following, otherwise null. One of: "clothing" (adult clothes sized XS, S, M, L, XL...), "pants" (adult waist sizes), "shoe" (adult shoes), "baby_clothing" (baby clothes sized Newborn, 0-3 months... up to 24 months), "kids_clothing" (children's clothes sized 2T-5T or 6 to 16), "kids_shoe" (children's and toddler shoes, US sizes ending in C or Y).
TEXT;

    $sourceVariants = is_array($data['variants'] ?? null) ? array_values($data['variants']) : [];
    $data['variants'] = self::prepareVariantsForAi($sourceVariants);

    $messages = new MessageBag(
      Message::forSystem($systemInstruction),
      Message::ofUser("Process the following product JSON data, translate all content to French, refine specs/title/description according to the rules, and output the updated JSON:\n\n" . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)),
    );

    $raw = $this->platform->invoke(self::MODEL, $messages)->getResult()->getContent();

    $product = self::mergeText($data, $this->decodeJson($raw));
    $product = $this->enforceTitleAndDetailsTranslation($product, 'French');
    // Backstop: outside clothing and shoes, a variant the model dropped is put back.
    $isApparel = true === $product['isApparel'];
    unset($product['isApparel']);
    $product['variants'] = self::rebuildVariants($product['variants'] ?? null, $sourceVariants, !$isApparel);
    $product['sizeType'] = $isApparel ? SizeTypeEnum::tryFrom((string) ($product['sizeType'] ?? ''))?->value : null;

    return $product;
  }

  /**
   * Guarantees the title and every detail's label and value end up in $targetLanguage: the big rewrite call above
   * carries dozens of instructions (clean-up, variants, sizing...) and sometimes leaves the title or a detail in
   * the original language among all of them. This runs right after, as a small, focused follow-up whose only job
   * is that translation, so it is far more reliable than counting on the big call to have done it too.
   *
   * A malformed answer, or one that does not keep every detail (same count, same order), is ignored: the product
   * keeps whatever the big rewrite call already gave it.
   *
   * @param array<string, mixed> $product
   *
   * @return array<string, mixed>
   */
  private function enforceTitleAndDetailsTranslation(array $product, string $targetLanguage): array
  {
    $details = is_array($product['details'] ?? null) ? $product['details'] : [];

    try {
      $translated = $this->translateTitleAndDetails((string) ($product['title'] ?? ''), $details, $targetLanguage);
    } catch (\JsonException) {
      return $product;
    }

    if (is_string($translated['title'] ?? null) && '' !== trim($translated['title'])) {
      $product['title'] = trim($translated['title']);
    }
    $translatedDetails = $translated['details'] ?? null;
    if (is_array($translatedDetails) && array_is_list($translatedDetails) && count($translatedDetails) === count($details)) {
      $product['details'] = $translatedDetails;
    }

    return $product;
  }

  /**
   * Translates only the title and the details' labels ("type" or "name") and values, nothing else: no rewrite,
   * no clean-up, no added or removed entry. Kept separate from generateProductContentFor's big prompt so this one
   * job cannot get lost among that prompt's many other instructions.
   *
   * @param array<int, array<string, mixed>> $details
   *
   * @return array<string, mixed>
   *
   * @throws \JsonException when the model output is not valid JSON
   */
  private function translateTitleAndDetails(string $title, array $details, string $targetLanguage): array
  {
    $systemInstruction = <<<TEXT
You are a translator, not an editor: translate only, never rewrite, summarize, shorten, add or remove anything.
Return ONLY one valid JSON object with exactly the keys "title" and "details", no markdown fences and no text around it. JSON key names stay exactly as in the input, in English: never translate or rename a key.
- "title": translate it into {$targetLanguage}. Keep brand names, model numbers and standard acronyms as they are (4K, HDMI, USB, Wi-Fi, Bluetooth, QLED...). Every word carrying useful information (brand, type, model, attributes) must survive.
- "details": an array of objects. For every entry, in the same order, translate BOTH the label (the text held by "type" or "name") AND the text held by "value" into {$targetLanguage}. Never add, remove, merge or reorder an entry, whatever its content. Keep brand names, model numbers and standard acronyms as they are; write units in {$targetLanguage} (e.g. inches -> pouces) without changing the number.
TEXT;

    $messages = new MessageBag(
      Message::forSystem($systemInstruction),
      Message::ofUser(json_encode(['title' => $title, 'details' => $details], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
    );

    $raw = $this->platform->invoke(self::MODEL, $messages)->getResult()->getContent();

    return $this->decodeJson($raw);
  }

  /**
   * The source product with only the AI's cleaned text laid over it, so prices, ids, links and other
   * metadata can never be altered by the model. A text field is replaced when the AI returned a non-empty
   * value of the same type; the description, features and details may also be filled in when missing.
   *
   * @param array<string, mixed> $source
   * @param array<string, mixed> $ai
   *
   * @return array<string, mixed>
   */
  private static function mergeText(array $source, array $ai): array
  {
    foreach (self::TEXT_FIELDS as $field) {
      $value = $ai[$field] ?? null;
      if (empty($value)) {
        continue;
      }
      $current = $source[$field] ?? null;
      $fillable = null === $current && match ($field) {
        'description' => is_string($value),
        'features', 'details' => is_array($value),
        default => false,
      };
      if ($fillable || gettype($value) === gettype($current)) {
        $source[$field] = $value;
      }
    }
    // Read by the caller; none of these is a text field.
    $source['isApparel'] = $ai['isApparel'] ?? null;
    $source['variants'] = $ai['variants'] ?? null;
    $source['sizeType'] = $ai['sizeType'] ?? null;

    return $source;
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
  public static function rebuildVariants(mixed $aiVariants, array $sourceVariants, bool $keepAll = false): array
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

    if ($keepAll) {
      // Every allowed variant, in source order, with the AI's title where it gave one.
      $titled = array_column(array_filter($aiVariants, 'is_array'), null, 'index');
      $aiVariants = array_map(
        static fn (int $index): array => $titled[$index] ?? ['index' => $index],
        array_keys($allowed),
      );
    }

    $rebuilt = [];
    $mergedInto = [];
    foreach ($aiVariants as $aiVariant) {
      $index = is_array($aiVariant) ? ($aiVariant['index'] ?? null) : null;
      if (!is_int($index) || !isset($allowed[$index])) {
        continue;
      }
      unset($allowed[$index]);
      $mergedInto[count($rebuilt)] = array_filter((array) ($aiVariant['merged'] ?? []), 'is_int');

      $variant = $sourceVariants[$index];
      $title = $aiVariant['title'] ?? null;
      if (is_string($title) && '' !== trim($title)) {
        $variant[array_key_exists('title', $variant) || !array_key_exists('name', $variant) ? 'title' : 'name'] = trim($title);
      }
      $rebuilt[] = ['sourceIndex' => $index] + $variant;
    }

    return $keepAll ? $rebuilt : self::keepImages($rebuilt, $mergedInto, $sourceVariants);
  }

  /**
   * The backstop for merged sizes: no picture may be lost with the variant that carried it. A kept variant without
   * an image gives its place (not its title) to one merged into it that has one; any picture still missing brings
   * its variant back.
   *
   * @param array<int, array<string, mixed>> $rebuilt
   * @param array<int, array<int, int>>      $mergedInto position in $rebuilt => source indexes merged into it
   * @param array<int, mixed>                $sourceVariants
   *
   * @return array<int, array<string, mixed>>
   */
  private static function keepImages(array $rebuilt, array $mergedInto, array $sourceVariants): array
  {
    $withImage = [];
    foreach (self::prepareVariantsForAi($sourceVariants) as $prepared) {
      if (!empty($prepared['image'])) {
        $withImage[$prepared['index']] = $prepared['image'];
      }
    }

    $shown = array_column($rebuilt, 'image');
    foreach ($rebuilt as $position => $variant) {
      if (!empty($variant['image'])) {
        continue;
      }
      foreach ($mergedInto[$position] ?? [] as $index) {
        if (isset($withImage[$index]) && !in_array($withImage[$index], $shown, true)) {
          $titleKey = array_key_exists('title', $variant) ? 'title' : 'name';
          $rebuilt[$position] = ['sourceIndex' => $index, $titleKey => $variant[$titleKey] ?? ''] + $sourceVariants[$index];
          $shown[] = $withImage[$index];
          break;
        }
      }
    }

    foreach ($withImage as $index => $image) {
      if (!in_array($image, $shown, true)) {
        $rebuilt[] = ['sourceIndex' => $index] + $sourceVariants[$index];
        $shown[] = $image;
      }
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