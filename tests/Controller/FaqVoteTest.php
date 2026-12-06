<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Faq;
use App\Entity\FaqCategory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

final class FaqVoteTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());
    }

    private function faq(bool $published = true): int
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $category = (new FaqCategory())
            ->setSlug('livraison-'.($published ? 'a' : 'b'))
            ->setTitle('Livraison')
            ->setIcon('help_outline')
            ->setAccordionBehavior(FaqCategory::ACCORDION_MULTI_OPEN)
            ->setTargetPages(['all_pages']);
        $faq = (new Faq())->setQuestion('Où livrez-vous ?')->setPublished($published);
        $category->addItem($faq);
        $em->persist($category);
        $em->persist($faq);
        $em->flush();

        return (int) $faq->getId();
    }

    /**
     * @return array<mixed>
     */
    private function vote(int $id, mixed $body): array
    {
        $this->client->request('POST', "/api/faq/$id/vote", [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode($body, JSON_THROW_ON_ERROR));

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testAVisitorVotesAndCanChangeTheirMind(): void
    {
        $id = $this->faq();

        $data = $this->vote($id, ['helpful' => true, 'previous' => null]);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $data['helpfulCount']);
        self::assertSame(0, $data['notHelpfulCount']);
        self::assertEqualsWithDelta(1.0, $data['satisfactionRate'], 0.0001);

        // Another visitor says no: one of each
        $data = $this->vote($id, ['helpful' => false, 'previous' => null]);
        self::assertSame(1, $data['helpfulCount']);
        self::assertSame(1, $data['notHelpfulCount']);
        self::assertEqualsWithDelta(0.5, $data['satisfactionRate'], 0.0001);

        // The first visitor changes their mind: their yes is taken back
        $data = $this->vote($id, ['helpful' => false, 'previous' => true]);
        self::assertSame(0, $data['helpfulCount']);
        self::assertSame(2, $data['notHelpfulCount']);
        self::assertEqualsWithDelta(0.0, $data['satisfactionRate'], 0.0001);

        // Sending the same answer again changes nothing
        $data = $this->vote($id, ['helpful' => false, 'previous' => false]);
        self::assertSame(2, $data['notHelpfulCount']);
    }

    public function testCountsNeverGoBelowZero(): void
    {
        $id = $this->faq();

        $data = $this->vote($id, ['helpful' => true, 'previous' => false]);
        self::assertSame(1, $data['helpfulCount']);
        self::assertSame(0, $data['notHelpfulCount']);
    }

    public function testThePublicListCarriesTheCounts(): void
    {
        $id = $this->faq();
        $this->vote($id, ['helpful' => true, 'previous' => null]);

        $this->client->request('GET', '/api/faq');
        $tree = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $tree[0]['items'][0]['helpfulCount']);
        self::assertSame(0, $tree[0]['items'][0]['notHelpfulCount']);
    }

    public function testUnpublishedQuestionsCannotBeVotedOn(): void
    {
        $id = $this->faq(false);

        $data = $this->vote($id, ['helpful' => true, 'previous' => null]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('faq_not_found', $data['error']);
    }

    public function testTheAnswerMustBeYesOrNo(): void
    {
        $id = $this->faq();

        $this->vote($id, ['helpful' => 'yes']);
        self::assertResponseStatusCodeSame(400);
        $this->vote($id, ['helpful' => true, 'previous' => 'no']);
        self::assertResponseStatusCodeSame(400);
    }
}
