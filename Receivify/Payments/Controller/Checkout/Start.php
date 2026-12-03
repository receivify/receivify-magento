<?php
/**
 * Receivify for Magento 2 — create the invoice and redirect to hosted checkout.
 *
 *   /receivify/checkout/start?coin=<ticker>
 *
 * `coin` is the Receivify ticker the customer picked at checkout (`usdt_tron`).
 * It comes from the browser, so it is checked against the coins the store owner
 * enabled (Config::getOfferedCoins) before anything is created; in "One fixed
 * coin" mode it is ignored and the fixed coin is used.
 *
 * Magento has already placed the order by the time we get here (the checkout
 * method renderer redirects after placeOrder), so the order increment id exists
 * and becomes the invoice `reference` — that is how the webhook finds its way
 * back to this order.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Controller\Checkout;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;
use Receivify\Payments\Model\Config;
use Receivify\Payments\Model\DebugLogger;
use Receivify\Payments\Model\StoreToken;
use Receivify\Payments\Model\Ui\ConfigProvider;

class Start extends Action implements HttpGetActionInterface
{
    /** @var CheckoutSession */
    private $checkoutSession;

    /** @var Config */
    private $config;

    /** @var OrderRepositoryInterface */
    private $orderRepository;

    /** @var LoggerInterface */
    private $logger;

    /** @var StoreToken */
    private $storeToken;

    /** @var DebugLogger */
    private $debug;

    public function __construct(
        Context $context,
        CheckoutSession $checkoutSession,
        Config $config,
        OrderRepositoryInterface $orderRepository,
        LoggerInterface $logger,
        StoreToken $storeToken,
        DebugLogger $debug
    ) {
        parent::__construct($context);
        $this->checkoutSession = $checkoutSession;
        $this->config = $config;
        $this->orderRepository = $orderRepository;
        $this->logger = $logger;
        $this->storeToken = $storeToken;
        $this->debug = $debug;
    }

    /**
     * @return ResultInterface|\Magento\Framework\App\ResponseInterface
     */
    public function execute()
    {
        /** @var Order|null $order */
        $order = $this->checkoutSession->getLastRealOrder();

        if (!$order || !$order->getId()) {
            $this->messageManager->addErrorMessage(__('We could not find your order. Please try again.'));
            return $this->_redirect('checkout/cart');
        }

        if ($order->getPayment() === null
            || $order->getPayment()->getMethod() !== ConfigProvider::CODE) {
            $this->messageManager->addErrorMessage(__('That order is not paid with Receivify.'));
            return $this->_redirect('checkout/cart');
        }

        try {
            // `m2-<store token>-<increment id>[-a<n>]`: unique to this shop even
            // when several shops share one Receivify account (Model/StoreToken).
            //
            // createOrderInvoice walks the order's payment ATTEMPTS: a replay of a
            // still-open invoice is reused (double-click / Back button never mints
            // a second one), while an expired or cancelled one moves on to a fresh
            // invoice under `-a2`, `-a3`… Receivify itself replays a dead invoice
            // for a repeated reference, which used to strand retries.
            $storeId = (int) $order->getStoreId();
            $ticker = $this->chooseTicker($order, $storeId);
            if ($ticker === null) {
                $this->checkoutSession->restoreQuote();
                $this->messageManager->addErrorMessage(__('Please choose one of the listed coins to pay with.'));
                return $this->_redirect('checkout/cart');
            }
            $coin = $this->config->coins()->resolve($ticker);
            $client = $this->config->createClient($storeId);   // also loads the SDK
            $params = [
                // The grand total as a STRING at the currency's precision.
                // Money never round-trips through a float.
                'amount_fiat' => number_format((float) $order->getGrandTotal(), 2, '.', ''),
                'currency' => (string) $order->getOrderCurrencyCode(),
                'asset' => $coin['asset'],
                'callback_url' => $this->_url->getUrl('receivify/webhook', ['_secure' => true]),
                // Back to the store from the hosted checkout (https only).
                'return_url' => $this->_url->getUrl('checkout/onepage/success', ['_secure' => true]),
                'cancel_url' => $this->_url->getUrl('checkout/cart', ['_secure' => true]),
                // Hosted paid screen: seconds before it returns to return_url (0 = button only).
                'return_redirect_seconds' => $this->config->getReturnRedirectSeconds($storeId),
                'metadata' => [
                    'increment_id' => $order->getIncrementId(),
                    'entity_id' => $order->getId(),
                    'store_id' => $order->getStoreId(),
                    'source' => 'magento2',
                ],
            ];
            if ($coin['chain'] !== null) {
                $params['chain'] = $coin['chain'];
            }
            foreach (['return_url', 'cancel_url'] as $k) {
                if (strpos($params[$k], 'https://') !== 0) {
                    unset($params[$k]);   // a plain-http dev store: Receivify accepts https only
                }
            }
            $this->debug->debug('creating invoice', [
                'order' => (string) $order->getIncrementId(),
                'ticker' => $ticker,
                'amount_fiat' => $params['amount_fiat'],
                'currency' => $params['currency'],
            ], $storeId);
            $invoice = $client->createOrderInvoice(
                $params,
                StoreToken::PLATFORM,
                $this->storeToken->get(),
                (string) $order->getIncrementId()
            );
            if ($order->getPayment() !== null && !empty($invoice['id'])) {
                // The webhook ignores expiry of any OTHER (earlier) attempt.
                $order->getPayment()->setAdditionalInformation('receivify_invoice_id', (string) $invoice['id']);
                $order->getPayment()->setAdditionalInformation('receivify_ticker', $ticker);
                // 1.4.2: the locked fiat price and the coin, shown on the order from the start.
                $previous = $order->getPayment()->getAdditionalInformation('receivify_payment');
                $order->getPayment()->setAdditionalInformation(
                    'receivify_payment',
                    \Receivify::orderPayment($invoice, is_array($previous) ? $previous : null)
                );
            }

            $this->debug->debug('invoice ready', [
                'order' => (string) $order->getIncrementId(),
                'invoice' => isset($invoice['id']) ? (string) $invoice['id'] : '',
                'status' => isset($invoice['status']) ? (string) $invoice['status'] : '',
            ], $storeId);

            if (empty($invoice['checkout_url'])) {
                throw new \RuntimeException('Receivify returned no checkout_url.');
            }

            $order->addCommentToStatusHistory(sprintf(
                'Receivify invoice %s created (%s). Awaiting %s base units at %s.',
                isset($invoice['id']) ? $invoice['id'] : '?',
                $this->config->coins()->label($ticker),
                isset($invoice['amount_expected']) ? $invoice['amount_expected'] : '?',
                isset($invoice['address']) ? $invoice['address'] : '?'
            ));
            $this->orderRepository->save($order);

            // Straight to the hosted checkout. Not a Magento result object:
            // the target is an external URL.
            $this->getResponse()->setRedirect($invoice['checkout_url']);
            return $this->getResponse();
        } catch (\Exception $e) {
            $detail = ($e instanceof \ReceivifyApiError)
                ? '[' . $e->getErrorCode() . '] ' . $e->getDetail()
                : $e->getMessage();

            $this->logger->error('Receivify createInvoice failed for order ' . $order->getIncrementId() . ': ' . $detail);
            $this->debug->debug('invoice create failed', ['order' => (string) $order->getIncrementId(), 'error' => $detail]);

            if ($e instanceof \ReceivifyApiError && $e->getErrorCode() === 'payout_address_missing') {
                // No payout address for that coin (the cached readiness was stale).
                $this->config->invalidatePayoutState((int) $order->getStoreId());
                $this->checkoutSession->restoreQuote();
                $this->messageManager->addErrorMessage(__("This coin isn't available right now, please choose another."));
                return $this->_redirect('checkout', ['_fragment' => 'payment']);
            }

            // Put the cart back so the customer can choose another method.
            $this->checkoutSession->restoreQuote();
            $this->messageManager->addErrorMessage(
                __('The crypto payment could not be started. Please try again or choose another payment method.')
            );
            return $this->_redirect('checkout/cart');
        }
    }

    /**
     * The coin for this order: the fixed coin; else the customer's pick, which
     * must be one the owner enabled (null = refuse); else, when no pick was sent
     * (a retry, or a checkout page cached from before 1.2), the coin chosen last
     * time or the first accepted coin.
     */
    private function chooseTicker(Order $order, int $storeId): ?string
    {
        $offered = $this->config->getOfferedCoins($storeId);
        if (!$offered) {
            return null;   // no accepted coin has an active payout address
        }
        if ($this->config->getCoinMode($storeId) === 'fixed') {
            return $offered[0];
        }
        $requested = strtolower(trim((string) $this->getRequest()->getParam('coin', '')));
        if ($requested !== '') {
            return in_array($requested, $offered, true) ? $requested : null;
        }
        $stored = $order->getPayment() ? (string) $order->getPayment()->getAdditionalInformation('receivify_ticker') : '';
        return in_array($stored, $offered, true) ? $stored : $offered[0];
    }
}
