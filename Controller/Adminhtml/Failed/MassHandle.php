<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Adminhtml\Failed;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;
use Magento\Ui\Component\MassAction\Filter;

/**
 * Marks the selected unpaid carts as handled.
 */
class MassHandle extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Amwal_Payments::failed';

    public function __construct(
        Action\Context $context,
        private readonly Filter $filter,
        private readonly SearchResult $collection,
        private readonly ResourceConnection $resource
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        $collection = $this->filter->getCollection($this->collection);
        $quoteIds = array_unique(array_map('intval', $collection->getColumnValues('quote_id')));

        if ($quoteIds) {
            $this->resource->getConnection()->update(
                $this->resource->getTableName('amwal_payment'),
                ['handled_at' => new \Zend_Db_Expr('UTC_TIMESTAMP()')],
                ['quote_id IN (?)' => $quoteIds]
            );
        }
        $this->messageManager->addSuccessMessage(__('%1 attempt(s) marked as followed up.', count($quoteIds)));

        return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)->setPath('*/*/');
    }
}
