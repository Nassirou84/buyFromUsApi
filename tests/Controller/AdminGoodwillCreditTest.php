<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\CreditTrail;
use App\Entity\User;
use App\Message\GoodwillCreditMessage;
use App\MessageHandler\GoodwillCreditMessageHandler;
use App\Service\BrevoEmailService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Twig\Environment;

/**
 * POST /api/admin/customers/{id}/goodwill-credit: a good faith store credit from the manager, and its email.
 */
final class AdminGoodwillCreditTest extends WebTestCase
{
    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        static::createClient();
        $em = $this->em();
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());

        foreach (['admin' => [User::ROLE_ADMIN], 'customer' => [], 'marketing' => [User::ROLE_MARKETING]] as $name => $roles) {
            $user = (new User())->setEmail($name . '@test.com')->setFirstName('Awa')->setLastName(ucfirst($name))->setRoles($roles)->setPassword('x');
            $em->persist($user);
            $em->flush();
            $this->ids[$name] = (int) $user->getId();
        }
        $customer = $em->find(User::class, $this->ids['customer']);
        $customer->setCreditBalance(1000);
        $em->flush();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return array{0: int, 1: array<string, mixed>, 2: list<object>}
     */
    private function grant(?string $as, mixed $amount, string $target = 'customer'): array
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        if (null !== $as) {
            $client->loginUser($this->em()->find(User::class, $this->ids[$as]), 'api');
        }
        $id = $this->ids[$target] ?? 999999;
        $client->request('POST', '/api/admin/customers/' . $id . '/goodwill-credit', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], (string) json_encode(['amount' => $amount]));

        /** @var InMemoryTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.async_default');
        $sent = array_map(static fn ($envelope): object => $envelope->getMessage(), $transport->getSent());

        return [$client->getResponse()->getStatusCode(), json_decode((string) $client->getResponse()->getContent(), true) ?? [], $sent];
    }

    /** @return CreditTrail[] */
    private function trails(): array
    {
        return $this->em()->getRepository(CreditTrail::class)->findBy(['customer' => $this->ids['customer']]);
    }

    public function testOnlyAdminsCanGiveCredit(): void
    {
        self::assertSame(401, $this->grant(null, 5000)[0]);
        self::assertSame(403, $this->grant('customer', 5000)[0]);
        self::assertSame([], $this->trails());
    }

    public function testTheCreditIsAddedRecordedAndTheCustomerIsEmailed(): void
    {
        [$status, $body, $sent] = $this->grant('admin', 7500);

        self::assertSame(201, $status);
        self::assertSame(7500, $body['amount']);
        self::assertSame(8500, $body['balance']);
        self::assertSame(8500, $this->em()->find(User::class, $this->ids['customer'])->getCreditBalance());

        $trails = $this->trails();
        self::assertCount(1, $trails);
        self::assertSame(CreditTrail::ACTION_GOODWILL, $trails[0]->getAction());
        self::assertSame(7500, $trails[0]->getAmount());
        self::assertSame(8500, $trails[0]->getBalanceAfter());
        self::assertSame($this->ids['admin'], $trails[0]->getCreditedBy()?->getId());

        $messages = array_values(array_filter($sent, static fn (object $m): bool => $m instanceof GoodwillCreditMessage));
        self::assertCount(1, $messages);
        self::assertSame([$this->ids['customer'], 7500, 8500], [$messages[0]->userId, $messages[0]->amount, $messages[0]->balanceAfter]);
    }

    public function testOnlyTheOfferedAmountsAreAccepted(): void
    {
        foreach ([0, 100, 3000, 20000, -5000] as $amount) {
            [$status, $body] = $this->grant('admin', $amount);
            self::assertSame(400, $status, (string) $amount);
            self::assertSame('invalid_amount', $body['error']);
            self::assertSame([2500, 5000, 7500, 10000], $body['allowedAmounts']);
        }
        self::assertSame(400, $this->grant('admin', '5000')[0]);
        self::assertSame([], $this->trails());
        self::assertSame(1000, $this->em()->find(User::class, $this->ids['customer'])->getCreditBalance());
    }

    public function testStaffAndUnknownAccountsAreRefused(): void
    {
        self::assertSame(422, $this->grant('admin', 2500, 'marketing')[0]);
        self::assertSame(404, $this->grant('admin', 2500, 'nobody')[0]);
    }

    public function testASecondCreditWithinAMinuteIsRefusedAsADoubleSubmit(): void
    {
        self::assertSame(201, $this->grant('admin', 2500)[0]);
        [$status, $body] = $this->grant('admin', 2500);
        self::assertSame(409, $status);
        self::assertSame('recent_goodwill_credit', $body['error']);
        self::assertCount(1, $this->trails());

        // Once the minute has passed, another one can be given.
        $this->trails()[0]->setCreatedAt(new DateTime('-2 minutes'));
        $this->em()->flush();
        self::assertSame(201, $this->grant('admin', 10000)[0]);
        self::assertSame(13500, $this->em()->find(User::class, $this->ids['customer'])->getCreditBalance());
    }

    public function testTheEmailTellsTheCustomerTheAmountAndNewBalance(): void
    {
        $captured = [];
        $brevo = $this->createMock(BrevoEmailService::class);
        $brevo->expects(self::once())->method('sendLocalTemplateEmail')
            ->willReturnCallback(function (string $to, string $subject, string $template, array $data) use (&$captured): void {
                $captured = compact('to', 'subject', 'template', 'data');
            });
        static::getContainer()->set(BrevoEmailService::class, $brevo);

        static::getContainer()->get(GoodwillCreditMessageHandler::class)(new GoodwillCreditMessage($this->ids['customer'], 7500, 18500));

        self::assertSame('customer@test.com', $captured['to']);
        self::assertSame('email/credit_added.html.twig', $captured['template']);
        self::assertStringContainsString('7 500', $captured['subject']);
        $html = static::getContainer()->get(Environment::class)->render($captured['template'], $captured['data']);
        self::assertStringContainsString('Awa Customer', $html);
        self::assertStringContainsString('+7 500', $html);
        self::assertStringContainsString('18 500', $html);
        self::assertStringContainsString('crédit d&#039;achat', $html);
    }
}
