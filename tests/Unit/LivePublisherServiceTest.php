<?php

declare(strict_types=1);

namespace Wexample\SymfonyLive\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Wexample\SymfonyLive\Service\LivePublisherService;

class LivePublisherServiceTest extends TestCase
{
    public function testAnUpdateIsForTheSubscribersItsTopicsWereGrantedTo(): void
    {
        $published = null;
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(function (Update $update) use (&$published): string {
            $published = $update;

            return 'id';
        });

        (new LivePublisherService($hub))->publishEvent('/entity/note/42', 'update', ['id' => '42']);

        $this->assertInstanceOf(Update::class, $published);
        // Public, the hub would hand it to anyone listening, token or not.
        $this->assertTrue($published->isPrivate());
        $this->assertSame(['/entity/note/42'], $published->getTopics());
        $this->assertSame(
            ['topics' => ['/entity/note/42'], 'event' => 'update', 'data' => ['id' => '42']],
            json_decode($published->getData(), true)
        );
    }
}
