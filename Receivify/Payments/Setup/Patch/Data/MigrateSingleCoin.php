<?php
/**
 * Receivify for Magento 2 — 1.2.0 settings migration.
 *
 * Before 1.2.0 the module had ONE "Settlement coin" (`asset`). 1.2.0 adds a
 * coin picker ("Coins" = choose, the default for new installs). An existing
 * install must not change behaviour on upgrade, so for every scope where the
 * module was already configured (an API key or a coin saved) and no coin mode
 * is set yet, this writes `coin_mode = fixed` — the old single coin keeps
 * working as "Fixed coin" — and pre-fills "Accepted coins" with that coin plus
 * the defaults, so switching to the picker is one click.
 *
 * A fresh install has no such rows: nothing is written and config.xml's
 * defaults apply (choose, with the default coin set).
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Receivify\Payments\Model\Coins;

class MigrateSingleCoin implements DataPatchInterface
{
    private const PREFIX = 'payment/receivify_payments/';

    /** @var ModuleDataSetupInterface */
    private $setup;

    /** @var Coins */
    private $coins;

    public function __construct(ModuleDataSetupInterface $setup, Coins $coins)
    {
        $this->setup = $setup;
        $this->coins = $coins;
    }

    public function apply()
    {
        $conn = $this->setup->getConnection();
        $table = $this->setup->getTable('core_config_data');
        $rows = $conn->fetchAll(
            $conn->select()
                ->from($table, ['scope', 'scope_id', 'path', 'value'])
                ->where('path IN (?)', [self::PREFIX . 'api_key', self::PREFIX . 'asset', self::PREFIX . 'coin_mode'])
        );

        $scopes = [];
        foreach ($rows as $r) {
            $key = $r['scope'] . ':' . $r['scope_id'];
            $scopes[$key]['scope'] = (string) $r['scope'];
            $scopes[$key]['scope_id'] = (int) $r['scope_id'];
            $scopes[$key][substr((string) $r['path'], strlen(self::PREFIX))] = (string) $r['value'];
        }

        foreach ($scopes as $s) {
            if (isset($s['coin_mode'])) {
                continue;   // already set (a re-run, or saved by hand)
            }
            if (!isset($s['asset']) && $s['scope'] !== 'default') {
                continue;   // a website with only a key inherits the default scope's mode
            }
            $asset = isset($s['asset']) && $this->coins->has(strtolower($s['asset'])) ? strtolower($s['asset']) : 'btc';
            $enabled = $this->coins->sanitize(array_merge([$asset], Coins::DEFAULTS));
            foreach (['coin_mode' => 'fixed', 'asset' => $asset, 'assets_enabled' => implode(',', $enabled)] as $field => $value) {
                $conn->insertOnDuplicate($table, [
                    'scope' => $s['scope'],
                    'scope_id' => $s['scope_id'],
                    'path' => self::PREFIX . $field,
                    'value' => $value,
                ], ['value']);
            }
        }
        return $this;
    }

    public static function getDependencies()
    {
        return [];
    }

    public function getAliases()
    {
        return [];
    }
}
