<?php
declare(strict_types=1);

namespace Tryspeed\BitcoinPayment\Model\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Store\Model\ScopeInterface;
use Tryspeed\BitcoinPayment\Model\Config\LiveKeys;

/**
 * Backend model for the live key fields.
 *
 * Values are encrypted at rest and shown decrypted in the admin form (the
 * "Test Connection" button reads them from the form).
 *
 * This deliberately extends Value and NOT Magento's Encrypted backend: Encrypted
 * implements ProcessorInterface, for which the admin config form skips _afterLoad(),
 * so the form would show the raw encrypted string.
 *
 * On load: decrypt; if nothing is saved at the current path, show the value from
 * the legacy payment/speedBitcoinPayment/live/* path.
 *
 * On save: encrypt (never twice) and remove the legacy row for the same scope so it
 * can no longer reappear as a fallback (e.g. after the merchant clears the field).
 */
class LiveKey extends Value
{
    /**
     * @var EncryptorInterface
     */
    private $encryptor;

    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        EncryptorInterface $encryptor,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        $this->encryptor = $encryptor;
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /**
     * @inheritdoc
     */
    protected function _afterLoad()
    {
        $value = trim((string)$this->getValue());

        if (LiveKeys::isEmpty($value)) {
            $legacyValue = $this->_config->getValue(
                $this->getLegacyPath(),
                $this->getFormScopeType(),
                $this->getFormScopeCode()
            );
            $value = LiveKeys::isEmpty($legacyValue) ? '' : trim((string)$legacyValue);
        }

        if ($value !== '') {
            $this->setValue(LiveKeys::decryptIfNeeded($value, $this->encryptor));
        }

        return parent::_afterLoad();
    }

    /**
     * @inheritdoc
     */
    public function beforeSave()
    {
        $value = trim((string)$this->getValue());

        // Encrypt plain keys. A value that is already encrypted (e.g. submitted from a
        // form rendered by an earlier buggy version) is stored as-is, never encrypted twice.
        if ($value !== '' && !LiveKeys::isEncrypted($value)) {
            $value = $this->encryptor->encrypt($value);
        }
        $this->setValue($value);

        return parent::beforeSave();
    }

    /**
     * @inheritdoc
     */
    public function afterSave()
    {
        $connection = $this->getResource()->getConnection();
        $connection->delete(
            $this->getResource()->getMainTable(),
            [
                'path = ?' => $this->getLegacyPath(),
                'scope = ?' => $this->getScope() ?: ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
                'scope_id = ?' => (int)$this->getScopeId(),
            ]
        );

        return parent::afterSave();
    }

    /**
     * @return string
     */
    private function getLegacyPath(): string
    {
        $field = substr((string)$this->getPath(), strrpos((string)$this->getPath(), '/') + 1);

        return LiveKeys::legacyPath($field);
    }

    /**
     * Scope type of the admin config form being rendered.
     *
     * @return string
     */
    private function getFormScopeType(): string
    {
        if ($this->getStore()) {
            return ScopeInterface::SCOPE_STORE;
        }
        if ($this->getWebsite()) {
            return ScopeInterface::SCOPE_WEBSITE;
        }

        return ScopeConfigInterface::SCOPE_TYPE_DEFAULT;
    }

    /**
     * Scope code of the admin config form being rendered.
     *
     * @return string|null
     */
    private function getFormScopeCode(): ?string
    {
        if ($this->getStore()) {
            return (string)$this->getStore();
        }
        if ($this->getWebsite()) {
            return (string)$this->getWebsite();
        }

        return null;
    }
}
