<?php

namespace Wexample\SymfonyLive\Service;

use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

class LivePublisherService
{
    public function __construct(
        private readonly HubInterface $hub,
    ) {
    }

    /**
     * Sends the `{topics, event, data}` envelope every browser subscriber expects, so a topic
     * carries a named event rather than a bare payload the receiver has to guess.
     *
     * @param string|string[] $topics
     *
     * @return string the update id returned by the hub
     */
    public function publishEvent(
        string|array $topics,
        string $event,
        mixed $data
    ): string {
        return $this->publish($topics, [
            'event' => $event,
            'data' => $data,
        ]);
    }

    /**
     * The payload goes out with the topics it was published on: a browser holds one
     * stream for all the topics of its page (js-api-entity LiveUpdatesMultiplexer),
     * and Mercure does not say on which of them an update arrived.
     *
     * Private: the hub hands it to the subscribers whose token names one of its
     * topics, and to nobody else. Left public, it went to whoever listened —
     * `topic=*` with no token on a hub that takes anonymous subscribers —, and
     * the token a subscriber is handed restricted nothing.
     *
     * @param string|string[] $topics
     *
     * @return string the update id returned by the hub
     */
    public function publish(
        string|array $topics,
        array $payload
    ): string {
        $topics = (array) $topics;

        return $this->hub->publish(
            new Update(
                $topics,
                json_encode(['topics' => array_values($topics)] + $payload, JSON_THROW_ON_ERROR),
                true
            )
        );
    }
}
