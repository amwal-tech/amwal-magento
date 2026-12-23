<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Adminhtml\Failed;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * "Mark as handled": the merchant has dealt with this unpaid cart (contacted the shopper, or it does
 * not need action), so it drops out of the "worth contacting" count. Applies to the whole cart.
 */
class Handle extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Amwal_Payments::failed';

    public function __construct(
        Action\Context $context,
        private readonly ResourceConnection $resource,
        private readonly JsonFactory $jsonFactory
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        $id = (int)$this->getRequest()->getParam('id');
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('amwal_payment');
        $quoteId = (int)$db->fetchOne("SELECT quote_id FROM {$table} WHERE entity_id = ?", [$id]);

        if ($quoteId > 0) {
            $db->update($table, ['handled_at' => new \Zend_Db_Expr('UTC_TIMESTAMP()')], ['quote_id = ?' => $quoteId]);
        }

        return $this->jsonFactory->create()->setData(['ok' => $quoteId > 0]);
    }
}
