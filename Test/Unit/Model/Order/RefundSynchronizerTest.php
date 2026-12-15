<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Model\Order;

use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Order\PaymentStatus;
use Amwal\Payments\Model\Order\RefundSynchronizer;
use Amwal\Payments\Model\Payment;
use Amwal\Payments\Model\ResourceModel\Payment as PaymentResource;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\CreditmemoManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\CreditmemoFactory;
use Magento\Sales\Model\Order\Email\Sender\CreditmemoSender;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RefundSynchronizerTest extends TestCase
{
    private OrderRepositoryInterface&MockObject $orders;
    private CreditmemoFactory&MockObject $factory;
    private CreditmemoManagementInterface&MockObject $management;
    private LockManagerInterface&MockObject $locks;
    private PaymentResource&MockObject $paymentResource;
    private RefundSynchronizer $sync;
    private Payment $payment;
    private \ArrayObject $memos;

    protected function setUp(): void
    {
        $this->orders = $this->createMock(OrderRepositoryInterface::class);
        $this->factory = $this->createMock(CreditmemoFactory::class);
        $this->management = $this->createMock(CreditmemoManagementInterface::class);
        $this->locks = $this->createMock(LockManagerInterface::class);
        $this->locks->method('lock')->willReturn(true);
        $this->paymentResource = $this->createMock(PaymentResource::class);

        $this->sync = new RefundSynchronizer(
            $this->orders,
            $this->factory,
            $this->management,
            $this->createMock(CreditmemoSender::class),
            $this->locks,
            $this->paymentResource,
            $this->createMock(Log::class)
        );

        $this->payment = (new \ReflectionClass(Payment::class))->newInstanceWithoutConstructor();
        $this->payment->setData(['id' => 7, 'entity_id' => 7, 'order_id' => 901, 'amount' => 100.0, 'status' => 'paid']);
    }

    /**
     * @param float[] $memos Grand totals of the existing credit memos
     */
    private \ArrayObject $history;

    private function order(string $state = Order::STATE_PROCESSING, array $memos = [], bool $canCreditmemo = true): Order&MockObject
    {
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()
            ->onlyMethods(['getState', 'canCreditmemo', 'getCreditmemosCollection', 'getGrandTotal', 'getId', 'getIncrementId', 'addCommentToStatusHistory', 'getStatusHistoryCollection'])
            ->getMock();
        $order->method('getState')->willReturn($state);
        $order->method('canCreditmemo')->willReturn($canCreditmemo);
        $order->method('getGrandTotal')->willReturn(100.0);
        $order->method('getId')->willReturn(901);
        $order->method('getIncrementId')->willReturn('000000901');
        $this->memos = new \ArrayObject(array_map(
            fn(float $total) => (new \Magento\Framework\DataObject())->setData('grand_total', $total),
            $memos
        ));
        $order->method('getCreditmemosCollection')->willReturn($this->memos);
        $this->history = new \ArrayObject();
        $order->method('getStatusHistoryCollection')->willReturnCallback(fn() => $this->history);
        $this->orders->method('get')->willReturn($order);

        return $order;
    }

    private function memo(): Creditmemo&MockObject
    {
        $setters = [
            'setShippingAmount' => 'shipping_amount', 'setBaseShippingAmount' => 'base_shipping_amount',
            'setAdjustmentPositive' => 'adjustment_positive', 'setAdjustmentNegative' => 'adjustment_negative',
            'setSubtotal' => 'subtotal', 'setBaseSubtotal' => 'base_subtotal',
            'setGrandTotal' => 'grand_total', 'setBaseGrandTotal' => 'base_grand_total',
        ];
        $memo = $this->getMockBuilder(Creditmemo::class)->disableOriginalConstructor()
            ->onlyMethods(array_merge(['getAllItems', 'addComment'], array_keys($setters)))->getMock();
        $memo->method('getAllItems')->willReturn([]);
        // The real setters round through a price currency service that unit tests do not have.
        foreach ($setters as $method => $key) {
            $memo->method($method)->willReturnCallback(fn($v) => $memo->setData($key, $v));
        }
        $this->factory->method('createByOrder')->willReturn($memo);
        // Like Magento: saving the memo adds it to the order's memos (a full memo = what is left).
        $this->management->method('refund')->willReturnCallback(function (Creditmemo $saved): Creditmemo {
            $existing = array_sum(array_map(fn($m) => (float)$m->getGrandTotal(), $this->memos->getArrayCopy()));
            $total = (float)$saved->getGrandTotal() ?: 100.0 - $existing;
            $this->memos->append((new \Magento\Framework\DataObject())->setData('grand_total', $total));

            return $saved;
        });

        return $memo;
    }

    public function testIsRefundDetection(): void
    {
        $this->assertTrue(RefundSynchronizer::isRefund(['status' => 'refunded']));
        $this->assertTrue(RefundSynchronizer::isRefund(['status' => 'partially_refunded']));
        $this->assertTrue(RefundSynchronizer::isRefund(['status' => 'partially refunded']));
        $this->assertTrue(RefundSynchronizer::isRefund(['status' => 'Partially Refunded']));
        $this->assertTrue(RefundSynchronizer::isRefund(['status' => 'success', 'refunded_amount' => '5.00']));
        $this->assertFalse(RefundSynchronizer::isRefund(['status' => 'success', 'refunded_amount' => 0]));
        $this->assertFalse(RefundSynchronizer::isRefund(['status' => 'success']));
    }

    public function testFullRefundCreatesOneOfflineMemoClosesTheOrderAndMarksThePayment(): void
    {
        $order = $this->order();
        $memo = $this->memo();
        $this->management->expects($this->once())->method('refund')->with($memo, true);
        $this->paymentResource->expects($this->once())->method('save');

        $this->assertTrue($this->sync->sync($this->payment, ['status' => 'refunded', 'refunded_amount' => 100.0]));

        $this->assertSame(Order::STATE_CLOSED, $order->getStatus());
        $this->assertSame(PaymentStatus::Refunded, $this->payment->getStatus());
        $this->assertTrue((bool)$memo->getData('offline_requested'));
    }

    public function testFullRefundWithoutAmountUsesThePaymentAmount(): void
    {
        $this->order();
        $this->memo();
        $this->management->expects($this->once())->method('refund');

        $this->sync->sync($this->payment, ['status' => 'refunded']);

        $this->assertSame(PaymentStatus::Refunded, $this->payment->getStatus());
    }

    public function testPartialRefundCreatesAMemoForExactlyThatAmountAndKeepsThePaymentPaid(): void
    {
        $this->order();
        $memo = $this->memo();
        $this->management->expects($this->once())->method('refund');

        $this->sync->sync($this->payment, ['status' => 'partially_refunded', 'refunded_amount' => 40.0]);

        $this->assertSame(40.0, (float)$memo->getGrandTotal());
        $this->assertSame(PaymentStatus::Paid, $this->payment->getStatus());
    }

    public function testOnlyTheDifferenceIsRefundedOnASecondPartialRefund(): void
    {
        $this->order(Order::STATE_PROCESSING, [40.0]);
        $memo = $this->memo();
        $this->management->expects($this->once())->method('refund');

        $this->sync->sync($this->payment, ['status' => 'partially_refunded', 'refunded_amount' => 70.0]);

        $this->assertSame(30.0, (float)$memo->getGrandTotal());
    }

    public function testTheRestAfterAnEarlierPartialRefundIsAnAdjustmentNotAFullMemo(): void
    {
        $this->order(Order::STATE_PROCESSING, [40.0]);
        $memo = $this->memo();
        $this->factory->expects($this->once())->method('createByOrder')->willReturn($memo);

        $this->sync->sync($this->payment, ['status' => 'refunded', 'refunded_amount' => 100.0]);

        $this->assertSame(60.0, (float)$memo->getGrandTotal());
    }

    public function testDuplicateWebhookOrMagentoInitiatedRefundCreatesNothing(): void
    {
        $this->order(Order::STATE_PROCESSING, [40.0]);
        $this->management->expects($this->never())->method('refund');

        $this->assertTrue(
            $this->sync->sync($this->payment, ['status' => 'partially_refunded', 'refunded_amount' => 40.0])
        );
    }

    public function testRefundMoreThanTheOrderTotalIsClamped(): void
    {
        $this->order();
        $this->memo();
        $this->management->expects($this->once())->method('refund');

        $this->sync->sync($this->payment, ['status' => 'success', 'refunded_amount' => 250.0]);

        $this->assertSame(PaymentStatus::Refunded, $this->payment->getStatus());
    }

    public function testAlreadyClosedOrderOnlyCatchesThePaymentStatusUp(): void
    {
        $this->order(Order::STATE_CLOSED, [100.0]);
        $this->management->expects($this->never())->method('refund');

        $this->sync->sync($this->payment, ['status' => 'refunded', 'refunded_amount' => 100.0]);

        $this->assertSame(PaymentStatus::Refunded, $this->payment->getStatus());
    }

    public function testOrderThatCannotBeRefundedIsLeftAlone(): void
    {
        $this->order(Order::STATE_HOLDED);
        $this->management->expects($this->never())->method('refund');

        $this->assertTrue($this->sync->sync($this->payment, ['status' => 'refunded', 'refunded_amount' => 100.0]));
        $this->assertSame(PaymentStatus::Paid, $this->payment->getStatus());
    }

    public function testNoCreditmemoPossibleLeavesACommentForTheMerchant(): void
    {
        $order = $this->order(Order::STATE_PROCESSING, [], false);
        $this->management->expects($this->never())->method('refund');
        $this->orders->expects($this->once())->method('save')->with($order);

        $this->sync->sync($this->payment, ['status' => 'refunded', 'refunded_amount' => 100.0]);
    }

    public function testRepeatedWebhookDoesNotRepeatTheNoCreditmemoNote(): void
    {
        $order = $this->order(Order::STATE_PROCESSING, [], false);
        $this->history->append((new \Magento\Framework\DataObject())->setData(
            'comment',
            (string)__('Amwal refunded %1 but no credit memo can be created automatically. Please review.', 100.0)
        ));
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $this->orders->expects($this->never())->method('save');

        $this->sync->sync($this->payment, ['status' => 'refunded', 'refunded_amount' => 100.0]);
    }

    public function testCreditMemoFailureIsReportedSoTheWebhookIsRetried(): void
    {
        $this->order();
        $this->memo();
        $this->management->method('refund')->willThrowException(new \RuntimeException('db'));

        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        $this->sync->sync($this->payment, ['status' => 'refunded', 'refunded_amount' => 100.0]);
    }

    public function testLockHeldElsewhereReturnsFalseWithoutTouchingTheOrder(): void
    {
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->method('lock')->willReturn(false);
        $sync = new RefundSynchronizer(
            $this->orders,
            $this->factory,
            $this->management,
            $this->createMock(CreditmemoSender::class),
            $locks,
            $this->paymentResource,
            $this->createMock(Log::class)
        );
        $this->orders->expects($this->never())->method('get');

        $this->assertFalse($sync->sync($this->payment, ['status' => 'refunded', 'refunded_amount' => 100.0]));
    }

    public function testLockIsReleasedEvenWhenTheRefundFails(): void
    {
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->method('lock')->willReturn(true);
        $locks->expects($this->once())->method('unlock')->with(RefundSynchronizer::lockName(901));
        $sync = new RefundSynchronizer(
            $this->orders,
            $this->factory,
            $this->management,
            $this->createMock(CreditmemoSender::class),
            $locks,
            $this->paymentResource,
            $this->createMock(Log::class)
        );
        $this->order();
        $this->memo();
        $this->management->method('refund')->willThrowException(new \RuntimeException('db'));

        try {
            $sync->sync($this->payment, ['status' => 'refunded', 'refunded_amount' => 100.0]);
        } catch (\Throwable) {
        }
    }

    public function testNothingToDoWithoutAnOrderOrAnAmount(): void
    {
        $this->orders->expects($this->never())->method('get');
        $this->assertTrue($this->sync->sync($this->payment, ['status' => 'success']));

        $this->payment->setData('order_id', null);
        $this->assertTrue($this->sync->sync($this->payment, ['status' => 'refunded']));
    }
}
