<?php

namespace Tryspeed\BitcoinPayment\Cron;

use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Psr\Log\LoggerInterface;
use Magento\Sales\Model\Order\Config as OrderConfig;

class CancelAbandonedOrders
{
    const XML_ENABLE = 'payment/speedBitcoinPayment/enable_auto_cancel';
    const XML_CANCEL_STATUS = 'payment/speedBitcoinPayment/cancel_order_status';
    const PAYMENT_METHOD = 'speedBitcoinPayment';
    const XML_CHECKOUT_TTL = 'payment/speedBitcoinPayment/checkout_ttl';
    const MIN_MINUTES = 30;
    const WEBHOOK_BUFFER_MINUTES = 10;

    protected $orderCollectionFactory;
    protected $scopeConfig;
    protected $logger;
    protected $orderManagement;
    protected $orderRepository;
    protected $orderConfig;

    public function __construct(
        CollectionFactory $orderCollectionFactory,
        ScopeConfigInterface $scopeConfig,
        LoggerInterface $logger,
        OrderManagementInterface $orderManagement,
        OrderRepositoryInterface $orderRepository,
        OrderConfig $orderConfig
    ) {
        $this->orderCollectionFactory = $orderCollectionFactory;
        $this->scopeConfig = $scopeConfig;
        $this->logger = $logger;
        $this->orderManagement = $orderManagement;
        $this->orderRepository = $orderRepository;
        $this->orderConfig = $orderConfig;
    }

    public function execute(): void
    {

        if (!$this->scopeConfig->isSetFlag(self::XML_ENABLE)) {
            return;
        }

        // Pre-filter with the global minimum; each order is then checked against its own store's TTL.
        $thresholdTime = (new \DateTime())
            ->modify('-' . self::MIN_MINUTES . ' minutes')
            ->format('Y-m-d H:i:s');

        $cancelStatus = $this->scopeConfig->getValue(
            self::XML_CANCEL_STATUS,
            ScopeInterface::SCOPE_STORE
        );

        $validCancelStatuses = $this->orderConfig->getStateStatuses(Order::STATE_CANCELED);

        if (!$cancelStatus || !isset($validCancelStatuses[$cancelStatus])) {
            $this->logger->warning(
                'Configured cancel status does not exist for canceled state: ' . (string) $cancelStatus
            );
            $cancelStatus = Order::STATE_CANCELED;
        }

        $collection = $this->orderCollectionFactory->create();

        $collection->addFieldToFilter('state', Order::STATE_NEW)
            ->addFieldToFilter('created_at', ['lt' => $thresholdTime]);

        $collection->getSelect()->join(
            ['payment' => $collection->getTable('sales_order_payment')],
            'main_table.entity_id = payment.parent_id',
            []
        )->where(
            'payment.method = ?',
            self::PAYMENT_METHOD
        );

        $minutesByStore = [];
        $now = time();

        foreach ($collection as $order) {
            try {
                // Never cancel an order whose Speed payment page may still be payable.
                if ($now < $this->getCancelAfter($order, $minutesByStore)) {
                    continue;
                }

                if (!$order->canCancel()) {
                    $this->logger->warning(
                        'Speed auto-cancel skipped: order cannot be canceled',
                        [
                            'order_id'     => $order->getEntityId(),
                            'increment_id' => $order->getIncrementId(),
                            'state'        => $order->getState(),
                            'status'       => $order->getStatus()
                        ]
                    );
                    continue;
                }

                $this->orderManagement->cancel($order->getEntityId());
                $order = $this->orderRepository->get($order->getEntityId());
                $order->setStatus($cancelStatus);
                $order->addCommentToStatusHistory(
                    __('Order automatically canceled due to unpaid Speed payment.')
                );
                $this->orderRepository->save($order);
            } catch (\Throwable $e) {
                $this->logger->error(
                    'Speed auto-cancel failed for order #' . $order->getIncrementId(),
                    ['exception' => $e]
                );
            }
        }
    }

    /**
     * Unix time after which the order may be auto-canceled.
     *
     * With a stored page expiry: the later of created_at + 30 minutes and expiry + webhook buffer.
     * Without one (orders placed before 2.0.17, or created with no valid TTL, so Speed used its default):
     * falls back to the store's current TTL rule from getWaitMinutes().
     */
    private function getCancelAfter(Order $order, array &$minutesByStore): int
    {
        $createdAt = (new \DateTime((string)$order->getCreatedAt(), new \DateTimeZone('UTC')))->getTimestamp();

        $payment = $order->getPayment();
        $expiresAt = $payment
            ? $payment->getAdditionalInformation(\Tryspeed\BitcoinPayment\Controller\Payment\Index::PAGE_EXPIRES_AT_KEY)
            : null;
        if (is_scalar($expiresAt) && ctype_digit((string)$expiresAt)) {
            return max(
                $createdAt + self::MIN_MINUTES * 60,
                (int)$expiresAt + self::WEBHOOK_BUFFER_MINUTES * 60
            );
        }

        $storeId = (int)$order->getStoreId();
        if (!isset($minutesByStore[$storeId])) {
            $minutesByStore[$storeId] = $this->getWaitMinutes($storeId);
        }

        return $createdAt + $minutesByStore[$storeId] * 60;
    }

    /**
     * Fallback minutes to wait for orders with no stored page expiry.
     *
     * Uses the same store-scoped TTL as payment page creation, with a 30-minute minimum.
     */
    private function getWaitMinutes(int $storeId): int
    {
        $minutes = self::MIN_MINUTES;
        $ttl = $this->scopeConfig->getValue(self::XML_CHECKOUT_TTL, ScopeInterface::SCOPE_STORE, $storeId);
        if (is_scalar($ttl) && ctype_digit((string)$ttl)) {
            $minutes = max($minutes, (int)ceil(((int)$ttl) / 60) + self::WEBHOOK_BUFFER_MINUTES);
        }

        return $minutes;
    }
}
