<?php
/**
 * Copyright © Amwal. All rights reserved.
 */
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Observer;

use Amwal\Payments\Observer\CleanPageCacheOnConfigChange;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CleanPageCacheOnConfigChangeTest extends TestCase
{
    private TypeListInterface&MockObject $types;
    private CleanPageCacheOnConfigChange $observer;

    protected function setUp(): void
    {
        $this->types = $this->createMock(TypeListInterface::class);
        $this->observer = new CleanPageCacheOnConfigChange($this->types);
    }

    /**
     * @param array<int, string> $paths
     */
    private function event(array $paths): Observer
    {
        return new Observer(['event' => new Event(['changed_paths' => $paths])]);
    }

    public function testAnAmwalSettingClearsThePageCache(): void
    {
        $this->types->expects($this->once())->method('cleanType')->with('full_page');

        $this->observer->execute($this->event(['payment/amwal_payments/active', 'payment/amwal_payments/title']));
    }

    public function testOtherPaymentSettingsLeaveThePageCacheAlone(): void
    {
        $this->types->expects($this->never())->method('cleanType');

        $this->observer->execute($this->event(['payment/checkmo/active']));
    }

    public function testNothingChangedLeavesThePageCacheAlone(): void
    {
        $this->types->expects($this->never())->method('cleanType');

        $this->observer->execute($this->event([]));
    }
}
