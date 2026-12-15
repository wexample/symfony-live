<?php

namespace Wexample\SymfonyLive\Service;

use DateTimeImmutable;
use Symfony\Component\Mercure\Jwt\LcobucciFactory;
use Wexample\SymfonyLive\Class\LiveSubscriberInfo;

class LiveSubscriberTokenService
{
    private readonly LcobucciFactory $tokenFactory;

    public function __construct(
        string $jwtSecret,
        private readonly string $hubPublicUrl,
        private readonly int $ttlSeconds,
    ) {
        $this->tokenFactory = new LcobucciFactory($jwtSecret, jwtLifetime: $this->ttlSeconds);
    }

    /**
     * @param string[] $topics the exact topics the token grants, never a wildcard: the
     *                         token reaches the browser and is replayable until it expires
     */
    public function buildSubscriberInfo(array $topics): LiveSubscriberInfo
    {
        $topics = array_values($topics);

        return new LiveSubscriberInfo(
            hubUrl: $this->hubPublicUrl,
            // A null publish claim omits it entirely, where an empty array would grant
            // publication on the empty topic selector.
            jwt: $this->tokenFactory->create(subscribe: $topics, publish: null),
            topics: $topics,
            expiresAt: new DateTimeImmutable('+'.$this->ttlSeconds.' seconds'),
        );
    }

    /**
     * The hub's address subscribing to those topics, the token in it — an
     * `EventSource` sets no header, the hub reads it as `authorization` —:
     * what a page opens as it is, a stream told in a header — the end of a
     * computation, symfony-api's `X-Computed-Watch`.
     *
     * `$earliest`, what the hub still keeps of those topics told first —
     * an end said before the page listened is heard all the same.
     *
     * @param string[] $topics as `buildSubscriberInfo()` takes them
     */
    public function buildSubscribeUrl(array $topics, bool $earliest = false): string
    {
        $info = $this->buildSubscriberInfo($topics);
        $query = implode('&', [
            ...array_map(static fn (string $topic): string => 'topic='.rawurlencode($topic), $info->topics),
            'authorization='.rawurlencode($info->jwt),
            ...($earliest ? ['lastEventID=earliest'] : []),
        ]);

        return $info->hubUrl.(str_contains($info->hubUrl, '?') ? '&' : '?').$query;
    }
}
