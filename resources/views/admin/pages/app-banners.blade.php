@extends('layouts.admin')

@section('title', 'Banner ứng dụng')
@section('content')
<div class="right_col" role="main">
    <div class="x_panel">
        <div class="x_title"><h2>Banner trên ứng dụng</h2><div class="clearfix"></div></div>
        <div class="x_content">
            @if(session('success'))
                <div class="alert alert-success" role="status">{{ session('success') }}</div>
            @endif
            @if($errors->any())
                <div class="alert alert-danger" role="alert">
                    @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
                </div>
            @endif
            <form method="post" action="{{ route('admin.app-banners.store') }}" enctype="multipart/form-data">
                @csrf
                <div class="form-group">
                    <label for="banner-images">Ảnh banner</label>
                    <input id="banner-images" name="images[]" type="file" class="form-control" accept="image/jpeg,image/png,image/webp" multiple required aria-describedby="banner-hint">
                    <p class="help-block" id="banner-hint">Chọn tối đa 10 ảnh JPG, PNG hoặc WebP. Mỗi ảnh tối đa 4 MB. Ảnh ngang khoảng 2,2:1 phù hợp với khung trên trang chủ.</p>
                </div>
                <button class="btn btn-success" type="submit">Đăng banner</button>
            </form>

            <hr>
            <h3>Banner đã đăng</h3>
            <p>Số thứ tự nhỏ hơn sẽ hiển thị trước. Các ảnh cùng số được xếp theo thứ tự đăng.</p>
            @forelse($banners as $banner)
                <form class="row" style="margin-bottom:16px" method="post" action="{{ route('admin.app-banners.update', $banner->id) }}">
                    @csrf
                    @method('PUT')
                    <div class="col-sm-5">
                        <img src="{{ url('storage/'.$banner->image_path) }}" class="img-responsive img-thumbnail" style="max-height:110px" alt="Banner {{ $banner->id }}" loading="lazy">
                    </div>
                    <div class="col-sm-3">
                        <label for="position-{{ $banner->id }}">Thứ tự</label>
                        <input class="form-control" id="position-{{ $banner->id }}" type="number" min="0" max="9999" name="position" value="{{ $banner->position }}" required>
                    </div>
                    <div class="col-sm-4">
                        <label for="active-{{ $banner->id }}">Trạng thái</label>
                        <select class="form-control" id="active-{{ $banner->id }}" name="active">
                            <option value="1" @selected($banner->active)>Hiển thị</option>
                            <option value="0" @selected(!$banner->active)>Ẩn</option>
                        </select>
                        <button type="submit" class="btn btn-default" style="margin-top:8px">Lưu thay đổi</button>
                    </div>
                </form>
            @empty
                <p>Chưa có banner.</p>
            @endforelse
        </div>
    </div>
</div>
@endsection
