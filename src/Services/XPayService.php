<?php

namespace Larapay\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Larapay\Core\Gateways\XPay;
use Larapay\Facades\Larapay;
use Larapay\Models\LarapayTransaction;
use RuntimeException;

class XPayService
{
    protected PaymentCurrencyResolverService $currencyResolver;
    protected CustomerNormalizerService $customerNormalizer;

    public function __construct(
        ?PaymentCurrencyResolverService $currencyResolver = null,
        ?CustomerNormalizerService $customerNormalizer = null
    ) {
        $this->currencyResolver   = $currencyResolver ?? new PaymentCurrencyResolverService();
        $this->customerNormalizer = $customerNormalizer ?? new CustomerNormalizerService();
    }

    /**
     * Calculate XPay gateway fee and total amount for a given base amount.
     *
     * @return array{pass_fees: bool, fee_percentage: float, fee_fixed: float, fee_amount: float, base_amount: float, total_amount: float}
     */
    public function calculateFeeBreakdown(
        float $baseAmount,
        float $exchangeRate = 1.0,
        int $decimals = 2,
        ?bool $passFees = null,
        ?float $feePercentage = null,
        ?float $feeFixedUsd = null
    ): array {
        $baseAmount    = round(max(0.0, $baseAmount), $decimals);
        $passFees      = $passFees ?? (bool) config('larapay.xpay.pass_fees', false);
        $feePercentage = max(0.0, (float) ($feePercentage ?? config('larapay.xpay.fee_percentage', 0)));
        $feeFixedBase  = max(0.0, (float) ($feeFixedUsd ?? config('larapay.xpay.fee_fixed', 0)));
        $feeFixed      = $feeFixedBase > 0
            ? round($feeFixedBase * max(0.000001, $exchangeRate), $decimals)
            : 0.0;

        $feeAmount = 0.0;
        if ($passFees && ($feePercentage > 0 || $feeFixed > 0)) {
            $feeAmount = round(($baseAmount * ($feePercentage / 100)) + $feeFixed, $decimals);
        }

        return [
            'pass_fees'      => $passFees,
            'fee_percentage' => $feePercentage,
            'fee_fixed'      => $feeFixed,
            'fee_amount'     => $feeAmount,
            'base_amount'    => $baseAmount,
            'total_amount'   => round($baseAmount + $feeAmount, $decimals),
        ];
    }

    /**
     * Calculate fee breakdown aligned with storefront ceiling rounding so
     * `base_amount + fee_amount === total_amount` matches the final displayed total.
     *
     * @return array{pass_fees: bool, fee_percentage: float, fee_fixed: float, fee_amount: float, base_amount: float, total_amount: float}
     */
    public function calculateDisplayedFeeBreakdown(
        float $baseUsdAmount,
        float $chargeBaseAmount,
        float $exchangeRate = 1.0,
        int $decimals = 2,
        bool $roundToCeiling = true,
        ?bool $passFees = null,
        ?float $feePercentage = null,
        ?float $feeFixedUsd = null
    ): array {
        $usdFee = $this->calculateFeeBreakdown(
            baseAmount: $baseUsdAmount,
            exchangeRate: 1.0,
            decimals: 2,
            passFees: $passFees,
            feePercentage: $feePercentage,
            feeFixedUsd: $feeFixedUsd
        );

        $baseAmount = round(max(0.0, $chargeBaseAmount), $decimals);

        if ($usdFee['pass_fees'] && $usdFee['fee_amount'] > 0) {
            $rawTotal = (float) $usdFee['total_amount'] * max(0.000001, $exchangeRate);
            $finalTotal = $roundToCeiling
                ? $this->currencyResolver->roundDisplayedAmount($rawTotal)
                : round($rawTotal, $decimals);
            $feeAmount = max(0.0, round($finalTotal - $baseAmount, $decimals));
        } else {
            $finalTotal = $baseAmount;
            $feeAmount  = 0.0;
        }

        return [
            'pass_fees'      => $usdFee['pass_fees'],
            'fee_percentage' => $usdFee['fee_percentage'],
            'fee_fixed'      => 0.0,
            'fee_amount'     => $feeAmount,
            'base_amount'    => $baseAmount,
            'total_amount'   => round($baseAmount + $feeAmount, $decimals),
        ];
    }

    /**
     * Verify the incoming XPay-Signature webhook header if a webhook signing secret is configured.
     */
    public function verifyWebhook(string $rawBody, ?string $signatureHeader, ?string $webhookSecret = null): bool
    {
        $mode          = config('larapay.mode', 'sandbox') === 'live' ? 'live' : 'sandbox';
        $webhookSecret = trim((string) ($webhookSecret ?? config("larapay.xpay.{$mode}.webhook_secret", '')));

        if ($webhookSecret === '') {
            return true;
        }

        /** @var XPay $xpay */
        $xpay = Larapay::init('xpay');

        return $xpay->verifyWebhookSignature($rawBody, $signatureHeader, $webhookSecret);
    }

    /**
     * Create an XPay Checkout Session, attach customer details (`POST /customers` + `metadata`),
     * and persist a pending `LarapayTransaction`.
     *
     * @param array{
     *   uid: string,
     *   amount: float,
     *   currency: string,
     *   description?: string,
     *   client_callback?: string,
     *   server_callback?: string,
     *   cancel_url?: string,
     *   pass_fees?: bool,
     *   fee_amount?: ?float,
     *   fee_fixed?: float,
     *   customer?: array{name?: ?string, email?: ?string, phone?: ?string, external_id?: ?string, customer_id?: ?string},
     *   metadata?: array<string, scalar>,
     *   transactionable?: ?Model
     * } $params
     * @return array{redirect_url: string, transaction: LarapayTransaction, gateway: XPay}
     */
    public function createCheckoutSession(array $params): array
    {
        $uid       = (string) ($params['uid'] ?? uniqid('xpay_'));
        $currency  = strtoupper((string) ($params['currency'] ?? config('larapay.xpay.currency', 'USD')));
        $amount    = (float) ($params['amount'] ?? 0);
        $custInput = (array) ($params['customer'] ?? []);

        $normalizedCustomer = $this->customerNormalizer->normalize(
            name: $custInput['name'] ?? null,
            email: $custInput['email'] ?? null,
            phone: $custInput['phone'] ?? null,
            externalId: $custInput['external_id'] ?? null,
        );

        /** @var XPay $pay */
        $pay = Larapay::init('xpay')
            ->set(
                uid:                  $uid,
                client_callback:      $params['client_callback'] ?? null,
                server_callback:      $params['server_callback'] ?? null,
                cancel_url:           $params['cancel_url'] ?? null,
                pass_fees:            $params['pass_fees'] ?? null,
                fee_fixed:            $params['fee_fixed'] ?? 0.0,
                fee_amount:           $params['fee_amount'] ?? null,
                customer_id:          $custInput['customer_id'] ?? null,
                external_customer_id: $normalizedCustomer['external_id'],
            )
            ->cart(
                id:          $uid,
                description: (string) ($params['description'] ?? ('Order #' . $uid)),
                amount:      $amount,
                currency:    $currency,
            )
            ->billing(
                name:        $normalizedCustomer['name'],
                email:       $normalizedCustomer['email'],
                phone:       $normalizedCustomer['phone'],
                external_id: $normalizedCustomer['external_id'],
                customer_id: $custInput['customer_id'] ?? null,
            );

        if (! empty($params['metadata']) && is_array($params['metadata'])) {
            $pay->customFields($params['metadata']);
        }

        $pay->pay();

        if ($pay->hasError()) {
            throw new RuntimeException($pay->getError() ?: 'Unable to initialize XPay payment.');
        }

        $tx = $pay->register();

        if (! empty($params['transactionable']) && $params['transactionable'] instanceof Model) {
            $tx->transactionable()->associate($params['transactionable'])->save();
        }

        if (! $pay->hasRedirect()) {
            throw new RuntimeException('XPay did not return a payment redirect URL.');
        }

        return [
            'redirect_url' => (string) $pay->getRedirect(),
            'transaction'  => $tx,
            'gateway'      => $pay,
        ];
    }

    /**
     * Lock-protected idempotent session verification via `GET /checkout/sessions/{id}`.
     *
     * @param  callable(LarapayTransaction, string): void|null  $onPaid
     * @return array{status: string, transaction: ?LarapayTransaction, message: string, payment_ref: ?string}
     */
    public function verifySession(string $sessionId, ?callable $onPaid = null): array
    {
        $tx = LarapayTransaction::with('transactionable')
            ->where('gateway', 'xpay')
            ->where(function ($q) use ($sessionId) {
                $q->where('refrance', $sessionId)
                    ->orWhere('uid', $sessionId);
            })
            ->latest('id')
            ->first();

        if (! $tx) {
            Log::warning('[Larapay][XPay] Session ID not found locally: ' . $sessionId);
            return [
                'status'      => 'not_found',
                'transaction' => null,
                'message'     => 'Payment reference could not be found.',
                'payment_ref' => null,
            ];
        }

        $sessionId = (string) ($tx->refrance ?: $sessionId);
        $lock      = Cache::lock('xpay_tx_' . $tx->id, 15);

        $acquired = false;
        try {
            $acquired = $lock->block(8);
        } catch (\Throwable) {
            $acquired = false;
        }

        if (! $acquired) {
            $tx->refresh();
            if ($tx->status === 'success') {
                if ($onPaid) {
                    $onPaid($tx, $sessionId);
                }

                return [
                    'status'      => 'success',
                    'transaction' => $tx,
                    'message'     => 'Payment completed successfully via XPay!',
                    'payment_ref' => $sessionId,
                ];
            }

            return [
                'status'      => 'locked',
                'transaction' => $tx,
                'message'     => 'Payment is currently being processed. Please wait.',
                'payment_ref' => null,
            ];
        }

        try {
            $tx->refresh();
            if ($tx->status === 'success') {
                if ($onPaid) {
                    $onPaid($tx, $sessionId);
                }

                return [
                    'status'      => 'success',
                    'transaction' => $tx,
                    'message'     => 'Payment completed successfully via XPay!',
                    'payment_ref' => $sessionId,
                ];
            }

            /** @var XPay $check */
            $check = Larapay::init('xpay')
                ->set(transaction: $tx)
                ->check($sessionId);

            if ($check->hasError()) {
                Log::warning('[Larapay][XPay] Inquiry failed for ' . $sessionId . ': ' . $check->getError());
                return [
                    'status'      => 'error',
                    'transaction' => $tx,
                    'message'     => 'Could not verify payment with XPay: ' . $check->getError(),
                    'payment_ref' => null,
                ];
            }

            if ($check->paymentAccepted()) {
                $paymentRef = $check->getPaymentIntentId() ?: $sessionId;
                if ($onPaid) {
                    $onPaid($tx, $paymentRef);
                }

                return [
                    'status'      => 'success',
                    'transaction' => $tx,
                    'message'     => 'Payment completed successfully via XPay!',
                    'payment_ref' => $paymentRef,
                ];
            }

            if ($check->paymentCancelled()) {
                return [
                    'status'      => 'failed',
                    'transaction' => $tx,
                    'message'     => 'Payment failed or was cancelled.',
                    'payment_ref' => null,
                ];
            }

            return [
                'status'      => 'pending',
                'transaction' => $tx,
                'message'     => 'Your payment is still pending confirmation.',
                'payment_ref' => null,
            ];
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Inquiry helper for a stored XPay transaction.
     *
     * @param  callable(LarapayTransaction, string): void|null  $onPaid
     */
    public function checkTransaction(LarapayTransaction $tx, ?callable $onPaid = null): XPay
    {
        /** @var XPay $check */
        $check = Larapay::init('xpay')
            ->set(transaction: $tx)
            ->check();

        if (! $check->hasError() && $check->paymentAccepted() && $onPaid) {
            $paymentRef = $check->getPaymentIntentId() ?: (string) $tx->refrance;
            $onPaid($tx, $paymentRef);
        }

        return $check;
    }

    /**
     * Refund helper validating remaining balance and enforcing the transaction's gateway currency
     * with ISO-4217 decimal precision.
     */
    public function refundTransaction(LarapayTransaction $tx, float $amount, ?string $reason = null): XPay
    {
        $txCurrency = strtoupper((string) ($tx->currency ?: 'USD'));
        $decimals   = $this->currencyResolver->getDecimalsForCurrency($txCurrency);
        $tol        = 10 ** -$decimals;

        $alreadyRefunded = (float) $tx->children()
            ->where('type', 'refund')
            ->where('status', 'success')
            ->sum('amount');

        $maxRefundable = round(max(0, (float) $tx->amount - $alreadyRefunded), $decimals);

        if ($amount <= 0 || $amount > ($maxRefundable + $tol)) {
            throw new RuntimeException(
                sprintf(
                    'Refund amount (%s %s) exceeds remaining refundable balance (%s %s).',
                    number_format($amount, $decimals),
                    $txCurrency,
                    number_format($maxRefundable, $decimals),
                    $txCurrency
                )
            );
        }

        /** @var XPay $refund */
        $refund = Larapay::init('xpay')
            ->set(
                transaction: $tx,
                currency:    $txCurrency,
            )
            ->refund($amount, $reason);

        if ($refund->hasError()) {
            throw new RuntimeException($refund->getError() ?: 'XPay refund failed.');
        }

        return $refund;
    }
}
