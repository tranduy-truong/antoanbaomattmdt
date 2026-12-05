<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Promotion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PromotionController extends Controller
{
    public function index(Request $request)
    {
        $editing = $request->filled('edit') ? Promotion::findOrFail($request->integer('edit')) : new Promotion();
        return view('admin.pages.promotions', [
            'editing' => $editing,
            'promotions' => Promotion::with(['product', 'giftProduct'])->latest('id')->paginate(20),
            'products' => Product::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function save(Request $request, ?Promotion $promotion = null)
    {
        $type = $request->input('type');
        if ($type === 'voucher' && is_string($request->input('code'))) {
            $request->merge(['code' => strtoupper(trim($request->input('code')))]);
        }
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'type' => ['required', Rule::in(['percent', 'gift', 'voucher'])],
            'enabled' => 'sometimes|boolean',
            'product_id' => 'exclude_if:type,voucher|required|exists:products,id',
            'gift_product_id' => 'exclude_unless:type,gift|required|exists:products,id',
            'buy_quantity' => 'exclude_unless:type,gift|required|integer|between:1,999',
            'gift_quantity' => 'exclude_unless:type,gift|required|integer|between:1,999',
            'max_gifts' => 'exclude_unless:type,gift|nullable|integer|between:1,999',
            'percent' => 'exclude_if:type,gift|required|integer|between:1,99',
            'code' => ['exclude_unless:type,voucher', 'required', 'regex:/^[A-Z0-9_-]{2,32}$/',
                $promotion ? Rule::unique('promotions', 'code')->ignore($promotion) : Rule::unique('promotions', 'code')],
            'min_total' => 'exclude_unless:type,voucher|required|integer|min:0|max:9999999999',
            'max_discount' => 'exclude_unless:type,voucher|nullable|integer|min:1|max:9999999999',
            'usage_limit' => 'exclude_unless:type,voucher|required|integer|between:1,1000000',
            'starts_at' => 'nullable|date',
            'ends_at' => ['nullable', 'date', Rule::when($request->filled('starts_at'), ['after:starts_at'])],
        ]);
        if ($type === 'gift' && isset($data['max_gifts']) && $data['max_gifts'] < $data['gift_quantity']) {
            throw ValidationException::withMessages(['max_gifts' => 'Giới hạn mỗi đơn phải đủ cho ít nhất một suất quà.']);
        }
        $values = $data + array_fill_keys([
            'product_id', 'gift_product_id', 'buy_quantity', 'gift_quantity', 'max_gifts', 'percent',
            'code', 'min_total', 'max_discount', 'usage_limit', 'starts_at', 'ends_at',
        ], null);
        $values['enabled'] = $request->boolean('enabled');
        DB::transaction(function () use ($promotion, $values) {
            if (!$promotion) {
                Promotion::create($values);
                return;
            }
            $current = Promotion::whereKey($promotion->id)->lockForUpdate()->firstOrFail();
            if ($current->used > 0 && ($values['type'] !== 'voucher' ||
                $values['code'] !== $current->code || $values['usage_limit'] < $current->used)) {
                throw ValidationException::withMessages(['code' => 'Mã đã được dùng. Giữ nguyên mã và đặt hạn mức từ số lượt đã dùng trở lên.']);
            }
            $current->update($values);
        });

        return redirect()->route('admin.promotions.index')->with('promotion_success', 'Đã lưu chương trình khuyến mãi.');
    }
}
