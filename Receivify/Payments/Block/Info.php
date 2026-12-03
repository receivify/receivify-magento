<?php
/**
 * Receivify for Magento 2 — the payment info block (1.4.2).
 *
 * Magento renders a payment method's info block wherever the order's payment
 * is shown: the admin order view ("Payment & Shipping Method"), the customer's
 * My Account → My Orders → order view, order emails and PDFs. This one adds a
 * "Receivify payment" panel to all of them, from what the webhook stored on
 * the payment (`receivify_payment`, see OrderUpdater::recordPayment) — no API
 * call on a page view:
 *
 *   - the order total in its currency, LOCKED when the invoice was created;
 *   - the crypto amount, symbol and network ("25.123 USDC on Base");
 *   - every incoming transaction, shortened, with a Copy button and a link to
 *     the explorer URL Receivify returned for that chain (http/https only);
 *   - status, confirmations, paid time and an honest under/overpaid line.
 *
 * HTML: \Receivify::paymentPanelHtml() escapes every value (htmlspecialchars)
 * and refuses any non-http(s) link. PDFs and plain-text views get the same
 * rows through _prepareSpecificInformation().
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Block;

class Info extends \Magento\Payment\Block\Info
{
    /** @var string */
    protected $_template = 'Receivify_Payments::info/receivify.phtml';

    /** The stored payment details, or null before Receivify reported anything. */
    public function getReceivifyPayment(): ?array
    {
        try {
            $details = $this->getInfo()->getAdditionalInformation('receivify_payment');
        } catch (\Exception $e) {
            return null;
        }
        if (!is_array($details) || !isset($details['v'])) {
            return null;
        }
        self::loadSdk();
        return $details;
    }

    /** The panel as escaped HTML ('' when there is nothing to show). */
    public function getPanelHtml(): string
    {
        $details = $this->getReceivifyPayment();
        if ($details === null) {
            return '';
        }
        return \Receivify::paymentPanelHtml($details, $this->labels(), [
            'heading_tag' => 'strong',
            'format_date' => function ($iso) {
                return $this->formatPaidAt((string) $iso);
            },
        ]);
    }

    /**
     * Label => value rows for the PDF / plain-text renderers, transactions
     * included as full txids (a PDF cannot be clicked or copied from).
     */
    protected function _prepareSpecificInformation($transport = null)
    {
        $transport = parent::_prepareSpecificInformation($transport);
        $details = $this->getReceivifyPayment();
        if ($details === null) {
            return $transport;
        }
        $labels = $this->labels();
        $rows = [];
        foreach (\Receivify::paymentRows($details, $labels, null, function ($iso) {
            return $this->formatPaidAt((string) $iso);
        }) as $row) {
            $rows[$row[0]] = $row[1];
        }
        $txids = [];
        foreach ($details['payments'] as $tx) {
            $txids[] = $tx['txid'];
        }
        if ($txids) {
            $rows[$labels['transactions']] = implode(', ', $txids);
        }
        $balance = \Receivify::paymentBalanceText($details, $labels);
        if ($balance !== '') {
            $rows[$labels['title']] = $balance;
        }
        return $transport->addData($rows);
    }

    /** Translated panel labels (i18n/en_US.csv). */
    private function labels(): array
    {
        $out = [];
        foreach (\Receivify::paymentLabels() as $key => $english) {
            // Magento placeholders are %1, %2 — the SDK's sprintf ones are %1$s / %1$d / %s.
            $out[$key] = (string) __($english);
        }
        return $out;
    }

    private function formatPaidAt(string $iso): string
    {
        try {
            return (string) $this->formatDate($iso, \IntlDateFormatter::MEDIUM, true);
        } catch (\Exception $e) {
            return $iso;
        }
    }

    private static function loadSdk(): void
    {
        if (!class_exists('Receivify')) {
            require_once __DIR__ . '/../Lib/Receivify.php';
        }
    }
}
