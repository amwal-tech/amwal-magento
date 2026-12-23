<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Controller\Payment;

use Amwal\Payments\Test\Unit\MagicMocks;
use Amwal\Payments\Controller\Payment\Complete;
use Amwal\Payments\Model\Order\FinalizeResult;
use Amwal\Payments\Model\Order\PaymentFinalizer;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Asset\Repository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CompleteTest extends TestCase
{
    use MagicMocks;

    private RequestInterface&MockObject $request;
    private PaymentFinalizer&MockObject $finalizer;
    private Redirect&MockObject $redirect;
    private Raw&MockObject $raw;
    private ManagerInterface&MockObject $messages;
    private Complete $controller;

    protected function setUp(): void
    {
        $this->request = $this->createMock(RequestInterface::class);
        $this->finalizer = $this->createMock(PaymentFinalizer::class);

        $this->redirect = $this->createMock(Redirect::class);
        $this->redirect->method('setPath')->willReturnSelf();
        $redirects = $this->createMock(RedirectFactory::class);
        $redirects->method('create')->willReturn($this->redirect);

        $this->raw = $this->createMock(Raw::class);
        $this->raw->method('setContents')->willReturnSelf();
        $raws = $this->createMock(RawFactory::class);
        $raws->method('create')->willReturn($this->raw);

        $url = $this->createMock(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(fn(string $path) => 'https://shop.test/' . $path);
        $assets = $this->createMock(Repository::class);
        $assets->method('getUrl')->willReturn('https://shop.test/static/breakout.js');

        $setters = ['setLastQuoteId', 'setLastSuccessQuoteId', 'setLastOrderId', 'setLastRealOrderId', 'setLastOrderStatus'];
        $session = $this->mockWithMagic(CheckoutSession::class, $setters);
        foreach ($setters as $setter) {
            $session->method($setter)->willReturnSelf();
        }

        $this->controller = new Complete(
            $this->request,
            $this->finalizer,
            $session,
            $redirects,
            $raws,
            $url,
            $assets,
            $this->createMock(ManagerInterface::class)
        );
    }

    /**
     * @param array<string, string> $params
     */
    private function params(array $params): void
    {
        $this->request->method('getParam')->willReturnCallback(fn(string $key) => $params[$key] ?? null);
    }

    public function testRedirectModeRedirects(): void
    {
        $this->params(['reference' => 'bad']);
        $this->redirect->expects($this->once())->method('setPath')->with('checkout/cart');
        $this->raw->expects($this->never())->method('setContents');

        $this->assertSame($this->redirect, $this->controller->execute());
    }

    public function testModalModeWithoutAPaymentOnlyAsksToCloseThePopUp(): void
    {
        // The shopper pressed Close on Amwal's page: stay on the page they came from, not an empty cart.
        $this->params(['reference' => 'bad', 'mode' => 'modal']);
        $this->redirect->expects($this->never())->method('setPath');
        $this->raw->expects($this->once())->method('setContents')->with($this->callback(
            fn(string $html) => str_contains($html, 'data-close')
                && !str_contains($html, 'checkout/cart')
                && str_contains($html, 'src="https://shop.test/static/breakout.js"')
                && !str_contains($html, '<script>')
        ));

        $this->assertSame($this->raw, $this->controller->execute());
    }

    public function testModalModeCannotBeUsedToRedirectToAnotherSite(): void
    {
        $this->params(['reference' => 'bad', 'mode' => 'modal', 'url' => 'https://evil.test', 'return' => 'https://evil.test']);
        $this->raw->expects($this->once())->method('setContents')->with($this->callback(
            fn(string $html) => !str_contains($html, 'evil.test')
        ));

        $this->controller->execute();
    }

    public function testPaidGoesToTheSuccessPage(): void
    {
        $order = $this->createMock(\Magento\Sales\Api\Data\OrderInterface::class);
        $this->finalizer->method('finalize')->willReturn(FinalizeResult::paid($order));
        $this->params(['reference' => 'ref_abcdefghij', 'transaction_id' => 'txn_1234567890']);
        $this->redirect->expects($this->once())->method('setPath')->with('checkout/onepage/success');

        $this->controller->execute();
    }

    public function testModalModeSendsTheTopWindowToThisPageSoTheSessionIsSetThere(): void
    {
        // The iframe has no store session cookie, so finalizing happens in the top window instead.
        $this->finalizer->expects($this->never())->method('finalize');
        $this->params(['reference' => 'ref_abcdefghij', 'transaction_id' => 'txn_1234567890', 'mode' => 'modal']);
        $this->raw->expects($this->once())->method('setContents')->with($this->stringContains(
            'data-url="https://shop.test/amwal/payment/complete"'
        ));

        $this->controller->execute();
    }
}
