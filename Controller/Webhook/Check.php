<?php

namespace Tryspeed\BitcoinPayment\Controller\Webhook;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Store\Model\StoreManagerInterface;
use Tryspeed\BitcoinPayment\Logger\WebhooksLogger;
use Tryspeed\BitcoinPayment\Model\Config\LiveKeys;

class Check extends Action
{
    private const CACHE_PREFIX = 'tryspeed_webhook_status_';
    private const CACHE_TTL_ACTIVE = 600;   // 10 minutes
    private const CACHE_TTL_INACTIVE = 60;  // 1 minute

    protected $resultJsonFactory;
    protected $scopeConfig;
    protected $storeManager;
    protected $webhooksLogger;
    protected $cache;

    public function __construct(
        Context $context,
        JsonFactory $resultJsonFactory,
        ScopeConfigInterface $scopeConfig,
        StoreManagerInterface $storeManager,
        WebhooksLogger $webhooksLogger,
        CacheInterface $cache
    ) {
        parent::__construct($context);
        $this->resultJsonFactory = $resultJsonFactory;
        $this->scopeConfig       = $scopeConfig;
        $this->storeManager      = $storeManager;
        $this->webhooksLogger    = $webhooksLogger;
        $this->cache             = $cache;
    }

    public function execute()
    {
        $result = $this->resultJsonFactory->create();

        try {
            return $result->setData([
                'success' => true,
                'active'  => $this->getWebhookStatus()
            ]);
        } catch (\Throwable $e) {
            $this->webhooksLogger->error("Webhook status check failed: " . $e->getMessage());

            return $result->setData([
                'success' => false,
                'active'  => false,
                'message' => (string)__('Unable to verify payment method availability.')
            ]);
        }
    }

    /**
     * Returns the cached webhook status, querying the Speed API at most once per TTL.
     * This endpoint is public, so it must not trigger an outbound API call per request.
     *
     * @return bool
     */
    private function getWebhookStatus(): bool
    {
        $key = LiveKeys::get($this->scopeConfig, LiveKeys::PUBLISHABLE_KEY);
        $secret = LiveKeys::get($this->scopeConfig, LiveKeys::SIGNING_SECRET);

        if ($key === null || $secret === null) {
            return false;
        }

        $webhookUrl = $this->getWebhookUrl();

        // Key changes (or a different store URL) produce a new cache entry automatically.
        $cacheKey = self::CACHE_PREFIX . hash('sha256', $key . '|' . $secret . '|' . $webhookUrl);
        $cached = $this->cache->load($cacheKey);
        if ($cached === '1' || $cached === '0') {
            return $cached === '1';
        }

        $active = $this->checkWebhookStatus($key, $secret, $webhookUrl);
        $this->cache->save(
            $active ? '1' : '0',
            $cacheKey,
            [\Magento\Framework\App\Config::CACHE_TAG],
            $active ? self::CACHE_TTL_ACTIVE : self::CACHE_TTL_INACTIVE
        );

        return $active;
    }

    private function getWebhookUrl(): string
    {
        $storeUrl = $this->storeManager->getStore()->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_WEB);

        return $storeUrl . 'tryspeed/webhook';
    }

    private function checkWebhookStatus(string $key, string $secret, string $webhookUrl): bool
    {
        $params = [
            'url'    => $webhookUrl,
            'secret' => $secret
        ];

        // Never log the API key or signing secret.
        $this->webhooksLogger->info('Webhook status check', ['url' => $webhookUrl]);

        $url = 'https://api.tryspeed.com/webhooks/verify-secret';

        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_POST              => true,
            CURLOPT_POSTFIELDS        => json_encode($params),
            CURLOPT_HTTPHEADER        => [
                'Content-Type: application/json',
                'Authorization: Basic ' . base64_encode($key),
                'speed-version: 2022-10-15'
            ],
            CURLOPT_SSL_VERIFYPEER    => true,
            CURLOPT_SSL_VERIFYHOST    => 2,
            CURLOPT_TIMEOUT           => 10,
            CURLOPT_CONNECTTIMEOUT    => 5,
            CURLOPT_FOLLOWLOCATION    => false,
        ]);

        $response = curl_exec($curl);
        $curlError = curl_error($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        $this->webhooksLogger->info('Webhook status check result', ['http_code' => $httpCode]);

        if ($httpCode !== 200 || !$response || $curlError) {
            return false;
        }

        $result = json_decode($response);

        if (isset($result->exists) && $result->exists === true) {
            return isset($result->status) && is_string($result->status)
                && strtolower($result->status) === 'active';
        }

        $this->webhooksLogger->error('Webhook verify: endpoint not found for provided URL/secret');
        return false;
    }
}
