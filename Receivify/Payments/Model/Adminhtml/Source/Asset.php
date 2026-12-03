<?php
/**
 * Receivify for Magento 2 — the coin options for "Accepted coins" (multiselect)
 * and "Fixed coin" (select).
 *
 * Read from etc/coins.php (generated from Receivify's real ticker list), so the
 * admin screen renders without calling out to the API. Values are Receivify
 * tickers: `<asset>` or `<asset>_<chain>` (see GET /api/v1/tickers).
 *
 * Grouped by category: an option whose `value` is an array renders as an
 * <optgroup> in Magento's select and multiselect elements (Popular first, then
 * Stablecoins, Bitcoin & payments coins, ...). The stored value is unchanged:
 * a comma-separated list of tickers.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Model\Adminhtml\Source;

use Magento\Framework\Data\OptionSourceInterface;
use Receivify\Payments\Model\Coins;

class Asset implements OptionSourceInterface
{
    /** @var Coins */
    private $coins;

    public function __construct(Coins $coins)
    {
        $this->coins = $coins;
    }

    public function toOptionArray(): array
    {
        $all = $this->coins->all();
        $options = [];
        foreach ($this->coins->grouped() as $group => $tickers) {
            $items = [];
            foreach ($tickers as $ticker) {
                $items[] = ['value' => $ticker, 'label' => (string) $all[$ticker]['label']];
            }
            $options[] = [
                'label' => __(Coins::CATEGORIES[$group]) . ' (' . count($items) . ')',
                'value' => $items,
            ];
        }
        return $options;
    }
}
