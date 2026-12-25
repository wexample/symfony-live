<?php

namespace Wexample\SymfonyLive\Tests\Unit;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Wexample\SymfonyLive\Class\LiveEntityDefinition;
use Wexample\SymfonyLive\Enum\LiveTopicAction;
use Wexample\SymfonyLive\EventListener\LiveEntityPublishListener;
use Wexample\SymfonyLive\Helper\LiveTopicHelper;
use Wexample\SymfonyLive\Service\LiveEntityRegistryService;
use Wexample\SymfonyLive\Service\LivePublisherService;
use Wexample\SymfonyLive\Tests\Fixtures\Entity\MeetingRoom;
use Wexample\SymfonyLive\Tests\Fixtures\Entity\Room;

/**
 * What a flush wrote is announced once it is done, and only then: a flush
 * that failed announces nothing, not even through the next one.
 */
class LiveEntityPublishListenerTest extends TestCase
{
    private LiveEntityPublishListener $listener;

    /**
     * @var list<string> the topics published on, in order
     */
    private array $topics = [];

    protected function setUp(): void
    {
        $registry = $this->createStub(LiveEntityRegistryService::class);
        $registry->method('findByClassName')->willReturn(
            new LiveEntityDefinition(Room::class, 'room', LiveTopicAction::cases())
        );

        $hub = new MockHub('https://hub.test/.well-known/mercure', new StaticTokenProvider('jwt'), function (Update $update): string {
            $this->topics = [...$this->topics, ...$update->getTopics()];

            return 'id';
        });

        $this->listener = new LiveEntityPublishListener($registry, new LivePublisherService($hub), []);
    }

    public function testAWrittenEntityIsAnnouncedOnceItsFlushIsDone(): void
    {
        $room = new MeetingRoom();
        $entityManager = $this->createEntityManager();

        $this->listener->postPersist(new PostPersistEventArgs($room, $entityManager));
        $this->assertSame([], $this->topics);

        $this->listener->postFlush(new PostFlushEventArgs($entityManager));
        $this->assertSame([LiveTopicHelper::entity($room, LiveTopicAction::CREATE)], $this->topics);
    }

    public function testWhatAFailedFlushWroteIsNotAnnouncedByTheNextOne(): void
    {
        $lost = new MeetingRoom();
        $stored = new MeetingRoom();

        // A flush failing after its first insert: rolled back, its manager
        // closed, and no postFlush.
        $failed = $this->createEntityManager();
        $this->listener->postPersist(new PostPersistEventArgs($lost, $failed));

        // The manager that replaces it flushes another row.
        $entityManager = $this->createEntityManager();
        $this->listener->postPersist(new PostPersistEventArgs($stored, $entityManager));
        $this->listener->postFlush(new PostFlushEventArgs($entityManager));

        $this->assertSame([LiveTopicHelper::entity($stored, LiveTopicAction::CREATE)], $this->topics);
    }

    /**
     * A manager with a unit of work of its own, as each one has.
     */
    private function createEntityManager(): EntityManagerInterface
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getUnitOfWork')->willReturn($this->createStub(UnitOfWork::class));

        return $entityManager;
    }
}
