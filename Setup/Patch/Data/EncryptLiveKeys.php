<?php
declare(strict_types=1);

namespace Tryspeed\BitcoinPayment\Setup\Patch\Data;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Tryspeed\BitcoinPayment\Model\Config\LiveKeys;

/**
 * Encrypts Speed API keys that older plugin versions stored in plain text
 * in core_config_data (current and legacy paths, all scopes).
 */
class EncryptLiveKeys implements DataPatchInterface
{
    private $moduleDataSetup;
    private $encryptor;

    public function __construct(
        ModuleDataSetupInterface $moduleDataSetup,
        EncryptorInterface $encryptor
    ) {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->encryptor = $encryptor;
    }

    /**
     * @inheritdoc
     */
    public function apply()
    {
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable('core_config_data');

        $paths = [];
        foreach ([LiveKeys::PUBLISHABLE_KEY, LiveKeys::SIGNING_SECRET] as $field) {
            $paths[] = LiveKeys::path($field);
            $paths[] = LiveKeys::legacyPath($field);
        }

        $rows = $connection->fetchAll(
            $connection->select()
                ->from($table, ['config_id', 'value'])
                ->where('path IN (?)', $paths)
        );

        foreach ($rows as $row) {
            $value = trim((string)$row['value']);
            if ($value === '' || LiveKeys::isEncrypted($value)) {
                continue;
            }
            $connection->update(
                $table,
                ['value' => $this->encryptor->encrypt($value)],
                ['config_id = ?' => (int)$row['config_id']]
            );
        }

        return $this;
    }

    /**
     * @inheritdoc
     */
    public static function getDependencies()
    {
        return [];
    }

    /**
     * @inheritdoc
     */
    public function getAliases()
    {
        return [];
    }
}
