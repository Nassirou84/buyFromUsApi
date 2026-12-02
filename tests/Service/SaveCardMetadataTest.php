<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\PaymentFinalizationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * metadata.save_card as Paystack returns it on verify/webhook: true stays a
 * boolean but false comes back as the string "false" (seen on test transactions).
 */
final class SaveCardMetadataTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function metadata(): iterable
    {
        yield 'opted in (boolean)' => [['save_card' => true], true];
        yield 'opted in (string)' => [['save_card' => 'true'], true];
        yield 'opted in (1)' => [['save_card' => 1], true];
        yield 'not opted in (boolean)' => [['save_card' => false], false];
        yield 'not opted in (string, as Paystack returns it)' => [['save_card' => 'false'], false];
        yield 'not opted in (0)' => [['save_card' => '0'], false];
        yield 'empty string' => [['save_card' => ''], false];
        yield 'missing' => [[], false];
        yield 'garbage' => [['save_card' => 'yes please'], false];
    }

    /**
     * @param array<string, mixed> $metadata
     */
    #[DataProvider('metadata')]
    public function testWantsCardSaved(array $metadata, bool $expected): void
    {
        self::assertSame($expected, PaymentFinalizationService::wantsCardSaved($metadata));
    }
}
