<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Payment;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;

/**
 * Counts how far shoppers get in the pop-up checkout. Only an allow-listed step name, the button
 * position and a random per-visit id are stored: no name, email, phone, address or quote.
 */
class Track implements HttpPostActionInterface
{
    public const EVENTS = ['button_seen', 'form_opened', 'welcome_shown', 'phone_verified', 'address_done'];
    public const ENTRIES = ['product', 'cart', 'minicart'];
    private const MAX_PER_MINUTE = 40;

    public function __construct(
        private readonly RequestInterface $request,
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $storeManager,
        private readonly RawFactory $rawFactory
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        $result = $this->rawFactory->create()->setHttpResponseCode(204);
        $event = (string)$this->request->getParam('event');
        $entry = (string)$this->request->getParam('entry');
        $key = (string)$this->request->getParam('key');
        $variant = (string)$this->request->getParam('variant');

        if (!in_array($event, self::EVENTS, true) || !in_array($entry, self::ENTRIES, true)
            || !preg_match('/^[a-f0-9]{16,32}$/', $key) || !preg_match('/^[a-z]{0,16}$/', $variant)
        ) {
            return $result->setHttpResponseCode(400);
        }

        try {
            $db = $this->resource->getConnection();
            $table = $this->resource->getTableName('amwal_funnel_event');
            $recent = (int)$db->fetchOne(
                "SELECT COUNT(*) FROM {$table} WHERE session_key = ? AND created_at > (UTC_TIMESTAMP() - INTERVAL 1 MINUTE)",
                [$key]
            );
            if ($recent >= self::MAX_PER_MINUTE) {
                return $result->setHttpResponseCode(429);
            }
            $db->insert($table, [
                'event' => $event,
                'entry' => $entry,
                'variant' => $variant !== '' ? $variant : null,
                'website_id' => (int)$this->storeManager->getStore()->getWebsiteId(),
                'session_key' => $key,
            ]);
        } catch (Throwable) {
            // Statistics must never get in the way of a payment.
        }

        return $result;
    }
}
