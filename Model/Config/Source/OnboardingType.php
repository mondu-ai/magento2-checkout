<?php

declare(strict_types=1);

namespace Mondu\Mondu\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

class OnboardingType implements OptionSourceInterface
{
    /**
     * Returns the options as option array. The names stay in English in every admin language.
     *
     * @return array
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'hosted_onboarding', 'label' => 'Hosted Onboarding'],
            ['value' => 'trade_account', 'label' => 'Digital Trade Account (DTA)'],
        ];
    }
}
