<?php
/**
 * Receivify for Magento 2 — optional debug log, var/log/receivify.log.
 *
 * Off by default ("Debug logging" in the method's settings). When off, debug()
 * does nothing. Context values whose KEY looks secret (key, secret, signature,
 * authorization, token, password) are replaced by "[redacted]" before anything
 * is written, so an API key, a webhook secret or a signature header can never
 * reach the file even if a caller passes one by mistake. Callers log event
 * names, order numbers, invoice ids and outcomes — never request bodies.
 *
 * The underlying logger is a Monolog virtual type with its own file handler,
 * declared in etc/di.xml (ReceivifyDebugMonolog).
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Model;

use Psr\Log\LoggerInterface;

class DebugLogger
{
    /** @var LoggerInterface */
    private $logger;

    /** @var Config */
    private $config;

    public function __construct(LoggerInterface $logger, Config $config)
    {
        $this->logger = $logger;
        $this->config = $config;
    }

    /**
     * @param string $message
     * @param array  $context
     * @param int|string|null $storeId
     */
    public function debug(string $message, array $context = [], $storeId = null): void
    {
        if (!$this->config->isDebug($storeId)) {
            return;
        }
        try {
            $this->logger->debug('Receivify: ' . $message, self::redact($context));
        } catch (\Exception $e) {
            // Logging must never break a checkout or a webhook.
        }
    }

    /** Replace secret-looking values, recursively. Exported for reuse. */
    public static function redact(array $context): array
    {
        $out = [];
        foreach ($context as $k => $v) {
            if (is_string($k) && preg_match('/key|secret|signature|authori[sz]ation|token|password/i', $k)) {
                $out[$k] = '[redacted]';
            } elseif (is_array($v)) {
                $out[$k] = self::redact($v);
            } elseif (is_scalar($v) || $v === null) {
                $out[$k] = $v;
            } else {
                $out[$k] = '[' . gettype($v) . ']';
            }
        }
        return $out;
    }
}
