@extends('layouts.admin')
@section('title', 'Khuyến mãi')
@section('content')
<div class="right_col" role="main">
    <h2>Khuyến mãi và mã giảm giá</h2>
    @if (session('promotion_success'))<p class="alert alert-success">{{ session('promotion_success') }}</p>@endif
    @if ($errors->any())
        <ul class="alert alert-danger">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    @endif
    <div class="x_panel">
        <h3>{{ $editing->exists ? 'Sửa chương trình' : 'Tạo chương trình' }}</h3>
        <form method="POST" action="{{ $editing->exists ? route('admin.promotions.update', $editing) : route('admin.promotions.store') }}">
            @csrf
            @if ($editing->exists) @method('PUT') @endif
            <div class="row">
                <label class="col-sm-6">Tên chương trình
                    <input class="form-control" name="name" maxlength="120" value="{{ old('name', $editing->name) }}" required>
                </label>
                <label class="col-sm-6">Loại khuyến mãi
                    <select class="form-control" name="type" id="promotion-type">
                        @foreach (['gift' => 'Mua X tặng Y', 'percent' => 'Giảm giá sản phẩm theo %', 'voucher' => 'Mã giảm giá đơn hàng'] as $value => $label)
                            <option value="{{ $value }}" @selected(old('type', $editing->type) === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
            <div class="row">
                @foreach (['product_id' => 'Sản phẩm áp dụng', 'gift_product_id' => 'Sản phẩm tặng'] as $field => $label)
                    <label class="col-sm-6" data-promotion-for="{{ $field === 'product_id' ? 'gift percent' : 'gift' }}">{{ $label }}
                        <select class="form-control" name="{{ $field }}">
                            <option value="">Chọn sản phẩm</option>
                            @foreach ($products as $product)
                                <option value="{{ $product->id }}" @selected((string) old($field, $editing->$field) === (string) $product->id)>{{ $product->name }}</option>
                            @endforeach
                        </select>
                    </label>
                @endforeach
                @foreach ([
                    'buy_quantity' => ['Số lượng mua để nhận một suất quà', 'gift', 1, 999],
                    'gift_quantity' => ['Số lượng tặng mỗi suất', 'gift', 1, 999],
                    'max_gifts' => ['Tối đa quà mỗi đơn (không bắt buộc)', 'gift', 1, 999],
                    'percent' => ['Phần trăm giảm', 'percent voucher', 1, 99],
                    'min_total' => ['Tiền hàng tối thiểu (₫)', 'voucher', 0, null],
                    'max_discount' => ['Tiền giảm tối đa (₫, không bắt buộc)', 'voucher', 1, null],
                    'usage_limit' => ['Tổng số lượt dùng mã', 'voucher', 1, 1000000],
                ] as $field => [$label, $types, $min, $max])
                    <label class="col-sm-6" data-promotion-for="{{ $types }}">{{ $label }}
                        <input class="form-control" type="number" name="{{ $field }}" min="{{ $min }}" @if ($max) max="{{ $max }}" @endif
                            value="{{ old($field, $editing->$field ?? ($field === 'min_total' ? 0 : '')) }}">
                    </label>
                @endforeach
                <label class="col-sm-6" data-promotion-for="voucher">Mã giảm giá
                    <input class="form-control" name="code" maxlength="32" value="{{ old('code', $editing->code) }}">
                </label>
            </div>
            <div class="row">
                <label class="col-sm-6">Bắt đầu (giờ hệ thống)
                    <input class="form-control" type="datetime-local" name="starts_at" value="{{ old('starts_at', $editing->starts_at?->format('Y-m-d\TH:i')) }}">
                </label>
                <label class="col-sm-6">Kết thúc (giờ hệ thống)
                    <input class="form-control" type="datetime-local" name="ends_at" value="{{ old('ends_at', $editing->ends_at?->format('Y-m-d\TH:i')) }}">
                </label>
            </div>
            <input type="hidden" name="enabled" value="0">
            <label><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $editing->enabled))> Bật chương trình</label>
            <p><button type="submit" class="btn btn-success">Lưu chương trình</button>
                @if ($editing->exists)<a class="btn btn-default" href="{{ route('admin.promotions.index') }}">Tạo chương trình khác</a>@endif
            </p>
        </form>
    </div>
    <div class="x_panel table-responsive">
        <table class="table">
            <thead><tr><th>Chương trình</th><th>Ưu đãi</th><th>Thời gian</th><th>Trạng thái</th><th></th></tr></thead>
            <tbody>
                @forelse ($promotions as $promotion)
                    <tr>
                        <td>{{ $promotion->name }}</td>
                        <td>
                            @if ($promotion->type === 'gift')
                                Mua {{ $promotion->buy_quantity }} {{ $promotion->product?->name }},
                                tặng {{ $promotion->gift_quantity }} {{ $promotion->giftProduct?->name }}
                            @elseif ($promotion->type === 'percent')
                                {{ $promotion->product?->name }} giảm {{ $promotion->percent }}%
                            @else
                                {{ $promotion->code }} · giảm {{ $promotion->percent }}% · {{ $promotion->used }}/{{ $promotion->usage_limit }} lượt
                            @endif
                        </td>
                        <td>{{ $promotion->starts_at?->format('d/m/Y H:i') ?? 'Ngay khi bật' }} – {{ $promotion->ends_at?->format('d/m/Y H:i') ?? 'Không giới hạn' }}</td>
                        <td>{{ $promotion->enabled ? 'Đã bật' : 'Đã tắt' }}</td>
                        <td><a href="{{ route('admin.promotions.index', ['edit' => $promotion->id]) }}">Sửa</a></td>
                    </tr>
                @empty
                    <tr><td colspan="5">Chưa có chương trình.</td></tr>
                @endforelse
            </tbody>
        </table>
        {{ $promotions->links() }}
    </div>
</div>
<script>
    const promotionType = document.getElementById('promotion-type');
    function showPromotionFields() {
        document.querySelectorAll('[data-promotion-for]').forEach(group => {
            const visible = group.dataset.promotionFor.split(' ').includes(promotionType.value);
            group.style.display = visible ? '' : 'none';
            group.querySelector('input, select').disabled = !visible;
        });
    }
    promotionType.addEventListener('change', showPromotionFields);
    showPromotionFields();
</script>
@endsection
