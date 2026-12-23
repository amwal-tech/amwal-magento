<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Adminhtml\Insights;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

/** Orders paid through Amwal: totals, trend, methods and what is still unpaid. */
class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Amwal_Payments::insights';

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
        $page->getConfig()->getTitle()->prepend((string)__('Amwal insights'));

        return $page;
    }
}
