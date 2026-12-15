<?php

declare(strict_types=1);

namespace App\Tests\Presentation\Unit\State\Shared;

use App\Application\Customer\ReadModel\CurrentCustomerItem;
use App\Application\Customer\UseCase\Query\DisplayMyCustomer\DisplayMyCustomerQuery;
use App\Application\Shared\CQRS\Query\QueryBusInterface;
use App\Presentation\Shared\State\CurrentCustomerResolver;
use App\Tests\Presentation\Unit\State\Customer\CustomerUserTrait;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Le client courant se deduit du compte authentifie, et de lui seul. Chaque refus leve
 * l'`AccessDeniedException` du composant Security : le pare-feu en fait un 401 quand personne
 * n'est authentifie (voir CustomerMeSecurityTrait).
 */
final class CurrentCustomerResolverTest extends TestCase
{
    use CustomerUserTrait;

    private const string USER_ACCOUNT_ID = '550e8400-e29b-41d4-a716-446655440031';

    private const string CUSTOMER_ID = '550e8400-e29b-41d4-a716-446655440032';

    public function testItResolvesTheCustomerOfTheAuthenticatedAccount(): void
    {
        $queryBus = $this->createMock(QueryBusInterface::class);
        $queryBus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function ($query): CurrentCustomerItem {
                $this->assertInstanceOf(DisplayMyCustomerQuery::class, $query);
                $this->assertSame(self::USER_ACCOUNT_ID, $query->userAccountId);

                return new CurrentCustomerItem(self::CUSTOMER_ID);
            });

        $this->assertSame(self::CUSTOMER_ID, $this->resolver($queryBus, $this->createUser(self::USER_ACCOUNT_ID))->resolve());
    }

    public function testItRejectsAnAnonymousRequest(): void
    {
        $this->expectAccessDeniedFor(null, 'Utilisateur non authentifie.');
    }

    public function testItRejectsAUserWithoutIdentifier(): void
    {
        $this->expectAccessDeniedFor($this->createStub(UserInterface::class), 'Utilisateur invalide.');
    }

    public function testItRejectsAnIdentifierThatIsNotAnId(): void
    {
        $user = new class implements UserInterface {
            public function getRoles(): array
            {
                return [];
            }

            public function eraseCredentials(): void
            {
            }

            public function getUserIdentifier(): string
            {
                return 'user@example.com';
            }

            public function getId(): stdClass
            {
                return new stdClass();
            }
        };

        $this->expectAccessDeniedFor($user, 'Identifiant utilisateur invalide.');
    }

    private function expectAccessDeniedFor(?UserInterface $user, string $message): void
    {
        $queryBus = $this->createMock(QueryBusInterface::class);
        $queryBus->expects($this->never())->method('dispatch');

        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessage($message);

        $this->resolver($queryBus, $user)->resolve();
    }

    private function resolver(QueryBusInterface $queryBus, ?UserInterface $user): CurrentCustomerResolver
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        return new CurrentCustomerResolver($queryBus, $security);
    }
}
