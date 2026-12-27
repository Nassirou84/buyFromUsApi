<?php

declare(strict_types=1);

namespace App\Controller;

use InvalidArgumentException;
use App\Entity\Product;
use App\Entity\User;
use App\Enumeration\SizeTypeEnum;
use App\Exception\ProductEditException;
use App\Message\NewProductAddedMessage;
use App\Repository\CategoryRepository;
use App\Repository\ProductRepository;
use App\Repository\SubcategoryRepository;
use App\Service\GcsUploaderService;
use App\Service\PhotoService;
use App\Service\ProductService;
use App\Service\UniqUidGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\String\Slugger\SluggerInterface;

#[Route('api/product')]
final class ProductController extends AbstractController
{
    #[Route('/publish-product', name: 'app_product_scrape', methods: ['POST'])]
    public function publishProduct(
        Request $request,
        EntityManagerInterface $entityManager,
        GcsUploaderService $gcsUploaderService,
        UniqUidGenerator $uniqUidGenerator,
        CategoryRepository $categoryRepository,
        SubcategoryRepository $subcategoryRepository,
        PhotoService $photoService,
        NormalizerInterface $normalizer,
        SluggerInterface $slugger,
        MessageBusInterface $messageBus,
        ProductService $productService,
    ): JsonResponse {
        // Implementation goes here
        $user = $this->getUser();
        if (!$user) {
            return new JsonResponse(['error' => 'Unauthorized'], JsonResponse::HTTP_UNAUTHORIZED);
        }
        if (in_array(User::ROLE_ADMIN, $user->getRoles()) === false) {
            return new JsonResponse(['error' => 'Forbidden'], JsonResponse::HTTP_FORBIDDEN);
        }

        // data is being retrieved from a form submission
        $data = $request->request->all();

        $images = $request->files->get('images');

        // Slug is computed up front so every image (product and variant) can be
        // stored under "images/products/{slug}/" via uploadProductImage().
        // The title part is capped at 60 chars so long (scraped / AI-written) titles can't
        // push image URLs past photo.url's 255 chars; trailing hyphens are trimmed so a cut
        // between words doesn't leave "--" before the uniqid.
        $slug = $slugger->slug($data['title'] ?? '')->lower()->truncate(60)->trimEnd('-') . '-' . uniqid();

        // Size selection (fashion): the admin decides whether customers must pick a size, and which kind.
        $sizeSupport = 'true' === ($data['sizeSupport'] ?? null);
        $sizeType = null;
        if ($sizeSupport) {
            $sizeType = SizeTypeEnum::tryFrom((string) ($data['sizeType'] ?? ''));
            if (null === $sizeType) {
                return new JsonResponse([
                    'error' => 'invalid_size_type',
                    'allowed' => SizeTypeEnum::values(),
                ], JsonResponse::HTTP_BAD_REQUEST);
            }
        }

        // Optional here (the manager form requires it), but it must be a web link when given.
        $supplierLink = trim((string) ($data['currentSupplierLink'] ?? ''));
        if ('' !== $supplierLink && (false === filter_var($supplierLink, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $supplierLink))) {
            return new JsonResponse(['error' => 'invalid_current_supplier_link'], JsonResponse::HTTP_BAD_REQUEST);
        }
        if (mb_strlen(trim((string) ($data['sellerAsin'] ?? ''))) > 64) {
            return new JsonResponse(['error' => 'invalid_seller_asin'], JsonResponse::HTTP_BAD_REQUEST);
        }

        $variants = json_decode($data['variants'] ?? '[]', true) ?: [];
        $uploadedFiles = [];
        // Variant image files picked in the admin arrive as variantImages[<variant index>].
        $variantImages = $request->files->get('variantImages');
        $variantImages = is_array($variantImages) ? $variantImages : [];
        // Variants that share the same image are uploaded once; the resulting URL is
        // reused for every variant with identical content (keyed by a content hash).
        $uploadedByHash = [];
        foreach ($variants as $index => &$variant) {
            $variantImage = $variantImages[$index] ?? null;
            if ($variantImage instanceof UploadedFile && $variantImage->isValid()) {
                $hash = md5_file($variantImage->getPathname());
                $variant['image'] = $uploadedByHash[$hash]
                    ??= $gcsUploaderService->uploadProductImage($variantImage, $slug);
                $uploadedFiles[] = $variant['image'];
            } elseif (!empty($variant['image']) && str_starts_with($variant['image'], 'data:')) {
                $hash = md5($variant['image']);
                try {
                    $variant['image'] = $uploadedByHash[$hash]
                        ??= $gcsUploaderService->uploadDataUri(
                            $variant['image'],
                            $variant['title'] ?? 'variant'
                        );
                    $uploadedFiles[] = $variant['image'];
                } catch (\InvalidArgumentException $e) {
                    foreach ($uploadedFiles as $uploadedFile) {
                        $gcsUploaderService->deleteByUrl($uploadedFile);
                    }

                    return new JsonResponse(['error' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
                }
            }
        }
        unset($variant);

        $uploadedProductImages = [];
        try {
            if (!empty($images)) {
                foreach ($images as $image) {
                    $file = $gcsUploaderService->uploadProductImage($image, $slug);
                    $uploadedProductImages[] = $file;
                    $uploadedFiles[] = $file;
                }
            }
        } catch (\Throwable) {
            foreach ($uploadedFiles as $uploadedFile) {
                $gcsUploaderService->deleteByUrl($uploadedFile);
            }

            return new JsonResponse(['error' => 'image_upload_failed'], JsonResponse::HTTP_BAD_GATEWAY);
        }

        $productUid = $uniqUidGenerator->generateUniqueUid(Product::class);

        $category = $categoryRepository->find($data['category']);
        $subcategory = $subcategoryRepository->find($data['subCategory']);

        $product = new Product();
        $product->setUid($productUid);
        $product->setTitle($data['title'] ?? null);
        $product->setDescription($data['description'] ?? null);
        $product->setUsdPrice(isset($data['usdPrice']) ? (float) $data['usdPrice'] : null);
        $product->setSeller($data['supplierInfo'] ?? null);
        $product->setFullPrice(isset($data['retailPrice']) ? (float) $data['retailPrice'] : null);

        $product->setScrappingUrl($data['scrappingUrl'] ?? null);
        // Defaults to the scraped url; the manager sends it for products that could not be scraped.
        $product->setCurrentSupplierLink(($data['currentSupplierLink'] ?? null) ?: ($data['scrappingUrl'] ?? null));
        $product->setSellerAsin($data['sellerAsin'] ?? null);
        $product->setProductCondition($data['productCondition'] ?? null);
        $product->setCategory($category);
        $product->setSubcategory($subcategory);
        $product->setBrand($data['brand'] ?? null);
        $product->setUpdatedAt(new \DateTime());
        $product->setReturnPolicy($data['returnPolicy'] ?? null);
        // New products accept returns unless the manager says otherwise.
        $product->setAcceptReturn(isset($data['acceptReturn']) ? $data['acceptReturn'] == 'true' : true);
        $product->setPrimeDelivery(isset($data['primeDelivery']) ? $data['primeDelivery'] == 'true' : false);
        $product->setSellerChoice(isset($data['sellerChoice']) ? $data['sellerChoice'] == 'true' : false);
        $product->setIsAvailable(isset($data['available']) ? $data['available'] == 'true' : false);
        $product->setCustomerSays($data['customerSays'] ?? null);
        $product->setOverallRating(isset($data['overallRating']) ? (float) $data['overallRating'] : null);
        // The manager sends overallRatingsCounts; overallRatingCount is the older spelling (same as ProductService::editProduct).
        $ratingsCount = $data['overallRatingsCounts'] ?? $data['overallRatingCount'] ?? null;
        $product->setOverallRatingsCounts(null !== $ratingsCount && '' !== $ratingsCount ? (int) $ratingsCount : null);
        $product->setDetails(json_decode($data['details'] ?? null, true));
        $product->setFeatures(json_decode($data['features'] ?? null, true));
        $product->setVariants($variants);
        $product->setVariantSourcePrices((array) json_decode($data['variantSourcePrices'] ?? '[]', true));
        $product->setVariantSourceIds((array) json_decode($data['variantSourceIds'] ?? '[]', true));
        $product->setShowConditionChart('true' === ($data['showConditionChart'] ?? null));
        $product->setExtendedWarranty('true' === ($data['extendedWarranty'] ?? null));
        $product->setSizeSupport($sizeSupport);
        $product->setSizeType($sizeType?->value);
        // The manager sends the final tags (inherited from the subcategory, minus the removed ones, plus its own);
        // a client that sends none gets the subcategory's defaults.
        $keywords = array_key_exists('keywords', $data) ? json_decode((string) $data['keywords'], true) : $subcategory?->getKeywords();
        $product->setKeywords(is_array($keywords) ? $keywords : null);
        $product->setSlug($slug);
        $productService->updateLatestPrice($product);

        try {
            $entityManager->wrapInTransaction(function () use ($entityManager, $product, $photoService, $uploadedProductImages): void {
                $entityManager->persist($product);
                $entityManager->flush();

                foreach ($uploadedProductImages as $file) {
                    $photoService->createPhotoForProduct($product, $file);
                }
            });
        } catch (\Throwable) {
            foreach ($uploadedFiles as $uploadedFile) {
                $gcsUploaderService->deleteByUrl($uploadedFile);
            }

            return new JsonResponse(['error' => 'product_publish_failed'], JsonResponse::HTTP_BAD_GATEWAY);
        }
        $productService->indexInSearch($product);
        $normalizedProduct = $normalizer->normalize($product, null, ['groups' => 'product:read']);
        // uid isn't in product:read; the admin needs it to open the related-products follow-up.
        if (is_array($normalizedProduct)) {
            $normalizedProduct['uid'] = $product->getUid();
        }

        if ($product->getScrappingUrl()) {
            $newProductAddedMessage = new NewProductAddedMessage($product->getUid());
            $messageBus->dispatch($newProductAddedMessage);
        }

        return new JsonResponse($normalizedProduct, 201);
    }

    /**
     * Edits a product; see ProductService::editProduct() for the accepted payload.
     * Accepts a JSON body or multipart/form-data (array fields may then be JSON strings),
     * with new photo files under "newImages".
     */
    #[Route('/{uid}/edit', name: 'app_product_edit', methods: ['POST'])]
    public function editProduct(
        string $uid,
        Request $request,
        ProductRepository $productRepository,
        ProductService $productService,
        NormalizerInterface $normalizer,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user) {
            return new JsonResponse(['error' => 'Unauthorized'], JsonResponse::HTTP_UNAUTHORIZED);
        }
        if (in_array(User::ROLE_ADMIN, $user->getRoles()) === false) {
            return new JsonResponse(['error' => 'Forbidden'], JsonResponse::HTTP_FORBIDDEN);
        }

        $product = $productRepository->findOneBy(['uid' => $uid]);
        if (!$product) {
            return new JsonResponse(['error' => 'Product not found'], 404);
        }

        try {
            $data = $this->parseEditPayload($request);
        } catch (\JsonException) {
            return new JsonResponse(['error' => 'Invalid JSON'], JsonResponse::HTTP_BAD_REQUEST);
        }

        $newImages = $request->files->get('newImages') ?? [];
        try {
            $productService->editProduct($product, $data, is_array($newImages) ? $newImages : [$newImages]);
        } catch (ProductEditException $e) {
            $body = ['error' => $e->getMessage()];
            if ($e->getViolations()) {
                $body['violations'] = $e->getViolations();
            }

            return new JsonResponse($body, $e->getStatusCode());
        }

        return new JsonResponse($normalizer->normalize($product, null, [
            'groups' => ['product:read', 'product:read:details', 'product:read:admin'],
        ]), 200);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws \JsonException
     */
    private function parseEditPayload(Request $request): array
    {
        if (str_contains((string) $request->headers->get('Content-Type'), 'json')) {
            $data = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $data = is_array($data) ? $data : [];
        } else {
            $data = $request->request->all();
        }

        foreach (['images', 'details', 'features', 'variants'] as $key) {
            if (isset($data[$key]) && is_string($data[$key])) {
                $data[$key] = json_decode($data[$key], true, 512, JSON_THROW_ON_ERROR);
            }
        }

        return $data;
    }

    #[Route('/change-price', name: 'create_product', methods: ['POST'])]
    public function changePrice(Request $request, ProductRepository $productRepository, EntityManagerInterface $entityManager, ProductService $productService): JsonResponse
    {
        $user = $this->getUser();
        if (!$user) {
            return new JsonResponse(['error' => 'Unauthorized'], JsonResponse::HTTP_UNAUTHORIZED);
        }
        if (in_array(User::ROLE_ADMIN, $user->getRoles()) === false) {
            return new JsonResponse(['error' => 'Forbidden'], JsonResponse::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);
        $productUid = $data['uid'] ?? null;
        $newPrice = isset($data['newPrice']) ? (float) $data['newPrice'] : null;

        if (!$productUid || $newPrice === null) {
            return new JsonResponse(['error' => 'Invalid data'], 400);
        }
        // Optional new source cost (usdPrice), typed in or scraped from the source in the manager's price modal.
        $usdPrice = $data['usdPrice'] ?? null;
        if (null !== $usdPrice && (!is_numeric($usdPrice) || (float) $usdPrice <= 0)) {
            return new JsonResponse(['error' => 'Invalid data'], 400);
        }

        $product = $productRepository->findOneBy(['uid' => $productUid]);
        if (!$product) {
            return new JsonResponse(['error' => 'Product not found'], 404);
        }
        if (null !== $usdPrice) {
            $product->setUsdPrice((float) $usdPrice);
        }
        // Optional per-variant prices and source costs.
        if (isset($data['variants'])) {
            try {
                $productService->updateVariantPrices($product, (array) $data['variants']);
            } catch (InvalidArgumentException) {
                return new JsonResponse(['error' => 'Invalid data'], 400);
            }
        }

        $actualPrice = $product->getFullPrice();
        if ($newPrice > $actualPrice) {
            $product->setLatestPrice($newPrice);
        }
        $product->setFullPrice($newPrice);
        $entityManager->flush();

        return new JsonResponse(['success' => true], 200);
    }

    #[Route('/bulk-apply-margin', name: 'bulk_apply_margin', methods: ['POST'])]
    public function bulkApplyMargin(Request $request, ProductRepository $productRepository, EntityManagerInterface $entityManager): JsonResponse
    {
        $user = $this->getUser();
        if (!$user) {
            return new JsonResponse(['error' => 'Unauthorized'], JsonResponse::HTTP_UNAUTHORIZED);
        }
        if (in_array(User::ROLE_ADMIN, $user->getRoles()) === false) {
            return new JsonResponse(['error' => 'Forbidden'], JsonResponse::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);
        $margin = isset($data['margin']) ? (int) $data['margin'] : null;
        $selectedProducts = $data['productUids'] ?? null;

        foreach ($selectedProducts as $productUid) {
            $product = $productRepository->findOneBy(['uid' => $productUid]);
            if ($product) {
                // margin = (fullPrice - usdPrice) / usdPrice * 100, so fullPrice = usdPrice * (1 + margin / 100)
                $newPrice = ceil($product->getUsdPrice() * (1 + $margin / 100));
                $product->setFullPrice($newPrice);
                if ($newPrice > $product->getLatestPrice()) {
                    $product->setLatestPrice($newPrice);
                }
            }
        }
        $entityManager->flush();

        return new JsonResponse(['success' => true], 200);
    }


    #[Route('/bulk-mark-as-available', name: 'bulk_mark_as_available', methods: ['POST'])]
    public function bulkMarkAsAvailable(Request $request, ProductRepository $productRepository, EntityManagerInterface $entityManager): JsonResponse
    {
        $user = $this->getUser();
        if (!$user) {
            return new JsonResponse(['error' => 'Unauthorized'], JsonResponse::HTTP_UNAUTHORIZED);
        }
        if (in_array(User::ROLE_ADMIN, $user->getRoles()) === false) {
            return new JsonResponse(['error' => 'Forbidden'], JsonResponse::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);
        $selectedProducts = $data['productUids'] ?? null;

        foreach ($selectedProducts as $productUid) {
            $product = $productRepository->findOneBy(['uid' => $productUid]);
            if ($product) {
                $product->setIsAvailable(true);
            }
        }
        $entityManager->flush();

        return new JsonResponse(['success' => true], 200);
    }

    #[Route('/bulk-mark-as-unavailable', name: 'bulk_mark_as_unavailable', methods: ['POST'])]
    public function bulkMarkAsUnavailable(Request $request, ProductRepository $productRepository, EntityManagerInterface $entityManager): JsonResponse
    {
        $user = $this->getUser();
        if (!$user) {
            return new JsonResponse(['error' => 'Unauthorized'], JsonResponse::HTTP_UNAUTHORIZED);
        }
        if (in_array(User::ROLE_ADMIN, $user->getRoles()) === false) {
            return new JsonResponse(['error' => 'Forbidden'], JsonResponse::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);
        $selectedProducts = $data['productUids'] ?? null;

        foreach ($selectedProducts as $productUid) {
            $product = $productRepository->findOneBy(['uid' => $productUid]);
            if ($product) {
                $product->setIsAvailable(false);
            }
        }
        $entityManager->flush();

        return new JsonResponse(['success' => true], 200);
    }
}