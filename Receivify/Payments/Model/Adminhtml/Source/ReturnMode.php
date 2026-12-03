<?php
/**
 * Receivify for Magento 2 — "After payment on the Receivify page": go back to
 * the store automatically, or show a "Back to store" button only.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Model\Adminhtml\Source;

use Magento\Framework\Data\OptionSourceInterface;

class ReturnMode implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'auto', 'label' => __('Go back to my store automatically (default)')],
            ['value' => 'button', 'label' => __('Only show a "Back to store" button')],
        ];
    }
}
