<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Inventory;
use App\Entity\OrderItem;
use App\Entity\Product;
use App\Entity\User;
use App\Exception\InventorySerialNumberTakenException;
use App\Repository\InventoryRepository;
use App\Repository\OrderItemRepository;
use App\Service\InventoryService;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function array_key_exists;
use function in_array;
use function is_bool;
use function is_int;
use function is_string;

use const DATE_ATOM;

/**
 * Inventory in the manager: the list of every entry with where it came from (a customer return, a sale or
 * stock added by an admin), adding stock by hand and changing an entry's quantity. A scanned serial number is
 * looked up first, so a unit that is already in stock is updated rather than added twice.
 */
#[Route('/api/admin/inventory', priority: 1)]
#[IsGranted('ROLE_ADMIN')]
final class AdminInventoryController extends AbstractController
{
    public const PAGE_SIZE = 20;

    private const TYPES = [Inventory::TYPE_RETURN, Inventory::TYPE_SALE, Inventory::TYPE_STOCK];

    /**
     * GET /api/admin/inventory?page=1&type=stock&search=…&available=1
     * Newest first. Returns { items, totalItems, page, pageSize }.
     */
    #[Route('', name: 'app_admin_inventory_list', methods: ['GET'])]
    public function list(Request $request, InventoryRepository $repository): JsonResponse
    {
        $page = max(1, $request->query->getInt('page', 1));
        $type = $request->query->getString('type');
        if ('' !== $type && !in_array($type, self::TYPES, true)) {
            return $this->json(['error' => 'invalid_type'], Response::HTTP_BAD_REQUEST);
        }
        $available = $request->query->getString('available');
        $isAvailable = match ($available) {
            '1', 'true' => true,
            '0', 'false' => false,
            default => null,
        };

        $result = $repository->findAdminPage(
            $page,
            self::PAGE_SIZE,
            '' === $type ? null : $type,
            trim($request->query->getString('search')),
            $isAvailable,
        );

        return $this->json([
            'items' => array_map(self::normalize(...), $result['items']),
            'totalItems' => $result['totalItems'],
            'page' => $page,
            'pageSize' => self::PAGE_SIZE,
        ]);
    }

    /**
     * GET /api/admin/inventory/lookup?serialNumber=…
     * What a scanned serial number matches: an inventory entry (match "inventory", its quantity can be updated),
     * else a unit sold in an order (match "order_item", the product is known but not in stock), else nothing.
     */
    #[Route('/lookup', name: 'app_admin_inventory_lookup', methods: ['GET'])]
    public function lookup(Request $request, InventoryRepository $inventoryRepository, OrderItemRepository $orderItemRepository): JsonResponse
    {
        try {
            $serialNumber = InventoryService::normalizeSerialNumber($request->query->getString('serialNumber'));
        } catch (InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
        if (null === $serialNumber) {
            return $this->json(['error' => 'missing_serial_number'], Response::HTTP_BAD_REQUEST);
        }

        $inventory = $inventoryRepository->findOneBySerialNumber($serialNumber);
        if (null !== $inventory) {
            return $this->json([
                'serialNumber' => $serialNumber,
                'match' => 'inventory',
                'product' => self::normalizeProduct($inventory->getProduct()),
                'inventory' => self::normalize($inventory),
                'orderUid' => null,
            ]);
        }

        $orderItem = $orderItemRepository->findOneBySerialNumber($serialNumber);
        if ($orderItem instanceof OrderItem && null !== $orderItem->getProduct()) {
            return $this->json([
                'serialNumber' => $serialNumber,
                'match' => 'order_item',
                'product' => self::normalizeProduct($orderItem->getProduct()),
                'inventory' => null,
                'orderUid' => $orderItem->getCurrentOrder()?->getUid(),
            ]);
        }

        return $this->json(['serialNumber' => $serialNumber, 'match' => null, 'product' => null, 'inventory' => null, 'orderUid' => null]);
    }

    /**
     * POST /api/admin/inventory { productId, quantity, serialNumber?, canBeResold?, isAvailable? }
     * Adds stock by hand (source "stock", recorded with the admin). 201 with the entry.
     * 409 serial_number_exists with the existing entry when the serial number is already in the inventory.
     */
    #[Route('', name: 'app_admin_inventory_add', methods: ['POST'])]
    public function add(Request $request, InventoryService $inventoryService, EntityManagerInterface $em): JsonResponse
    {
        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return $this->json(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
        }

        $productId = $data['productId'] ?? null;
        $quantity = $data['quantity'] ?? null;
        $serialNumber = $data['serialNumber'] ?? null;
        $canBeResold = $data['canBeResold'] ?? true;
        $isAvailable = $data['isAvailable'] ?? true;
        if (!is_int($productId) || !is_int($quantity) || (null !== $serialNumber && !is_string($serialNumber))
            || !is_bool($canBeResold) || !is_bool($isAvailable)) {
            return $this->json(['error' => 'invalid_input'], Response::HTTP_BAD_REQUEST);
        }

        $product = $em->find(Product::class, $productId);
        if (!$product instanceof Product) {
            return $this->json(['error' => 'product_not_found'], Response::HTTP_NOT_FOUND);
        }
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $inventory = $inventoryService->addStock($product, $quantity, $serialNumber, $user, $canBeResold, $isAvailable);
        } catch (InventorySerialNumberTakenException $e) {
            return $this->json(['error' => 'serial_number_exists', 'inventory' => self::normalize($e->inventory)], Response::HTTP_CONFLICT);
        } catch (InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(self::normalize($inventory), Response::HTTP_CREATED);
    }

    /**
     * PATCH /api/admin/inventory/{id} { quantity?, isAvailable?, canBeResold? }
     * Updates an entry from any source. Returns the entry.
     */
    #[Route('/{id}', name: 'app_admin_inventory_update', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function update(int $id, Request $request, InventoryRepository $repository, InventoryService $inventoryService): JsonResponse
    {
        $inventory = $repository->find($id);
        if (!$inventory instanceof Inventory) {
            return $this->json(['error' => 'inventory_not_found'], Response::HTTP_NOT_FOUND);
        }
        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return $this->json(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
        }

        $quantity = $data['quantity'] ?? null;
        $isAvailable = $data['isAvailable'] ?? null;
        $canBeResold = $data['canBeResold'] ?? null;
        $hasChange = array_key_exists('quantity', $data) || array_key_exists('isAvailable', $data) || array_key_exists('canBeResold', $data);
        if (!$hasChange || (null !== $quantity && !is_int($quantity))
            || (null !== $isAvailable && !is_bool($isAvailable)) || (null !== $canBeResold && !is_bool($canBeResold))) {
            return $this->json(['error' => 'invalid_input'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $inventoryService->updateEntry($inventory, $quantity, $isAvailable, $canBeResold);
        } catch (InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(self::normalize($inventory));
    }

    /**
     * Every field of the entry, with its product and its source: for a return the RMA, the order and the
     * condition graded at inspection; for stock added by hand the admin who added it.
     *
     * @return array<string, mixed>
     */
    private static function normalize(Inventory $inventory): array
    {
        $returnItem = $inventory->getProductReturnItem();
        $addedBy = $inventory->getAddedBy();

        return [
            'id' => $inventory->getId(),
            'quantity' => $inventory->getQuantity(),
            'serialNumber' => $inventory->getSerialNumber(),
            'isAvailable' => $inventory->isAvailable(),
            'canBeResold' => $inventory->isCanBeResold(),
            'createdAt' => $inventory->getCreatedAt()?->format(DATE_ATOM),
            'updatedAt' => $inventory->getUpdatedAt()?->format(DATE_ATOM),
            'product' => self::normalizeProduct($inventory->getProduct()),
            'source' => [
                'type' => $inventory->getType(),
                'returnUid' => $returnItem?->getProductReturn()?->getUid(),
                'orderUid' => $returnItem?->getOrderItem()?->getCurrentOrder()?->getUid(),
                'itemCondition' => $returnItem?->getItemCondition(),
                'returnedQuantity' => $returnItem?->getQuantity(),
                'addedBy' => null === $addedBy ? null : [
                    'fullName' => trim($addedBy->getFullName()) ?: null,
                    'email' => $addedBy->getEmail(),
                ],
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    private static function normalizeProduct(?Product $product): ?array
    {
        if (null === $product) {
            return null;
        }

        return [
            'id' => $product->getId(),
            'uid' => $product->getUid(),
            'title' => $product->getTitle(),
            'slug' => $product->getSlug(),
            'coverImage' => $product->getCoverImage(),
            'actualPrice' => $product->getActualPrice(),
        ];
    }
}
