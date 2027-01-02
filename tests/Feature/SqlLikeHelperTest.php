<?php

namespace Tests\Feature;

use App\Enums\PostStatus;
use App\Enums\PublicationTicketStatus;
use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Models\Certificate;
use App\Models\NimRecord;
use App\Models\Period;
use App\Models\Post;
use App\Models\Proker;
use App\Models\PublicationSchedule;
use App\Models\PublicationTicket;
use App\Models\ShortUrl;
use App\Models\User;
use App\Support\SqlLike;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SqlLikeHelperTest extends TestCase
{
    use RefreshDatabase;

    public function test_escape_and_strip_wildcards_behave_safely(): void
    {
        $this->assertSame('!!', SqlLike::escape('!'));
        $this->assertSame('!%', SqlLike::escape('%'));
        $this->assertSame('!_', SqlLike::escape('_'));
        $this->assertSame('a!!b!%c!_d\\\'\"', SqlLike::escape('a!b%c_d\\\'\"'));
        $this->assertSame('abcd', SqlLike::stripWildcards('a%b_c\\!d'));
    }

    public function test_all_eight_search_endpoints_escape_wildcards_and_special_chars(): void
    {
        $admin = User::factory()->create([
            'role' => UserRole::Admin,
            'nim' => '000000000001',
            'is_active' => true,
        ]);

        $period = Period::query()->create([
            'name' => 'Periode Test 2026',
            'slug' => '2026',
            'is_active' => true,
        ]);

        $proker = Proker::query()->create([
            'period_id' => $period->id,
            'name' => 'Proker Alpha',
            'slug' => 'proker-alpha',
            'status' => true,
        ]);

        NimRecord::query()->create([
            'nim' => '242410102001',
            'name' => 'Alpha Student',
            'angkatan' => '2024',
            'status' => StudentStatus::Aktif,
        ]);

        Certificate::query()->create([
            'public_token' => 'tok-alpha-01',
            'certificate_number' => 'CERT-ALPHA-01',
            'recipient_name' => 'Alpha Recipient',
            'recipient_role' => 'Peserta',
            'title' => 'Workshop Alpha',
            'category' => 'Peserta',
            'issued_at' => now(),
        ]);

        Post::query()->create([
            'user_id' => $admin->id,
            'title' => 'Berita Alpha',
            'slug' => 'berita-alpha',
            'body' => 'Konten biasa tanpa wildcard',
            'status' => PostStatus::Published,
            'published_at' => now(),
        ]);

        ShortUrl::query()->create([
            'code' => 'alpha-link',
            'title' => 'Alpha Link',
            'original_url' => 'https://example.test/alpha',
            'created_by' => $admin->id,
        ]);

        $ticket = PublicationTicket::query()->create([
            'proker_id' => $proker->id,
            'title' => 'Tiket Alpha',
            'content_type' => 'Feed',
            'status' => PublicationTicketStatus::DraftScript,
            'created_by' => $admin->id,
        ]);

        PublicationSchedule::query()->create([
            'proker_id' => $proker->id,
            'ticket_id' => $ticket->id,
            'notes' => 'Jadwal Alpha',
            'content_type' => 'Story',
            'channel' => 'instagram',
            'publish_date' => now()->toDateString(),
            'status' => 'pending',
            'created_by' => $admin->id,
        ]);

        // Wildcard & special-char searches must return 200 and NOT match normal Alpha rows
        foreach (['%', '_', '!', '\\', "'", '"', "a!b%c_d\\'\"e"] as $term) {
            $this->get(route('frontpage.berita', ['q' => $term]))
                ->assertOk()
                ->assertViewHas('posts', fn ($posts): bool => $posts->isEmpty());

            $this->actingAs($admin)
                ->get(route('dashboard.admin.nim-records.index', ['q' => $term]))
                ->assertOk()
                ->assertViewHas('records', fn ($records): bool => $records->isEmpty());

            $this->actingAs($admin)
                ->get(route('dashboard.admin.posts.index', ['q' => $term]))
                ->assertOk()
                ->assertViewHas('posts', fn ($posts): bool => $posts->isEmpty());

            $this->actingAs($admin)
                ->get(route('dashboard.admin.short-urls.index', ['q' => $term]))
                ->assertOk()
                ->assertViewHas('shortUrls', fn ($urls): bool => $urls->isEmpty());

            $this->actingAs($admin)
                ->get(route('dashboard.publications.index', ['q' => $term]))
                ->assertOk()
                ->assertViewHas('tickets', fn ($tickets): bool => $tickets->isEmpty());

            $this->actingAs($admin)
                ->get(route('dashboard.publications.timeline.index', ['q' => $term]))
                ->assertOk()
                ->assertViewHas('schedules', fn ($schedules): bool => $schedules->isEmpty());
        }

        $this->get(route('frontpage.nim-checker', ['q' => '%%%%']))
            ->assertOk()
            ->assertViewHas('nims', fn ($nims): bool => $nims->isEmpty());

        $this->get(route('frontpage.nim-checker', ['q' => 'ab!%cd']))
            ->assertOk()
            ->assertViewHas('nims', fn ($nims): bool => $nims->isEmpty());

        $this->get(route('frontpage.certificates.index', ['q' => '!!!!']))
            ->assertOk()
            ->assertViewHas('certificates', fn ($certs): bool => $certs->isEmpty());

        $this->get(route('frontpage.certificates.index', ['q' => 'ab%cd']))
            ->assertOk()
            ->assertViewHas('certificates', fn ($certs): bool => $certs->isEmpty());

        // Normal searches still match
        $this->get(route('frontpage.berita', ['q' => 'Alpha']))
            ->assertOk()
            ->assertViewHas('posts', fn ($posts): bool => $posts->total() === 1);

        $this->get(route('frontpage.nim-checker', ['q' => '242410102001']))
            ->assertOk()
            ->assertViewHas('nims', fn ($nims): bool => $nims->count() === 1);

        $this->get(route('frontpage.certificates.index', ['q' => 'Alpha']))
            ->assertOk()
            ->assertViewHas('certificates', fn ($certs): bool => $certs->count() === 1);
    }
}
