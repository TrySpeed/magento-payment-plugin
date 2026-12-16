<?php
declare(strict_types=1);

namespace Tryspeed\BitcoinPayment\Model\Config;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Reads the Speed live keys.
 *
 * Keys are now saved to payment/speedBitcoinPayment/<field>. Older plugin versions
 * saved them to payment/speedBitcoinPayment/live/<field>. The MigrateLegacyLiveKeys data
 * patch copies those rows to the current path at their original scopes, so scope
 * inheritance resolves correctly; the legacy path remains only as a last-resort fallback.
 */
class LiveKeys
{
    public const PUBLISHABLE_KEY = 'speed_live_pk';
    public const SIGNING_SECRET = 'speed_live_sk';

    private const PATH_PREFIX = 'payment/speedBitcoinPayment/';
    private const LEGACY_PATH_PREFIX = 'payment/speedBitcoinPayment/live/';

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param string $field One of the class constants, e.g. LiveKeys::PUBLISHABLE_KEY
     * @param string $scopeType
     * @param null|int|string $scopeCode
     * @return string|null
     */
    public static function get(
        ScopeConfigInterface $scopeConfig,
        string $field,
        string $scopeType = ScopeInterface::SCOPE_STORE,
        $scopeCode = null,
        ?EncryptorInterface $encryptor = null
    ): ?string {
        $value = $scopeConfig->getValue(self::path($field), $scopeType, $scopeCode);
        if (self::isEmpty($value)) {
            $value = $scopeConfig->getValue(self::legacyPath($field), $scopeType, $scopeCode);
        }

        if (self::isEmpty($value)) {
            return null;
        }

        $value = self::decryptIfNeeded(trim((string)$value), $encryptor);

        return self::isEmpty($value) ? null : trim($value);
    }

    /**
     * Values are stored encrypted (Magento "<keyVersion>:<cryptVersion>:<data>" format).
     * Plain-text values saved by older plugin versions are returned unchanged.
     *
     * @param string $value
     * @param EncryptorInterface|null $encryptor
     * @return string
     */
    public static function decryptIfNeeded(string $value, ?EncryptorInterface $encryptor = null): string
    {
        if (!self::isEncrypted($value)) {
            return $value;
        }
        if ($encryptor === null) {
            $encryptor = ObjectManager::getInstance()->get(EncryptorInterface::class);
        }

        // Loop (bounded) to recover values that were accidentally encrypted twice.
        for ($i = 0; $i < 3 && self::isEncrypted($value); $i++) {
            $decrypted = trim((string)$encryptor->decrypt($value));
            if ($decrypted === '') {
                break;
            }
            $value = $decrypted;
        }

        return $value;
    }

    /**
     * @param string $value
     * @return bool
     */
    public static function isEncrypted(string $value): bool
    {
        return (bool)preg_match('/^\d+:\d+:/', $value);
    }

    /**
     * Current config path for a field.
     *
     * @param string $field
     * @return string
     */
    public static function path(string $field): string
    {
        return self::PATH_PREFIX . $field;
    }

    /**
     * Legacy (pre test-mode removal) config path for a field.
     *
     * @param string $field
     * @return string
     */
    public static function legacyPath(string $field): string
    {
        return self::LEGACY_PATH_PREFIX . $field;
    }

    /**
     * @param mixed $value
     * @return bool
     */
    public static function isEmpty($value): bool
    {
        return $value === null || trim((string)$value) === '';
    }
}
