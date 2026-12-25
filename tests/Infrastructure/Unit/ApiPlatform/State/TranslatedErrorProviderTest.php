<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\ApiPlatform\State;

use ApiPlatform\Metadata\Get;
use ApiPlatform\State\ApiResource\Error;
use ApiPlatform\State\ProviderInterface;
use App\Domain\SharedKernel\Exception\DomainException;
use App\Infrastructure\ApiPlatform\State\TranslatedErrorProvider;
use LogicException;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use Throwable;

final class TranslatedErrorProviderTest extends TestCase
{
    private const string TEMPLATE = 'You cannot have more than %limit% contacts.';

    public function testTranslatesTheDetailOfADomainErrorInTheRequestLanguage(): void
    {
        $exception = new DomainException(self::TEMPLATE, parameters: ['%limit%' => 50]);

        $error = $this->provide(Error::createFromException($exception, 409), $exception, 'fr');

        self::assertInstanceOf(Error::class, $error);
        self::assertSame('Vous ne pouvez pas avoir plus de 50 contacts.', $error->getDetail());
    }

    public function testKeepsTheEnglishMessageWithoutATranslation(): void
    {
        $exception = new DomainException(self::TEMPLATE, parameters: ['%limit%' => 50]);

        $error = $this->provide(Error::createFromException($exception, 409), $exception, 'de');

        self::assertInstanceOf(Error::class, $error);
        self::assertSame('You cannot have more than 50 contacts.', $error->getDetail());
    }

    public function testLeavesTheDetailOfAnotherErrorAlone(): void
    {
        $exception = new LogicException(self::TEMPLATE);

        $error = $this->provide(Error::createFromException($exception, 500), $exception, 'fr');

        self::assertInstanceOf(Error::class, $error);
        self::assertSame(self::TEMPLATE, $error->getDetail());
    }

    public function testReturnsAnotherResultAsIs(): void
    {
        $result = new stdClass();

        self::assertSame($result, $this->provide($result, new DomainException(self::TEMPLATE), 'fr'));
    }

    private function provide(object $result, Throwable $exception, string $locale): object|array|null
    {
        $decorated = $this->createStub(ProviderInterface::class);
        $decorated->method('provide')->willReturn($result);

        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', [self::TEMPLATE => 'Vous ne pouvez pas avoir plus de %limit% contacts.'], 'fr', TranslatedErrorProvider::DOMAIN);

        $request = new Request();
        $request->setLocale($locale);
        $request->attributes->set('exception', $exception);

        return new TranslatedErrorProvider($decorated, $translator)->provide(new Get(), [], ['request' => $request]);
    }
}
