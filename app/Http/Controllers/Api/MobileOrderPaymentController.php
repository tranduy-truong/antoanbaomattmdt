<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Support\VinmarkPayOS;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PayOS\Exceptions\PayOSException;
use UnexpectedValueException;

class MobileOrderPaymentController extends Controller
{
    public const QR_VALID_MINUTES = 15;

    public function show(Request $request, int $id, MobileCheckoutController $checkout): JsonResponse
    {
        $user = $checkout->sessionUser($request);
        abort_unless($user, 401, 'Phiên đăng nhập Vinmark đã hết hạn.');
        $order = $user->orders()->with('payment')->findOrFail($id);

        return response()->json(self::summary($order, includeTransfer: true), headers: ['Cache-Control' => 'no-store']);
    }

    public function renew(Request $request, int $id, MobileCheckoutController $checkout): JsonResponse
    {
        $user = $checkout->sessionUser($request);
        abort_unless($user, 401, 'Phiên đăng nhập Vinmark đã hết hạn.');
        abort_unless(VinmarkPayOS::enabled(), 503, 'Chuyển khoản ngân hàng tạm thời chưa khả dụng.');

        try {
            $summary = DB::transaction(function () use ($user, $id) {
                $order = $user->orders()->lockForUpdate()->findOrFail($id);
                $payment = $order->payment()->lockForUpdate()->firstOrFail();
                $order->setRelation('payment', $payment);
                $summary = self::summary($order, includeTransfer: true);
                if (!$summary['canRenew']) {
                    return $summary;
                }

                // Old app orders may still have a hosted link. Confirm the prior link is
                // closed and has received no money before assigning any new payment code.
                if ($payment->payos_link_id && !VinmarkPayOS::closeUnpaidLink($payment, 'Vinmark requested a new QR')) {
                    throw ValidationException::withMessages([
                        'payment' => 'Giao dịch trước đang được đối soát. Vui lòng kiểm tra trạng thái sau.',
                    ]);
                }

                VinmarkPayOS::createLink($order, $payment, now()->addMinutes(self::QR_VALID_MINUTES)->timestamp);

                return self::summary($order, includeTransfer: true);
            });
        } catch (PayOSException | UnexpectedValueException $error) {
            logger()->warning('Unable to renew mobile bank transfer', ['order_id' => $id, 'type' => get_class($error)]);

            return response()->json(['message' => 'Chưa tạo được mã QR. Vui lòng thử lại.'], 502);
        }

        return response()->json($summary, headers: ['Cache-Control' => 'no-store']);
    }

    public static function summary(Order $order, bool $includeTransfer = false): array
    {
        $payment = $order->payment;
        $transfer = $payment?->payos_transfer;
        $now = now()->timestamp;
        $status = $payment?->status;
        if ($status !== 'completed' && in_array($order->status, ['cancelled', 'canceled'], true)) {
            $status = 'cancelled';
        } elseif ($status === 'pending' && $payment?->payment_method === 'payos'
            && isset($transfer['expiresAt']) && $transfer['expiresAt'] <= $now) {
            $status = 'expired';
        }

        $summary = [
            'id' => $order->id,
            'totalPrice' => (float) $order->total_price,
            'orderStatus' => $order->status,
            'paymentMethod' => $payment?->payment_method,
            'paymentStatus' => $status,
        ];
        if ($includeTransfer) {
            $summary['transfer'] = $status === 'pending' ? $transfer : null;
            $summary['serverTime'] = $now;
            $summary['canRenew'] = $order->status === 'pending' && $payment?->payment_method === 'payos'
                && ($status === 'expired' || ($status === 'pending' && empty($transfer['qrCode'])));
        }

        return $summary;
    }
}
