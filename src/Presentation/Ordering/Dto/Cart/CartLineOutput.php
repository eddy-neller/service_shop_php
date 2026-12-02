<?php

declare(strict_types=1);

namespace App\Presentation\Ordering\Dto\Cart;

use Symfony\Component\Serializer\Attribute\Groups;

/**
 * One line of the cart, nested in `CartResource`. Not an API resource: it has no route of its own.
 */
final class CartLineOutput
{
    #[Groups(['shop_cart:read'])]
    public string $id;

    #[Groups(['shop_cart:read'])]
    public string $productId;

    #[Groups(['shop_cart:read'])]
    public string $productTitle;

    #[Groups(['shop_cart:read'])]
    public string $productSlug;

    #[Groups(['shop_cart:read'])]
    public ?string $imageUrl = null;

    #[Groups(['shop_cart:read'])]
    public float $unitPrice;

    #[Groups(['shop_cart:read'])]
    public int $quantity;

    #[Groups(['shop_cart:read'])]
    public float $lineTotal;
}
