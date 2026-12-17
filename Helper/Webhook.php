<?php

namespace Tryspeed\BitcoinPayment\Helper;

use Tryspeed\BitcoinPayment\Exception\WebhookException;

class Webhook
{
    public const SECRET_PREFIX = "wsec_";

    /**
     * Maximum allowed clock difference (seconds) between the webhook timestamp and now.
     * Requests outside this window are rejected to prevent replay of captured webhooks.
     */
    public const TIMESTAMP_TOLERANCE = 300;

    private $secret;
    protected $logger;

    public function __construct(
        \Tryspeed\BitcoinPayment\Logger\WebhooksLogger $logger
    ) {
        $this->logger = $logger;
    }

    /**
     * Verify a signed webhook and return the decoded payload.
     *
     * @param string $payload
     * @param array $headers
     * @param string|null $secret
     * @return array
     * @throws WebhookException
     */
    public function verify($payload, $headers, $secret)
    {
        if (!is_string($secret) || trim($secret) === '') {
            $this->logger->error("Webhook rejected: signing secret is not configured");
            throw new WebhookException("Webhook signing secret is not configured", 401);
        }

        $secret = trim($secret);
        if (substr($secret, 0, strlen(self::SECRET_PREFIX)) === self::SECRET_PREFIX) {
            $secret = substr($secret, strlen(self::SECRET_PREFIX));
        }

        $decoded = base64_decode($secret, true);
        if ($decoded === false || $decoded === '') {
            $this->logger->error("Webhook rejected: signing secret is invalid");
            throw new WebhookException("Webhook signing secret is invalid", 401);
        }
        $this->secret = $decoded;

        $msgId = $headers['webhook-id'] ?? null;
        $msgTimestamp = $headers['webhook-timestamp'] ?? null;
        $msgSignature = $headers['webhook-signature'] ?? null;

        // Request::getHeader() returns false (not null) for missing headers.
        if (!is_string($msgId) || $msgId === ''
            || !is_string($msgTimestamp) || $msgTimestamp === ''
            || !is_string($msgSignature) || $msgSignature === ''
        ) {
            $this->logger->error("WEBHOOK Headers Not Sent");
            throw new WebhookException("Missing required headers", 401);
        }

        if (!is_string($payload)) {
            throw new WebhookException("Invalid payload", 400);
        }

        $this->assertTimestampFresh($msgTimestamp);

        $expectedSignature = explode(',', $this->sign($msgId, $msgTimestamp, $payload), 2)[1];

        // The header may carry several space-separated "version,signature" pairs (key rotation).
        foreach (preg_split('/\s+/', trim($msgSignature)) as $versionedSignature) {
            $parts = explode(',', $versionedSignature, 2);
            if (count($parts) !== 2 || $parts[0] !== 'v1') {
                continue;
            }
            if (hash_equals($expectedSignature, $parts[1])) {
                $data = json_decode($payload, true);
                if (!is_array($data)) {
                    throw new WebhookException("Invalid JSON payload", 400);
                }
                return $data;
            }
        }

        $this->logger->error("Webhook Signature not matching");
        throw new WebhookException("No matching signature found", 401);
    }

    /**
     * @param string $msgId
     * @param string $timestamp
     * @param string $payload
     * @return string
     * @throws WebhookException
     */
    public function sign($msgId, $timestamp, $payload)
    {
        if (!is_string($timestamp) || !ctype_digit($timestamp)) {
            throw new WebhookException("Invalid timestamp", 401);
        }
        $toSign = "{$msgId}.{$timestamp}.{$payload}";
        $hex_hash = hash_hmac('sha256', $toSign, $this->secret);
        $signature = base64_encode(pack('H*', $hex_hash));
        return "v1,{$signature}";
    }

    /**
     * @param string $timestamp
     * @throws WebhookException
     */
    private function assertTimestampFresh($timestamp)
    {
        if (!ctype_digit($timestamp)) {
            throw new WebhookException("Invalid timestamp", 401);
        }
        if (abs(time() - (int)$timestamp) > self::TIMESTAMP_TOLERANCE) {
            $this->logger->warning("Webhook rejected: timestamp outside tolerance window");
            throw new WebhookException("Message timestamp too old or too new", 401);
        }
    }
}
