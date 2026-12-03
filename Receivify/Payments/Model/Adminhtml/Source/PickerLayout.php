<?php
/**
 * Receivify for Magento 2 — "Picker layout": cards in a grid (default), one card
 * per row, or a compact dropdown.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Model\Adminhtml\Source;

use Magento\Framework\Data\OptionSourceInterface;

class PickerLayout implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'grid', 'label' => __('Grid of cards (default)')],
            ['value' => 'list', 'label' => __('List, one coin per row')],
            ['value' => 'compact', 'label' => __('Dropdown (compact)')],
        ];
    }
}
