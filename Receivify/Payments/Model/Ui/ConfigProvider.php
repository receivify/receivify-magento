<?php
/**
 * Receivify for Magento 2 — checkout configuration provider.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Model\Ui;

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Asset\Repository as AssetRepository;
use Receivify\Payments\Model\Coins;
use Receivify\Payments\Model\Config;

class ConfigProvider implements ConfigProviderInterface
{
    /** The payment method code. Referenced from di.xml and system.xml. */
    public const CODE = 'receivify_payments';

    /** Show the search box above this many coins. */
    public const SEARCH_THRESHOLD = 8;

    /** @var Config */
    private $config;

    /** @var UrlInterface */
    private $urlBuilder;

    /** @var AssetRepository */
    private $assetRepo;

    public function __construct(Config $config, UrlInterface $urlBuilder, AssetRepository $assetRepo)
    {
        $this->config = $config;
        $this->urlBuilder = $urlBuilder;
        $this->assetRepo = $assetRepo;
    }

    /**
     * Everything the checkout renderer needs. No secret material is ever placed
     * here — this payload is public to the browser.
     *
     * @return array
     */
    public function getConfig(): array
    {
        if (!$this->config->isActive()) {
            return [];
        }

        // The picker: one card per coin the owner enabled, logos bundled in
        // this module (view/frontend/web/assets). Empty in "One fixed coin"
        // mode: no picker then.
        $cards = $this->config->getCoinMode() === 'fixed' ? [] : $this->cards();

        return [
            'payment' => [
                self::CODE => [
                    'title' => $this->config->getTitle(),
                    // Where the method renderer sends the browser once Magento
                    // has placed the order (with `?coin=<ticker>` appended).
                    'redirectUrl' => $this->urlBuilder->getUrl('receivify/checkout/start', ['_secure' => true]),
                    'instructions' => __(
                        'You will be taken to Receivify to pay. Your order is confirmed once the payment '
                        . 'is confirmed on-chain — nothing ships before then.'
                    )->render(),
                    'coins' => $cards,
                    // The same cards by category, for "Group coins by category".
                    'groups' => $this->config->groupByCategory() ? $this->groups($cards) : [],
                    'legend' => __('Pay with')->render(),
                    // Appearance (Stores → Configuration → Receivify → Appearance).
                    'layout' => $this->config->getPickerLayout(),
                    'showLogos' => $this->config->showLogos(),
                    'showBadges' => $this->config->showBadges(),
                    'accent' => $this->config->getAccentColor(),
                    'customCss' => $this->config->getCustomCss(),
                    'searchThreshold' => self::SEARCH_THRESHOLD,
                    'searchPlaceholder' => __('Search coins')->render(),
                    'noMatch' => __('No coin matches your search.')->render(),
                ],
            ],
        ];
    }

    /** @return array[] id, symbol, name, network, label, logo URL, chain_logo URL|'', group, search */
    private function cards(): array
    {
        $coins = $this->config->coins();
        $all = $coins->all();
        $cards = [];
        foreach ($this->config->getShownCoins() as $ticker) {
            $c = $all[$ticker];
            $cards[] = [
                'id' => $ticker,
                'symbol' => (string) $c['symbol'],
                'name' => (string) $c['name'],
                'network' => (string) $c['network_label'],
                'label' => (string) $c['label'],
                'logo' => $this->assetRepo->getUrl('Receivify_Payments::assets/' . $c['logo']),
                'chain_logo' => $c['chain_logo'] ? $this->assetRepo->getUrl('Receivify_Payments::assets/' . $c['chain_logo']) : '',
                'group' => $coins->groupOf($ticker),
                // What the search box matches against, lowercase.
                'search' => strtolower($c['symbol'] . ' ' . $c['name'] . ' ' . $c['network_label'] . ' ' . $ticker),
            ];
        }
        return $cards;
    }

    /**
     * @param array[] $cards
     * @return array[] each: id, label, coins (cards), in category order
     */
    private function groups(array $cards): array
    {
        $byGroup = [];
        foreach ($cards as $card) {
            $byGroup[$card['group']][] = $card;
        }
        $groups = [];
        foreach (Coins::CATEGORIES as $id => $label) {
            if (!empty($byGroup[$id])) {
                $groups[] = ['id' => $id, 'label' => __($label)->render(), 'coins' => $byGroup[$id]];
            }
        }
        return $groups;
    }
}
