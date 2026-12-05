<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AppBannerTest extends TestCase
{
    public function test_batch_upload_reorder_and_hide_banners(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->withoutMiddleware();
        Storage::fake('public');

        $this->getJson('/api/banners')->assertOk()->assertExactJson([]);
        $this->post('/admin/app-banners', ['images' => [
            UploadedFile::fake()->image('first.png'),
            UploadedFile::fake()->image('second.jpg'),
        ]])->assertRedirect()->assertSessionHasNoErrors();

        $images = $this->getJson('/api/banners')->assertOk()
            ->assertJsonCount(2)->assertJsonPath('0._id', '1')->assertJsonPath('1._id', '2')->json();
        foreach ($images as $banner) {
            Storage::disk('public')->assertExists(substr(parse_url($banner['image'], PHP_URL_PATH), strlen('/storage/')));
        }

        $this->put('/admin/app-banners/1', ['position' => 2, 'active' => 1])->assertRedirect();
        $this->getJson('/api/banners')->assertOk()->assertJsonPath('0._id', '2');
        $this->put('/admin/app-banners/2', ['position' => 0, 'active' => 0])->assertRedirect();
        $this->getJson('/api/banners')->assertOk()->assertJsonCount(1)->assertJsonPath('0._id', '1');
    }

    public function test_invalid_file_rejects_entire_batch(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->withoutMiddleware();
        Storage::fake('public');

        $this->postJson('/admin/app-banners', ['images' => [
            UploadedFile::fake()->image('valid.png'),
            UploadedFile::fake()->createWithContent('invalid.txt', 'Not an image'),
        ]])->assertUnprocessable()->assertJsonValidationErrors('images.1');

        $this->assertDatabaseCount('app_banners', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
