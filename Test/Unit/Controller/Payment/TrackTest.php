<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Controller\Payment;

use Amwal\Payments\Controller\Payment\Track;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class TrackTest extends TestCase
{
    private function run_(array $params, int $recent, ?array $expectInsert, int $expectCode): void
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(fn(string $k) => $params[$k] ?? '');

        $db = $this->createMock(AdapterInterface::class);
        $db->method('fetchOne')->willReturn((string)$recent);
        if ($expectInsert === null) {
            $db->expects($this->never())->method('insert');
        } else {
            $db->expects($this->once())->method('insert')->with('amwal_funnel_event', $expectInsert);
        }
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);

        $store = $this->createMock(StoreInterface::class);
        $store->method('getWebsiteId')->willReturn(1);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);

        $raw = $this->createMock(Raw::class);
        $codes = [];
        $raw->method('setHttpResponseCode')->willReturnCallback(
            function (int $code) use ($raw, &$codes) {
                $codes[] = $code;

                return $raw;
            }
        );
        $raws = $this->createMock(RawFactory::class);
        $raws->method('create')->willReturn($raw);

        (new Track($request, $resource, $stores, $raws))->execute();
        $this->assertSame($expectCode, end($codes));
    }

    public function testStoresAllowedEvent(): void
    {
        $this->run_(
            ['event' => 'form_opened', 'entry' => 'cart', 'key' => str_repeat('a', 32)],
            0,
            ['event' => 'form_opened', 'entry' => 'cart', 'variant' => null, 'website_id' => 1, 'session_key' => str_repeat('a', 32)],
            204
        );
    }

    public function testRejectsUnknownEventOrBadKey(): void
    {
        $this->run_(['event' => 'drop_table', 'entry' => 'cart', 'key' => str_repeat('a', 32)], 0, null, 400);
        $this->run_(['event' => 'button_seen', 'entry' => 'cart', 'key' => 'nope'], 0, null, 400);
    }

    public function testRateLimited(): void
    {
        $this->run_(['event' => 'button_seen', 'entry' => 'product', 'key' => str_repeat('b', 32)], 40, null, 429);
    }
}
