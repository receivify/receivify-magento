<?php
/**
 * Receivify for Magento 2 — turns a verified event into an order transition.
 *
 * The mapping is shared with every other Receivify cart plugin via
 * Receivify::classifyEvent(), so the platforms agree on what each event means.
 *
 * What each event DOES is configurable (Config::getEventAction / getPaidStatus,
 * "Order status mapping" in the settings), with defaults equal to 1.2. One rule
 * is not configurable: an order that is already paid (invoiced), shipped,
 * complete or closed is never moved by a non-payment event — it only gets a
 * comment. A late "expired" can never cancel a paid order.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Model;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\DB\Transaction;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\App\ObjectManager;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\OrderCommentSender;
use Magento\Sales\Model\Service\InvoiceService;
use Psr\Log\LoggerInterface;

class OrderUpdater
{
    /** @var OrderRepositoryInterface */
    private $orderRepository;

    /** @var SearchCriteriaBuilder */
    private $searchCriteriaBuilder;

    /** @var InvoiceService */
    private $invoiceService;

    /** @var TransactionFactory */
    private $transactionFactory;

    /** @var OrderCommentSender */
    private $commentSender;

    /** @var LoggerInterface */
    private $logger;

    /** @var Config */
    private $config;

    /** @var DebugLogger */
    private $debug;

    /** @var EventManager */
    private $eventManager;

    public function __construct(
        OrderRepositoryInterface $orderRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        InvoiceService $invoiceService,
        TransactionFactory $transactionFactory,
        OrderCommentSender $commentSender,
        LoggerInterface $logger,
        Config $config,
        DebugLogger $debug,
        ?EventManager $eventManager = null
    ) {
        $this->orderRepository = $orderRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->invoiceService = $invoiceService;
        $this->transactionFactory = $transactionFactory;
        $this->commentSender = $commentSender;
        $this->logger = $logger;
        $this->config = $config;
        $this->debug = $debug;
        // Optional, so an existing generated factory keeps working until setup:di:compile.
        $this->eventManager = $eventManager ?? ObjectManager::getInstance()->get(EventManager::class);
    }

    /**
     * @param string $eventName the raw `event` from the envelope
     * @param array  $data      the `data` payload
     */
    public function apply(string $eventName, array $data): void
    {
        $incrementId = isset($data['reference']) ? (string) $data['reference'] : '';
        if ($incrementId === '') {
            return;
        }

        $order = $this->loadByIncrementId($incrementId);
        if ($order === null) {
            $this->logger->warning('Receivify: webhook for unknown order ' . $incrementId);
            return;
        }

        $invoiceId = isset($data['id']) ? (string) $data['id'] : '';
        $storeId = (int) $order->getStoreId();
        // Pass $data: a "paid" event only counts when data.status is paid/swept.
        $kind = \Receivify::classifyEvent($eventName, $data);
        $this->debug->debug('applying event', [
            'event' => $eventName,
            'kind' => $kind,
            'order' => $incrementId,
            'invoice' => $invoiceId,
            'state' => (string) $order->getState(),
        ], $storeId);

        // 1.4.2: what was paid (locked fiat, coin, txids) onto the payment, where
        // Block\Info shows it on the admin and customer order views. First, so
        // each new transaction's comment precedes the status comment.
        if ($kind !== 'test' && $kind !== 'ignore') {
            $this->recordPayment($order, $data, $storeId);
        }

        // Never downgrade: only a payment may change an order that is already
        // paid, shipped, complete or closed. Everything else is a comment.
        if ($kind !== 'paid' && $kind !== 'test' && $kind !== 'ignore' && $this->isSettled($order)) {
            $this->comment($order, 'Receivify: ' . $eventName . ' received for an order that is already paid or shipped — no change.');
            return;
        }

        // 1.4.5: the invoice must cover the order as it is NOW. The total can
        // change after an invoice was made, and the earlier link stays payable.
        if ($kind === 'paid') {
            $problem = \Receivify::paidProblem($data, $order->getGrandTotal(), (string) $order->getOrderCurrencyCode());
            if ($problem !== '') {
                $kind = 'review';
                $this->comment($order, 'Receivify: invoice ' . $invoiceId . ' was paid, but it does not cover this order ('
                    . $problem . '). Do not ship. Needs a human.', $eventName === 'invoice.paid' && !$this->isSettled($order) ? Order::STATE_HOLDED : null);
            }
        }

        switch ($kind) {
            case 'paid':
                $this->markPaid($order, $eventName, $invoiceId);
                break;

            case 'confirming':
                // Seen on-chain but NOT final. Do not release anything.
                $this->comment(
                    $order,
                    'Receivify: payment detected, awaiting confirmations. Do not ship yet.',
                    $this->config->getEventAction('confirming', $storeId) === 'hold' ? Order::STATE_HOLDED : null
                );
                break;

            case 'underpaid':
            case 'underpaid_expired':
                $this->comment($order, sprintf(
                    'Receivify: under-payment — received %s of %s base units. Needs a human.',
                    isset($data['amount_received']) ? (string) $data['amount_received'] : '?',
                    isset($data['amount_expected']) ? (string) $data['amount_expected'] : '?'
                ), $this->config->getEventAction('underpaid', $storeId) === 'hold' ? Order::STATE_HOLDED : null);
                break;

            case 'expired':
            case 'cancelled':
                // An EARLIER payment attempt dying (the customer retried, see
                // Controller/Checkout/Start) must not cancel the order the newer
                // attempt is paying.
                $payment = $order->getPayment();
                $current = $payment !== null ? (string) $payment->getAdditionalInformation('receivify_invoice_id') : '';
                if ($current !== '' && $invoiceId !== '' && $current !== $invoiceId) {
                    $this->comment($order, 'Receivify: an earlier payment attempt (' . $invoiceId . ') ' . $eventName . ' — ignored, a newer attempt is active.');
                    break;
                }
                if ($this->config->getEventAction($kind, $storeId) === 'comment') {
                    $this->comment($order, 'Receivify: invoice ' . $eventName . ' without payment. Left open (settings: comment only).');
                    break;
                }
                $this->cancel($order, 'Receivify: invoice ' . $eventName . ' without payment.');
                break;

            case 'partial_forwarded':
                // invoice.partial_forwarded: a part payment was forwarded. The
                // invoice is NOT paid — note it, never invoice or release.
                $this->comment($order, sprintf(
                    'Receivify: a part payment was forwarded (%s of %s base units). The order is NOT paid. Needs a human.',
                    isset($data['amount_received']) ? (string) $data['amount_received'] : '?',
                    isset($data['amount_expected']) ? (string) $data['amount_expected'] : '?'
                ));
                break;

            case 'failed':
                $action = $this->config->getEventAction('failed', $storeId);
                if ($action === 'cancel') {
                    $this->cancel($order, 'Receivify: settlement failed. Order cancelled (settings).');
                } else {
                    $this->comment($order, 'Receivify: settlement failed. Needs review.', $action === 'hold' ? Order::STATE_HOLDED : null);
                }
                break;

            // 'test'   — POST /api/v1/webhooks/test. Acknowledge, change nothing.
            // 'ignore' — forward.* and any event name added after this module was
            //            written. Receivers MUST ignore names they do not know.
        }

        /*
         * Server-side hook (1.6.0): observe `receivify_payment_status` in your
         * module's etc/events.xml. Data: order (OrderInterface), status (the
         * kind: paid, review (paid, but not enough for this order), confirming, underpaid, underpaid_expired, expired,
         * cancelled, failed, partial_forwarded), event (e.g. invoice.paid), data (the webhook's
         * invoice). Dispatched after the order was updated.
         */
        if ($kind !== 'test' && $kind !== 'ignore') {
            $this->eventManager->dispatch('receivify_payment_status', [
                'order' => $order, 'status' => $kind, 'event' => $eventName, 'data' => $data,
            ]);
        }
    }

    /**
     * Merge the event's invoice into the payment's `receivify_payment`
     * (\Receivify::orderPayment: txids accumulate, confirmations only grow, a
     * paid invoice never reads unpaid again) and comment each NEW transaction
     * once. A repeated event changes nothing and comments nothing. An event
     * for an EARLIER attempt with no money never replaces the current one.
     * A webhook from a Receivify that predates `payments` costs one public
     * status read instead.
     */
    private function recordPayment(OrderInterface $order, array $data, int $storeId): void
    {
        /** @var Order $order */
        $payment = $order->getPayment();
        $invoiceId = isset($data['id']) ? (string) $data['id'] : '';
        if ($payment === null || $invoiceId === '') {
            return;
        }
        $current = (string) $payment->getAdditionalInformation('receivify_invoice_id');
        $money = (isset($data['amount_received']) && (string) $data['amount_received'] !== '0') || !empty($data['payments']);
        if ($current !== '' && $current !== $invoiceId && !$money) {
            return;
        }
        $invoice = $data;
        if (!array_key_exists('payments', $data)) {
            try {
                $invoice = array_merge($data, $this->config->createClient($storeId)->getPublicInvoice($invoiceId));
            } catch (\Exception $e) {
                $this->logger->info('Receivify: could not read invoice ' . $invoiceId . ' for its payment details: ' . $e->getMessage());
            }
        }
        $before = $payment->getAdditionalInformation('receivify_payment');
        $before = is_array($before) ? $before : null;
        $after = \Receivify::orderPayment($invoice, $before);
        if (!\Receivify::orderPaymentChanged($before, $after)) {
            return;
        }
        $payment->setAdditionalInformation('receivify_payment', $after);
        foreach (\Receivify::newPayments($before, $after) as $tx) {
            $amount = \Receivify::paymentAmountText($after, $tx);
            $text = (string) __(
                'Receivify: payment transaction %1 (%2 on %3).',
                $tx['txid'],
                $amount !== '' ? $amount : $after['symbol'],
                $after['network'] !== '' ? $after['network'] : $after['symbol']
            );
            if ($tx['explorer_url'] !== '') {
                $text .= ' ' . $tx['explorer_url'];
            }
            $order->addCommentToStatusHistory($text, false, false)->setIsCustomerNotified(false);
        }
        try {
            $this->orderRepository->save($order);
        } catch (\Exception $e) {
            $this->logger->error('Receivify: could not save payment details on order ' . $order->getIncrementId() . ': ' . $e->getMessage());
        }
    }

    private function markPaid(OrderInterface $order, string $eventName, string $invoiceId): void
    {
        /** @var Order $order */
        if ($order->getState() === Order::STATE_CANCELED || $order->getState() === Order::STATE_CLOSED) {
            $this->comment($order, 'Receivify: payment arrived for a ' . $order->getState() . ' order (' . $eventName . '). Needs a human.');
            return;
        }

        // Already paid: invoice.paid, invoice.swept and sweep.sent are three
        // separate events for one payment. Never move a shipped (complete)
        // order back to processing or re-notify the customer.
        if (!$order->canInvoice()
            && in_array($order->getState(), [Order::STATE_PROCESSING, Order::STATE_COMPLETE], true)) {
            return;
        }

        // A hold set by "payment detected" / "under-payment" (status mapping)
        // must not block invoicing: canInvoice() is false while held.
        if ($order->canUnhold()) {
            $order->unhold();
        }

        $payment = $order->getPayment();
        if ($payment !== null && $invoiceId !== '') {
            $payment->setLastTransId($invoiceId);
            $payment->setTransactionId($invoiceId);
            $payment->setIsTransactionClosed(true);
        }

        // Invoice the order so it reads as Paid in the admin. Offline capture:
        // the money moved on-chain, not through Magento.
        if ($order->canInvoice()) {
            try {
                $invoice = $this->invoiceService->prepareInvoice($order);
                $invoice->setRequestedCaptureCase(Order\Invoice::CAPTURE_OFFLINE);
                if ($invoiceId !== '') {
                    $invoice->setTransactionId($invoiceId);
                }
                $invoice->register();

                /** @var Transaction $transaction */
                $transaction = $this->transactionFactory->create();
                $transaction->addObject($invoice)->addObject($invoice->getOrder())->save();
            } catch (\Exception $e) {
                $this->logger->error('Receivify: could not invoice order ' . $order->getIncrementId() . ': ' . $e->getMessage());
            }
        }

        $order->setState(Order::STATE_PROCESSING);
        $order->setStatus($this->paidStatus($order));
        $this->comment($order, 'Receivify: payment confirmed on-chain (' . $eventName . '). Invoice ' . $invoiceId . '.', null, true);
    }

    /**
     * The configured "paid" status when it really belongs to the processing
     * state, else that state's default status.
     */
    private function paidStatus(Order $order): string
    {
        $wanted = $this->config->getPaidStatus((int) $order->getStoreId());
        $statuses = $order->getConfig()->getStateStatuses(Order::STATE_PROCESSING);
        if ($wanted !== '' && is_array($statuses) && isset($statuses[$wanted])) {
            return $wanted;
        }
        return (string) $order->getConfig()->getStateDefaultStatus(Order::STATE_PROCESSING);
    }

    /** Paid (invoiced), shipped, complete or closed: nothing but a payment may move it. */
    private function isSettled(OrderInterface $order): bool
    {
        /** @var Order $order */
        if (in_array($order->getState(), [Order::STATE_PROCESSING, Order::STATE_COMPLETE, Order::STATE_CLOSED], true)) {
            return true;
        }
        return $order->hasInvoices() || $order->hasShipments();
    }

    private function cancel(OrderInterface $order, string $message): void
    {
        /** @var Order $order */
        if ($order->canCancel()) {
            $order->cancel();
        }
        $this->comment($order, $message);
    }

    /**
     * Add a status-history comment, optionally moving the order, and save.
     */
    private function comment(OrderInterface $order, string $message, ?string $state = null, bool $notify = false): void
    {
        /** @var Order $order */
        if ($state === Order::STATE_HOLDED) {
            // hold() records hold_before_state/status, so the unhold() in
            // markPaid() can restore the order properly.
            if ($order->canHold()) {
                $order->hold();
            }
        } elseif ($state !== null) {
            $order->setState($state);
            $order->setStatus($order->getConfig()->getStateDefaultStatus($state));
        }

        // addCommentToStatusHistory(), not the deprecated addStatusHistoryComment().
        $history = $order->addCommentToStatusHistory($message, false, false);
        $history->setIsCustomerNotified($notify);

        try {
            $this->orderRepository->save($order);
            if ($notify) {
                $this->commentSender->send($order, true, $message);
            }
        } catch (\Exception $e) {
            $this->logger->error('Receivify: could not save order ' . $order->getIncrementId() . ': ' . $e->getMessage());
        }
    }

    private function loadByIncrementId(string $incrementId): ?OrderInterface
    {
        $criteria = $this->searchCriteriaBuilder
            ->addFilter('increment_id', $incrementId)
            ->setPageSize(1)
            ->create();

        $orders = $this->orderRepository->getList($criteria)->getItems();
        return $orders ? array_values($orders)[0] : null;
    }
}
