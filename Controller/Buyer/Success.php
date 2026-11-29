<?php

declare(strict_types=1);

namespace Mondu\Mondu\Controller\Buyer;

use Exception;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Message\ManagerInterface as MessageManager;
use Magento\Store\Model\StoreManagerInterface;
use Mondu\Mondu\Helpers\BuyerStatus;
use Mondu\Mondu\Helpers\Logger\Logger as MonduFileLogger;

class Success implements ActionInterface
{
    /**
     * @param RedirectFactory $redirectFactory
     * @param MessageManager $messageManager
     * @param CustomerSession $customerSession
     * @param StoreManagerInterface $storeManager
     * @param BuyerStatus $buyerStatus
     * @param MonduFileLogger $logger
     */
    public function __construct(
        private readonly RedirectFactory $redirectFactory,
        private readonly MessageManager $messageManager,
        private readonly CustomerSession $customerSession,
        private readonly StoreManagerInterface $storeManager,
        private readonly BuyerStatus $buyerStatus,
        private readonly MonduFileLogger $logger,
    ) {
    }

    /**
     * Marks the application as submitted when the buyer returns from the hosted page.
     *
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        if ($this->customerSession->isLoggedIn()) {
            try {
                $this->buyerStatus->markSubmitted(
                    (int) $this->customerSession->getCustomerId(),
                    (int) $this->storeManager->getStore()->getWebsiteId()
                );
            } catch (Exception $e) {
                $this->logger->warning('Could not mark the buyer application as submitted', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->messageManager->addSuccessMessage(
            __('Your application has been submitted. You will be notified once it is reviewed.')
        );

        $redirect = $this->redirectFactory->create();
        $redirect->setPath('mondu/buyer/index');
        return $redirect;
    }
}
