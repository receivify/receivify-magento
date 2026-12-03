<?php
/**
 * Receivify for Magento 2 — what an unpaid ending (invoice expired / cancelled)
 * does to the order: cancel it and return the stock (default), or only add a
 * comment and leave it pending for a human.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Model\Adminhtml\Source;

use Magento\Framework\Data\OptionSourceInterface;

class CancelAction implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'cancel', 'label' => __('Cancel the order (default)')],
            ['value' => 'comment', 'label' => __('Add a note only, leave it pending')],
        ];
    }
}
