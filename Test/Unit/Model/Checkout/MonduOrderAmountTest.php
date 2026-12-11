<?php

declare(strict_types=1);

namespace Mondu\Mondu\Test\Unit\Model\Checkout;

use Mondu\Mondu\Model\Checkout\MonduOrderAmount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MonduOrderAmountTest extends TestCase
{
    /**
     * @return array
     */
    public static function mismatches(): array
    {
        return [
            'cart grew' => [731.00, 'EUR', ['real_price_cents' => 6500, 'currency' => 'EUR']],
            'cart shrank' => [10.00, 'EUR', ['real_price_cents' => 6500, 'currency' => 'EUR']],
            'one cent more' => [65.01, 'EUR', ['real_price_cents' => 6500, 'currency' => 'EUR']],
            'other currency' => [65.00, 'GBP', ['real_price_cents' => 6500, 'currency' => 'EUR']],
            'no amount' => [65.00, 'EUR', ['currency' => 'EUR']],
            'no currency' => [65.00, 'EUR', ['real_price_cents' => 6500]],
        ];
    }

    #[DataProvider('mismatches')]
    public function testMismatch(float $grandTotal, string $currency, array $monduOrder): void
    {
        $this->assertNotNull((new MonduOrderAmount())->getMismatch($grandTotal, $currency, $monduOrder));
    }

    public function testMatch(): void
    {
        $amount = new MonduOrderAmount();

        $this->assertNull($amount->getMismatch(65.00, 'EUR', ['real_price_cents' => 6500, 'currency' => 'EUR']));
        $this->assertNull($amount->getMismatch(82.1099999, 'EUR', ['real_price_cents' => 8211, 'currency' => 'EUR']));
        $this->assertNull($amount->getMismatch(82.11, 'eur', ['real_price_cents' => '8211', 'currency' => 'EUR']));
    }
}
