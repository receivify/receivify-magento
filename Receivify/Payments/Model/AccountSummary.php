<?php
/**
 * Receivify for Magento 2 — the "Your Receivify account" summary shown in the
 * Connection settings: GET {api_url}/api/v1/account with the saved API key.
 *
 * Cached 5 minutes in the Magento cache (key per API URL + key + store).
 * Fails soft: no key, an error, a 404 (older Receivify) or invalid JSON all
 * return null, and the block then renders nothing. Nothing secret is cached
 * or logged; the response holds a masked email only.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\HTTP\Client\Curl;

class AccountSummary
{
    private const TTL = 300;

    /** @var Config */
    private $config;

    /** @var CacheInterface */
    private $cache;

    /** @var Curl */
    private $curl;

    public function __construct(Config $config, CacheInterface $cache, Curl $curl)
    {
        $this->config = $config;
        $this->cache = $cache;
        $this->curl = $curl;
    }

    /**
     * @param int|string|null $storeId
     * @param bool $force skip the cache (the Refresh link)
     * @return array|null the decoded response, or null when there is nothing to show
     */
    public function get($storeId = null, bool $force = false): ?array
    {
        $apiUrl = $this->config->getApiUrl($storeId);
        $apiKey = $this->config->getApiKey($storeId);
        if ($apiKey === '' || !preg_match('#^https?://#i', $apiUrl)) {
            return null;
        }
        $key = 'receivify_account_' . hash('sha256', $apiUrl . '|' . $apiKey . '|' . (string) $storeId);

        if (!$force) {
            $raw = $this->cache->load($key);
            $cached = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            if (is_array($cached)) {
                return $cached;
            }
        }

        try {
            $this->curl->setTimeout(8);
            $this->curl->setHeaders([
                'Accept' => 'application/json',
                'User-Agent' => 'receivify-magento2',
                'Authorization' => 'Bearer ' . $apiKey,
            ]);
            $this->curl->get($apiUrl . '/api/v1/account');
            if ((int) $this->curl->getStatus() !== 200) {
                return null;
            }
            $body = json_decode((string) $this->curl->getBody(), true);
        } catch (\Exception $e) {
            return null;
        }
        if (!is_array($body)) {
            return null;
        }

        $this->cache->save((string) json_encode($body), $key, ['config'], self::TTL);
        return $body;
    }
}
