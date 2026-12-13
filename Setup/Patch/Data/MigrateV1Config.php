<?php
declare(strict_types=1);

namespace Amwal\Payments\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Upgrades V1 settings in place. Most V1 paths are unchanged in V2 (merchant_id, secret_key,
 * api_url, pay_url, promotion flags, debug_mode), so only renamed values are copied, and only where
 * the V2 path has no value yet:
 *  - webhook/public_key           -> webhook_public_key
 *  - enable_bank_installments     -> installment_widget_enabled
 *  - bank_installments_active     -> payment/amwal_payments_bank_installments/active (the second method)
 *
 * "store_id" is new in V2 and cannot be derived: the merchant must enter it once.
 */
class MigrateV1Config implements DataPatchInterface
{
    private const MAP = [
        'payment/amwal_payments/webhook/public_key' => 'payment/amwal_payments/webhook_public_key',
        'payment/amwal_payments/enable_bank_installments' => 'payment/amwal_payments/installment_widget_enabled',
        'payment/amwal_payments/bank_installments_active' => 'payment/amwal_payments_bank_installments/active',
    ];

    public function __construct(private readonly ModuleDataSetupInterface $setup)
    {
    }

    /**
     * @inheritDoc
     */
    public function apply(): self
    {
        $connection = $this->setup->getConnection();
        $table = $this->setup->getTable('core_config_data');

        foreach (self::MAP as $from => $to) {
            $rows = $connection->fetchAll(
                $connection->select()->from($table)->where('path = ?', $from)
            );

            foreach ($rows as $row) {
                $exists = $connection->fetchOne(
                    $connection->select()->from($table, 'config_id')
                        ->where('path = ?', $to)
                        ->where('scope = ?', $row['scope'])
                        ->where('scope_id = ?', $row['scope_id'])
                );

                if (!$exists && $row['value'] !== null && $row['value'] !== '') {
                    $connection->insert($table, [
                        'scope' => $row['scope'],
                        'scope_id' => $row['scope_id'],
                        'path' => $to,
                        'value' => $row['value'],
                    ]);
                }
            }
        }

        return $this;
    }

    /**
     * @inheritDoc
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @inheritDoc
     */
    public function getAliases(): array
    {
        return [];
    }
}
