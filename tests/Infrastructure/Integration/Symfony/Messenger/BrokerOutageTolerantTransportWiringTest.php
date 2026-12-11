<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Integration\Symfony\Messenger;

use App\Infrastructure\Symfony\Messenger\Transport\BrokerOutageTolerantTransport;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Le transport `async` est bien décoré par `BrokerOutageTolerantTransport`.
 *
 * Ses tests unitaires l'instancient à la main : aucun ne verrait une décoration perdue. Le
 * consommateur mourrait de nouveau à chaque essai pendant une panne de RabbitMQ, et finirait `FATAL`
 * sous Supervisor.
 */
final class BrokerOutageTolerantTransportWiringTest extends KernelTestCase
{
    public function testTheAsyncTransportWaitsForTheBrokerInsteadOfDying(): void
    {
        self::assertInstanceOf(BrokerOutageTolerantTransport::class, self::getContainer()->get('messenger.transport.async'));
    }
}
