<?php
declare(strict_types=1);

/**
 * Unit test bootstrap. V1 and V2 share the Amwal\Payments namespace, so V2 is registered first to
 * make sure the classes under test come from this module and not from vendor/amwal/payments.
 */
$root = dirname(__DIR__, 5);
require $root . '/vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'Amwal\\Payments\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = dirname(__DIR__, 2) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
}, true, true);

// Magento generates factories at runtime; unit tests need a stand-in.
if (!class_exists(\Amwal\Payments\Model\PaymentFactory::class)) {
    eval('namespace Amwal\Payments\Model; class PaymentFactory { public function create(array $data = []) { return (new \ReflectionClass(Payment::class))->newInstanceWithoutConstructor(); } }');
}

if (!class_exists(\Magento\Payment\Gateway\Validator\ResultInterfaceFactory::class)) {
    eval('namespace Magento\Payment\Gateway\Validator; class ResultInterfaceFactory { public function create(array $data = []) {} }');
}
