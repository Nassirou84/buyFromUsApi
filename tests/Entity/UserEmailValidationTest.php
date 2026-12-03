<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class UserEmailValidationTest extends TestCase
{
    private function validator(): ValidatorInterface
    {
        return Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
    }

    /** @return iterable<string, array{string}> */
    public static function invalidEmails(): iterable
    {
        yield 'no domain ending' => ['name@gmail'];
        yield 'no at sign' => ['name.gmail.com'];
        yield 'double at sign' => ['name@@gmail.com'];
        yield 'space' => ['na me@gmail.com'];
        yield 'blank' => [''];
    }

    #[DataProvider('invalidEmails')]
    public function testSignUpRejectsAnEmailPaystackRefuses(string $email): void
    {
        $user = (new User())->setEmail($email);

        self::assertGreaterThan(0, \count($this->validator()->validateProperty($user, 'email', ['user:create'])));
    }

    public function testSignUpAcceptsAValidEmail(): void
    {
        $user = (new User())->setEmail('jane.doe+shop@example.co.uk');

        self::assertCount(0, $this->validator()->validateProperty($user, 'email', ['user:create']));
    }

    public function testProfileEditsDoNotRecheckAnExistingEmail(): void
    {
        $user = (new User())->setEmail('name@gmail');

        self::assertCount(0, $this->validator()->validateProperty($user, 'email', ['Default']));
    }
}
