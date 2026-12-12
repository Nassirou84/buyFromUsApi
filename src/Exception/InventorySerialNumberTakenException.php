<?php

declare(strict_types=1);

namespace App\Exception;

use App\Entity\Inventory;
use RuntimeException;

/**
 * Stock was added with a serial number that is already on an inventory entry; $inventory is that entry,
 * so the manager can offer to update its quantity instead.
 */
final class InventorySerialNumberTakenException extends RuntimeException
{
    public function __construct(public readonly Inventory $inventory)
    {
        parent::__construct('serial_number_exists');
    }
}
