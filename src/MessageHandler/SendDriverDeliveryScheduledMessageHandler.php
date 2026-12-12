<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\DriverDeliveryScheduledMessage;
use App\Service\BrevoEmailService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class SendDriverDeliveryScheduledMessageHandler
{
    public function __construct(
        private BrevoEmailService $brevoMailer,
        private string $driverInterfaceUrl,
    ) {
    }

    public function __invoke(DriverDeliveryScheduledMessage $message): void
    {
        $this->brevoMailer->sendLocalTemplateEmail(
            $message->email,
            'Nouvelles livraisons programmées',
            'email/driver_delivery_scheduled.html.twig',
            [
                'fullName' => $message->fullName,
                'deliveriesCount' => $message->deliveriesCount,
                'scheduledFor' => $message->scheduledFor,
                'driverInterfaceUrl' => $this->driverInterfaceUrl,
            ],
        );
    }
}
