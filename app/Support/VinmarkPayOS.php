<?php

namespace App\Support;

use App\Models\Order;
use App\Models\Payment;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Schema;
use PayOS\Core\HTTPClient;
use PayOS\Models\V2\PaymentRequests\CreatePaymentLinkRequest;
use PayOS\Models\V2\PaymentRequests\PaymentLink;
use PayOS\Models\V2\PaymentRequests\PaymentLinkStatus;
use PayOS\PayOS;
use UnexpectedValueException;

final class VinmarkPayOS
{
    public static function configured(): bool
    {
        return (bool) (config('services.payos.client_id')
            && config('services.payos.api_key')
            && config('services.payos.checksum_key'));
    }

    public static function enabled(): bool
    {
        return config('services.payos.enabled') && self::configured();
    }

    public static function createLink(Order $order, Payment $payment, ?int $expiresAt = null): string
    {
        $amount = (int) $payment->amount;
        if ($amount <= 0 || (float) $payment->amount !== (float) $amount) {
            throw new UnexpectedValueException('payOS requires a positive whole VND amount.');
        }

        $code = random_int(100000000, 999999999);
        $payment->payos_order_code = $code;
        $payment->save();
        $url = route('order.show', ['id' => $order->id]);
        $link = self::client()->paymentRequests->create(
            new CreatePaymentLinkRequest(
                orderCode: $code,
                amount: $amount,
                description: (string) $code,
                cancelUrl: $url,
                returnUrl: $url,
                expiredAt: $expiresAt,
            )
        );

        if ($link->orderCode !== $code || $link->amount !== $amount
            || parse_url($link->checkoutUrl, PHP_URL_SCHEME) !== 'https'
            || parse_url($link->checkoutUrl, PHP_URL_HOST) !== 'pay.payos.vn') {
            throw new UnexpectedValueException('Unexpected payOS payment link.');
        }

        if ($expiresAt !== null || ($link->qrCode !== '' && Schema::hasColumn('payments', 'payos_transfer'))) {
            if ($link->currency !== 'VND' || $link->status !== PaymentLinkStatus::PENDING
                || $link->paymentLinkId === '' || $link->qrCode === '' || strlen($link->qrCode) > 1024
                || $link->accountNumber === '' || $link->description === '') {
                throw new UnexpectedValueException('Incomplete payOS transfer information.');
            }
            $payment->payos_transfer = [
                'qrCode' => $link->qrCode,
                'bankCode' => $link->bin,
                'accountNumber' => $link->accountNumber,
                'accountName' => $link->accountName,
                'description' => $link->description,
                'expiresAt' => $expiresAt === null ? $link->expiredAt
                    : min($expiresAt, $link->expiredAt ?? $expiresAt),
            ];
        }

        $payment->payos_link_id = $link->paymentLinkId;
        $payment->payos_checkout_url = $link->checkoutUrl;
        $payment->save();

        return $link->checkoutUrl;
    }

    public static function ensureMatchingLink(Payment $payment, PaymentLink $link): void
    {
        if ($link->id !== $payment->payos_link_id || $link->orderCode !== (int) $payment->payos_order_code
            || (float) $link->amount !== (float) $payment->amount) {
            throw new UnexpectedValueException('payOS returned a different payment link.');
        }
    }

    public static function closeUnpaidLink(Payment $payment, string $reason): bool
    {
        $requests = self::client()->paymentRequests;
        $link = $requests->get($payment->payos_link_id);
        self::ensureMatchingLink($payment, $link);
        if ($link->amountPaid !== 0) {
            return false;
        }
        if ($link->status === PaymentLinkStatus::PENDING) {
            $link = $requests->cancel($payment->payos_link_id, $reason);
            self::ensureMatchingLink($payment, $link);
        }
        return $link->amountPaid === 0
            && in_array($link->status, [PaymentLinkStatus::EXPIRED, PaymentLinkStatus::CANCELLED, PaymentLinkStatus::FAILED], true);
    }

    public static function client(): PayOS
    {
        if (!self::configured()) {
            throw new \LogicException('Vinmark payOS credentials are missing.');
        }

        return app(PayOS::class);
    }

    public static function makeClient(): PayOS
    {
        return new PayOS(
            clientId: config('services.payos.client_id'),
            apiKey: config('services.payos.api_key'),
            checksumKey: config('services.payos.checksum_key'),
            maxRetries: 0,
            httpClient: new HTTPClient(new Client(['connect_timeout' => 4, 'timeout' => 10])),
        );
    }
}
