<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Product;
use App\Exception\ElasticsearchException;
use App\Exception\ProductEditException;
use App\Repository\CategoryRepository;
use App\Repository\SubcategoryRepository;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\String\Slugger\SluggerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Throwable;

use function array_is_list;
use function array_key_exists;
use function array_slice;
use function count;
use function in_array;
use function is_array;
use function is_string;

use const FILTER_NULL_ON_FAILURE;
use const FILTER_VALIDATE_BOOLEAN;
use const FILTER_VALIDATE_URL;

class ProductService
{
    /**
     * Markup range (in percent) applied on the full price, by full price threshold.
     * The higher the full price, the closer the markup is to 1%.
     */
    private const LATEST_PRICE_MARKUP_TIERS = [
        50 => [20.0, 30.0],
        250 => [15.0, 22.0],
        750 => [10.0, 15.0],
    ];
    private const LATEST_PRICE_MARKUP_HIGH_PRICE = [10.0, 12.0];

    public function __construct(
        private EntityManagerInterface $entityManagerInterface,
        private SluggerInterface $sluggerInterface,
        private CategoryRepository $categoryRepository,
        private SubcategoryRepository $subcategoryRepository,
        private GcsUploaderService $gcsUploaderService,
        private PhotoService $photoService,
        private ValidatorInterface $validator,
        private LoggerInterface $logger,
        private ElasticsearchService $elasticsearch,
        private ProductSearchDocumentBuilder $documentBuilder,
    ) {
    }

    /**
     * Indexes the product in Elasticsearch right away, instead of waiting for the queued message
     * (ProductSearchIndexListener) that would otherwise only run once a messenger worker consumes it. A failure here
     * (Elasticsearch down) is logged, not thrown: the queued message is still sent on the same flush and will retry.
     */
    public function indexInSearch(Product $product): void
    {
        $uid = $product->getUid();
        if (!$this->elasticsearch->isEnabled() || null === $uid || '' === $uid) {
            return;
        }

        try {
            $this->elasticsearch->indexDocument($uid, $this->documentBuilder->build($product));
        } catch (ElasticsearchException $e) {
            $this->logger->warning('Immediate Elasticsearch indexing failed for product {uid}: {message}', [
                'uid' => $uid,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function createProduct($product): Product
    {
        $product->setSlug($this->sluggerInterface->slug($product->getTitle()) . '-' . uniqid());

        $this->updateLatestPrice($product);

        $this->entityManagerInterface->persist($product);
        $this->entityManagerInterface->flush();
        $this->indexInSearch($product);

        return $product;
    }

    /**
     * Sets the latest price to a random 10% to 30% increase over the full price:
     * 20-30% for low prices, getting closer to 10% as the full price grows.
     */
    public function updateLatestPrice(Product $product): Product
    {
        $fullPrice = $product->getFullPrice();
        if (null === $fullPrice) {
            return $product;
        }

        [$minPercent, $maxPercent] = self::LATEST_PRICE_MARKUP_HIGH_PRICE;
        foreach (self::LATEST_PRICE_MARKUP_TIERS as $threshold => $range) {
            if ($fullPrice < $threshold) {
                [$minPercent, $maxPercent] = $range;
                break;
            }
        }

        $percent = random_int((int) ($minPercent * 100), (int) ($maxPercent * 100)) / 100;
        $product->setLatestPrice(round($fullPrice * (1 + $percent / 100), 2));

        return $product;
    }

    /**
     * Applies a price/availability update sent by the scrapper on update_product_queue.
     *
     * Payload: {uid, price, variants, isAvailable} (a positional [uid, price, variants, isAvailable] list is
     * accepted too). Only the fields that are sent (present and non-null) are updated, nothing else is touched:
     *  - price:       stored as usdPrice.
     *  - variants:    merged into the stored variants by title/name: a variant's "price" is what the supplier
     *                 charges, so it is stored as its source cost and the selling price is left alone. Other keys
     *                 sent are updated, the rest are kept. "image" (the admin's bucket image) and "id" are never
     *                 overwritten, and variants that are not stored yet are ignored.
     *  - isAvailable: the product availability.
     *
     * @param array<int|string, mixed> $payload
     *
     * @return Product|null the updated product, or null when no product has this uid
     *
     * @throws InvalidArgumentException when the payload is malformed
     */
    public function applyScrapperUpdate(array $payload): ?Product
    {
        if (array_is_list($payload)) {
            $payload = array_combine(
                ['uid', 'price', 'variants', 'isAvailable'],
                array_pad(array_slice($payload, 0, 4), 4, null),
            );
        }

        $uid = $payload['uid'] ?? null;
        if (!is_string($uid) || '' === trim($uid)) {
            throw new InvalidArgumentException('Missing or invalid "uid".');
        }

        $product = $this->entityManagerInterface->getRepository(Product::class)->findOneBy(['uid' => trim($uid)]);
        if (null === $product) {
            return null;
        }

        $price = $payload['price'] ?? null;
        if (null !== $price) {
            if (!is_numeric($price) || (float) $price < 0) {
                throw new InvalidArgumentException('Invalid "price".');
            }
            $product->setUsdPrice((float) $price);
        }

        $variants = $payload['variants'] ?? null;
        if (null !== $variants) {
            if (!is_array($variants)) {
                throw new InvalidArgumentException('Invalid "variants".');
            }
            $this->mergeScrappedVariants($product, $variants);
        }

        $isAvailable = $payload['isAvailable'] ?? null;
        if (null !== $isAvailable) {
            $available = filter_var($isAvailable, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if (null === $available) {
                throw new InvalidArgumentException('Invalid "isAvailable".');
            }
            $product->setIsAvailable($available);
        }

        $this->entityManagerInterface->flush();

        return $product;
    }

    /**
     * Sets the selling price and/or source cost of stored variants (the manager's price modal). Variants are
     * matched by id, else by title/name; everything else on them, and variants not listed, stay as they are.
     *
     * @param array<array-key, mixed> $updates [{id, title, price, sourcePrice?, sourceId?}, ...]
     *
     * @throws InvalidArgumentException when an update is malformed; nothing is changed in that case
     */
    public function updateVariantPrices(Product $product, array $updates): void
    {
        foreach ($updates as $update) {
            if (!is_array($update) || !is_numeric($update['price'] ?? null) || (float) $update['price'] < 0
                || (isset($update['sourcePrice']) && (!is_numeric($update['sourcePrice']) || (float) $update['sourcePrice'] <= 0))) {
                throw new InvalidArgumentException('Invalid "variants".');
            }
        }

        $variants = $product->getVariants() ?? [];
        $sourcePrices = $product->getVariantSourcePrices() ?? [];
        $sourceIds = $product->getVariantSourceIds() ?? [];
        foreach ($updates as $update) {
            $key = $this->findVariantKey($variants, $update);
            if (null === $key) {
                continue;
            }
            // Older variants have no id: they keep the one the manager gave them, so their source cost can be found.
            $id = (string) ($variants[$key]['id'] ?? $update['id'] ?? '');
            $variants[$key]['price'] = (float) $update['price'];
            if ('' !== $id) {
                $variants[$key]['id'] = $id;
                if (isset($update['sourcePrice'])) {
                    $sourcePrices[$id] = (float) $update['sourcePrice'];
                }
                if (is_string($update['sourceId'] ?? null)) {
                    $sourceIds[$id] = $update['sourceId'];
                }
            }
        }
        $product->setVariants($variants);
        $product->setVariantSourcePrices($sourcePrices);
        $product->setVariantSourceIds($sourceIds);
    }

    /**
     * @param array<int, mixed>       $variants
     * @param array<array-key, mixed> $update
     */
    private function findVariantKey(array $variants, array $update): ?int
    {
        $id = (string) ($update['id'] ?? '');
        foreach ($variants as $key => $variant) {
            if ('' !== $id && is_array($variant) && (string) ($variant['id'] ?? '') === $id) {
                return $key;
            }
        }

        $title = mb_strtolower(trim((string) ($update['title'] ?? '')));
        foreach ($variants as $key => $variant) {
            if ('' !== $title && is_array($variant) && !isset($variant['id'])
                && mb_strtolower((string) Product::getVariantLabel($variant)) === $title) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @param array<int|string, mixed> $scrapped
     */
    private function mergeScrappedVariants(Product $product, array $scrapped): void
    {
        $current = $product->getVariants();
        if (null === $current) {
            return;
        }

        $updates = [];
        $updatesBySourceId = [];
        foreach ($scrapped as $variant) {
            if (is_array($variant) && is_string($variant['asin'] ?? null) && '' !== $variant['asin']) {
                $updatesBySourceId[$variant['asin']] = $variant;
            }
            $label = is_array($variant) ? Product::getVariantLabel($variant) : null;
            if (null !== $label) {
                $updates[mb_strtolower($label)] = $variant;
            }
        }

        $sourcePrices = $product->getVariantSourcePrices() ?? [];
        $sourceIds = $product->getVariantSourceIds() ?? [];
        foreach ($current as $index => &$variant) {
            if (!is_array($variant)) {
                continue;
            }
            $label = Product::getVariantLabel($variant);
            // Same fallback id as the manager gives to variants saved without one.
            $id = (string) ($variant['id'] ?? sprintf('variant-%s-%d', $product->getId(), $index));
            // The source's id first; the title only when we have none or the source no longer lists it.
            $update = $updatesBySourceId[$sourceIds[$id] ?? ''] ?? (null !== $label ? ($updates[mb_strtolower($label)] ?? null) : null);
            if (null === $update) {
                continue;
            }
            foreach ($update as $key => $value) {
                // title/name are the match key, keep the stored spelling.
                if (null !== $value && !in_array($key, ['id', 'image', 'title', 'name', 'price', 'sourcePrice', 'asin'], true)) {
                    $variant[$key] = $value;
                }
            }
            $cost = $update['price'] ?? null;
            if (is_numeric($cost) && (float) $cost > 0) {
                $variant['id'] = $id;
                $sourcePrices[$id] = (float) $cost;
            }
            if (is_string($update['asin'] ?? null) && '' !== $update['asin']) {
                $variant['id'] = $id;
                $sourceIds[$id] = $update['asin'];
            }
        }
        unset($variant);

        $product->setVariants($current);
        $product->setVariantSourcePrices($sourcePrices);
        $product->setVariantSourceIds($sourceIds);
    }

    /**
     * Edits a product. Every field is optional: only the keys present in $data are updated.
     *
     *  - images:   the photos to keep, as [{url}]. Existing photos missing from the list are deleted
     *              (database and bucket). A "data:" URI entry is uploaded as a new photo and a plain
     *              http(s) URL is saved as is. Omit the key to leave the photos untouched.
     *  - variants: the full variants list. An "image" holding a "data:" URI is uploaded; bucket images of
     *              variants that were removed or whose image changed are deleted.
     *
     * @param array<string, mixed> $data
     * @param UploadedFile[]       $newImageFiles files uploaded as new photos
     *
     * @throws ProductEditException when the data is invalid; nothing is saved in that case
     */
    public function editProduct(Product $product, array $data, array $newImageFiles = []): Product
    {
        $this->applyEditableFields($product, $data);
        $this->assertValid($product);

        // Bucket files are only deleted once the database changes are saved.
        $candidatesForDeletion = [];

        if (array_key_exists('variants', $data)) {
            $candidatesForDeletion = $this->syncVariants($product, $data['variants']);
        }
        // Left as they are when the client doesn't send them.
        if (array_key_exists('variantSourcePrices', $data)) {
            $product->setVariantSourcePrices((array) $data['variantSourcePrices']);
        }
        if (array_key_exists('variantSourceIds', $data)) {
            $product->setVariantSourceIds((array) $data['variantSourceIds']);
        }
        if (array_key_exists('images', $data)) {
            $candidatesForDeletion = array_merge($candidatesForDeletion, $this->syncPhotos($product, $data['images']));
        }
        foreach ($newImageFiles as $file) {
            $this->photoService->createPhotoForProduct($product, $this->gcsUploaderService->upload($file), flush: false);
        }

        $this->entityManagerInterface->flush();

        $this->deleteUnusedBucketFiles($product, $candidatesForDeletion);
        $this->indexInSearch($product);

        return $product;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function applyEditableFields(Product $product, array $data): void
    {
        if (array_key_exists('category', $data)) {
            $category = $this->categoryRepository->find($data['category']);
            if (!$category) {
                throw new ProductEditException('Category not found', 404);
            }
            $product->setCategory($category);
        }
        if (array_key_exists('subCategory', $data)) {
            $subcategory = empty($data['subCategory']) ? null : $this->subcategoryRepository->find($data['subCategory']);
            if (!empty($data['subCategory']) && !$subcategory) {
                throw new ProductEditException('Subcategory not found', 404);
            }
            $product->setSubcategory($subcategory);
        }

        if (array_key_exists('title', $data)) {
            $product->setTitle(trim((string) $data['title']));
        }
        if (array_key_exists('brand', $data)) {
            $product->setBrand(trim((string) $data['brand']));
        }
        if (array_key_exists('productCondition', $data)) {
            $product->setProductCondition((string) $data['productCondition']);
        }
        // "seller" is the stored value; "supplierInfo" is what the publish form calls it.
        $seller = $data['seller'] ?? null;
        if (null === $seller || '' === $seller) {
            $seller = $data['supplierInfo'] ?? null;
        }
        if (null !== $seller && '' !== $seller) {
            $product->setSeller((string) $seller);
        }
        if (array_key_exists('scrappingUrl', $data)) {
            $product->setScrappingUrl($data['scrappingUrl'] ?: null);
        }
        if (array_key_exists('currentSupplierLink', $data)) {
            $product->setCurrentSupplierLink(is_string($data['currentSupplierLink']) ? $data['currentSupplierLink'] : null);
        }
        if (array_key_exists('sellerAsin', $data)) {
            $product->setSellerAsin(is_string($data['sellerAsin']) ? $data['sellerAsin'] : null);
        }
        if (array_key_exists('description', $data)) {
            $product->setDescription($data['description']);
        }
        if (array_key_exists('customerSays', $data)) {
            $product->setCustomerSays($data['customerSays']);
        }
        if (array_key_exists('returnPolicy', $data)) {
            $product->setReturnPolicy($data['returnPolicy']);
        }
        if (null !== ($data['usdPrice'] ?? null) && '' !== $data['usdPrice']) {
            $product->setUsdPrice((float) $data['usdPrice']);
        }
        if (null !== ($data['retailPrice'] ?? null) && '' !== $data['retailPrice']) {
            $newFullPrice = (float) $data['retailPrice'];
            if ($newFullPrice !== $product->getFullPrice()) {
                $product->setFullPrice($newFullPrice);
                $this->updateLatestPrice($product);
            }
        }
        if (array_key_exists('available', $data)) {
            $product->setIsAvailable(filter_var($data['available'], FILTER_VALIDATE_BOOLEAN));
        }
        if (array_key_exists('acceptReturn', $data)) {
            $product->setAcceptReturn(filter_var($data['acceptReturn'], FILTER_VALIDATE_BOOLEAN));
        }
        if (array_key_exists('primeDelivery', $data)) {
            $product->setPrimeDelivery(filter_var($data['primeDelivery'], FILTER_VALIDATE_BOOLEAN));
        }
        if (array_key_exists('sellerChoice', $data)) {
            $product->setSellerChoice(filter_var($data['sellerChoice'], FILTER_VALIDATE_BOOLEAN));
        }
        if (array_key_exists('showConditionChart', $data)) {
            $product->setShowConditionChart(filter_var($data['showConditionChart'], FILTER_VALIDATE_BOOLEAN));
        }
        if (array_key_exists('extendedWarranty', $data)) {
            $product->setExtendedWarranty(filter_var($data['extendedWarranty'], FILTER_VALIDATE_BOOLEAN));
        }
        // Size selection; assertValid() rejects an unknown sizeType or sizeSupport without one.
        if (array_key_exists('sizeSupport', $data)) {
            $product->setSizeSupport(filter_var($data['sizeSupport'], FILTER_VALIDATE_BOOLEAN));
        }
        if (array_key_exists('sizeType', $data)) {
            $product->setSizeType(null === $data['sizeType'] || '' === $data['sizeType'] ? null : (string) $data['sizeType']);
        }
        if (array_key_exists('overallRating', $data)) {
            $product->setOverallRating(null === $data['overallRating'] || '' === $data['overallRating'] ? null : (float) $data['overallRating']);
        }
        $ratingsCount = $data['overallRatingsCounts'] ?? $data['overallRatingCount'] ?? null;
        if (null !== $ratingsCount && '' !== $ratingsCount) {
            $product->setOverallRatingsCounts((int) $ratingsCount);
        }
        if (array_key_exists('details', $data)) {
            $product->setDetails(is_array($data['details']) ? array_values($data['details']) : null);
        }
        if (array_key_exists('features', $data)) {
            $product->setFeatures(is_array($data['features']) ? array_values($data['features']) : null);
        }
        if (array_key_exists('keywords', $data)) {
            $product->setKeywords(is_array($data['keywords']) ? $data['keywords'] : null);
        }
        $product->setUpdatedAt(new DateTime());
    }

    private function assertValid(Product $product): void
    {
        $violations = $this->validator->validate($product);
        if (0 === count($violations)) {
            return;
        }

        $errors = [];
        foreach ($violations as $violation) {
            $errors[$violation->getPropertyPath()] = (string) $violation->getMessage();
        }

        throw new ProductEditException('Validation failed', 422, $errors);
    }

    /**
     * Replaces the variants and returns the old bucket images that may no longer be needed.
     *
     * @return string[]
     */
    private function syncVariants(Product $product, mixed $newVariants): array
    {
        $candidates = [];
        foreach ($product->getVariants() ?? [] as $oldVariant) {
            if (!empty($oldVariant['image'])) {
                $candidates[] = $oldVariant['image'];
            }
        }

        $variants = is_array($newVariants) ? array_values($newVariants) : [];
        foreach ($variants as &$variant) {
            if (!is_array($variant)) {
                throw new ProductEditException('Invalid variants', 400);
            }
            if (!empty($variant['image']) && str_starts_with($variant['image'], 'data:')) {
                $variant['image'] = $this->uploadDataUri($variant['image'], $variant['title'] ?? 'variant');
            }
        }
        unset($variant);
        $product->setVariants($variants);

        return $candidates;
    }

    /**
     * Makes the product photos match the given list and returns the removed photo URLs.
     *
     * @return string[]
     */
    private function syncPhotos(Product $product, mixed $images): array
    {
        $photosByUrl = [];
        foreach ($product->getPhotos() as $photo) {
            $photosByUrl[$photo->getUrl()] = $photo;
        }

        $kept = [];
        $newUrls = [];
        $coverUrl = null;
        foreach (is_array($images) ? $images : [] as $image) {
            $url = is_array($image) ? ($image['url'] ?? null) : $image;
            if (!is_string($url) || '' === $url) {
                continue;
            }
            if (str_starts_with($url, 'data:')) {
                $url = $this->uploadDataUri($url, $product->getSlug() ?? 'product');
                $newUrls[] = $url;
            } elseif (isset($photosByUrl[$url])) {
                $kept[$url] = true;
            } elseif (filter_var($url, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $url)) {
                $newUrls[] = $url;
            } else {
                throw new ProductEditException('Invalid image URL', 400);
            }
            // The first image of the list is the cover.
            $coverUrl ??= $url;
        }

        $removed = [];
        foreach ($photosByUrl as $url => $photo) {
            if (!isset($kept[$url])) {
                $product->removePhoto($photo);
                $this->entityManagerInterface->remove($photo);
                $removed[] = $url;
            }
        }
        // Saved with the rest of the edit (editProduct flushes once).
        foreach ($newUrls as $url) {
            $this->photoService->createPhotoForProduct($product, $url, flush: false);
        }
        if (null !== $coverUrl) {
            foreach ($product->getPhotos() as $photo) {
                $photo->setIsCover($photo->getUrl() === $coverUrl);
            }
        }

        return $removed;
    }

    private function uploadDataUri(string $dataUri, string $baseName): string
    {
        try {
            return $this->gcsUploaderService->uploadDataUri($dataUri, $baseName);
        } catch (InvalidArgumentException $e) {
            throw new ProductEditException($e->getMessage(), 400, previous: $e);
        }
    }

    /**
     * Deletes from the bucket the given URLs, unless the product still uses them.
     * A failed delete is logged: an orphan file is better than failing a saved edit.
     *
     * @param string[] $candidates
     */
    private function deleteUnusedBucketFiles(Product $product, array $candidates): void
    {
        $stillUsed = [];
        foreach ($product->getPhotos() as $photo) {
            $stillUsed[] = $photo->getUrl();
        }
        foreach ($product->getVariants() ?? [] as $variant) {
            if (!empty($variant['image'])) {
                $stillUsed[] = $variant['image'];
            }
        }

        foreach (array_unique(array_diff($candidates, $stillUsed)) as $url) {
            try {
                $this->gcsUploaderService->deleteByUrl($url);
            } catch (Throwable $e) {
                $this->logger->error('Could not delete product image from the bucket.', ['url' => $url, 'exception' => $e]);
            }
        }
    }
}
