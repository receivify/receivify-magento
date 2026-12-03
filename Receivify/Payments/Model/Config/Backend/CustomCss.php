<?php
/**
 * Receivify for Magento 2 — "Custom CSS" is stored cleaned (too long is refused): no `<`, no
 * comments, at most Appearance::MAX_CSS bytes. It is scoped to the picker on
 * output (Appearance::scopeCss).
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;
use Receivify\Payments\Model\Appearance;

class CustomCss extends Value
{
    /**
     * Too long is refused with a plain message rather than silently cut off
     * (which could leave a half rule behind).
     *
     * @return $this
     * @throws LocalizedException
     */
    public function beforeSave()
    {
        $raw = str_replace(["\0", '<'], '', (string) $this->getValue());
        $length = strlen(trim((string) preg_replace('#/\*.*?\*/#s', '', $raw)));
        if ($length > Appearance::MAX_CSS) {
            throw new LocalizedException(__(
                '"Custom CSS" is too long (%1 characters). Keep it to %2 characters or fewer: remove rules you no longer need, or leave it empty.',
                $length,
                Appearance::MAX_CSS
            ));
        }
        $this->setValue(Appearance::cleanCss((string) $this->getValue()));
        return parent::beforeSave();
    }
}
