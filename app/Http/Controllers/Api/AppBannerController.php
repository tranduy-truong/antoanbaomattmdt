<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AppBannerController extends Controller
{
    public function index()
    {
        if (!Schema::hasTable('app_banners')) {
            return response()->json([]);
        }

        return response()->json(DB::table('app_banners')
            ->where('active', true)
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->map(fn ($banner) => [
                '_id' => (string) $banner->id,
                'image' => url('storage/'.$banner->image_path),
                'status' => 'active',
            ]));
    }
}
