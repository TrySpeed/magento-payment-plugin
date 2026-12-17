<?php

namespace Tryspeed\BitcoinPayment\Controller\Payment;

use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\StoreManagerInterface;

class Index extends \Magento\Framework\App\Action\Action
{
    /** Payment additional_information key: Unix time the latest Speed payment page expires. */
    const PAGE_EXPIRES_AT_KEY = 'speed_page_expires_at';

    protected $resultJsonFactory;
    protected $scopeConfig;
    protected $storeManager;
    protected $checkoutSession;
    protected $webhooksLogger;
    protected $paymentRepository;

    public function __construct(
        Context $context,
        \Magento\Framework\Controller\Result\JsonFactory $resultJsonFactory,
        ScopeConfigInterface $scopeConfig,
        \Magento\Checkout\Model\Session $checkoutSession,
        StoreManagerInterface $storeManager,
        \Tryspeed\BitcoinPayment\Logger\WebhooksLogger $webhooksLogger,
        \Magento\Sales\Api\OrderPaymentRepositoryInterface $paymentRepository
    ) {
        $this->resultJsonFactory = $resultJsonFactory;
        $this->scopeConfig = $scopeConfig;
        $this->checkoutSession = $checkoutSession;
        $this->storeManager = $storeManager;
        $this->webhooksLogger = $webhooksLogger;
        $this->paymentRepository = $paymentRepository;
        parent::__construct($context);
    }
    public function execute()
    {
        $order = $this->checkoutSession->getLastRealOrder();
        $response = $this->resultJsonFactory->create();

        if (!$order || !$order->getEntityId()) {
            $this->webhooksLogger->error('No valid order found in session');
            return $response->setData(['error' => true, 'message' => 'Unable to initiate payment.']);
        }

        // Only create a payment page for an unpaid Speed order.
        $payment = $order->getPayment();
        if (!$payment || $payment->getMethod() !== 'speedBitcoinPayment') {
            $this->webhooksLogger->error('Payment page refused: order does not use Speed', ['order_id' => $order->getEntityId()]);
            return $response->setData(['error' => true, 'message' => 'Unable to initiate payment.']);
        }
        $payableStates = [\Magento\Sales\Model\Order::STATE_NEW, \Magento\Sales\Model\Order::STATE_PENDING_PAYMENT];
        if (!in_array($order->getState(), $payableStates, true) || $order->hasInvoices()) {
            $this->webhooksLogger->error('Payment page refused: order is not payable', ['order_id' => $order->getEntityId(), 'state' => $order->getState()]);
            return $response->setData(['error' => true, 'message' => 'This order can no longer be paid.']);
        }

        // Amount and currency are always taken from the order, never from the request.
        $amount = round((float)$order->getBaseGrandTotal(), 2);
        $currency = (string)$order->getBaseCurrencyCode();
        if ($amount <= 0 || $currency === '') {
            $this->webhooksLogger->error('Payment page refused: invalid order total', ['order_id' => $order->getEntityId()]);
            return $response->setData(['error' => true, 'message' => 'Unable to initiate payment.']);
        }

        $orderId = (int)$order->getEntityId();
        $protectCode = $order->getProtectCode();

        $success_url = $this->storeManager->getStore()->getUrl('checkout/onepage/success');
        $cancel_url = $this->storeManager->getStore()->getUrl(
            'tryspeed/payment/cancel',
            [
                '_secure' => true,
                '_query' => [
                    'order_id' => $orderId,
                    'protected_code' => $protectCode
                ]
            ]
        );
        $key = \Tryspeed\BitcoinPayment\Model\Config\LiveKeys::get(
            $this->scopeConfig,
            \Tryspeed\BitcoinPayment\Model\Config\LiveKeys::PUBLISHABLE_KEY
        );

        $statement_descriptor = $this->scopeConfig->getValue('payment/speedBitcoinPayment/descriptor', \Magento\Store\Model\ScopeInterface::SCOPE_STORE);
        if ($statement_descriptor == '') {
            $statement_descriptor = 'Payment to Speed Magento2';
        }

        $payment_description = $this->scopeConfig->getValue('payment/speedBitcoinPayment/payment_description', \Magento\Store\Model\ScopeInterface::SCOPE_STORE);
        $payment_description = trim((string)$payment_description);

        $checkoutTTL = $this->scopeConfig->getValue('payment/speedBitcoinPayment/checkout_ttl', \Magento\Store\Model\ScopeInterface::SCOPE_STORE);

        $params = [
            'currency' => $currency,
            'amount' => $amount,
            'statement_descriptor' => $statement_descriptor,
            'description' => 'Magento2 Store Order Id - ' . $orderId,
            'success_url' => $success_url,
            'cancel_url' => $cancel_url,
            'source' => "Speed Magento2",
            'source_id' => $orderId
        ];

        if ($payment_description != '') {
            $storeName = $order->getStore()->getName();
            if ($storeName == '') {
                $storeName = 'Magento Store';
            }

            $params['title'] = $storeName;
            $params['title_description'] = $payment_description;
        }

        if (is_scalar($checkoutTTL) && ctype_digit((string)$checkoutTTL)) {
            $checkoutTTL = (int)$checkoutTTL;
            if ($checkoutTTL >= 300 && $checkoutTTL <= 86400) {
                $params['ttl'] = $checkoutTTL;
            }
        }

        $url = 'https://api.tryspeed.com/payment-page';
        $encodedData = json_encode($params);
        // Log only non-sensitive fields: cancel_url carries the order's protect code.
        $this->webhooksLogger->info('Payment page request', [
            'order_id' => $orderId,
            'amount' => $amount,
            'currency' => $currency,
            'ttl' => $params['ttl'] ?? null,
        ]);
        $requestedAt = time();
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_POST              => true,
            CURLOPT_POSTFIELDS        => $encodedData,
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

        $curlResponse = curl_exec($curl);
        $curlError = curl_error($curl);
        curl_close($curl);

        if ($curlError || !$curlResponse) {
            $this->webhooksLogger->error('Speed API cURL Error', ['error' => $curlError]);
            return $response->setData(['error' => true, 'message' => 'Unable to initiate payment.']);
        }

        $result = json_decode($curlResponse);
        // Allowlist response fields; never log URLs (they may echo cancel_url) or other tokens.
        $logData = ['order_id' => $orderId];
        if (is_object($result)) {
            foreach (['id', 'object', 'status', 'amount', 'currency'] as $field) {
                if (isset($result->$field) && is_scalar($result->$field)) {
                    $logData[$field] = $result->$field;
                }
            }
        }
        $this->webhooksLogger->info('Payment page response', $logData);

        if (
            is_object($result) && !empty($result->url) && is_string($result->url)
            && stripos($result->url, 'https://') === 0
        ) {
            if (isset($params['ttl'])) {
                $this->storePageExpiry($payment, $requestedAt + $params['ttl'], $orderId);
            }
            $response->setData(['redirect_url' => $result->url . "?source_type=magento2"]);
            return $response;
        }

        $this->webhooksLogger->error('Speed API returned no payment URL', ['order_id' => $orderId]);
        return $response->setData(['error' => true, 'message' => 'Unable to initiate payment.']);
    }

    /**
     * Remember when the payment page expires so auto-cancel waits for this page's own TTL.
     * Keeps the latest expiry if several pages were created for the order. Never blocks the redirect.
     */
    private function storePageExpiry($payment, int $expiresAt, int $orderId): void
    {
        try {
            $current = $payment->getAdditionalInformation(self::PAGE_EXPIRES_AT_KEY);
            if (is_scalar($current) && ctype_digit((string)$current) && (int)$current >= $expiresAt) {
                return;
            }
            $payment->setAdditionalInformation(self::PAGE_EXPIRES_AT_KEY, $expiresAt);
            $this->paymentRepository->save($payment);
        } catch (\Throwable $e) {
            $this->webhooksLogger->error('Unable to store payment page expiry', ['order_id' => $orderId, 'error' => $e->getMessage()]);
        }
    }
}
