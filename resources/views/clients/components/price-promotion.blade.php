@php
    $promotionService = app(\App\Services\Promotions::class);
    $activeOffers = once(fn () => $promotionService->rules());
    $promo = $promotionService->offers($activeOffers, $product);
@endphp
@if ($promo['salePrice'] !== null && $promo['salePrice'] < $product->price)
    <del>{{ number_format($product->price, 0, ',', '.') }} ₫</del>
    <strong>{{ number_format($promo['salePrice'], 0, ',', '.') }} ₫</strong>
    <span class="badge bg-danger">-{{ $promo['salePercent'] }}%</span>
@else
    <span>{{ number_format($product->price, 0, ',', '.') }} ₫</span>
@endif
@if ($promo['offerDescription'])<div><strong>{{ $promo['offerDescription'] }}</strong></div>@endif
