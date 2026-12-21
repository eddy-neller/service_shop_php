<?php

declare(strict_types=1);

namespace App\Infrastructure\Symfony\DataFixtures\dev\Customer;

use App\Infrastructure\Persistence\Mongo\Customer\AddressEmbeddedDocument;
use App\Infrastructure\Persistence\Mongo\Customer\CustomerDocument;
use App\Infrastructure\Symfony\DataFixtures\DataFixturesTrait;
use Doctrine\Bundle\MongoDBBundle\Fixture\Fixture;
use Doctrine\Bundle\MongoDBBundle\Fixture\FixtureGroupInterface;
use Doctrine\Persistence\ObjectManager;

/**
 * Les clients des comptes de demonstration d'identity, sous **les memes identifiants** :
 * `venom`, `marine` et `anna`, avec leurs adresses, puis `user_1` a `user_30`, sans adresse. On
 * se connecte chez identity avec l'un d'eux, et le `sub` du token designe ici un client qui
 * existe deja.
 *
 * Il faut les ecrire ici parce que les fixtures d'identity ne passent pas par son outbox : le bus
 * ne les provisionnera jamais. Les identifiants sont recopies de `UserFixtures` (service_identity),
 * qui explique leur schema ; aucun code n'est partage (`back_php/AGENTS.md`, regle 3), donc un
 * identifiant change la-bas doit l'etre ici aussi.
 */
final class CustomerFixtures extends Fixture implements FixtureGroupInterface
{
    use DataFixturesTrait;

    private const array CUSTOMERS = [
        'venom' => [
            'userAccountId' => '00000000-0000-4000-8000-000000000001',
            'reference' => 'customer_venom',
            'addresses' => [
                ['label' => 'Maison', 'firstname' => 'Eddy', 'lastname' => 'Neller', 'company' => 'EN Develop', 'street' => '10 rue de la Paix', 'zipCode' => '75001', 'city' => 'Paris', 'country' => 'France', 'phone' => '+33 1 23 45 67 89'],
                ['label' => 'Bureau', 'firstname' => 'Eddy', 'lastname' => 'Neller', 'company' => 'EN Develop', 'street' => '42 avenue des Champs-Élysées', 'zipCode' => '75008', 'city' => 'Paris', 'country' => 'France', 'phone' => '+33 1 98 76 54 32'],
                ['label' => 'Parents', 'firstname' => 'Eddy', 'lastname' => 'Neller', 'company' => null, 'street' => '3 impasse des Lilas', 'zipCode' => '59000', 'city' => 'Lille', 'country' => 'France', 'phone' => '+33 3 20 11 22 33'],
            ],
        ],
        'marine' => [
            'userAccountId' => '00000000-0000-4000-8000-000000000002',
            'reference' => 'customer_marine',
            'addresses' => [
                ['label' => 'Bureau', 'firstname' => 'Marine', 'lastname' => 'Durand', 'company' => null, 'street' => '25 avenue Victor Hugo', 'zipCode' => '69001', 'city' => 'Lyon', 'country' => 'France', 'phone' => '+33 4 12 34 56 78'],
                ['label' => 'Domicile', 'firstname' => 'Marine', 'lastname' => 'Durand', 'company' => null, 'street' => '8 rue Bellecour', 'zipCode' => '69002', 'city' => 'Lyon', 'country' => 'France', 'phone' => '+33 6 11 22 33 44'],
                ['label' => 'Famille', 'firstname' => 'Marine', 'lastname' => 'Durand', 'company' => null, 'street' => '17 rue du Rhône', 'zipCode' => '01000', 'city' => 'Bourg-en-Bresse', 'country' => 'France', 'phone' => '+33 4 74 55 66 77'],
            ],
        ],
        'anna' => [
            'userAccountId' => '00000000-0000-4000-8000-000000000003',
            'reference' => 'customer_anna',
            'addresses' => [
                ['label' => 'Appartement', 'firstname' => 'Anna', 'lastname' => 'Martin', 'company' => null, 'street' => '5 boulevard des Alpes', 'zipCode' => '38000', 'city' => 'Grenoble', 'country' => 'France', 'phone' => '+33 6 98 76 54 32'],
                ['label' => 'Travail', 'firstname' => 'Anna', 'lastname' => 'Martin', 'company' => 'Schneider Electric', 'street' => '35 rue Joseph Monier', 'zipCode' => '92500', 'city' => 'Rueil-Malmaison', 'country' => 'France', 'phone' => '+33 1 41 29 70 00'],
                ['label' => 'Résidence secondaire', 'firstname' => 'Anna', 'lastname' => 'Martin', 'company' => null, 'street' => '12 chemin du Vercors', 'zipCode' => '38250', 'city' => 'Villard-de-Lans', 'country' => 'France', 'phone' => '+33 4 76 95 10 38'],
            ],
        ],
    ];

    /** `user_1` a `user_30` : `UserFixtures::NB_USER` chez identity. */
    private const int GENERATED_CUSTOMER_COUNT = 30;

    private const string ID_PATTERN = '00000000-0000-4000-8000-%012d';

    private const int GENERATED_CUSTOMER_ID_OFFSET = 1000;

    public function load(ObjectManager $manager): void
    {
        foreach ($this->customers() as $username => $data) {
            $customer = $this->createCustomer($username, $data);
            $this->addReference($data['reference'], $customer);
            $manager->persist($customer);
        }

        $manager->flush();
    }

    private function createCustomer(string $username, array $data): CustomerDocument
    {
        $timestamps = $this->generateTimestamps();
        $customer = new CustomerDocument();
        $customer->id = $this->fixtureId('dev:customer', $username);
        $customer->userAccountId = $data['userAccountId'];
        $customer->status = 1;
        $customer->createdAt = $timestamps['createdAt'];
        $customer->updatedAt = $timestamps['updatedAt'];

        foreach ($data['addresses'] as $index => $addressData) {
            $customer->addresses->add($this->createAddress($customer->id, $username, $index, $addressData));
        }

        return $customer;
    }

    private function createAddress(string $customerId, string $username, int $index, array $data): AddressEmbeddedDocument
    {
        $timestamps = $this->generateTimestamps();
        $address = new AddressEmbeddedDocument();
        $address->id = $this->fixtureId('dev:address', $username . ':' . $index);
        $address->ownerId = $customerId;
        $address->label = $data['label'];
        $address->firstname = $data['firstname'];
        $address->lastname = $data['lastname'];
        $address->company = $data['company'];
        $address->street = $data['street'];
        $address->zipCode = $data['zipCode'];
        $address->city = $data['city'];
        $address->country = $data['country'];
        $address->phone = $data['phone'];
        $address->isDefault = 0 === $index;
        $address->createdAt = $timestamps['createdAt'];
        $address->updatedAt = $timestamps['updatedAt'];

        return $address;
    }

    public static function getGroups(): array
    {
        return ['dev'];
    }

    private function customers(): array
    {
        $customers = self::CUSTOMERS;
        for ($index = 1; $index <= self::GENERATED_CUSTOMER_COUNT; ++$index) {
            $customers['user_' . $index] = [
                'userAccountId' => sprintf(self::ID_PATTERN, self::GENERATED_CUSTOMER_ID_OFFSET + $index),
                'reference' => 'customer_user_' . $index,
                'addresses' => [],
            ];
        }

        return $customers;
    }
}
