<?php
/**
 * Receivify for Magento 2 — "Highlight colour" (accent_color) must be empty or #rrggbb.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;
use Receivify\Payments\Model\Appearance;

class AccentColor extends Value
{
    /**
     * @return $this
     * @throws LocalizedException
     */
    public function beforeSave()
    {
        $value = trim((string) $this->getValue());
        if ($value !== '' && Appearance::accent($value) === '') {
            throw new LocalizedException(__(
                '"Highlight colour" is not a colour code: "%1". Type # followed by 6 letters or digits, e.g. #1979c3, or leave it empty for the default.',
                $value
            ));
        }
        $this->setValue($value === '' ? '' : Appearance::accent($value));
        return parent::beforeSave();
    }
}
