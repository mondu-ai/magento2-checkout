<?php

declare(strict_types=1);

namespace Mondu\Mondu\Model\Checkout;

use Magento\Framework\Exception\LocalizedException;

/**
 * Thrown when the cart no longer matches the Mondu order it was approved for.
 *
 * Its message is meant for the buyer and is shown on the cart page as it is.
 */
class CartChangedException extends LocalizedException
{
}
