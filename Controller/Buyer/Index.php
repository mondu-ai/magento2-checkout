<?php

declare(strict_types=1);

namespace Mondu\Mondu\Controller\Buyer;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Mondu\Mondu\Model\Ui\ConfigProvider;

/**
 * The Mondu account is shown on the Stored Payment Methods page. This route stays for the return URLs of the
 * onboarding and for links to the former page.
 */
class Index implements ActionInterface
{
    public const ACCOUNT_PATH = 'vault/cards/listaction';

    /**
     * @param CustomerSession $customerSession
     * @param RedirectFactory $redirectFactory
     * @param ConfigProvider $configProvider
     */
    public function __construct(
        private readonly CustomerSession $customerSession,
        private readonly RedirectFactory $redirectFactory,
        private readonly ConfigProvider $configProvider,
    ) {
    }

    /**
     * Redirects to the Mondu account on the Stored Payment Methods page.
     *
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        $redirect = $this->redirectFactory->create();

        if (!$this->customerSession->isLoggedIn()) {
            return $redirect->setPath('customer/account/login');
        }

        if (!$this->configProvider->isBuyerOnboardingEnabled()) {
            return $redirect->setPath('customer/account');
        }

        return $redirect->setPath(self::ACCOUNT_PATH);
    }
}
