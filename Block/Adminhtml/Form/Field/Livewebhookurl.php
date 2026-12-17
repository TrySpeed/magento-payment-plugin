<?php

namespace Tryspeed\BitcoinPayment\Block\Adminhtml\Form\Field;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Livewebhookurl extends Field
{
    protected $storeManager;

    public function __construct(
        Context $context,
        StoreManagerInterface $storeManager,
        array $data = []
    ) {
        $this->storeManager = $storeManager;
        parent::__construct($context, $data);
    }

    /**
     * @inheritDoc
     */
    protected function _renderScopeLabel(AbstractElement $element): string
    {
        // Return empty label
        return '';
    }

    /**
     * @inheritDoc
     *
     * @throws LocalizedException
     */
    protected function _getElementHtml(AbstractElement $element): string
    {
        $store = $this->storeManager->getStore();
        $storeUrl = $store->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_WEB);
        $webhookUrl = $this->escapeHtmlAttr($storeUrl . 'tryspeed/webhook');

        // Read by view/adminhtml/web/js/speed-system.js (statement descriptor default and logo option).
        $storeName = $this->escapeHtmlAttr((string)$store->getName());
        $logoImg = $this->escapeHtmlAttr($this->getViewFileUrl('Tryspeed_BitcoinPayment::images/Logo.png'));

        $title = $this->escapeHtml(__('Copy URL'));
        $html = <<<TEXT
            <input
                type="text"
                title="webhook url" id="speed_live_webhook_url"
                class="input-text admin__control-text" value="{$webhookUrl}" readonly>
                <button
                    type="button"
                    title="{$title}"
                    class="button"
                    onclick="copyLiveSpeedWebhookUrl()">
                    <span>{$title}</span>
                </button>
                <div class="webhook-live-url-success d-none">Copied!</div>
                <input type="hidden" id="store_name" value="{$storeName}">
                <input type="hidden" id="logo_img" value="{$logoImg}">
            TEXT;
        // @codingStandardsIgnoreEnd
        return $html;
    }
}
