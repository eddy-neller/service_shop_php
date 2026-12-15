<?php

declare(strict_types=1);

namespace App\Tests\Domain\SharedKernel\Unit\Event;

use App\Domain\SharedKernel\Event\DomainEventInterface;
use App\Domain\SharedKernel\Event\DomainEventTrait;
use PHPUnit\Framework\TestCase;

/**
 * `getDomainEvents()` laisse voir les evenements enregistres sans les consommer — c'est ce que
 * les tests d'agregat lisent (src/Domain/AGENTS.md) ; `releaseEvents()` les rend une seule fois.
 */
final class DomainEventTraitTest extends TestCase
{
    public function testGetDomainEventsShowsRecordedEventsWithoutReleasingThem(): void
    {
        $event = $this->createStub(DomainEventInterface::class);
        $aggregate = new class {
            use DomainEventTrait;

            public function record(DomainEventInterface $event): void
            {
                $this->recordEvent($event);
            }
        };

        $aggregate->record($event);

        $this->assertSame([$event], $aggregate->getDomainEvents());
        $this->assertSame([$event], $aggregate->getDomainEvents(), 'Une lecture ne vide pas la liste.');
        $this->assertSame([$event], $aggregate->releaseEvents());
        $this->assertSame([], $aggregate->getDomainEvents(), "Les evenements ne sont rendus qu'une fois.");
    }
}
