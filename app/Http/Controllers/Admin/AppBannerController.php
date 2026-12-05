<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class AppBannerController extends Controller
{
    public function index()
    {
        return view('admin.pages.app-banners', [
            'banners' => DB::table('app_banners')->orderBy('position')->orderBy('id')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'images' => ['required', 'array', 'min:1', 'max:10'],
            'images.*' => ['required', 'file', 'mimes:jpeg,png,webp', 'max:4096'],
        ], [
            'images.required' => 'Hãy chọn ít nhất một ảnh banner.',
            'images.max' => 'Mỗi lần có thể đăng tối đa 10 ảnh.',
            'images.*.mimes' => 'Banner phải là ảnh JPG, PNG hoặc WebP.',
            'images.*.max' => 'Mỗi ảnh tối đa 4 MB.',
        ]);

        $paths = [];
        try {
            foreach ($request->file('images') as $image) {
                $path = $image->store('app-banners', 'public');
                if (!$path) {
                    throw new RuntimeException('Could not save banner image.');
                }
                $paths[] = $path;
            }
            DB::table('app_banners')->insert(array_map(fn ($path) => [
                'image_path' => $path,
                'position' => 0,
                'active' => true,
            ], $paths));
        } catch (Throwable $exception) {
            Storage::disk('public')->delete($paths);
            report($exception);
            return back()->withErrors(['images' => 'Chưa lưu được banner. Vui lòng thử lại.']);
        }

        return back()->with('success', count($paths).' banner đã được đăng lên app.');
    }

    public function update(Request $request, int $banner)
    {
        $fields = $request->validate([
            'position' => ['required', 'integer', 'between:0,9999'],
            'active' => ['required', 'boolean'],
        ]);
        $query = DB::table('app_banners')->where('id', $banner);
        abort_unless($query->exists(), 404);
        $query->update($fields);

        return back()->with('success', 'Đã cập nhật banner.');
    }
}
