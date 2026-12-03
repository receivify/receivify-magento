<?php
/**
 * Receivify for Magento 2 — what an informational event does to the order
 * (payment detected / under-payment): add a comment only (default), or put
 * the order on hold so nobody ships it.
 *
 * A held order is released again by a later paid event (OrderUpdater unholds
 * it before invoicing). Never applied to an order that is already paid.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Model\Adminhtml\Source;

use Magento\Framework\Data\OptionSourceInterface;

class HoldAction implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'comment', 'label' => __('Add a note only (default)')],
            ['value' => 'hold', 'label' => __('Put the order on hold')],
        ];
    }
}
