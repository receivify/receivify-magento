<?php
/**
 * Receivify for Magento 2 — what "settlement failed" does to the order: hold it
 * (default), add a comment only, or cancel it.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Model\Adminhtml\Source;

use Magento\Framework\Data\OptionSourceInterface;

class FailedAction implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'hold', 'label' => __('Put the order on hold (default)')],
            ['value' => 'comment', 'label' => __('Add a note only')],
            ['value' => 'cancel', 'label' => __('Cancel the order')],
        ];
    }
}
