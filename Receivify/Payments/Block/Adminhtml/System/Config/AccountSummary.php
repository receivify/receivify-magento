<?php
/**
 * Receivify for Magento 2 — "Your Receivify account": a read-only summary in
 * the Connection settings (plan and fee, features, payout addresses, webhook
 * health, 30-day activity, dashboard links), from GET /api/v1/account.
 *
 * Every value comes from the response; nothing (thresholds, fees) is
 * hard-coded. Every value is escaped. When there is nothing to show (no key,
 * an error, an older Receivify without the endpoint) the row renders nothing.
 * "Refresh" reloads this page with a flag that skips the 5-minute cache.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Receivify\Payments\Model\AccountSummary as Summary;

class AccountSummary extends Field
{
    public const REFRESH_PARAM = 'receivify_refresh';

    /** @var Summary */
    private $summary;

    /** @var array|null|false false = not loaded yet */
    private $data = false;

    public function __construct(Context $context, Summary $summary, array $data = [])
    {
        parent::__construct($context, $data);
        $this->summary = $summary;
    }

    public function render(AbstractElement $element)
    {
        if ($this->load() === null) {
            return '';
        }
        $element->unsScope()->unsCanUseWebsiteValue()->unsCanUseDefaultValue();
        return parent::render($element);
    }

    protected function _getElementHtml(AbstractElement $element)
    {
        $d = $this->load();
        if ($d === null) {
            return '';
        }
        $rows = [];

        $plan = $this->arr($d, 'plan');
        $fees = $this->arr($d, 'fees');
        $line = [];
        if (isset($plan['name'])) {
            $p = (string) $plan['name'];
            if (isset($plan['credits_remaining']) && is_numeric($plan['credits_remaining'])) {
                $p .= ' · ' . __('%1 credits left', number_format((float) $plan['credits_remaining']));
            }
            $line[] = $p;
        }
        if (isset($fees['fee_bps']) && is_numeric($fees['fee_bps'])) {
            $f = __('%1 fee', $this->pct($fees['fee_bps']));
            if (!empty($fees['tier_name'])) {
                $f .= ' · ' . (string) $fees['tier_name'];
            }
            $next = $this->arr($fees, 'next_tier');
            if (isset($next['remaining_usd'], $next['fee_bps']) && is_numeric($next['remaining_usd']) && is_numeric($next['fee_bps'])) {
                $f .= '. ' . __('%1 more this month for %2', $this->usd($next['remaining_usd']), $this->pct($next['fee_bps']));
            }
            $line[] = $f;
        }
        if ($line) {
            $rows[] = $this->row(__('Plan'), implode(' — ', $line));
        }

        $acct = $this->arr($d, 'account');
        if (isset($acct['email_masked'])) {
            $e = (string) $acct['email_masked'];
            if (array_key_exists('email_verified', $acct) && !$acct['email_verified']) {
                $e .= ' (' . __('email not verified') . ')';
            }
            $rows[] = $this->row(__('Account'), $e);
        }

        $pay = $this->arr($d, 'payouts');
        if ($pay) {
            $t = __('%1 networks ready', $this->count($pay['ready_networks'] ?? null));
            $missing = $pay['missing_networks'] ?? null;
            if ($this->count($missing) > 0) {
                $t .= ', ' . __('missing an address: %1', is_array($missing) ? implode(', ', array_map('strval', array_filter($missing, 'is_scalar'))) : (string) $missing);
            }
            if (!empty($pay['held']) && is_array($pay['held'])) {
                $t .= '. ' . __('%1 payment(s) held', count($pay['held']));
            }
            $rows[] = $this->row(__('Payout addresses'), $t, $this->count($missing) > 0 || !empty($pay['held']));
        }

        $hook = $this->arr($d, 'webhooks');
        if (!empty($hook['failing'])) {
            $rows[] = $this->row(__('Webhooks'), __(
                'Failing: %1 failed in the last 24 hours. Orders will not update until this is fixed; check the webhook URL and secret in your Receivify dashboard.',
                (int) ($hook['failures_24h'] ?? 0)
            ), true);
        } elseif (!empty($hook['last_delivery_at'])) {
            $rows[] = $this->row(__('Webhooks'), __('Working. Last delivery: %1', (string) $hook['last_delivery_at']));
        }

        $act = $this->arr($d, 'activity');
        if (isset($act['payments_30d'])) {
            $t = __('%1 payments, %2 in the last 30 days', (int) $act['payments_30d'], $this->usd($act['volume_30d_usd'] ?? 0));
            if (!empty($act['last_payment_at'])) {
                $t .= '. ' . __('Last: %1', (string) $act['last_payment_at']);
            }
            $rows[] = $this->row(__('Activity'), $t);
        }

        foreach ($this->arr($d, 'features') as $key => $feat) {
            if (!is_array($feat)) {
                continue;
            }
            $name = ucfirst(str_replace('_', ' ', (string) $key));
            if (!empty($feat['unlocked'])) {
                $t = (string) __('Unlocked');
                if (!empty($feat['via']) && is_scalar($feat['via'])) {
                    $t .= ' (' . (string) $feat['via'] . ')';
                }
            } else {
                $t = (string) __('Locked');
                if (!empty($feat['how_to_unlock']) && is_scalar($feat['how_to_unlock'])) {
                    $t .= ': ' . (string) $feat['how_to_unlock'];
                }
                if (isset($feat['progress']) && is_scalar($feat['progress'])) {
                    $t .= ' (' . (string) $feat['progress'] . ')';
                }
            }
            $rows[] = $this->row($name, $t);
        }

        $links = [];
        $names = [
            'dashboard' => __('Dashboard'),
            'payouts' => __('Payout addresses'),
            'billing' => __('Billing'),
            'customer_emails' => __('Customer emails'),
            'webhooks' => __('Webhooks'),
        ];
        foreach ($this->arr($d, 'links') as $k => $url) {
            if (is_string($url) && preg_match('#^https?://#i', $url)) {
                $links[] = '<a href="' . $this->escapeUrl($url) . '" target="_blank" rel="noopener noreferrer">'
                    . $this->escapeHtml((string) ($names[$k] ?? ucfirst(str_replace('_', ' ', (string) $k)))) . '</a>';
            }
        }
        $refresh = $this->getUrl('*/*/*', ['_current' => true, self::REFRESH_PARAM => 1]);
        $links[] = '<a href="' . $this->escapeUrl($refresh) . '">' . $this->escapeHtml(__('Refresh')) . '</a>';

        return '<table class="receivify-account" style="width:100%;font-size:12px;border-collapse:collapse">'
            . implode('', $rows) . '</table>'
            . '<p style="margin-top:6px">' . implode(' · ', $links) . '</p>';
    }

    /** @return array|null */
    private function load()
    {
        if ($this->data === false) {
            $force = (bool) $this->getRequest()->getParam(self::REFRESH_PARAM);
            $this->data = $this->summary->get(null, $force);
        }
        return $this->data;
    }

    private function row($label, $value, bool $warn = false): string
    {
        return '<tr><th style="text-align:left;padding:2px 8px 2px 0;vertical-align:top;white-space:nowrap">'
            . $this->escapeHtml((string) $label) . '</th><td style="padding:2px 0' . ($warn ? ';color:#b30000' : '') . '">'
            . $this->escapeHtml((string) $value) . '</td></tr>';
    }

    private function arr(array $d, string $key): array
    {
        return isset($d[$key]) && is_array($d[$key]) ? $d[$key] : [];
    }

    /** Basis points as a percentage: 100 -> "1%", 65 -> "0.65%". */
    private function pct($bps): string
    {
        return rtrim(rtrim(number_format(((float) $bps) / 100, 2, '.', ''), '0'), '.') . '%';
    }

    private function usd($v): string
    {
        $v = is_numeric($v) ? (float) $v : 0.0;
        return '$' . number_format($v, floor($v) == $v ? 0 : 2);
    }

    /** A list's length, or a number as it is. */
    private function count($v): int
    {
        return is_array($v) ? count($v) : (is_numeric($v) ? (int) $v : 0);
    }
}
