<?php

declare(strict_types=1);

namespace App\Infrastructure\ApiPlatform\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ApiResource\Error;
use ApiPlatform\State\ProviderInterface;
use App\Domain\SharedKernel\Exception\DomainException;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Traduit le détail d'une erreur métier dans la langue de la requête (`Accept-Language`). API
 * Platform y recopie le message de l'exception, en anglais : le gabarit de ce message sert de clé
 * dans le domaine `exceptions`, ses valeurs de paramètres. Sans traduction, le message anglais
 * reste.
 *
 * @implements ProviderInterface<object>
 */
#[AsDecorator(decorates: 'api_platform.state.error_provider')]
final readonly class TranslatedErrorProvider implements ProviderInterface
{
    public const string DOMAIN = 'exceptions';

    /**
     * @param ProviderInterface<object> $decorated
     */
    public function __construct(
        #[AutowireDecorated]
        private ProviderInterface $decorated,
        private TranslatorInterface $translator,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $error = $this->decorated->provide($operation, $uriVariables, $context);
        $request = $context['request'] ?? null;
        $exception = $request instanceof Request ? $request->attributes->get('exception') : null;

        if ($error instanceof Error && $exception instanceof DomainException) {
            $error->setDetail($this->translator->trans(
                $exception->getMessageTemplate(),
                $exception->getMessageParameters(),
                self::DOMAIN,
                $request->getLocale(),
            ));
        }

        return $error;
    }
}
