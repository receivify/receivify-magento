<?php
/**
 * Receivify for Magento 2 — the method's `active` value: the "Enabled"
 * setting AND at least one accepted coin with an active payout address.
 *
 * Receivify refuses to invoice a coin without a payout address (409
 * `payout_address_missing`), so with none ready the method is hidden at
 * checkout instead of failing after the order is placed. Payout addresses are
 * set in the Receivify dashboard (never from the store: the API key must not be
 * able to redirect funds); "Test connection" shows which coins are ready.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Model\Config;

use Magento\Payment\Gateway\Config\ValueHandlerInterface;
use Receivify\Payments\Model\Config;

class ActiveValueHandler implements ValueHandlerInterface
{
    /** @var Config */
    private $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /**
     * @param array $subject
     * @param int|null $storeId
     * @return bool
     */
    public function handle(array $subject, $storeId = null)
    {
        if (!$this->config->isActive($storeId)) {
            return false;
        }
        try {
            return (bool) $this->config->getOfferedCoins($storeId);
        } catch (\Exception $e) {
            return false;   // fail safe: never offer a method that cannot invoice
        }
    }
}
