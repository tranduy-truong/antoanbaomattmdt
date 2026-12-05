<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ShippingAddress;
use App\Models\User;
use App\Support\VinmarkPayOS;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class MobileCheckoutController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email|max:255',
            'password' => 'required|string|max:255',
        ]);
        $user = User::where('email', $data['email'])->first();
        if (!$user || !$user->isActive() || !Hash::check($data['password'], $user->password)) {
            return response()->json(['message' => 'Email hoặc mật khẩu Vinmark không hợp lệ.'], 401);
        }

        $token = Crypt::encryptString(json_encode([
            'purpose' => 'mobile_checkout',
            'id' => $user->id,
            'expires' => now()->addDays(7)->timestamp,
            'password_version' => hash('sha256', $user->password),
        ], JSON_THROW_ON_ERROR));

        return response()->json([
            '_id' => (string) $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'token' => $token,
        ]);
    }

    public function sessionUser(Request $request): ?User
    {
        $token = $request->bearerToken();
        if (!$token) {
            return null;
        }

        try {
            $claims = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException | \JsonException) {
            return null;
        }

        if (($claims['purpose'] ?? null) !== 'mobile_checkout' || ($claims['expires'] ?? 0) <= now()->timestamp) {
            return null;
        }

        $user = User::find($claims['id'] ?? null);
        return $user && $user->isActive()
            && hash_equals(hash('sha256', $user->password), $claims['password_version'] ?? '')
            ? $user : null;
    }

    public function cart(Request $request): JsonResponse
    {
        $user = $this->sessionUser($request);
        if (!$user) {
            return response()->json(['message' => 'Vui lòng đăng nhập Vinmark.'], 401);
        }

        return response()->json(CartItem::where('user_id', $user->id)->pluck('quantity', 'product_id')->all() ?: (object) []);
    }

    public function updateCart(Request $request): JsonResponse
    {
        $user = $this->sessionUser($request);
        if (!$user) {
            return response()->json(['message' => 'Vui lòng đăng nhập Vinmark.'], 401);
        }

        $data = $request->validate([
            'items' => 'required|array|min:1|max:100',
            'items.*.id' => 'required|integer|min:1|distinct',
            'items.*.quantity' => 'required|integer|min:0|max:999',
            'mode' => 'required|in:add,set,merge',
        ]);
        DB::transaction(function () use ($data, $user) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            foreach ($data['items'] as $item) {
                $keys = ['user_id' => $user->id, 'product_id' => $item['id']];
                $current = CartItem::where($keys)->lockForUpdate()->first();
                $quantity = match ($data['mode']) {
                    'add' => ($current?->quantity ?? 0) + $item['quantity'],
                    'merge' => max($current?->quantity ?? 0, $item['quantity']),
                    'set' => $item['quantity'],
                };
                if ($quantity === 0) {
                    $current?->delete();
                    continue;
                }
                $product = Product::find($item['id']);
                if (!$product || $product->status !== 'in_stock' || $quantity > min(999, $product->stock)) {
                    if ($data['mode'] === 'merge') {
                        continue;
                    }
                    throw ValidationException::withMessages(['items' => 'Sản phẩm không còn đủ hàng.']);
                }
                CartItem::updateOrCreate($keys, ['quantity' => $quantity]);
            }
        }, 3);

        return $this->cart($request);
    }

    public function wishlist(Request $request, ?int $id = null): JsonResponse
    {
        $user = $this->sessionUser($request);
        if (!$user) {
            return response()->json(['message' => 'Vui lòng đăng nhập Vinmark.'], 401);
        }

        if ($request->isMethod('GET')) {
            $catalog = app(CatalogController::class);
            $products = $catalog->catalogProducts()
                ->whereIn('id', \App\Models\Wishlist::where('user_id', $user->id)->select('product_id'))
                ->orderByDesc('id')->get();
            return response()->json($products->map($catalog->productData(...)));
        }

        auth()->guard('web')->setUser($user);
        $request->merge(['product_id' => $id]);
        $controller = app(\App\Http\Controllers\Clients\WishlistController::class);
        return $request->isMethod('PUT') ? $controller->addToWishList($request)
            : $controller->removeWishListItem($request);
    }

    public function addresses(Request $request): JsonResponse
    {
        $user = $this->sessionUser($request);
        if (!$user) {
            return response()->json(['message' => 'Vui lòng đăng nhập lại Vinmark.'], 401);
        }

        if ($request->isMethod('GET')) {
            return response()->json(ShippingAddress::where('user_id', $user->id)
                ->orderByDesc('default')->orderBy('id')->get(['id', 'full_name', 'phone', 'address', 'city', 'default']));
        }

        auth()->guard('web')->setUser($user);
        $account = app(\App\Http\Controllers\Clients\AccountController::class);
        return match ($request->method()) {
            'POST' => $account->addAddress($request),
            'PUT' => $account->updatePrimaryAddress($request->route('id')),
            'DELETE' => $account->deleteAddress($request->route('id')),
        };
    }

    public function profile(Request $request): JsonResponse
    {
        $user = $this->sessionUser($request);
        return $user ? response()->json($this->profileData($user))
            : response()->json(['message' => 'Vui lòng đăng nhập lại Vinmark.'], 401);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $this->sessionUser($request);
        if (!$user) {
            return response()->json(['message' => 'Vui lòng đăng nhập lại Vinmark.'], 401);
        }

        auth()->guard('web')->setUser($user);
        app(\App\Http\Controllers\Clients\AccountController::class)->update($request);
        return response()->json($this->profileData($user->refresh()));
    }

    public function changePassword(Request $request): JsonResponse
    {
        $user = $this->sessionUser($request);
        if (!$user) {
            return response()->json(['message' => 'Vui lòng đăng nhập lại Vinmark.'], 401);
        }

        auth()->guard('web')->setUser($user);
        return app(\App\Http\Controllers\Clients\AccountController::class)->changePassword($request);
    }

    private function profileData(User $user): array
    {
        return [
            '_id' => (string) $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone_number,
            'profileAddress' => $user->address,
            'avatar' => $user->avatar ? ['url' => url('storage/' . $user->avatar)] : null,
            'orderCount' => $user->orders()->count(),
        ];
    }

    public function productReviews(int $id): JsonResponse
    {
        Product::findOrFail($id);
        return $this->reviewList(\App\Models\Review::where('product_id', $id));
    }

    public function ownReviews(Request $request): JsonResponse
    {
        $user = $this->sessionUser($request);
        return $user ? $this->reviewList(\App\Models\Review::where('user_id', $user->id))
            : response()->json(['message' => 'Vui lòng đăng nhập Vinmark.'], 401);
    }

    public function submitReview(Request $request): JsonResponse
    {
        $user = $this->sessionUser($request);
        if (!$user) {
            return response()->json(['message' => 'Vui lòng đăng nhập Vinmark.'], 401);
        }

        auth()->guard('web')->setUser($user);
        return app(\App\Http\Controllers\Clients\ReviewController::class)->createReview($request);
    }

    private function reviewList(\Illuminate\Database\Eloquent\Builder $query): JsonResponse
    {
        $reviews = $query->with(['user', 'product.firstImage'])->orderByDesc('id')->get();
        return response()->json([
            'total' => $reviews->count(),
            'data' => $reviews->map(fn ($review) => [
                '_id' => (string) $review->id,
                'productId' => (string) $review->product_id,
                'productName' => $review->product?->name,
                'productImage' => $review->product?->firstImage ? url('storage/' . $review->product->firstImage->image) : null,
                'customerName' => $review->user?->name ?? 'Khách hàng Vinmark',
                'userAvatar' => $review->user?->avatar ? url('storage/' . $review->user->avatar) : null,
                'rating' => (int) $review->rating,
                'content' => $review->comment,
                'createdAt' => $review->created_at?->toIso8601String(),
            ]),
        ]);
    }

    public function cancelOrder(Request $request, int $id): JsonResponse
    {
        $user = $this->sessionUser($request);
        if (!$user) {
            return response()->json(['message' => 'Vui lòng đăng nhập Vinmark.'], 401);
        }

        app(\App\Services\CancelOrder::class)->execute($id, $user->id);
        return response()->json(['message' => 'Đơn hàng đã được hủy.']);
    }

    public function orders(Request $request): JsonResponse
    {
        $user = $this->sessionUser($request);
        if (!$user) {
            return response()->json(['message' => 'Vui lòng đăng nhập Vinmark.'], 401);
        }

        $orders = $user->orders()->with(['orderItems.product.firstImage', 'shippingAddress', 'payment'])
            ->orderByDesc('id')->get();

        $reviewed = \App\Models\Review::where('user_id', $user->id)->pluck('product_id')->flip();

        return response()->json($orders->map(fn (Order $order) => [
            '_id' => (string) $order->id,
            'status' => $order->status,
            'createdAt' => $order->created_at?->format('d/m/Y H:i'),
            'totalPrice' => (float) $order->total_price,
            'customerName' => $order->shippingAddress?->full_name,
            'address' => $order->shippingAddress
                ? implode(', ', array_filter([$order->shippingAddress->address, $order->shippingAddress->city]))
                : null,
            'paymentMethod' => $order->payment?->payment_method,
            'paymentStatus' => MobileOrderPaymentController::summary($order)['paymentStatus'],
            'paymentUrl' => $order->payment?->status === 'pending' ? $order->payment->payos_checkout_url : null,
            'discountCode' => $order->discount_code,
            'discountAmount' => (float) $order->discount_amount,
            'canCancel' => $order->canCancel(),
            'items' => $order->orderItems->map(fn (OrderItem $item) => [
                'productId' => (string) $item->product_id,
                'name' => $item->product?->name ?? ('Sản phẩm #' . $item->product_id),
                'image' => $item->product?->firstImage ? url('storage/' . $item->product->firstImage->image) : null,
                'quantity' => (int) $item->quantity,
                'price' => (float) $item->price,
                'gift' => (bool) $item->is_gift,
                'oldPrice' => $item->original_price === null ? null : (float) $item->original_price,
                'reviewable' => !$item->is_gift && $order->status === 'completed' && $item->product !== null && !$reviewed->has($item->product_id),
            ]),
        ]));
    }

    public function promotionsQuote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => 'required|array|min:1|max:100',
            'items.*.id' => 'required|integer|min:1|distinct',
            'items.*.quantity' => 'required|integer|min:1|max:999',
            'coupon_code' => 'nullable|string|max:32',
        ]);
        if (!empty($data['coupon_code']) && !$this->sessionUser($request)) {
            return response()->json(['message' => 'Đăng nhập để sử dụng mã giảm giá.'], 401);
        }
        $quote = app(\App\Services\Promotions::class)->quote(
            collect($data['items'])->pluck('quantity', 'id'), $data['coupon_code'] ?? null
        );
        unset($quote['voucherId']);
        return response()->json($quote, headers: ['Cache-Control' => 'no-store']);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'request_id' => 'required|uuid',
            'payment_method' => 'sometimes|in:cash,payos',
            'native_transfer' => 'sometimes|boolean',
            'coupon_code' => 'nullable|string|max:32',
            'promotion_signature' => 'nullable|string|size:64',
            'shipping_address_id' => 'sometimes|required|integer|min:1',
            'items' => 'required|array|min:1|max:100',
            'items.*.id' => 'required|integer|min:1|distinct',
            'items.*.quantity' => 'required|integer|min:1|max:999',
            'items.*.price' => 'required|numeric|min:0',
        ]);

        $user = $this->sessionUser($request);
        if (!$user) {
            return response()->json(['message' => 'Phiên đăng nhập Vinmark đã hết hạn.'], 401);
        }

        $method = $data['payment_method'] ?? 'cash';
        $nativeTransfer = $method === 'payos' && !empty($data['native_transfer']);
        if ($nativeTransfer && !Schema::hasColumn('payments', 'payos_transfer')) {
            return response()->json(['message' => 'Chuyển khoản ngân hàng đang được cập nhật. Hãy thử lại sau.'], 503);
        }
        try {
            $order = DB::transaction(function () use ($user, $data, $method) {
                User::whereKey($user->id)->lockForUpdate()->firstOrFail();
                $existing = Order::where('user_id', $user->id)->where('mobile_request_id', $data['request_id'])->first();
                if ($existing) {
                    return $existing;
                }

                if ($method === 'payos' && !VinmarkPayOS::enabled()) {
                    throw ValidationException::withMessages(['payment_method' => 'Chuyển khoản ngân hàng hiện chưa khả dụng.']);
                }

                $address = ShippingAddress::where('user_id', $user->id)->where('default', true)->first();
                if (!$address) {
                    throw ValidationException::withMessages(['address' => 'Hãy chọn địa chỉ giao hàng mặc định trong Vinmark.']);
                }

                if (isset($data['shipping_address_id']) && (int) $data['shipping_address_id'] !== $address->id) {
                    throw ValidationException::withMessages(['address' => 'Địa chỉ mặc định đã thay đổi. Hãy kiểm tra lại trước khi đặt.']);
                }

                $items = collect($data['items'])->keyBy('id');
                $promotions = app(\App\Services\Promotions::class);
                $quote = $promotions->quote($items->map(fn ($item) => $item['quantity']),
                    $data['coupon_code'] ?? null, lock: true);
                foreach ($quote['rows'] as $row) {
                    if (!$row['gift'] && (float) $items[$row['productId']]['price'] !== $row['price']) {
                        throw ValidationException::withMessages(['items' => 'Giá sản phẩm đã thay đổi. Hãy kiểm tra giỏ hàng.']);
                    }
                }
                $signature = $data['promotion_signature'] ?? null;
                if ($signature !== null && !hash_equals($quote['signature'], $signature)
                    || $signature === null && ($quote['code'] !== null || collect($quote['rows'])->contains('gift', true))) {
                    throw ValidationException::withMessages(['items' => 'Khuyến mãi đã thay đổi. Hãy cập nhật giỏ hàng trước khi đặt.']);
                }
                $total = $quote['total'];

                $order = new Order([
                    'user_id' => $user->id,
                    'shipping_address_id' => $address->id,
                    'total_price' => $total,
                    'status' => 'pending',
                ]);
                $order->mobile_request_id = $data['request_id'];
                $order->save();

                $promotions->record($order, $quote);
                foreach ($items as $id => $item) {
                    $cartItem = CartItem::where('user_id', $user->id)->where('product_id', $id)->lockForUpdate()->first();
                    if ($cartItem && $cartItem->quantity <= $item['quantity']) {
                        $cartItem->delete();
                    } elseif ($cartItem) {
                        $cartItem->decrement('quantity', $item['quantity']);
                    }
                }
                $payment = Payment::create([
                    'order_id' => $order->id,
                    'amount' => $total,
                    'payment_method' => $method,
                    'status' => 'pending',
                ]);

                if ($method === 'payos') {
                    $expiresAt = !empty($data['native_transfer'])
                        ? now()->addMinutes(MobileOrderPaymentController::QR_VALID_MINUTES)->timestamp
                        : null;
                    VinmarkPayOS::createLink($order, $payment, $expiresAt);
                }

                return $order;
            }, $method === 'payos' ? 1 : 3);
        } catch (\PayOS\Exceptions\PayOSException | \UnexpectedValueException $error) {
            logger()->warning('Không tạo được thanh toán payOS cho đơn app', ['exception_type' => get_class($error)]);
            return response()->json(['message' => 'Chưa tạo được mã QR. Vui lòng thử lại.'], 502);
        }

        $payment = $order->payment;
        return response()->json(MobileOrderPaymentController::summary($order) + [
            'paymentUrl' => $payment?->status === 'pending' ? $payment->payos_checkout_url : null,
        ]);
    }
}
