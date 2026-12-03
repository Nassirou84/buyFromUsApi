<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\DealCampaign;
use App\Exception\DealException;
use App\Repository\DealCampaignRepository;
use App\Service\DealService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Saves a deal campaign from the manager: a unique slug from the title on creation, and no product in two active
 * campaigns at the same time once the dates or the active flag change.
 *
 * @implements ProcessorInterface<DealCampaign, DealCampaign>
 */
final class DealCampaignProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DealCampaignRepository $campaignRepository,
        private readonly DealService $dealService,
        private readonly SluggerInterface $slugger,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): DealCampaign
    {
        if (null === $data->getSlug()) {
            $data->setSlug($this->uniqueSlug((string) $data->getTitle()));
        }
        try {
            $this->dealService->assertCampaignHasNoOverlap($data);
        } catch (DealException $e) {
            throw new HttpException($e->status, $e->error);
        }

        $this->entityManager->persist($data);
        $this->entityManager->flush();

        return $data;
    }

    private function uniqueSlug(string $title): string
    {
        $base = (string) $this->slugger->slug($title)->lower()->truncate(150)->trimEnd('-');
        $base = '' === $base ? 'deal' : $base;
        $slug = $base;
        for ($i = 2; $this->campaignRepository->isSlugTaken($slug); ++$i) {
            $slug = $base . '-' . $i;
        }

        return $slug;
    }
}
