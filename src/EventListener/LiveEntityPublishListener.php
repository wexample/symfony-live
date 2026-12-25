<?php

namespace Wexample\SymfonyLive\EventListener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Mercure\Exception\ExceptionInterface as MercureExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\Service\ResetInterface;
use WeakMap;
use Wexample\SymfonyHelpers\Entity\Interfaces\AbstractEntityInterface;
use Wexample\SymfonyLive\Enum\LiveTopicAction;
use Wexample\SymfonyLive\Helper\LiveTopicHelper;
use Wexample\SymfonyLive\Interface\LiveEntityNormalizerInterface;
use Wexample\SymfonyLive\Interface\LivePublishedWithParentInterface;
use Wexample\SymfonyLive\Service\LiveEntityRegistryService;
use Wexample\SymfonyLive\Service\LivePublisherService;

/**
 * Publishes create, update and delete for every entity marked #[LiveEntity], so a service
 * changing one has nothing to call.
 *
 * The three entity events only note what happened; publication waits for postFlush. Pushing
 * from inside the transaction would announce a change that a rollback then undoes, and
 * subscribers have no way to hear the retraction.
 */
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::postRemove)]
#[AsDoctrineListener(event: Events::postFlush)]
class LiveEntityPublishListener implements ResetInterface
{
    /**
     * What each flush has written so far, by its unit of work: a flush that
     * fails never reaches postFlush, and what it noted goes with the manager
     * it closed instead of being published by the next flush.
     *
     * @var WeakMap<UnitOfWork, array<array{0: AbstractEntityInterface, 1: LiveTopicAction}>>
     */
    private WeakMap $pending;

    /**
     * @var array<string, LiveEntityNormalizerInterface>|null
     */
    private ?array $normalizersByClassName = null;

    /**
     * @param iterable<LiveEntityNormalizerInterface> $normalizers
     */
    public function __construct(
        private readonly LiveEntityRegistryService $registry,
        private readonly LivePublisherService $publisher,
        #[AutowireIterator(LiveEntityNormalizerInterface::TAG)]
        private readonly iterable $normalizers,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->pending = new WeakMap();
    }

    /**
     * Emptied by the flush that publishes them; a request that failed before
     * it would otherwise hand its changes to the next flush.
     */
    public function reset(): void
    {
        $this->pending = new WeakMap();
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $this->collect($args->getObjectManager()->getUnitOfWork(), $args->getObject(), LiveTopicAction::CREATE);
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $this->collect($args->getObjectManager()->getUnitOfWork(), $args->getObject(), LiveTopicAction::UPDATE);
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $this->collect($args->getObjectManager()->getUnitOfWork(), $args->getObject(), LiveTopicAction::DELETE);
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();
        $pending = $this->pending[$unitOfWork] ?? [];
        unset($this->pending[$unitOfWork]);

        foreach ($pending as [$entity, $action]) {
            $data = $this->buildData($entity, $action);

            foreach ($this->topicsFor($entity, $action) as $topic) {
                // The flush already committed; notifying subscribers is a
                // courtesy on top of it. A hub that is down — the board rebuilding
                // its projections at boot, before its own web server serves the
                // one that carries the hub — must not turn a written row into a
                // failed command. The catch is the hub's transport boundary, and
                // an event nobody is listening for yet is one nobody misses.
                try {
                    $this->publisher->publishEvent(
                        $topic,
                        $action->value,
                        $data
                    );
                } catch (HttpClientExceptionInterface | MercureExceptionInterface $exception) {
                    $this->logger?->warning(
                        'Live update not published, the hub is unreachable: {message}',
                        ['message' => $exception->getMessage(), 'topic' => $topic]
                    );
                }
            }
        }
    }

    /**
     * Its own topic, and those of whatever holds it.
     *
     * A collection watches the thing it is the collection of rather than each of
     * its rows, because the row it is waiting for is the one that does not exist
     * yet — see LivePublishedWithParentInterface.
     *
     * @return string[]
     */
    private function topicsFor(
        AbstractEntityInterface $entity,
        LiveTopicAction $action
    ): array {
        $topics = [LiveTopicHelper::entity($entity, $action)];

        if (! $entity instanceof LivePublishedWithParentInterface) {
            return $topics;
        }

        foreach ($entity->getLiveParents() as $parent) {
            // A parent nobody may subscribe to would be an address nothing
            // listens on: publishing there costs a round trip for no reader.
            if ($parent instanceof AbstractEntityInterface
                && $this->registry->findByClassName($parent)) {
                $topics[] = LiveTopicHelper::entity($parent, $action);
            }
        }

        return $topics;
    }

    private function collect(UnitOfWork $unitOfWork, object $entity, LiveTopicAction $action): void
    {
        if (! $entity instanceof AbstractEntityInterface) {
            return;
        }

        $definition = $this->registry->findByClassName($entity);

        if (! $definition || ! in_array($action, $definition->actions, true)) {
            return;
        }

        $this->pending[$unitOfWork] = [...($this->pending[$unitOfWork] ?? []), [$entity, $action]];
    }

    private function buildData(
        AbstractEntityInterface $entity,
        LiveTopicAction $action
    ): array {
        // A removed entity is still in memory but its relations are gone, and normalizing it
        // would walk into proxies of rows that no longer exist.
        if ($action !== LiveTopicAction::DELETE) {
            if ($normalizer = $this->findNormalizer($entity)) {
                return (array) $normalizer->normalize($entity);
            }
        }

        return ['id' => (string) $entity->getId()];
    }

    /**
     * The normalizer written for the nearest class in the entity's ancestry:
     * a subclass with one of its own goes to it, one without goes to its
     * root's.
     */
    private function findNormalizer(AbstractEntityInterface $entity): ?LiveEntityNormalizerInterface
    {
        if ($this->normalizersByClassName === null) {
            $this->normalizersByClassName = [];

            foreach ($this->normalizers as $normalizer) {
                $this->normalizersByClassName[$normalizer::getEntityClassName()] = $normalizer;
            }
        }

        $found = null;
        $foundClass = null;

        foreach ($this->normalizersByClassName as $className => $normalizer) {
            if ($entity instanceof $className && (null === $foundClass || is_subclass_of($className, $foundClass))) {
                $found = $normalizer;
                $foundClass = $className;
            }
        }

        return $found;
    }
}
