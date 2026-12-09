<?php

declare(strict_types=1);

namespace Mondu\Mondu\Test\Integration\Buyer;

use Magento\Customer\Api\Data\AddressInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\ObjectManager;
use Mondu\Mondu\Controller\Buyer\Apply;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The applicant's phone sent to the onboarding page: default billing address first,
 * then the default shipping address, then any other address of the customer.
 */
class ApplicantPhoneTest extends TestCase
{
    public function testBillingAddressPhoneComesFirst(): void
    {
        $billing = $this->address(1, '+49 30 111');
        $customer = $this->customer([$billing, $this->address(2, '+49 30 222')], 2);

        $this->assertSame('+49 30 111', $this->phone($customer, $billing));
    }

    public function testDefaultShippingAddressWhenTheBillingAddressHasNoPhone(): void
    {
        $billing = $this->address(1, '');
        $customer = $this->customer([$billing, $this->address(2, '+49 30 222'), $this->address(3, '+49 30 333')], 3);

        $this->assertSame('+49 30 333', $this->phone($customer, $billing));
    }

    public function testAnyOtherAddressWhenTheDefaultsHaveNoPhone(): void
    {
        $billing = $this->address(1, null);
        $customer = $this->customer([$billing, $this->address(2, ' '), $this->address(3, '+49 30 333')], 2);

        $this->assertSame('+49 30 333', $this->phone($customer, $billing));
    }

    public function testWithoutDefaultBillingAddress(): void
    {
        $customer = $this->customer([$this->address(4, '+49 30 444')], null);

        $this->assertSame('+49 30 444', $this->phone($customer, null));
    }

    public function testNoPhoneAnywhere(): void
    {
        $billing = $this->address(1, null);
        $customer = $this->customer([$billing], null);

        $this->assertNull($this->phone($customer, $billing));
    }

    private function phone(CustomerInterface $customer, ?AddressInterface $billing): ?string
    {
        $apply = ObjectManager::getInstance()->create(Apply::class);

        return (new ReflectionMethod(Apply::class, 'getApplicantPhone'))->invoke($apply, $customer, $billing);
    }

    /**
     * @param AddressInterface[] $addresses
     * @param int|null $defaultShippingId
     * @return CustomerInterface
     */
    private function customer(array $addresses, ?int $defaultShippingId): CustomerInterface
    {
        $customer = ObjectManager::getInstance()->create(CustomerInterface::class);
        $customer->setAddresses($addresses);
        if ($defaultShippingId !== null) {
            $customer->setDefaultShipping((string) $defaultShippingId);
        }

        return $customer;
    }

    private function address(int $id, ?string $phone): AddressInterface
    {
        $address = ObjectManager::getInstance()->create(AddressInterface::class);
        $address->setId($id);
        if ($phone !== null) {
            $address->setTelephone($phone);
        }

        return $address;
    }
}
