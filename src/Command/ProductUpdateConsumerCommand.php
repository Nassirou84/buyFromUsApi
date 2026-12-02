<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\ProductService;
use App\Service\RabbitMqMessengerService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;
use JsonException;
use PhpAmqpLib\Message\AMQPMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function is_array;

use const JSON_THROW_ON_ERROR;

/**
 * Consumes the price/availability updates the scrapper publishes on update_product_queue
 * (exchange product_exchange, routing key product.update).
 *
 * Every message is acked once handled. Malformed messages and processing errors are logged and
 * nacked without requeue, so a bad message can't loop forever.
 */
#[AsCommand(
    name: 'app:product-updates:consume',
    description: 'Consumes product price/availability updates sent by the scrapper',
)]
class ProductUpdateConsumerCommand extends Command
{
    public const EXCHANGE = 'product_exchange';
    public const QUEUE = 'update_product_queue';
    public const ROUTING_KEY = 'product.update';

    public function __construct(
        private readonly RabbitMqMessengerService $rabbitMqMessengerService,
        private readonly ProductService $productService,
        private readonly ManagerRegistry $managerRegistry,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->rabbitMqMessengerService->setupExchangeAndQueue(self::EXCHANGE, 'direct', self::QUEUE, self::ROUTING_KEY);
        $channel = $this->rabbitMqMessengerService->getConsumerChannel();

        $io->writeln('Waiting for messages in ' . self::QUEUE . '. To exit press CTRL+C');

        $channel->basic_qos(0, 1, false);
        $channel->basic_consume(self::QUEUE, '', false, false, false, false, function (AMQPMessage $message) use ($io): void {
            $this->handle($message, $io);
        });

        try {
            while ($channel->is_open()) {
                $channel->wait();
            }
        } finally {
            $this->rabbitMqMessengerService->closeConnection();
        }

        return Command::SUCCESS;
    }

    private function handle(AMQPMessage $message, SymfonyStyle $io): void
    {
        $body = $message->getBody();

        try {
            $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($payload)) {
                throw new InvalidArgumentException('Payload is not a JSON object or array.');
            }

            $this->ensureDatabaseIsUsable();
            $product = $this->productService->applyScrapperUpdate($payload);

            if (null === $product) {
                $this->logger->warning('Product update received for an unknown uid.', ['payload' => $body]);
                $io->warning('No product found for this uid, message dropped.');
            } else {
                $io->writeln('Product ' . $product->getUid() . ' updated.');
            }

            $message->ack();
        } catch (JsonException|InvalidArgumentException $e) {
            $this->logger->error('Invalid product update message.', ['error' => $e->getMessage(), 'payload' => $body]);
            $io->error('Invalid message: ' . $e->getMessage());
            $message->nack(false, false);
        } catch (Throwable $e) {
            $this->logger->error('Product update failed.', ['exception' => $e, 'payload' => $body]);
            $io->error('Error processing message: ' . $e->getMessage());
            $message->nack(false, false);
        } finally {
            $this->resetEntityManager();
        }
    }

    /**
     * The consumer is long-running: reconnect if the database dropped an idle connection.
     */
    private function ensureDatabaseIsUsable(): void
    {
        $connection = $this->managerRegistry->getConnection();

        try {
            $connection->executeQuery($connection->getDatabasePlatform()->getDummySelectSQL());
        } catch (Throwable) {
            $connection->close();
        }
    }

    /**
     * Drops the entities loaded for this message, and replaces the entity manager when a failed flush closed it.
     */
    private function resetEntityManager(): void
    {
        $entityManager = $this->managerRegistry->getManager();
        if ($entityManager instanceof EntityManagerInterface && !$entityManager->isOpen()) {
            $this->managerRegistry->resetManager();

            return;
        }
        $entityManager->clear();
    }
}
