<?php

namespace Tests\Feature;

use App\Enums\PostStatus;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Category;
use App\Models\Post;
use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class AuditM9BSecurityRegressionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::query()->create([
            'name' => 'Admin M9B Reg',
            'nim' => '990000000192',
            'email' => 'admin-m9b-reg@audit.test',
            'role' => UserRole::Admin,
            'password' => 'Password123',
            'is_active' => true,
            'onboarded_at' => now(),
            'password_set_at' => now(),
        ]);
    }

    private function asAdmin(): static
    {
        Auth::forgetGuards();
        $this->flushSession();

        return $this->actingAs($this->admin);
    }

    public function test_m9b_01_site_settings_json_blocks_home_bph_photos_and_logs_activity(): void
    {
        $bphSetting = SiteSetting::ensureHomeBphPhotosSetting();

        $this->asAdmin()->put(route('dashboard.admin.site-settings.update', $bphSetting), [
            'label' => 'Foto BPH',
            'editor_mode' => 'json',
            'data_json' => json_encode(['ketum' => ['path' => 'https://evil.example/a.png', 'alt' => 'x']]),
        ])->assertForbidden();

        $normalSetting = SiteSetting::query()->create([
            'group' => 'beranda',
            'key' => 'header-uji-m9b',
            'label' => 'Header Uji',
            'data' => ['title' => 'Lama'],
        ]);

        $logsBefore = ActivityLog::query()->count();
        $this->asAdmin()->put(route('dashboard.admin.site-settings.update', $normalSetting), [
            'label' => 'Header Uji',
            'editor_mode' => 'json',
            'data_json' => json_encode(['title' => 'Baru']),
        ])->assertRedirect(route('dashboard.admin.site-settings.index'));

        $this->assertSame($logsBefore + 1, ActivityLog::query()->count());
        $this->assertSame('Baru', $normalSetting->fresh()->data['title']);
    }

    public function test_m9b_02_alumni_instagram_validation_and_category_in_use_guard(): void
    {
        $this->asAdmin()->post(route('dashboard.admin.review-alumni.store'), [
            'name' => 'Alumni Uji',
            'experience' => 'Kerja bagus',
            'instagram' => 'javascript:alert(1)',
        ])->assertSessionHasErrors('instagram');

        $this->asAdmin()->post(route('dashboard.admin.review-alumni.store'), [
            'name' => 'Alumni Valid',
            'experience' => 'Kerja bagus',
            'instagram' => 'https://www.instagram.com/himatifunej',
        ])->assertRedirect(route('dashboard.admin.review-alumni.index'));

        $cat = Category::query()->create(['name' => 'Berita M9B', 'slug' => 'berita-m9b']);
        Post::query()->create([
            'user_id' => $this->admin->id,
            'category_id' => $cat->id,
            'title' => 'Post Terkait M9B',
            'slug' => 'post-terkait-m9b',
            'body' => '<p>Isi berita</p>',
            'status' => PostStatus::Published,
            'published_at' => now(),
        ]);

        $this->asAdmin()->delete(route('dashboard.admin.categories.destroy', $cat))
            ->assertRedirect(route('dashboard.admin.categories.index'));
        $this->assertDatabaseHas('categories', ['id' => $cat->id]);
    }

    public function test_m9b_03_post_and_berita_search_escape_wildcards(): void
    {
        $cat = Category::query()->create(['name' => 'Umum M9B', 'slug' => 'umum-m9b']);
        Post::query()->create([
            'user_id' => $this->admin->id,
            'category_id' => $cat->id,
            'title' => 'Pengumuman Resmi M9B',
            'slug' => 'pengumuman-resmi-m9b',
            'body' => '<p>Isi resmi</p>',
            'status' => PostStatus::Published,
            'published_at' => now(),
        ]);

        $this->asAdmin()->get(route('dashboard.admin.posts.index', ['q' => '%']))
            ->assertOk()
            ->assertDontSee('Pengumuman Resmi M9B');

        $this->get(route('frontpage.berita', ['q' => '%']))
            ->assertOk()
            ->assertViewHas('posts', fn ($posts): bool => $posts->isEmpty());
    }
}
