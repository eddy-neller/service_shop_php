<?php

declare(strict_types=1);

namespace App\Infrastructure\Symfony\DataFixtures\dev\Catalog;

use App\Infrastructure\Adapter\Storage\Catalog\S3ProductImageStorage;
use App\Infrastructure\Persistence\Mongo\Catalog\CategoryDocument;
use App\Infrastructure\Persistence\Mongo\Catalog\ProductDocument;
use App\Infrastructure\Symfony\DataFixtures\DataFixturesTrait;
use Doctrine\Bundle\MongoDBBundle\Fixture\Fixture;
use Doctrine\Bundle\MongoDBBundle\Fixture\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Faker\Factory;
use Ramsey\Uuid\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class ProductFixtures extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
{
    use DataFixturesTrait;

    public const int NB_PRODUCT = 1000;

    /**
     * Visuel de reference => vetement qu'il montre et matieres possibles : le titre d'un produit
     * genere decrit ainsi son image.
     */
    private const array GARMENTS = [
        'bonnet1.jpg' => ['Bonnet', ['en laine', 'en cachemire', 'en maille torsadée', 'en polaire']],
        'bonnet2.jpg' => ['Bonnet', ['en laine', 'en cachemire', 'en maille torsadée', 'en polaire']],
        'echarpe1.jpg' => ['Écharpe', ['en laine', 'en cachemire', 'en soie', 'en alpaga']],
        'echarpe2.jpg' => ['Écharpe', ['en laine', 'en cachemire', 'en soie', 'en alpaga']],
        'manteau1.jpg' => ['Manteau', ['en laine', 'en tweed', 'en velours', 'en laine bouillie']],
        'manteau2.jpg' => ['Manteau', ['en laine', 'en tweed', 'en velours', 'en laine bouillie']],
        'tshirt1.jpg' => ['T-shirt', ['en coton', 'en coton bio', 'en lin', 'en jersey']],
        'tshirt2.jpg' => ['T-shirt', ['en coton', 'en coton bio', 'en lin', 'en jersey']],
    ];

    /** Couleurs invariables : elles s'accordent avec tous les vetements. */
    private const array COLORS = ['anthracite', 'bleu marine', 'bordeaux', 'crème', 'émeraude', 'ivoire', 'kaki', 'marron', 'moutarde', 'turquoise'];

    private const array SUBTITLES = [
        'Confection artisanale à {{city}}',
        'Un modèle dessiné par {{name}}',
        'Une création de la maison {{lastName}}',
        'Série limitée, en vente à {{city}}',
        'La pièce que {{firstName}} ne quitte plus',
        'Une coupe intemporelle, à porter toute la saison',
        'Des finitions soignées et une matière qui dure',
    ];

    public function __construct(
        #[Autowire(param: 'kernel.project_dir')]
        private readonly string $projectDir,
        private readonly S3ProductImageStorage $imageStorage,
    ) {
    }

    public function load(ObjectManager $manager): void
    {
        $faker = Factory::create('fr_FR');
        $usedSlugs = [];

        $products = $this->seedProducts();
        $sourceImageNames = array_column($products, 'sourceImageName');

        for ($i = count($products); $i < self::NB_PRODUCT; ++$i) {
            $sourceImageName = $sourceImageNames[array_rand($sourceImageNames)];
            [$garment, $materials] = self::GARMENTS[$sourceImageName];

            $products[] = [
                // Ex. « Manteau Juliette en laine bordeaux » : le prenom, retire en cas de doublon, rend le titre unique.
                'title' => $faker->unique()->parse(sprintf('%s {{firstName}} %s %s', $garment, $faker->randomElement($materials), $faker->randomElement(self::COLORS))),
                'subtitle' => $faker->parse($faker->randomElement(self::SUBTITLES)),
                // Le prix est stocke en centimes, comme la valeur portee par `Money`.
                'price' => $faker->numberBetween(500, 10000),
                'sourceImageName' => $sourceImageName,
            ];
        }

        /** @var array<string, int> $productsPerCategory */
        $productsPerCategory = [];

        foreach ($products as $index => $value) {
            $level = $faker->numberBetween(1, 4);
            $max = (int) constant(CategoryFixtures::class . '::NB_LEVEL_' . $level);
            $category = $this->getReference(
                'shop_category_level_' . $level . '_' . $faker->numberBetween(1, $max),
                CategoryDocument::class,
            );

            $timestamps = $this->generateTimestamps();

            $product = new ProductDocument();
            $product->id = Uuid::uuid4()->toString();
            $product->title = $value['title'];
            $product->subtitle = $value['subtitle'];
            $product->description = $faker->realText($faker->numberBetween(100, 1000));
            $product->priceAmount = $value['price'];
            $product->priceCurrency = 'EUR';
            $product->slug = $this->uniqueSlug($value['title'], $usedSlugs);
            $product->categoryId = $category->id;
            // Chaque produit possede son propre fichier, meme lorsqu'il reutilise l'un des
            // huit visuels de reference. Le nom stable evite aussi d'accumuler des fichiers a
            // chaque rechargement des fixtures.
            $product->imageName = md5('shop-fixture-product-' . $index) . '.jpg';
            $product->createdAt = $timestamps['createdAt'];
            $product->updatedAt = $timestamps['updatedAt'];

            $productsPerCategory[$category->id] = ($productsPerCategory[$category->id] ?? 0) + 1;

            $this->addReference('shop_product_' . ($index + 1), $product);

            $manager->persist($product);
        }

        // `nbProduct` est denormalise sur la categorie : il est maintenu par les cas
        // d'usage a l'execution, donc c'est a la fixture de le poser elle-meme. Le
        // compter en memoire evite les 30 requetes d'agregation que ferait un recompte.
        foreach ($productsPerCategory as $categoryId => $count) {
            $category = $manager->find(CategoryDocument::class, $categoryId);
            if ($category instanceof CategoryDocument) {
                $category->nbProduct = $count;
            }
        }

        $manager->flush();

        $this->publishSeedImages($products);
    }

    /**
     * @return list<array{title: string, subtitle: string, price: int, sourceImageName: key-of<self::GARMENTS>}>
     */
    private function seedProducts(): array
    {
        return [
            ['title' => 'Bonnet rouge', 'subtitle' => "Le bonnet parfait pour l'hiver", 'price' => 900, 'sourceImageName' => 'bonnet1.jpg'],
            ['title' => 'Le Bonnet du skieur', 'subtitle' => 'Le bonnet parfait pour le ski', 'price' => 1200, 'sourceImageName' => 'bonnet2.jpg'],
            ['title' => "L'écharpe du lover", 'subtitle' => "L'écharpe parfaite pour les soirées romantiques", 'price' => 1900, 'sourceImageName' => 'echarpe1.jpg'],
            ['title' => "L'écharpe du samedi soir", 'subtitle' => "L'écharpe parfaite pour vos week-ends", 'price' => 1400, 'sourceImageName' => 'echarpe2.jpg'],
            ['title' => 'Le manteau de soirée', 'subtitle' => 'Le manteau martiniquais pour vos soirées', 'price' => 6900, 'sourceImageName' => 'manteau1.jpg'],
            ['title' => 'Le manteau famille', 'subtitle' => 'Le manteau pour vos sorties en famille', 'price' => 7990, 'sourceImageName' => 'manteau2.jpg'],
            ['title' => 'Le T-Shirt manche longue', 'subtitle' => 'Le T-Shirt taillé pour les hommes', 'price' => 1490, 'sourceImageName' => 'tshirt2.jpg'],
            ['title' => 'Le T-Shirt basique', 'subtitle' => 'Le T-Shirt basique parfait pour les hommes', 'price' => 990, 'sourceImageName' => 'tshirt1.jpg'],
        ];
    }

    /**
     * Les fixtures ecrivent des noms de fichiers ; sans les objets eux-memes, tous les
     * `imageUrl` du catalogue de dev pointeraient vers des 404. Les visuels de reference
     * vivent dans `assets/images/`, versionnes, et sont deposes dans le bucket sous le nom
     * stable de chaque produit : un rechargement reecrit les memes objets au lieu d'en accumuler.
     *
     * @param list<array{sourceImageName: string}> $products
     */
    private function publishSeedImages(array $products): void
    {
        $source = $this->projectDir . '/assets/images/catalog/product';

        foreach ($products as $index => $product) {
            $sourceFile = $source . '/' . $product['sourceImageName'];

            if (is_file($sourceFile)) {
                $this->imageStorage->upload(md5('shop-fixture-product-' . $index) . '.jpg', $sourceFile);
            }
        }
    }

    public function getDependencies(): array
    {
        return [CategoryFixtures::class];
    }

    public static function getGroups(): array
    {
        return ['dev'];
    }
}
