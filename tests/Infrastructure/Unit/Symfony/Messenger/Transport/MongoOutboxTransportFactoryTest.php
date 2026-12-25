<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\Symfony\Messenger\Transport;

use App\Application\Shared\Port\ClockInterface;
use App\Infrastructure\Persistence\Mongo\Outbox\DomainEventOutbox;
use App\Infrastructure\Symfony\Messenger\Transport\MongoOutboxTransportFactory;
use Doctrine\ODM\MongoDB\DocumentManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

final class MongoOutboxTransportFactoryTest extends TestCase
{
    /**
     * Sans nom de file, le transport lirait et ecrirait des messages que personne ne consomme : la
     * configuration fausse est refusee au demarrage, pas decouverte plus tard.
     */
    public function testItRefusesADsnThatNamesNoQueue(): void
    {
        $clock = $this->createStub(ClockInterface::class);
        $factory = new MongoOutboxTransportFactory(
            new DomainEventOutbox($this->createStub(DocumentManager::class), $clock),
            $clock,
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must name a queue');

        $factory->createTransport('mongodb-outbox://', [], $this->createStub(SerializerInterface::class));
    }
}
