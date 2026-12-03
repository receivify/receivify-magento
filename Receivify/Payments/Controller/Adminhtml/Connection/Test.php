<?php
/**
 * Receivify for Magento 2 — "Test connection" (admin, POST, form key + ACL).
 *
 * Uses the SAVED default-scope configuration and reports, line by line:
 *   1. the API key: GET {api_url}/api/v1/settings with the Bearer key — the
 *      account email, display currency and fee (no secret is ever echoed);
 *   2. the coins: public GET {api_url}/api/v1/assets — which of the accepted
 *      coins the account can settle right now;
 *   3. the webhook secret's FORMAT (whsec_...). The secret itself cannot be
 *      checked against Receivify without a signed delivery: use "Send test" in
 *      the Receivify dashboard for that.
 *
 * Backend actions validate the admin form key on POST and the URL secret key,
 * and ADMIN_RESOURCE limits it to admins who may edit payment methods.
 * The response is JSON {ok, lines: [{ok, text}]}; the button prints it.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Controller\Adminhtml\Connection;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\HTTP\Client\Curl;
use Receivify\Payments\Model\Config;
use Receivify\Payments\Model\DebugLogger;

class Test extends Action implements HttpPostActionInterface
{
    /** Same permission as the payment-methods configuration section. */
    public const ADMIN_RESOURCE = 'Magento_Payment::payment';

    /** @var JsonFactory */
    private $jsonFactory;

    /** @var Config */
    private $config;

    /** @var Curl */
    private $curl;

    /** @var DebugLogger */
    private $debug;

    public function __construct(Context $context, JsonFactory $jsonFactory, Config $config, Curl $curl, DebugLogger $debug)
    {
        parent::__construct($context);
        $this->jsonFactory = $jsonFactory;
        $this->config = $config;
        $this->curl = $curl;
        $this->debug = $debug;
    }

    public function execute()
    {
        $lines = [];
        $ok = true;
        $apiUrl = $this->config->getApiUrl();
        $apiKey = $this->config->getApiKey();

        if ($apiUrl === '' || !preg_match('#^https?://#i', $apiUrl)) {
            $lines[] = $this->line(false, __('API URL is missing or not a URL. Save the settings first.'));
            return $this->jsonFactory->create()->setData(['ok' => false, 'lines' => $lines]);
        }

        // 1. The API key.
        if ($apiKey === '') {
            $ok = false;
            $lines[] = $this->line(false, __('No API key saved.'));
        } else {
            $res = $this->get($apiUrl . '/api/v1/settings', $apiKey);
            if ($res['status'] === 200 && is_array($res['body'])) {
                $b = $res['body'];
                $lines[] = $this->line(true, __(
                    'API key works. Account: %1, display currency %2, fee %3 percent.',
                    isset($b['email']) ? (string) $b['email'] : '?',
                    isset($b['display_currency']) ? (string) $b['display_currency'] : '?',
                    isset($b['fee_bps']) ? number_format(((int) $b['fee_bps']) / 100, 2) : '?'
                ));
            } elseif ($res['status'] === 401) {
                $ok = false;
                $lines[] = $this->line(false, __('The API key was refused (401). Check it is a current rcv_live_ key.'));
            } else {
                $ok = false;
                $lines[] = $this->line(false, __(
                    'Could not reach %1 (%2).',
                    $apiUrl,
                    $res['error'] !== '' ? $res['error'] : 'HTTP ' . $res['status']
                ));
            }
        }

        // 2. Which accepted coins can settle right now.
        $res = $this->get($apiUrl . '/api/v1/assets', '');
        if ($res['status'] === 200 && is_array($res['body']) && isset($res['body']['data']) && is_array($res['body']['data'])) {
            $live = [];
            foreach ($res['body']['data'] as $a) {
                if (is_array($a) && !empty($a['symbol']) && !empty($a['live'])) {
                    $live[] = strtolower((string) $a['symbol']);
                }
            }
            $coins = $this->config->coins()->all();
            $ready = [];
            $notReady = [];
            foreach ($this->config->getConfiguredCoins() as $ticker) {
                if (!isset($coins[$ticker])) {
                    continue;
                }
                $c = $coins[$ticker];
                $label = (string) $c['symbol'] . ($c['chain'] ? ' (' . (string) $c['network_label'] . ')' : '');
                if (in_array((string) $c['asset'], $live, true)) {
                    $ready[] = $label;
                } else {
                    $notReady[] = $label;
                }
            }
            $lines[] = $this->line((bool) $ready, __(
                'Accepted coins that can settle now: %1',
                $ready ? implode(', ', $ready) : (string) __('none')
            ));
            if ($notReady) {
                $lines[] = $this->line(false, __('Not settleable right now (hidden from customers): %1', implode(', ', $notReady)));
            }
        } else {
            $ok = false;
            $lines[] = $this->line(false, __('Could not read the coin list from %1.', $apiUrl));
        }

        // 3. The webhook secret's format.
        $secret = $this->config->getWebhookSecret();
        if ($secret === '') {
            $ok = false;
            $lines[] = $this->line(false, __('No webhook secret saved: callbacks cannot be verified and orders will not update.'));
        } elseif (!preg_match('/^whsec_[A-Za-z0-9_\-]{16,}$/', $secret)) {
            $ok = false;
            $lines[] = $this->line(false, __('The webhook secret does not look like a whsec_ secret. Copy it again from Receivify, Webhooks.'));
        } else {
            $lines[] = $this->line(true, __('Webhook secret format looks right. Use "Send test" in Receivify, Webhooks, to confirm signatures verify.'));
        }

        $lines[] = $this->line(true, __('Webhook URL to register in Receivify: %1', $this->_url->getBaseUrl() . 'receivify/webhook'));

        $this->debug->debug('test connection', ['ok' => $ok, 'api_url' => $apiUrl]);
        return $this->jsonFactory->create()->setData(['ok' => $ok, 'lines' => $lines]);
    }

    /**
     * @param bool $ok
     * @param \Magento\Framework\Phrase|string $text
     * @return array{ok:bool, text:string}
     */
    private function line(bool $ok, $text): array
    {
        return ['ok' => $ok, 'text' => (string) $text];
    }

    /**
     * @return array{status:int, body:mixed, error:string}
     */
    private function get(string $url, string $apiKey): array
    {
        try {
            $this->curl->setTimeout(10);
            $headers = ['Accept' => 'application/json', 'User-Agent' => 'receivify-magento2'];
            if ($apiKey !== '') {
                $headers['Authorization'] = 'Bearer ' . $apiKey;
            }
            $this->curl->setHeaders($headers);
            $this->curl->get($url);
            return [
                'status' => (int) $this->curl->getStatus(),
                'body' => json_decode((string) $this->curl->getBody(), true),
                'error' => '',
            ];
        } catch (\Exception $e) {
            return ['status' => 0, 'body' => null, 'error' => 'connection failed'];
        }
    }
}
