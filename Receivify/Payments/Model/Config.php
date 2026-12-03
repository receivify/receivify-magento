<?php
/**
 * Receivify for Magento 2 — typed access to the method's configuration, and the
 * one place that builds a configured SDK client.
 *
 * The API key and both webhook secrets are stored with
 * Magento\Config\Model\Config\Backend\Encrypted, so they must be decrypted on
 * the way out. They are never logged and never leave the server.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;
use Receivify\Payments\Model\Ui\ConfigProvider;

class Config
{
    private const PATH = 'payment/' . ConfigProvider::CODE . '/';

    /** @var ScopeConfigInterface */
    private $scopeConfig;

    /** @var EncryptorInterface */
    private $encryptor;

    /** @var Coins */
    private $coins;

    /** @var CacheInterface */
    private $cache;

    public function __construct(ScopeConfigInterface $scopeConfig, EncryptorInterface $encryptor, Coins $coins, CacheInterface $cache)
    {
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
        $this->coins = $coins;
        $this->cache = $cache;
    }

    public function isActive($storeId = null): bool
    {
        return (bool) $this->value('active', $storeId);
    }

    public function getTitle($storeId = null): string
    {
        return (string) ($this->value('title', $storeId) ?: 'Bitcoin & crypto (Receivify)');
    }

    public function getApiUrl($storeId = null): string
    {
        return rtrim((string) $this->value('api_url', $storeId), '/');
    }

    public function getApiKey($storeId = null): string
    {
        return $this->decrypt((string) $this->value('api_key', $storeId));
    }

    /** The "Fixed coin" ticker (the pre-1.2 "Settlement coin"). */
    public function getAsset($storeId = null): string
    {
        $t = strtolower((string) ($this->value('asset', $storeId) ?: 'btc'));
        return $this->coins->has($t) ? $t : 'btc';
    }

    /** "choose" (customer picks at checkout) or "fixed" (getAsset(), no picker). */
    public function getCoinMode($storeId = null): string
    {
        return $this->value('coin_mode', $storeId) === 'fixed' ? 'fixed' : 'choose';
    }

    /**
     * The tickers a customer may pay with: the fixed coin alone, or the ticked
     * "Accepted coins" (nothing ticked = the defaults). The ONLY list the
     * checkout controller accepts a coin from.
     *
     * @return string[]
     */
    public function getOfferedCoins($storeId = null): array
    {
        $all = $this->coins->all();
        $ready = $this->getPayoutReadySymbols($storeId);
        $out = [];
        foreach ($this->getConfiguredCoins($storeId) as $ticker) {
            // Only coins with an active payout address: Receivify refuses the
            // others (409 payout_address_missing). null = not reported, no gate.
            if ($ready === null || (isset($all[$ticker]) && in_array(strtolower((string) $all[$ticker]['asset']), $ready, true))) {
                $out[] = $ticker;
            }
        }
        return $out;
    }

    /**
     * What the checkout picker shows: getOfferedCoins() minus the coins Fee Guard (opt-in, server side) has
     * hidden for the moment because their network fee is unusually high. Choose mode only (a fixed coin is
     * never filtered); if every coin is hidden the full list is kept. The checkout controller still accepts
     * a hidden coin (it checks getOfferedCoins()), so a page loaded earlier never fails.
     *
     * @return string[]
     */
    public function getShownCoins($storeId = null): array
    {
        $out = $this->getOfferedCoins($storeId);
        if ($this->getCoinMode($storeId) === 'fixed') {
            return $out;
        }
        try {
            $hidden = $this->payoutGate($storeId)->hiddenPairs();
        } catch (\Throwable $e) {
            $hidden = [];
        }
        if ($hidden) {
            $kept = [];
            foreach ($out as $ticker) {
                if (!in_array(strtolower((string) $ticker), $hidden, true)) {
                    $kept[] = $ticker;
                }
            }
            if ($kept) {
                $out = $kept;
            }
        }
        return $out;
    }

    /**
     * The fixed coin, or the ticked "Accepted coins" (nothing ticked = the
     * defaults), before the payout-address gate.
     *
     * @return string[]
     */
    public function getConfiguredCoins($storeId = null): array
    {
        if ($this->getCoinMode($storeId) === 'fixed') {
            return [$this->getAsset($storeId)];
        }
        $list = $this->coins->sanitize((string) $this->value('assets_enabled', $storeId));
        return $list ?: $this->coins->sanitize(Coins::DEFAULTS);
    }

    /**
     * Payout-ready asset symbols (\ReceivifyPayoutGate: cached 5 minutes in the
     * Magento cache, last known state kept for an hour when Receivify is
     * unreachable, then nothing), or null when the server does not report them.
     * Payout addresses are changed in the Receivify dashboard only, never with
     * the API key.
     *
     * @return string[]|null
     */
    public function getPayoutReadySymbols($storeId = null, bool $force = false): ?array
    {
        return $this->payoutGate($storeId)->readySymbols($force);
    }

    /** After a payout_address_missing refusal: re-read on the next check. */
    public function invalidatePayoutState($storeId = null): void
    {
        $this->payoutGate($storeId)->invalidate();
    }

    /** @return \ReceivifyPayoutGate */
    private function payoutGate($storeId)
    {
        $client = $this->createClient($storeId);   // also loads the SDK
        $key = 'receivify_payout_' . hash('sha256', $this->getApiUrl($storeId) . '|' . $this->getApiKey($storeId));
        $cache = $this->cache;
        return new \ReceivifyPayoutGate(
            $client,
            function () use ($cache, $key) {
                $raw = $cache->load($key);
                $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
                return is_array($state) ? $state : null;
            },
            function (array $state) use ($cache, $key) {
                $cache->save((string) json_encode($state), $key, ['config'], 86400);
            }
        );
    }

    public function coins(): Coins
    {
        return $this->coins;
    }

    /**
     * `return_redirect_seconds` for the invoice: 0 when the merchant chose
     * "Only show a Back to store button", else the delay as an int in 0-30
     * (empty or not a whole number = the default 3).
     */
    public function getReturnRedirectSeconds($storeId = null): int
    {
        if ($this->value('return_mode', $storeId) === 'button') {
            return 0;
        }
        $v = trim((string) $this->value('return_delay', $storeId));
        if ($v === '' || !ctype_digit($v)) {
            return 3;
        }
        return max(0, min(30, (int) $v));
    }

    public function getNewOrderStatus($storeId = null): string
    {
        return (string) ($this->value('order_status', $storeId) ?: 'pending_payment');
    }

    /* ---------------------------------------------------------- appearance */

    /** "grid" (default), "list" or "compact". */
    public function getPickerLayout($storeId = null): string
    {
        $v = (string) $this->value('picker_layout', $storeId);
        return in_array($v, ['grid', 'list', 'compact'], true) ? $v : 'grid';
    }

    public function showLogos($storeId = null): bool
    {
        return $this->flag('show_logos', $storeId, true);
    }

    public function showBadges($storeId = null): bool
    {
        return $this->flag('show_badges', $storeId, true);
    }

    public function groupByCategory($storeId = null): bool
    {
        return $this->flag('group_by_category', $storeId, false);
    }

    /** "#rrggbb", or '' for the stylesheet default. */
    public function getAccentColor($storeId = null): string
    {
        return Appearance::accent((string) $this->value('accent_color', $storeId));
    }

    /** Cleaned and scoped under Appearance::SCOPE; '' when none. */
    public function getCustomCss($storeId = null): string
    {
        $css = Appearance::cleanCss((string) $this->value('custom_css', $storeId));
        return $css === '' ? '' : Appearance::scopeCss($css);
    }

    /* ------------------------------------------------------ status mapping */

    /**
     * What an event does to the order. Only the values the source models
     * offer are returned; anything else falls back to the default, which is
     * the behaviour of 1.2.
     *
     * @param string $event confirming | underpaid | expired | cancelled | failed
     */
    public function getEventAction(string $event, $storeId = null): string
    {
        $allowed = [
            'confirming' => ['comment', 'hold'],
            'underpaid' => ['comment', 'hold'],
            'expired' => ['cancel', 'comment'],
            'cancelled' => ['cancel', 'comment'],
            'failed' => ['hold', 'comment', 'cancel'],
        ];
        if (!isset($allowed[$event])) {
            return 'comment';
        }
        $v = (string) $this->value('action_' . $event, $storeId);
        return in_array($v, $allowed[$event], true) ? $v : $allowed[$event][0];
    }

    /** The status a paid order gets (a status of the processing state), or '' for that state's default. */
    public function getPaidStatus($storeId = null): string
    {
        $v = (string) $this->value('paid_status', $storeId);
        return preg_match('/^[a-z0-9_]{1,32}$/', $v) ? $v : '';
    }

    /* ------------------------------------------------------------ developer */

    public function isDebug($storeId = null): bool
    {
        return $this->flag('debug', $storeId, false);
    }

    /** The webhook secret, for the format check in "Test connection" only. */
    public function getWebhookSecret($storeId = null): string
    {
        return $this->decrypt((string) $this->value('webhook_secret', $storeId));
    }

    /**
     * Current secret first, previous second.
     *
     * A rotation keeps the previous secret acceptable until its grace window
     * closes (24h by default) while Receivify keeps SIGNING with the current
     * one, so during a rotation two secrets are legitimately valid and the
     * receiver must try both.
     *
     * @return string[]
     */
    public function getWebhookSecrets($storeId = null): array
    {
        return array_values(array_filter([
            $this->decrypt((string) $this->value('webhook_secret', $storeId)),
            $this->decrypt((string) $this->value('webhook_secret_previous', $storeId)),
        ]));
    }

    /**
     * A configured SDK client. Every caller goes through here so there is
     * exactly one place that knows how credentials are stored.
     *
     * @return \Receivify
     */
    public function createClient($storeId = null)
    {
        if (!class_exists('Receivify')) {
            require_once __DIR__ . '/../Lib/Receivify.php';
        }

        return new \Receivify(
            $this->getApiUrl($storeId),
            $this->getApiKey($storeId),
            [
                'webhook_secrets' => $this->getWebhookSecrets($storeId),
                'timeout' => 30,
                'user_agent' => 'magento2',
            ]
        );
    }

    /**
     * @param string $field
     * @param int|string|null $storeId
     * @return mixed
     */
    private function value(string $field, $storeId)
    {
        return $this->scopeConfig->getValue(self::PATH . $field, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /** A Yes/No field, with its default when it was never saved. */
    private function flag(string $field, $storeId, bool $default): bool
    {
        $v = $this->value($field, $storeId);
        if ($v === null || $v === '') {
            return $default;
        }
        return (bool) (int) $v;
    }

    private function decrypt(string $value): string
    {
        if ($value === '') {
            return '';
        }
        try {
            return (string) $this->encryptor->decrypt($value);
        } catch (\Exception $e) {
            // A value saved before the encryption backend was applied comes back
            // as plain text; using it verbatim is better than failing closed on
            // every webhook.
            return $value;
        }
    }
}
