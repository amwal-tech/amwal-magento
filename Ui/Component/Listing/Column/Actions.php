<?php
declare(strict_types=1);

namespace Amwal\Payments\Ui\Component\Listing\Column;

use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Ui\Component\Listing\Columns\Column;

/**
 * Per-row actions for unpaid carts: the link to send the shopper (opens a fresh payment when used), a
 * ready WhatsApp message with it, and "mark as handled".
 */
class Actions extends Column
{
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly UrlInterface $backendUrl,
        private readonly StoreManagerInterface $storeManager,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @inheritDoc
     */
    public function prepareDataSource(array $dataSource)
    {
        $store = $this->storeManager->getDefaultStoreView() ?: $this->storeManager->getStore();
        $handleUrl = $this->backendUrl->getUrl('amwal/failed/handle');

        foreach ($dataSource['data']['items'] ?? [] as &$item) {
            $reference = (string)($item['reference'] ?? '');
            $link = $reference !== ''
                ? $store->getUrl('amwal/payment/revive', ['reference' => $reference, '_secure' => true, '_nosid' => true])
                : '';
            $name = trim((string)($item['customer_name'] ?? ''));
            $text = (string)__(
                'Hi%1, you left %2 in your cart at %3. You can finish your payment here: %4',
                $name !== '' ? ' ' . $name : '',
                (string)($item['products'] ?? '') !== '' ? (string)$item['products'] : (string)__('items'),
                (string)$store->getFrontendName(),
                $link
            );
            $item['amwal_link'] = $link;
            $item['amwal_wa'] = $this->whatsAppUrl((string)($item['phone'] ?? ''), $text);
            $item['amwal_handle_url'] = $handleUrl;
            unset($item['reference']);
        }

        return $dataSource;
    }

    private function whatsAppUrl(string $phone, string $text): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (preg_match('/^05\d{8}$/', $digits)) {
            $digits = '966' . substr($digits, 1);
        } elseif (preg_match('/^5\d{8}$/', $digits)) {
            $digits = '966' . $digits;
        }

        return $digits === '' ? '' : 'https://wa.me/' . $digits . '?text=' . rawurlencode($text);
    }
}
