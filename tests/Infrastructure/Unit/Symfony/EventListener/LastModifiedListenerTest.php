<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\Symfony\EventListener;

use App\Infrastructure\Symfony\EventListener\LastModifiedListener;
use ArrayIterator;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * `Last-Modified` permet au client de revalider ce qu'il a déjà : une date fausse lui ferait garder
 * une version périmée, une date absente ne lui coûte qu'un nouveau téléchargement. D'où la règle
 * éprouvée ici : la date la plus récente quand elle est connue, aucun en-tête sinon.
 */
final class LastModifiedListenerTest extends TestCase
{
    private const string OLDER = '2026-01-01 10:00:00 UTC';

    private const string NEWER = '2026-02-01 10:00:00 UTC';

    #[DataProvider('datedData')]
    public function testItDatesTheResponseFromTheData(mixed $data): void
    {
        self::assertEquals(new DateTimeImmutable(self::NEWER), $this->respond($data)->getLastModified());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function datedData(): iterable
    {
        $older = new DateTimeImmutable(self::OLDER);
        $newer = new DateTimeImmutable(self::NEWER);

        yield 'a date' => [$newer];
        yield 'public properties, the update first' => [(object) ['createdAt' => $older, 'updatedAt' => $newer]];
        yield 'a creation date alone' => [(object) ['createdAt' => $newer]];
        yield 'getters, the update first' => [self::withGetters($newer, $older)];
        yield 'getters, never updated' => [self::withGetters(null, $newer)];
        yield 'a collection, whatever its order' => [new ArrayIterator([
            (object) ['updatedAt' => $older],
            (object) ['updatedAt' => $newer],
            (object) ['updatedAt' => $older],
        ])];
        yield 'a collection of arrays' => [[['updatedAt' => $older], ['createdAt' => $newer]]];
        yield 'a collection with undated items' => [[new stdClass(), (object) ['updatedAt' => $newer], 'text']];
    }

    #[DataProvider('undatedData')]
    public function testItLeavesTheResponseUndatedWithoutAnyDate(mixed $data): void
    {
        self::assertFalse($this->respond($data)->headers->has('Last-Modified'));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function undatedData(): iterable
    {
        yield 'no data' => [null];
        yield 'a scalar' => ['text'];
        yield 'an object without dates' => [new stdClass()];
        yield 'an empty collection' => [[]];
        yield 'a collection of undated items' => [[new stdClass()]];
    }

    public function testItAnswers304ToAClientAlreadyUpToDate(): void
    {
        $request = Request::create('/');
        $request->headers->set('If-Modified-Since', 'Sun, 01 Feb 2026 10:00:00 GMT');

        self::assertSame(Response::HTTP_NOT_MODIFIED, $this->respond(new DateTimeImmutable(self::NEWER), $request)->getStatusCode());
    }

    public function testItLeavesAWriteAndAnErrorUndated(): void
    {
        $data = new DateTimeImmutable(self::NEWER);

        self::assertFalse($this->respond($data, Request::create('/', 'POST'))->headers->has('Last-Modified'));
        self::assertFalse($this->respond($data, response: new Response(status: 404))->headers->has('Last-Modified'));
    }

    public function testItKeepsADateAlreadySet(): void
    {
        $response = (new Response())->setLastModified(new DateTimeImmutable(self::OLDER));

        self::assertEquals(
            new DateTimeImmutable(self::OLDER),
            $this->respond(new DateTimeImmutable(self::NEWER), response: $response)->getLastModified(),
        );
    }

    private function respond(mixed $data, ?Request $request = null, ?Response $response = null): Response
    {
        $request ??= Request::create('/');
        $request->attributes->set('data', $data);
        $event = new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $response ?? new Response(),
        );

        (new LastModifiedListener())($event);

        return $event->getResponse();
    }

    private static function withGetters(?DateTimeImmutable $updatedAt, DateTimeImmutable $createdAt): object
    {
        return new readonly class($updatedAt, $createdAt) {
            public function __construct(
                private ?DateTimeImmutable $updatedAt,
                private DateTimeImmutable $createdAt,
            ) {
            }

            public function getUpdatedAt(): ?DateTimeImmutable
            {
                return $this->updatedAt;
            }

            public function getCreatedAt(): DateTimeImmutable
            {
                return $this->createdAt;
            }
        };
    }
}
