<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Order;

use Amwal\Payments\Logger\Log;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\TransactionInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Container\InvoiceIdentity;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface;
use Magento\Sales\Model\Service\InvoiceService;
use Magento\Store\Model\ScopeInterface;
use Throwable;

/**
 * Captures the Amwal payment on the order: payment transaction, paid invoice, order state, email.
 */
class InvoiceCreator
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly TransactionFactory $transactionFactory,
        private readonly BuilderInterface $transactionBuilder,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly InvoiceSender $invoiceSender,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly Log $log
    ) {
    }

    /**
     * Create the capture transaction and a paid invoice. Safe to call twice: it does nothing when
     * the order is already invoiced and throws when it can never be invoiced.
     *
     * @throws LocalizedException
     */
    public function create(OrderInterface $order, string $transactionId): void
    {
        if (!$order instanceof Order) {
            throw new LocalizedException(__('Unsupported order implementation.'));
        }

        if (!$order->canInvoice()) {
            if ($order->hasInvoices()) {
                return;
            }

            // Held, cancelled or otherwise blocked: never report such an order as paid.
            throw new LocalizedException(__('The order cannot be invoiced (state: %1).', $order->getState()));
        }

        $payment = $order->getPayment();
        $payment->setTransactionId($transactionId);
        $payment->setIsTransactionClosed(false);

        $transaction = $this->transactionBuilder->setPayment($payment)
            ->setOrder($order)
            ->setTransactionId($transactionId)
            ->build(TransactionInterface::TYPE_CAPTURE);
        $transaction->setIsClosed(false);

        $invoice = $this->invoiceService->prepareInvoice($order);
        // The transaction id lets the admin issue an online refund from the credit memo.
        $invoice->setTransactionId($transactionId);
        $invoice->setRequestedCaptureCase(Invoice::CAPTURE_OFFLINE);
        $invoice->register();
        $invoice->getOrder()->setIsInProcess(true);

        $order->addCommentToStatusHistory(
            (string)__('Amwal payment captured. Transaction ID: %1', $transactionId)
        );

        $this->transactionFactory->create()
            ->addObject($invoice)
            ->addObject($invoice->getOrder())
            ->addObject($transaction)
            ->save();

        $this->sendInvoiceEmail($invoice, $order);
    }

    private function sendInvoiceEmail(Invoice $invoice, Order $order): void
    {
        $enabled = $this->scopeConfig->isSetFlag(
            InvoiceIdentity::XML_PATH_EMAIL_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $order->getStoreId()
        );

        if (!$enabled) {
            return;
        }

        // The payment is captured and saved; a mail problem must not undo that.
        try {
            $this->invoiceSender->send($invoice);
        } catch (Throwable $e) {
            $this->log->exception($e, 'Unable to send the invoice email', ['order' => $order->getIncrementId()]);
        }
    }
}
