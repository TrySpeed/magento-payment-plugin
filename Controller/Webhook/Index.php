<?php

namespace Tryspeed\BitcoinPayment\Controller\Webhook;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Service\InvoiceService;
use Magento\Framework\DB\Transaction;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Tryspeed\BitcoinPayment\Helper\Webhook as WebhookHelper;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;

class Index extends Action implements CsrfAwareActionInterface
{
    protected $scopeConfig;
    protected $orderRepository;
    protected $webhookHelper;
    protected $request;
    protected $response;
    protected $invoiceService;
    protected $transaction;
    protected $invoiceSender;
    protected $productMetadata;
    protected $orderSender;
    protected $logger;

    public function __construct(
        Context $context,
        ScopeConfigInterface $scopeConfig,
        \Magento\Framework\App\Request\Http $request,
        \Magento\Framework\App\Response\Http $response,
        WebhookHelper $webhookHelper,
        Order $orderRepository,
        InvoiceService $invoiceService,
        Transaction $transaction,
        InvoiceSender $invoiceSender,
        ProductMetadataInterface $productMetadata,
        OrderSender $orderSender,
        \Tryspeed\BitcoinPayment\Logger\WebhooksLogger $logger
    ) {
        parent::__construct($context);
        $this->scopeConfig = $scopeConfig;
        $this->request = $request;
        $this->response = $response;
        $this->webhookHelper = $webhookHelper;
        $this->orderRepository = $orderRepository;
        $this->invoiceService = $invoiceService;
        $this->transaction = $transaction;
        $this->invoiceSender = $invoiceSender;
        $this->productMetadata = $productMetadata;
        $this->orderSender = $orderSender;
        $this->logger = $logger;
    }

    /**
     * CSRF validation exception
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    /**
     * Main webhook execution
     */
    public function execute()
    {
        try {
            // Trace log for troubleshooting delivery problems: logged before any check.
            // Contains no secrets (only whether the signature headers are present).
            // Debug level: not written by default (the log handler writes INFO and above);
            // change to info() temporarily when diagnosing webhook delivery.
            $this->logger->debug('Webhook request received', [
                'method'         => $this->request->getMethod(),
                'remote_ip'      => $this->request->getClientIp(),
                'user_agent'     => (string)$this->request->getHeader('User-Agent'),
                'content_length' => strlen((string)$this->request->getContent()),
                'has_id'         => $this->request->getHeader('Webhook-Id') !== false,
                'has_timestamp'  => $this->request->getHeader('Webhook-Timestamp') !== false,
                'has_signature'  => $this->request->getHeader('Webhook-Signature') !== false,
                'timestamp_skew' => is_string($this->request->getHeader('Webhook-Timestamp'))
                    ? time() - (int)$this->request->getHeader('Webhook-Timestamp')
                    : null,
            ]);

            if ($this->request->getMethod() !== 'POST') {
                $this->logger->warning('Webhook rejected: method not allowed (405)');
                $this->response->setStatusCode(405); // Method Not Allowed
                return;
            }

            $magentoVersion = $this->productMetadata->getVersion();
            $this->logger->info("Magento Version : " . $magentoVersion);

            $headers = [
                'webhook-id' => $this->request->getHeader('Webhook-Id'),
                'webhook-timestamp' => $this->request->getHeader('Webhook-Timestamp'),
                'webhook-signature' => $this->request->getHeader('Webhook-Signature')
            ];

            $secretkey = \Tryspeed\BitcoinPayment\Model\Config\LiveKeys::get(
                $this->scopeConfig,
                \Tryspeed\BitcoinPayment\Model\Config\LiveKeys::SIGNING_SECRET
            );
            $payload = $this->request->getContent();

            try {
                $data = $this->webhookHelper->verify($payload, $headers, $secretkey);
            } catch (\Tryspeed\BitcoinPayment\Exception\WebhookException $e) {
                $this->logger->error('Webhook verification failed: ' . $e->getMessage());
                $this->response->setStatusCode((int)$e->statusCode ?: 401);
                return;
            }

            $eventType = $data['event_type'] ?? null;
            $checkoutData = $data['data']['object'] ?? null;

            if (!is_string($eventType) || !is_array($checkoutData)) {
                $this->response->setStatusCode(400);
                return;
            }

            // Only handle successful checkout
            if ($eventType !== 'checkout_session.paid') {
                $this->response->setStatusCode(204);
                return;
            }

            $orderId = $checkoutData['source_id'] ?? null;
            if (!is_scalar($orderId) || !ctype_digit((string)$orderId)) {
                $this->response->setStatusCode(400);
                return;
            }
            $orderId = (int)$orderId;

            $order = $this->orderRepository->load($orderId);
            if (!$order || !$order->getId()) {
                $this->response->setStatusCode(404);
                return;
            }

            $this->logger->info("Processing order ID: {$orderId}");

            $orderPayment = $order->getPayment();
            if (!$orderPayment || $orderPayment->getMethod() !== 'speedBitcoinPayment') {
                $this->logger->error("Order ID {$orderId} does not use the Speed payment method; ignoring webhook");
                $this->response->setStatusCode(200);
                return;
            }

            // Already processed (e.g. a retried webhook): acknowledge without changes.
            if ($order->hasInvoices() && !$order->canInvoice()) {
                $this->logger->info("Order ID {$orderId} already invoiced; ignoring duplicate webhook");
                $this->response->setStatusCode(200);
                return;
            }

            $mismatch = $this->getAmountMismatch($order, $checkoutData);
            if ($mismatch !== null) {
                $this->logger->error("Order ID {$orderId} payment mismatch: {$mismatch}");
                $order->addStatusHistoryComment(
                    __('Speed payment NOT accepted: %1. Checkout session: %2. Please review manually.',
                        $mismatch,
                        (string)($checkoutData['id'] ?? 'n/a')
                    )
                );
                if ($order->canHold()) {
                    $order->hold();
                }
                $this->orderRepository->save($order);
                // Acknowledge so Speed does not keep retrying; the order is flagged for review.
                $this->response->setStatusCode(200);
                return;
            }

            // Save payment info
            $payment = $order->getPayment();
            if ($payment) {
                $paymentInfo = $checkoutData['payments'][0] ?? [];

                $payment->setAdditionalInformation('checkout_session_id', $checkoutData['id'] ?? null);
                $payment->setAdditionalInformation('amount', $checkoutData['amount'] ?? null);
                $payment->setAdditionalInformation('currency', $checkoutData['currency'] ?? null);
                $payment->setAdditionalInformation('amount_paid', $checkoutData['amount_paid']  ?? null);

                if (!empty($paymentInfo)) {
                    $payment->setAdditionalInformation('payment_id', $paymentInfo['id'] ?? null);
                    $payment->setAdditionalInformation('target_amount_paid', $paymentInfo['target_amount_paid'] ?? null);
                    $payment->setAdditionalInformation('target_currency', $paymentInfo['target_currency'] ?? null);
                    $payment->setAdditionalInformation('exchange_rate', $paymentInfo['exchange_rate'] ?? null);
                }

                $payment->save();
                if (!$order->getEmailSent()) {
                    $order->setSendEmail(true);
                    $order->setCanSendNewEmailFlag(true);
                    $this->orderSender->send($order);
                    $order->addStatusHistoryComment(__('Order paid, confirmation email sent.'));
                    $this->orderRepository->save($order);
                }
            }

            // Automatically create invoice
            if ($order->canInvoice()) {
                $invoice = $this->invoiceService->prepareInvoice($order);

                if ($invoice && $invoice->getTotalQty()) {
                    $invoice->register();
                    $invoice->getOrder()->setIsInProcess(true);

                    $transaction = $this->transaction
                        ->addObject($invoice)
                        ->addObject($invoice->getOrder());
                    $transaction->save();

                    $this->invoiceSender->send($invoice);
                } else {
                    $this->logger->error("Invoice not created: order has no items or zero quantity");
                }
            } else {
                $this->logger->error("Order ID {$orderId} cannot be invoiced at this time");
            }

            $this->response->setStatusCode(200);
        } catch (\Throwable $e) {
            $this->logger->error('Webhook processing failed: ' . $e->getMessage());
            $this->response->setStatusCode(500);
        }
    }

    /**
     * Compare the paid checkout session against the order.
     *
     * @param Order $order
     * @param array $checkoutData
     * @return string|null Description of the mismatch, or null when amounts match.
     */
    private function getAmountMismatch(Order $order, array $checkoutData): ?string
    {
        $expectedAmount = round((float)$order->getBaseGrandTotal(), 2);
        $expectedCurrency = strtoupper((string)$order->getBaseCurrencyCode());

        $currency = strtoupper((string)($checkoutData['currency'] ?? ''));
        if ($currency === '' || $currency !== $expectedCurrency) {
            return sprintf('currency %s does not match order currency %s', $currency ?: '(none)', $expectedCurrency);
        }

        if (!isset($checkoutData['amount']) || !is_numeric($checkoutData['amount'])) {
            return 'checkout amount missing';
        }
        $amount = round((float)$checkoutData['amount'], 2);
        if (abs($amount - $expectedAmount) > 0.009) {
            return sprintf('checkout amount %s does not match order total %s', $amount, $expectedAmount);
        }

        if (isset($checkoutData['amount_paid'])) {
            if (!is_numeric($checkoutData['amount_paid'])) {
                return 'amount_paid is not numeric';
            }
            // Apply the same rule Speed used to mark the session PAID:
            // amount_paid >= amount - amount * (amount_paid_tolerance / 100). Defaults to 0% (full amount).
            $tolerance = 0.0;
            if (isset($checkoutData['amount_paid_tolerance']) && is_numeric($checkoutData['amount_paid_tolerance'])) {
                $tolerance = min(100.0, max(0.0, (float)$checkoutData['amount_paid_tolerance']));
            }
            $minimumPaid = round($expectedAmount - ($expectedAmount * $tolerance / 100), 2);

            $amountPaid = round((float)$checkoutData['amount_paid'], 2);
            if ($amountPaid <= 0 || $amountPaid + 0.009 < $minimumPaid) {
                return sprintf(
                    'amount paid %s is less than required %s (order total %s, tolerance %s%%)',
                    $amountPaid,
                    $minimumPaid,
                    $expectedAmount,
                    $tolerance
                );
            }
        }

        return null;
    }
}
