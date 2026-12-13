<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Model\Order;

use Amwal\Payments\Test\Unit\MagicMocks;
use Amwal\Payments\Exception\AmwalNetworkException;
use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Client\AmwalApiClient;
use Amwal\Payments\Model\Order\FinalizeStatus;
use Amwal\Payments\Model\Order\InvoiceCreator;
use Amwal\Payments\Model\Order\OrderPlacer;
use Amwal\Payments\Model\Order\PaymentFinalizer;
use Amwal\Payments\Model\Order\QuoteFingerprint;
use Amwal\Payments\Model\Order\RefundSynchronizer;
use Amwal\Payments\Model\Payment;
use Amwal\Payments\Model\PaymentFactory;
use Amwal\Payments\Model\ResourceModel\Payment as PaymentResource;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Api\Data\OrderStatusHistoryInterface;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class PaymentFinalizerTest extends TestCase
{
    use MagicMocks;

    /** @var array<string, mixed> The "database row" shared with the fake resource model */
    private array $row;
    private bool $claimWins = true;

    private AmwalApiClient&MockObject $client;
    private PaymentResource&MockObject $resource;
    private CartRepositoryInterface&MockObject $carts;
    private OrderRepositoryInterface&MockObject $orders;
    private OrderPlacer&MockObject $placer;
    private InvoiceCreator&MockObject $invoices;
    private QuoteFingerprint&MockObject $fingerprint;
    private RefundSynchronizer&MockObject $refunds;
    private PaymentFinalizer $finalizer;

    private function paymentFactory(): PaymentFactory
    {
        $factory = $this->getMockBuilder(PaymentFactory::class)->disableOriginalConstructor()->onlyMethods(['create'])->getMock();
        $factory->method('create')->willReturnCallback(
            static fn() => (new \ReflectionClass(\Amwal\Payments\Model\Payment::class))->newInstanceWithoutConstructor()
        );

        return $factory;
    }

    protected function setUp(): void
    {
        $this->row = [
            'entity_id' => 7,
            'reference' => 'ref_abcdefghij',
            'payment_link_id' => 'link_1234567890',
            'website_id' => 3,
            'quote_id' => 55,
            'quote_hash' => 'hash-1',
            'currency' => 'SAR',
            'amount' => 100.0,
            'status' => 'pending',
            'attempts' => 0,
            'order_id' => null,
        ];
        $this->claimWins = true;

        $this->client = $this->createMock(AmwalApiClient::class);
        $this->resource = $this->createMock(PaymentResource::class);
        $this->carts = $this->createMock(CartRepositoryInterface::class);
        $this->orders = $this->createMock(OrderRepositoryInterface::class);
        $this->placer = $this->createMock(OrderPlacer::class);
        $this->invoices = $this->createMock(InvoiceCreator::class);
        $this->fingerprint = $this->createMock(QuoteFingerprint::class);
        $this->refunds = $this->createMock(RefundSynchronizer::class);

        $fill = function (Payment $payment): void {
            $payment->setData($this->row + ['id' => $this->row['entity_id']]);
        };
        $this->resource->method('loadByReference')->willReturnCallback(
            function (Payment $p, string $ref) use ($fill) {
                if ($ref === $this->row['reference']) {
                    $fill($p);
                }
                return $this->resource;
            }
        );
        $this->resource->method('loadByPaymentLinkId')->willReturnCallback(
            function (Payment $p, string $id) use ($fill) {
                if ($id === $this->row['payment_link_id']) {
                    $fill($p);
                }
                return $this->resource;
            }
        );
        $this->resource->method('load')->willReturnCallback(
            function (Payment $p) use ($fill) {
                $fill($p);
                return $this->resource;
            }
        );
        $this->resource->method('claim')->willReturnCallback(function (): bool {
            if ($this->claimWins) {
                $this->row['status'] = 'processing';
                $this->row['attempts']++;
            }
            return $this->claimWins;
        });
        $this->resource->method('save')->willReturnCallback(function (Payment $p) {
            $this->row = array_merge($this->row, array_diff_key($p->getData(), ['id' => 1]));
            return $this->resource;
        });
        $this->resource->method('recordMessage')->willReturnCallback(function (int $id, string $message): void {
            $this->row['message'] = $message;
        });
        $this->resource->method('expire')->willReturnCallback(function (): bool {
            if ($this->row['status'] !== 'pending') {
                return false;
            }
            $this->row['status'] = 'expired';

            return true;
        });
        $this->resource->method('markReview')->willReturnCallback(function (int $id, string $message): bool {
            if (in_array($this->row['status'], ['paid', 'refunded'], true)) {
                return false;
            }
            $this->row['status'] = 'review';
            $this->row['message'] = $message;

            return true;
        });
        $this->resource->method('release')->willReturnCallback(function (): void {
            $this->row['status'] = 'pending';
        });

        $emptyResult = $this->createMock(OrderSearchResultInterface::class);
        $emptyResult->method('getItems')->willReturn([]);
        $this->orders->method('getList')->willReturn($emptyResult);

        $criteria = $this->createMock(SearchCriteria::class);
        $builder = $this->createMock(SearchCriteriaBuilder::class);
        $builder->method('addFilter')->willReturnSelf();
        $builder->method('setPageSize')->willReturnSelf();
        $builder->method('create')->willReturn($criteria);

        $this->finalizer = new PaymentFinalizer(
            $this->client,
            $this->paymentFactory(),
            $this->resource,
            $this->carts,
            $this->orders,
            $builder,
            $this->placer,
            $this->invoices,
            $this->fingerprint,
            $this->refunds,
            $this->createMock(Log::class)
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function transaction(array $overrides = []): array
    {
        return $overrides + [
            'payment_link_id' => 'link_1234567890',
            'status' => 'success',
            'amount' => 100.0,
            'currency' => 'SAR',
        ];
    }

    private function order(float $total = 100.0): OrderInterface&MockObject
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getEntityId')->willReturn(901);
        $order->method('getIncrementId')->willReturn('000000901');
        $order->method('getGrandTotal')->willReturn($total);

        return $order;
    }

    private function activeQuote(float $grandTotal = 100.0): CartInterface&MockObject
    {
        $quote = $this->mockWithMagic(\Magento\Quote\Model\Quote::class, ['getGrandTotal'], ['collectTotals', 'getIsActive']);
        $quote->method('collectTotals')->willReturnSelf();
        $quote->method('getIsActive')->willReturn(true);
        $quote->method('getGrandTotal')->willReturn($grandTotal);
        $this->carts->method('get')->willReturn($quote);

        return $quote;
    }

    /**
     * @param array<string, mixed> $link
     * @param array<int, array<string, mixed>> $transactions
     */
    private function linkDetails(array $link, array $transactions = []): array
    {
        return ['payment_link' => $link + ['id' => 'link_1234567890'], 'transactions' => $transactions];
    }

    public function testExpireClosesAnUnpaidLinkThatAmwalReportsExpired(): void
    {
        $this->client->method('getPaymentLinkDetails')->willReturn($this->linkDetails(['status' => 'Expired']));

        $this->assertSame('expired', $this->finalizer->expire('link_1234567890'));
        $this->assertSame('expired', $this->row['status']);
    }

    public function testExpireIgnoresAFailedAttemptOnTheExpiredLink(): void
    {
        $this->client->method('getPaymentLinkDetails')->willReturn(
            $this->linkDetails(['status' => 'Expired'], [['id' => 'txn_1234567890', 'status' => 'fail']])
        );

        $this->assertSame('expired', $this->finalizer->expire('link_1234567890'));
    }

    public function testExpireDoesNotTrustTheEventWhenAmwalSaysTheLinkIsStillOpen(): void
    {
        $this->client->method('getPaymentLinkDetails')->willReturn($this->linkDetails(['status' => 'Unpaid']));

        $this->assertSame('ignored: link not expired', $this->finalizer->expire('link_1234567890'));
        $this->assertSame('pending', $this->row['status']);
    }

    public function testExpireLeavesPaymentsThatAreNotPendingAlone(): void
    {
        $this->row['status'] = 'paid';
        $this->client->expects($this->never())->method('getPaymentLinkDetails');

        $this->assertSame('ignored: payment is paid', $this->finalizer->expire('link_1234567890'));
        $this->assertSame('paid', $this->row['status']);
    }

    public function testExpireRejectsDetailsOfAnotherLink(): void
    {
        $this->client->method('getPaymentLinkDetails')->willReturn(
            $this->linkDetails(['id' => 'other_link_0000000', 'status' => 'Expired'])
        );

        $this->assertSame('ignored: link mismatch', $this->finalizer->expire('link_1234567890'));
        $this->assertSame('pending', $this->row['status']);
    }

    public function testExpireOfAnUnknownLink(): void
    {
        $this->assertSame('ignored: unknown payment link', $this->finalizer->expire('nope_nope_nope_1'));
    }

    public function testUnknownReference(): void
    {
        $this->client->expects($this->never())->method('getTransactionDetails');

        $result = $this->finalizer->finalize('txn_1234567890', 'nope_nope_nope');

        $this->assertSame(FinalizeStatus::Failed, $result->status);
    }

    private function pendingPayment(): Payment
    {
        $payment = $this->finalizer->locate('ref_abcdefghij', null);
        $this->assertNotNull($payment);

        return $payment;
    }

    public function testFinalizeIfPaidFindsNothingOnAnUnpaidLink(): void
    {
        $this->client->method('getPaymentLinkDetails')->willReturn($this->linkDetails(['status' => 'Unpaid']));
        $this->client->expects($this->never())->method('getTransactionDetails');

        $this->assertNull($this->finalizer->finalizeIfPaid($this->pendingPayment()));
    }

    public function testFinalizeIfPaidIgnoresAFailedAttempt(): void
    {
        $this->client->method('getPaymentLinkDetails')->willReturn(
            $this->linkDetails(['status' => 'Unpaid'], [['id' => 'txn_1234567890', 'status' => 'fail']])
        );

        $this->assertNull($this->finalizer->finalizeIfPaid($this->pendingPayment()));
    }

    public function testFinalizeIfPaidIgnoresDetailsOfAnotherLink(): void
    {
        $this->client->method('getPaymentLinkDetails')->willReturn(
            $this->linkDetails(['id' => 'other_link_0000000'], [['id' => 'txn_1234567890', 'status' => 'success']])
        );
        $this->client->expects($this->never())->method('getTransactionDetails');

        $this->assertNull($this->finalizer->finalizeIfPaid($this->pendingPayment()));
    }

    public function testFinalizeIfPaidSettlesAPaymentTheCustomerAlreadyMade(): void
    {
        $this->client->method('getPaymentLinkDetails')->willReturn(
            $this->linkDetails(['status' => 'Paid'], [['id' => 'txn_1234567890', 'status' => 'success']])
        );
        $this->client->expects($this->once())->method('getTransactionDetails')
            ->with('txn_1234567890', 3, 'link_1234567890')
            ->willReturn($this->transaction(['status' => 'pending']));

        $result = $this->finalizer->finalizeIfPaid($this->pendingPayment());

        $this->assertNotNull($result);
        $this->assertSame(FinalizeStatus::Pending, $result->status);
    }

    public function testUsesTheWebsiteOfThePaymentToFetchTheTransaction(): void
    {
        $this->client->expects($this->once())->method('getTransactionDetails')
            ->with('txn_1234567890', 3, 'link_1234567890')
            ->willReturn($this->transaction(['status' => 'pending']));

        $this->assertSame(
            FinalizeStatus::Pending,
            $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij')->status
        );
    }

    public function testTransactionOfAnotherLinkIsRejected(): void
    {
        $this->client->method('getTransactionDetails')
            ->willReturn($this->transaction(['payment_link_id' => 'someone_elses_link']));
        $this->placer->expects($this->never())->method('place');

        $this->assertSame(
            FinalizeStatus::Failed,
            $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij')->status
        );
    }

    public function testFailedTransactionLeavesThePaymentOpenForARetry(): void
    {
        $this->client->method('getTransactionDetails')->willReturn($this->transaction(['status' => 'failed']));

        $result = $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij');

        $this->assertSame(FinalizeStatus::Failed, $result->status);
        $this->assertSame('pending', $this->row['status']);
    }

    public function testFailureReasonIsNotedOnThePaymentWithoutChangingItsStatus(): void
    {
        $this->client->method('getTransactionDetails')->willReturn(
            $this->transaction(['status' => 'fail', 'failure_reason' => 'ACQUIRER_SYSTEM_ERROR : System Error'])
        );

        $this->finalizer->finalize('txn_1234567890', null, 'link_1234567890');

        $this->assertSame('pending', $this->row['status']);
        $this->assertSame('Attempt fail: ACQUIRER_SYSTEM_ERROR : System Error', $this->row['message']);
    }

    public function testAmountMismatchGoesToReviewWithoutPlacingAnOrder(): void
    {
        $this->client->method('getTransactionDetails')->willReturn($this->transaction(['amount' => 99.0]));
        $this->placer->expects($this->never())->method('place');

        $result = $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij');

        $this->assertSame(FinalizeStatus::Review, $result->status);
        $this->assertSame('review', $this->row['status']);
    }

    public function testCurrencyMismatchGoesToReview(): void
    {
        $this->client->method('getTransactionDetails')->willReturn($this->transaction(['currency' => 'USD']));

        $this->assertSame(
            FinalizeStatus::Review,
            $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij')->status
        );
    }

    public function testChangedCartGoesToReview(): void
    {
        $this->client->method('getTransactionDetails')->willReturn($this->transaction());
        $this->activeQuote();
        $this->fingerprint->method('compute')->willReturn('hash-2');
        $this->placer->expects($this->never())->method('place');

        $result = $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij');

        $this->assertSame(FinalizeStatus::Review, $result->status);
        $this->assertStringContainsString('cart changed', (string)$this->row['message']);
    }

    public function testQuoteTotalThatDiffersFromThePaidAmountPlacesNoOrder(): void
    {
        $this->client->method('getTransactionDetails')->willReturn($this->transaction());
        $this->activeQuote(95.0);
        $this->fingerprint->method('compute')->willReturn('hash-1');
        $this->placer->expects($this->never())->method('place');
        $this->invoices->expects($this->never())->method('create');

        $result = $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij');

        $this->assertSame(FinalizeStatus::Review, $result->status);
        $this->assertNull($this->row['order_id'] ?? null);
        $this->assertStringContainsString('differs', (string)$this->row['message']);
    }

    public function testHappyPathPlacesAndInvoicesOnce(): void
    {
        $this->client->method('getTransactionDetails')->willReturn($this->transaction());
        $this->activeQuote();
        $this->fingerprint->method('compute')->willReturn('hash-1');
        $order = $this->order();
        $this->placer->expects($this->once())->method('place')->willReturn($order);
        $this->invoices->expects($this->once())->method('create')->with($order, 'txn_1234567890');

        $result = $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij');

        $this->assertSame(FinalizeStatus::Paid, $result->status);
        $this->assertSame('paid', $this->row['status']);
        $this->assertSame(901, $this->row['order_id']);
        $this->assertSame('000000901', $this->row['increment_id']);
    }

    public function testAlreadyPaidDoesNotPlaceASecondOrder(): void
    {
        $this->row['status'] = 'paid';
        $this->row['order_id'] = 901;
        $this->client->method('getTransactionDetails')->willReturn($this->transaction());
        $this->orders->method('get')->willReturn($this->order());
        $this->placer->expects($this->never())->method('place');

        $this->assertSame(
            FinalizeStatus::Paid,
            $this->finalizer->finalize('txn_1234567890', null, 'link_1234567890')->status
        );
    }

    public function testLosingTheClaimRaceReportsPending(): void
    {
        $this->claimWins = false;
        $this->client->method('getTransactionDetails')->willReturn($this->transaction());
        $this->placer->expects($this->never())->method('place');

        $this->assertSame(
            FinalizeStatus::Pending,
            $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij')->status
        );
    }

    /**
     * An order as the order repository would return it for the cart, with the payment it was placed with.
     */
    private function orderPlacedWith(string $method, ?string $linkId): OrderInterface&MockObject
    {
        $info = $this->createMock(OrderPaymentInterface::class);
        $info->method('getMethod')->willReturn($method);
        $info->method('getAdditionalInformation')->willReturn($linkId === null ? [] : ['amwal_payment_link_id' => $linkId]);

        $order = $this->order();
        $order->method('getPayment')->willReturn($info);

        return $order;
    }

    /**
     * @param OrderInterface[] $found
     */
    private function finalizerWhereTheCartAlreadyHas(array $found): PaymentFinalizer
    {
        $result = $this->createMock(OrderSearchResultInterface::class);
        $result->method('getItems')->willReturn($found);
        $orders = $this->createMock(OrderRepositoryInterface::class);
        $orders->method('getList')->willReturn($result);

        $builder = $this->createMock(SearchCriteriaBuilder::class);
        $builder->method('addFilter')->willReturnSelf();
        $builder->method('setPageSize')->willReturnSelf();
        $builder->method('create')->willReturn($this->createMock(SearchCriteria::class));

        return new PaymentFinalizer(
            $this->client,
            $this->paymentFactory(),
            $this->resource,
            $this->carts,
            $orders,
            $builder,
            $this->placer,
            $this->invoices,
            $this->fingerprint,
            $this->refunds,
            $this->createMock(Log::class)
        );
    }

    public function testTheOrderThisLinkAlreadyPlacedIsResumedInsteadOfPlacingAnother(): void
    {
        $this->client->method('getTransactionDetails')->willReturn($this->transaction());
        $finalizer = $this->finalizerWhereTheCartAlreadyHas(
            [$this->orderPlacedWith('amwal_payments', 'link_1234567890')]
        );
        $this->placer->expects($this->never())->method('place');
        $this->invoices->expects($this->once())->method('create');

        $this->assertSame(
            FinalizeStatus::Paid,
            $finalizer->finalize('txn_1234567890', 'ref_abcdefghij')->status
        );
        $this->assertSame(901, $this->row['order_id']);
    }

    public function testAnOrderPlacedByAnotherPaymentLinkIsNeverInvoicedForThisPayment(): void
    {
        // Two links for one cart, both paid: the second must not be swallowed by the first one's order.
        $this->client->method('getTransactionDetails')->willReturn($this->transaction());
        $finalizer = $this->finalizerWhereTheCartAlreadyHas(
            [$this->orderPlacedWith('amwal_payments', 'another_link_99')]
        );
        $this->placer->expects($this->never())->method('place');
        $this->invoices->expects($this->never())->method('create');

        $result = $finalizer->finalize('txn_1234567890', 'ref_abcdefghij');

        $this->assertSame(FinalizeStatus::Review, $result->status);
        $this->assertSame('review', $this->row['status']);
        $this->assertNull($this->row['order_id']);
        $this->assertStringContainsString('already ordered', $this->row['message']);
    }

    public function testAnOrderFromAnotherCheckoutOfTheSameCartIsNeverInvoicedAsAmwal(): void
    {
        // The shopper ordered the cart with cash on delivery, then paid the Amwal link.
        $this->client->method('getTransactionDetails')->willReturn($this->transaction());
        $finalizer = $this->finalizerWhereTheCartAlreadyHas([$this->orderPlacedWith('cashondelivery', null)]);
        $this->invoices->expects($this->never())->method('create');

        $this->assertSame(
            FinalizeStatus::Review,
            $finalizer->finalize('txn_1234567890', 'ref_abcdefghij')->status
        );
    }

    public function testACartThatNoLongerExistsGoesToReviewWithoutRetrying(): void
    {
        $this->client->method('getTransactionDetails')->willReturn($this->transaction());
        $this->carts->method('get')->willThrowException(new NoSuchEntityException());
        $this->placer->expects($this->never())->method('place');

        $result = $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij');

        $this->assertSame(FinalizeStatus::Review, $result->status);
        $this->assertSame('review', $this->row['status'], 'not released for another try');
        $this->assertStringContainsString('no longer exists', $this->row['message']);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('refundsBeforeAnOrderExists')]
    public function testAPartRefundedPaymentWithNoOrderGoesToReview(array $overrides): void
    {
        $this->client->method('getTransactionDetails')->willReturn($this->transaction($overrides));
        $this->placer->expects($this->never())->method('place');

        $result = $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij');

        $this->assertSame(FinalizeStatus::Review, $result->status);
        $this->assertStringContainsString('partly refunded', $this->row['message']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function refundsBeforeAnOrderExists(): array
    {
        return [
            'partially refunded status' => [['status' => 'partially refunded', 'refunded_amount' => 20.0]],
            'success with a refunded amount' => [['status' => 'success', 'refunded_amount' => 20.0]],
        ];
    }

    public function testAFullRefundWithNoOrderIsOnlyAClosedAttempt(): void
    {
        $this->client->method('getTransactionDetails')->willReturn(
            $this->transaction(['status' => 'refunded', 'refunded_amount' => 100.0])
        );
        $this->placer->expects($this->never())->method('place');

        $this->assertSame(
            FinalizeStatus::Failed,
            $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij')->status
        );
    }

    public function testAMagentoReasonIsShownToAdminsAfterTheLastAttempt(): void
    {
        $this->row['attempts'] = 4;
        $this->client->method('getTransactionDetails')->willReturn($this->transaction());
        $this->activeQuote();
        $this->fingerprint->method('compute')->willReturn('hash-1');
        $this->placer->method('place')->willThrowException(new LocalizedException(__('Some of the products are out of stock.')));

        $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij');

        $this->assertStringContainsString('out of stock', $this->row['message']);
    }

    public function testASecondSuccessfulTransactionOnAPaidLinkIsNotedOnTheOrderOnce(): void
    {
        $this->row['status'] = 'paid';
        $this->row['order_id'] = 901;
        $this->row['transaction_id'] = 'txn_first_000001';
        $this->client->method('getTransactionDetails')->willReturn($this->transaction());

        $noted = $this->createMock(OrderStatusHistoryInterface::class);
        $noted->method('getComment')->willReturn('A second successful Amwal payment (txn_1234567890) was received');
        $order = $this->mockWithMagic(OrderInterface::class, ['addCommentToStatusHistory']);
        $order->method('getEntityId')->willReturn(901);
        $order->method('getStatusHistories')->willReturnOnConsecutiveCalls([], [$noted]);
        $order->expects($this->once())->method('addCommentToStatusHistory');
        $this->orders->method('get')->willReturn($order);

        $first = $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij');
        $retry = $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij');

        $this->assertSame(FinalizeStatus::Paid, $first->status);
        $this->assertSame(FinalizeStatus::Paid, $retry->status);
    }

    public function testRefundOfTheDuplicateTransactionDoesNotTouchThePaidOrder(): void
    {
        $this->row['status'] = 'paid';
        $this->row['order_id'] = 901;
        $this->row['transaction_id'] = 'txn_first_000001';
        $this->client->method('getTransactionDetails')
            ->willReturn($this->transaction(['status' => 'refunded', 'refunded_amount' => 100.0]));
        $this->orders->method('get')->willReturn($this->order());
        $this->refunds->expects($this->never())->method('sync');

        $result = $this->finalizer->finalize('txn_second_00002', null, 'link_1234567890');

        $this->assertSame(FinalizeStatus::Paid, $result->status);
        $this->assertSame('paid', $this->row['status']);
    }

    public function testReviewNeverOverwritesAPaymentAnotherRequestFinished(): void
    {
        // Loaded as pending, but paid by the time the part-refund check wants to park it.
        $this->client->method('getTransactionDetails')->willReturnCallback(function (): array {
            $this->row['status'] = 'paid';
            $this->row['order_id'] = 901;

            return $this->transaction(['status' => 'partially_refunded', 'refunded_amount' => 10.0]);
        });
        $this->orders->method('get')->willReturn($this->order());

        $result = $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij');

        $this->assertSame(FinalizeStatus::Paid, $result->status);
        $this->assertSame('paid', $this->row['status']);
        $this->assertSame(901, $this->row['order_id']);
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string, 2: string}>
     */
    public static function confirmers(): array
    {
        return [
            'return page' => ['ref_abcdefghij', null, 'callback'],
            'webhook' => [null, 'link_1234567890', 'webhook'],
        ];
    }

    #[DataProvider('confirmers')]
    public function testTheOrderRecordsWhatConfirmedThePayment(?string $reference, ?string $link, string $expected): void
    {
        $this->client->method('getTransactionDetails')->willReturn($this->transaction());
        $this->activeQuote();
        $this->fingerprint->method('compute')->willReturn('hash-1');
        $this->placer->expects($this->once())->method('place')
            ->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $expected)
            ->willReturn($this->order());

        $this->finalizer->finalize('txn_1234567890', $reference, $link);
    }

    public function testInvoiceFailureAfterOrderPlacementIsRetriedNotParked(): void
    {
        $this->client->method('getTransactionDetails')->willReturn($this->transaction());
        $this->activeQuote();
        $this->fingerprint->method('compute')->willReturn('hash-1');
        $this->placer->method('place')->willReturn($this->order());
        $this->invoices->method('create')->willThrowException(new RuntimeException('deadlock'));

        $result = $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij');

        $this->assertSame(FinalizeStatus::Pending, $result->status);
        $this->assertSame('pending', $this->row['status'], 'claim released so the next call resumes');
        $this->assertSame(901, $this->row['order_id'], 'order id kept so no second order is placed');
    }

    public function testRepeatedUnexpectedFailuresEndInReviewWithAGenericMessage(): void
    {
        $this->row['attempts'] = 4; // the claim makes it 5
        $this->client->method('getTransactionDetails')->willReturn($this->transaction());
        $this->activeQuote();
        $this->fingerprint->method('compute')->willReturn('hash-1');
        $this->placer->method('place')->willThrowException(new RuntimeException('SQLSTATE[HY000] secret details'));

        $result = $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij');

        $this->assertSame(FinalizeStatus::Review, $result->status);
        $this->assertStringNotContainsString('SQLSTATE', $result->message);
        $this->assertStringNotContainsString('SQLSTATE', (string)$this->row['message']);
    }

    public function testAmwalOutageIsPropagatedToTheCaller(): void
    {
        $this->client->method('getTransactionDetails')->willThrowException(new AmwalNetworkException('down'));

        $this->expectException(AmwalNetworkException::class);
        $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij');
    }

    public function testPartialRefundOfAPaidPaymentIsSyncedAndStaysPaid(): void
    {
        $this->row['status'] = 'paid';
        $this->row['order_id'] = 901;
        $transaction = $this->transaction(['status' => 'partially_refunded', 'refunded_amount' => 40.0]);
        $this->client->method('getTransactionDetails')->willReturn($transaction);
        $this->orders->method('get')->willReturn($this->order());
        $this->refunds->expects($this->once())->method('sync')->willReturn(true);

        $this->assertSame(
            FinalizeStatus::Paid,
            $this->finalizer->finalize('txn_1234567890', null, 'link_1234567890')->status
        );
    }

    public function testFullRefundReportsRefunded(): void
    {
        $this->row['status'] = 'paid';
        $this->row['order_id'] = 901;
        $this->client->method('getTransactionDetails')
            ->willReturn($this->transaction(['status' => 'refunded', 'refunded_amount' => 100.0]));
        $this->orders->method('get')->willReturn($this->order());
        $this->refunds->method('sync')->willReturnCallback(function (Payment $payment): bool {
            $payment->setStatus(\Amwal\Payments\Model\Order\PaymentStatus::Refunded);
            return true;
        });

        $this->assertSame(
            FinalizeStatus::Refunded,
            $this->finalizer->finalize('txn_1234567890', null, 'link_1234567890')->status
        );
    }

    public function testRefundInProgressElsewhereAsksForARetry(): void
    {
        $this->row['status'] = 'paid';
        $this->row['order_id'] = 901;
        $this->client->method('getTransactionDetails')
            ->willReturn($this->transaction(['status' => 'refunded', 'refunded_amount' => 100.0]));
        $this->refunds->method('sync')->willReturn(false);

        $this->assertSame(
            FinalizeStatus::Pending,
            $this->finalizer->finalize('txn_1234567890', null, 'link_1234567890')->status
        );
    }

    public function testCreditMemoFailureAsksForARetry(): void
    {
        $this->row['status'] = 'paid';
        $this->row['order_id'] = 901;
        $this->client->method('getTransactionDetails')
            ->willReturn($this->transaction(['status' => 'refunded', 'refunded_amount' => 100.0]));
        $this->refunds->method('sync')->willThrowException(new RuntimeException('boom'));

        $this->assertSame(
            FinalizeStatus::Pending,
            $this->finalizer->finalize('txn_1234567890', null, 'link_1234567890')->status
        );
    }

    public function testEventsAfterAFullRefundDoNotLoopOrPlaceOrders(): void
    {
        $this->row['status'] = 'refunded';
        $this->row['order_id'] = 901;
        $this->client->method('getTransactionDetails')->willReturn($this->transaction());
        $this->orders->method('get')->willReturn($this->order());
        $this->placer->expects($this->never())->method('place');
        $this->refunds->expects($this->never())->method('sync');

        $this->assertSame(
            FinalizeStatus::Refunded,
            $this->finalizer->finalize('txn_1234567890', null, 'link_1234567890')->status
        );
    }

    public function testLateFailedEventForAPaidPaymentChangesNothing(): void
    {
        $this->row['status'] = 'paid';
        $this->row['order_id'] = 901;
        $this->client->method('getTransactionDetails')->willReturn($this->transaction(['status' => 'failed']));
        $this->orders->method('get')->willReturn($this->order());
        $this->placer->expects($this->never())->method('place');
        $this->refunds->expects($this->never())->method('sync');

        $this->assertSame(
            FinalizeStatus::Paid,
            $this->finalizer->finalize('txn_1234567890', null, 'link_1234567890')->status
        );
        $this->assertSame('paid', $this->row['status']);
    }

    public function testRefundBeforeTheOrderWasPlacedDoesNotCreateAnOrder(): void
    {
        $this->client->method('getTransactionDetails')
            ->willReturn($this->transaction(['status' => 'refunded', 'refunded_amount' => 100.0]));
        $this->placer->expects($this->never())->method('place');

        $this->assertSame(
            FinalizeStatus::Failed,
            $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij')->status
        );
    }

    public function testReviewPaymentStaysInReviewWhateverTheEvent(): void
    {
        $this->row['status'] = 'review';
        $this->row['message'] = 'cart changed';
        $this->client->method('getTransactionDetails')->willReturn($this->transaction());
        $this->placer->expects($this->never())->method('place');

        $this->assertSame(
            FinalizeStatus::Review,
            $this->finalizer->finalize('txn_1234567890', null, 'link_1234567890')->status
        );
    }

    #[DataProvider('trackers')]
    public function testASuccessfulTransactionPlacesTheOrderWhateverTheInstallmentTrackerSays(string $tracker): void
    {
        $this->client->method('getTransactionDetails')->willReturn(
            $this->transaction(['payment_option' => 'Installment', 'installment_tracker' => ['status' => $tracker]])
        );
        $this->activeQuote();
        $this->fingerprint->method('compute')->willReturn('hash-1');
        $this->placer->method('place')->willReturn($this->order());

        $result = $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij');

        $this->assertSame(FinalizeStatus::Paid, $result->status);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function trackers(): array
    {
        return [
            'approved' => ['A'],
            'pending bank review' => ['P'],
            'declined by the bank' => ['R'],
            'lowercase pending' => ['p'],
        ];
    }

    public function testNoTrackerMeansACardPaymentAndProceeds(): void
    {
        $this->client->method('getTransactionDetails')->willReturn($this->transaction(['payment_option' => 'Pay In Full']));
        $this->activeQuote();
        $this->fingerprint->method('compute')->willReturn('hash-1');
        $this->placer->method('place')->willReturn($this->order());

        $this->assertSame(
            FinalizeStatus::Paid,
            $this->finalizer->finalize('txn_1234567890', 'ref_abcdefghij')->status
        );
    }
}
