<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Adminhtml\Failed;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

/**
 * Payments that were started but never turned into an order: abandoned, expired, or paid but held
 * for review. The reason Amwal gave for a failed attempt is shown when there is one.
 */
class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Amwal_Payments::failed';

    public function __construct(Action\Context $context, private readonly PageFactory $pageFactory)
    {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        $page = $this->pageFactory->create();
        $page->setActiveMenu('Amwal_Payments::insights');
        $page->getConfig()->getTitle()->prepend((string)__('Amwal payment attempts'));

        return $page;
    }
}
