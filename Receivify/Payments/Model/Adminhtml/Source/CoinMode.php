<?php
/**
 * Receivify for Magento 2 — "Coins": the customer chooses, or one fixed coin.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Model\Adminhtml\Source;

use Magento\Framework\Data\OptionSourceInterface;

class CoinMode implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'choose', 'label' => __('Customer chooses from the accepted coins (default)')],
            ['value' => 'fixed', 'label' => __('One fixed coin (no choice shown)')],
        ];
    }
}
