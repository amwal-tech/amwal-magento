<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit;

use PHPUnit\Framework\MockObject\MockObject;

/**
 * Mocks for Magento classes whose getters and setters are magic (__call) or only exist on an interface.
 * PHPUnit 12 removed addMethods(), so a small subclass that declares those methods is generated instead.
 */
trait MagicMocks
{
    /**
     * @param class-string $type   class or interface to mock
     * @param string[]     $magic  methods that do not exist on $type and must be added
     * @param string[]     $real   methods of $type to replace; the rest keep their real code
     */
    private function mockWithMagic(string $type, array $magic, array $real = []): MockObject
    {
        $name = 'Magic_' . md5($type . '|' . implode(',', $magic));
        $fqcn = __NAMESPACE__ . '\\Generated\\' . $name;
        if (!class_exists($fqcn, false)) {
            $body = '';
            foreach ($magic as $method) {
                $body .= 'public function ' . $method . '(...$args) { return null; } ';
            }
            $header = interface_exists($type) ? 'abstract class ' . $name . ' implements \\' . $type
                : 'class ' . $name . ' extends \\' . $type;
            eval('namespace ' . __NAMESPACE__ . '\\Generated; ' . $header . ' { ' . $body . '}');
        }

        if (interface_exists($type)) {
            return $this->createMock($fqcn);
        }

        return $this->getMockBuilder($fqcn)
            ->disableOriginalConstructor()
            ->onlyMethods(array_merge($real, $magic))
            ->getMock();
    }
}
