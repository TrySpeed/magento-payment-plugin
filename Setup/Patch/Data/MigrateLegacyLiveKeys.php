<?php
declare(strict_types=1);

namespace Tryspeed\BitcoinPayment\Setup\Patch\Data;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Tryspeed\BitcoinPayment\Model\Config\LiveKeys;

/**
 * Copies Speed keys saved by older plugin versions (payment/speedBitcoinPayment/live/<field>)
 * to the current path (payment/speedBitcoinPayment/<field>) at the same scope and scope id.
 *
 * Without this, a current-path value at default scope would be inherited by a website and
 * hide that website's own legacy key. Existing non-empty current-path values are never
 * overwritten. Legacy rows are kept, but EncryptLiveKeys has encrypted them: older plugin
 * versions read these values as plaintext, so a rollback must first restore the legacy
 * credentials to plaintext (re-enter them in admin, or decrypt the rows) before they work.
 */
class MigrateLegacyLiveKeys implements DataPatchInterface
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

        foreach ([LiveKeys::PUBLISHABLE_KEY, LiveKeys::SIGNING_SECRET] as $field) {
            $currentPath = LiveKeys::path($field);

            $legacyRows = $connection->fetchAll(
                $connection->select()
                    ->from($table, ['scope', 'scope_id', 'value'])
                    ->where('path = ?', LiveKeys::legacyPath($field))
            );

            foreach ($legacyRows as $legacy) {
                $value = trim((string)$legacy['value']);
                if ($value === '') {
                    continue;
                }
                if (!LiveKeys::isEncrypted($value)) {
                    $value = $this->encryptor->encrypt($value);
                }

                $current = $connection->fetchRow(
                    $connection->select()
                        ->from($table, ['config_id', 'value'])
                        ->where('scope = ?', $legacy['scope'])
                        ->where('scope_id = ?', (int)$legacy['scope_id'])
                        ->where('path = ?', $currentPath)
                );

                if (!$current) {
                    $connection->insert($table, [
                        'scope' => $legacy['scope'],
                        'scope_id' => (int)$legacy['scope_id'],
                        'path' => $currentPath,
                        'value' => $value,
                    ]);
                } elseif (LiveKeys::isEmpty($current['value'])) {
                    $connection->update(
                        $table,
                        ['value' => $value],
                        ['config_id = ?' => (int)$current['config_id']]
                    );
                }
                // A non-empty current-path value at this scope is an explicit override: keep it.
            }
        }

        return $this;
    }

    /**
     * @inheritdoc
     */
    public static function getDependencies()
    {
        return [EncryptLiveKeys::class];
    }

    /**
     * @inheritdoc
     */
    public function getAliases()
    {
        return [];
    }
}
