@extends('layouts.client')

@section('title', 'Đặt hàng')
@section('breadcrumb', 'Đặt hàng')

@section('content')
    <div class="ltn__checkout-area mb-105">
        <div class="container">
            <div class="row">
                <div class="col-lg-12">
                    <div class="ltn__checkout-inner">
                        <div class="ltn__checkout-single-content mt-50">
                            <h4 class="title-2">Thông tin thanh toán</h4>
                            <div class="select-address">
                                <div>
                                    <h6>Chọn địa chỉ khác:</h6>
                                </div>
                                <div>
                                    <select name="address_id" id="list_address" class="input-item">
                                        @foreach ($addresses as $address)
                                            <option value="{{ $address->id }}" {{ $address->default ? 'selected' : '' }}>
                                                {{ $address->full_name }} - {{ $address->address }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div>
                                    <a href="{{ route('account') }}"
                                        class="btn theme-btn-1 btn-effect-1 text-uppercase">Thêm địa chỉ mới</a>
                                </div>
                            </div>
                            <div class="ltn__checkout-single-content-info">
                                <form action="#">
                                    <h6>Thông tin cá nhân</h6>
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="input-item input-item-name ltn__custom-icon">
                                                <input type="text" name="ltn__name" placeholder="Họ và tên"
                                                    value="{{ $defaultAddress->full_name }}" readonly>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="input-item input-item-name ltn__custom-icon">
                                                <input type="text" name="ltn__lastname" placeholder="Số điện thoại"
                                                    value="{{ $defaultAddress->phone }}" readonly>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="row">
                                        <div class="col-lg-12 col-md-12">
                                            <h6>Địa chỉ</h6>
                                            <div class="row">
                                                <div class="col-md-6">
                                                    <div class="input-item">
                                                        <input type="text" name="ltn__address"
                                                            placeholder="Số nhà và tên đường"
                                                            value="{{ $defaultAddress->address }}" readonly>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="input-item">
                                                        <input type="text" name="ltn__city" placeholder="Thành phố"
                                                            value="{{ $defaultAddress->city }}" readonly>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <h6>Ghi chú đơn hàng (không bắt buộc)</h6>
                                    <div class="input-item input-item-textarea ltn__custom-icon">
                                        <textarea name="ltn__message" placeholder="Ghi chú về đơn hàng của bạn, ví dụ: hướng dẫn giao hàng đặc biệt..."></textarea>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="ltn__checkout-payment-method mt-50">
                        <h4 class="title-2">Phương thức thanh toán</h4>
                        @if ($errors->any())<p class="alert alert-danger">{{ $errors->first() }}</p>@endif
                        <form action="{{ route('checkout') }}" method="GET" class="mb-3">
                            <label for="coupon-code">Mã giảm giá</label>
                            <input id="coupon-code" name="coupon_code" maxlength="32" value="{{ $couponCode }}">
                            <button class="btn btn-outline-success" type="submit">Áp dụng</button>
                            @if ($couponCode)<a href="{{ route('checkout') }}">Bỏ mã</a>@endif
                            @if ($couponError)<p class="text-danger">{{ $couponError }}</p>@endif
                        </form>
                        <form id="checkout-form" action="{{ route('checkout.placeOrder') }}" method="POST">
                            @csrf
                            <input type="hidden" name="promotion_signature" value="{{ $quote['signature'] }}">
                            <input type="hidden" name="coupon_code" value="{{ $quote['code'] }}">
                            <input type="hidden" name="address_id" value="{{ $defaultAddress->id }}">
                            <div id="checkout_payment">
                                {{-- COD --}}
                                <div class="card">
                                    <h5 class="collapsed ltn__card-title" data-bs-toggle="collapse"
                                        data-bs-target="#faq-item-2-4" aria-expanded="false">
                                        <input type="radio" name ="payment_method" value="cash" id="payment_cod"
                                            checked>
                                        <label for="payment_cod">
                                            Thanh toán khi nhận hàng (COD)
                                            <img src="{{ asset('assets/clients/img/icons/cash.png') }}" alt="#">
                                        </label>
                                    </h5>
                                </div>
                                {{-- /COD  --}}
                                @if (\App\Support\VinmarkPayOS::enabled())
                                    <div class="card">
                                        <h5 class="ltn__card-title">
                                            <input type="radio" name="payment_method" value="payos" id="payment_payos">
                                            <label for="payment_payos">Chuyển khoản ngân hàng (QR payOS)</label>
                                        </h5>
                                    </div>
                                @endif
                            </div>
                            <div class="ltn__payment-note mt-30 mb-30">
                                <p>Thông tin cá nhân của bạn sẽ được sử dụng để xử lý đơn hàng, hỗ trợ trải nghiệm trên
                                    website
                                    và cho các mục đích khác được mô tả trong chính sách bảo mật.</p>
                            </div>
                            <button class="btn theme-btn-1 btn-effect-1 text-uppercase" id="place-order-button"
                                type="submit">
                                Đặt hàng
                            </button>
                            <div id="paypal-button-container"></div>
                        </form>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="shoping-cart-total mt-50">
                        <h4 class="title-2">Tổng đơn hàng</h4>
                        <table class="table">
                            <tbody>

                                @foreach ($quote['rows'] as $row)
                                    <tr>
                                        <td>{{ $row['name'] }} × {{ $row['quantity'] }} @if ($row['gift']) <strong>Quà tặng giá 0đ</strong>@endif</td>
                                        <td>{{ number_format($row['price'] * $row['quantity'], 0, ',', '.') }} ₫</td>
                                    </tr>
                                @endforeach
                                @if ($quote['unavailableGifts'])<tr><td colspan="2">Một số suất quà đã hết hàng.</td></tr>@endif
                                @if ($quote['discount'] > 0)
                                    <tr><td>Mã {{ $quote['code'] }}</td><td>−{{ number_format($quote['discount'], 0, ',', '.') }} ₫</td></tr>
                                @endif
                                <tr>
                                    <td>Phí vận chuyển</td>
                                    <td>Miễn phí</td>
                                </tr>
                                <tr>
                                    <td><strong>Tổng thanh toán</strong></td>
                                    <td><strong
                                            class="totalPrice_Checkout">{{ number_format($totalPrice, 0, ',', '.') }}
                                            đ</strong></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
        </div>
    </div>
@endsection