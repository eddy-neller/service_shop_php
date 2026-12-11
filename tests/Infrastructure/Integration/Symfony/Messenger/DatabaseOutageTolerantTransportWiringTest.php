<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Integration\Symfony\Messenger;

use App\Infrastructure\Symfony\Messenger\Transport\DatabaseOutageTolerantTransport;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Le transport `domain_events` est bien décoré par `DatabaseOutageTolerantTransport`.
 *
 * Ses tests unitaires l'instancient à la main : aucun ne verrait une décoration perdue — un
 * identifiant de transport renommé, un attribut retiré. Le consommateur de l'outbox mourrait de
 * nouveau à chaque essai pendant une panne de MongoDB, et finirait `FATAL` sous Supervisor.
 */
final class DatabaseOutageTolerantTransportWiringTest extends KernelTestCase
{
    public function testTheOutboxTransportWaitsForTheDatabaseInsteadOfDying(): void
    {
        self::assertInstanceOf(DatabaseOutageTolerantTransport::class, self::getContainer()->get('messenger.transport.domain_events'));
    }
}
