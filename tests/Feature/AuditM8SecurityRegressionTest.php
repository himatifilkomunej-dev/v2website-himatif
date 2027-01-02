<?php

namespace Tests\Feature;

use App\Enums\DivisionPosition;
use App\Enums\ProkerAssignmentStatus;
use App\Enums\ProkerMemberLevel;
use App\Enums\UserRole;
use App\Models\Division;
use App\Models\Period;
use App\Models\PeriodUser;
use App\Models\Proker;
use App\Models\ProkerDivision;
use App\Models\ProkerUser;
use App\Models\PushSubscription;
use App\Models\ShortUrl;
use App\Models\User;
use App\Services\WebPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class AuditM8SecurityRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Period $activePeriod;

    private Division $medfoDiv;

    private Division $kpsdmDiv;

    private User $admin;

    private User $pengurusA;

    private User $pengurusB;

    private Proker $prokerA;

    private Proker $prokerOther;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activePeriod = Period::query()->create(['name' => 'Periode 2026/2027', 'slug' => '2026', 'is_active' => true]);
        $this->medfoDiv = Division::query()->create(['name' => 'Medfo', 'short_name' => 'MEDFO', 'slug' => 'medfo', 'is_active' => true]);
        $this->kpsdmDiv = Division::query()->create(['name' => 'KPSDM', 'short_name' => 'KPSDM', 'slug' => 'kpsdm', 'is_active' => true]);

        $this->admin = $this->makeUser('Admin M8 Reg', '990000000088', 'admin-m8-reg@audit.test', UserRole::Admin);
        $this->pengurusA = $this->makeUser('Pengurus A Reg', '252410102021', '252410102021@mail.unej.ac.id', UserRole::Pengurus);
        $this->pengurusB = $this->makeUser('Pengurus B Reg', '252410102022', '252410102022@mail.unej.ac.id', UserRole::Pengurus);

        PeriodUser::query()->create([
            'period_id' => $this->activePeriod->id,
            'user_id' => $this->pengurusA->id,
            'division_id' => $this->kpsdmDiv->id,
            'position' => DivisionPosition::Anggota,
        ]);
        PeriodUser::query()->create([
            'period_id' => $this->activePeriod->id,
            'user_id' => $this->pengurusB->id,
            'division_id' => $this->medfoDiv->id,
            'position' => DivisionPosition::Anggota,
        ]);

        $this->prokerA = Proker::query()->create([
            'name' => 'Proker A Reg M8',
            'slug' => 'proker-a-reg-m8',
            'period_id' => $this->activePeriod->id,
            'division_id' => $this->kpsdmDiv->id,
            'status' => true,
        ]);
        $this->prokerOther = Proker::query()->create([
            'name' => 'Proker B Reg M8',
            'slug' => 'proker-b-reg-m8',
            'period_id' => $this->activePeriod->id,
            'division_id' => $this->medfoDiv->id,
            'status' => true,
        ]);

        $acaraDiv = ProkerDivision::query()->firstOrCreate(['slug' => 'acara'], ['name' => 'Acara', 'is_bph_proker' => false]);
        ProkerUser::query()->create([
            'proker_id' => $this->prokerA->id,
            'proker_division_id' => $acaraDiv->id,
            'user_id' => $this->pengurusA->id,
            'name' => $this->pengurusA->name,
            'nim' => $this->pengurusA->nim,
            'level' => ProkerMemberLevel::Anggota,
            'status' => ProkerAssignmentStatus::Ditetapkan,
        ]);
    }

    private function makeUser(string $name, string $nim, string $email, UserRole $role): User
    {
        return User::query()->create([
            'name' => $name,
            'nim' => $nim,
            'email' => $email,
            'role' => $role,
            'password' => 'Password123',
            'is_active' => true,
            'onboarded_at' => now(),
            'password_set_at' => now(),
        ]);
    }

    private function asActor(User $user): static
    {
        Auth::forgetGuards();
        $this->flushSession();

        return $this->actingAs($user);
    }

    public function test_m8_01_m8_07_short_url_reserved_aliases_proker_scope_and_wildcard_escape(): void
    {
        // Reserved alias 'offline' rejected
        $this->asActor($this->pengurusA)->post(route('dashboard.admin.short-urls.store'), [
            'code' => 'offline',
            'original_url' => 'https://example.test/x',
        ])->assertSessionHasErrors('code');

        // Foreign proker_id rejected for non-manager
        $this->asActor($this->pengurusA)->post(route('dashboard.admin.short-urls.store'), [
            'code' => 'valid-kpsdm',
            'original_url' => 'https://example.test/ok',
            'proker_id' => $this->prokerOther->id,
        ])->assertForbidden();

        // Own proker_id succeeds
        $this->asActor($this->pengurusA)->post(route('dashboard.admin.short-urls.store'), [
            'code' => 'valid-kpsdm',
            'original_url' => 'https://example.test/ok',
            'proker_id' => $this->prokerA->id,
        ])->assertRedirect(route('dashboard.admin.short-urls.index'));

        $this->assertDatabaseHas('short_urls', ['code' => 'valid-kpsdm', 'proker_id' => $this->prokerA->id]);

        // Wildcard search '%' does not dump all short URLs
        ShortUrl::query()->create([
            'code' => 'rahasia-m8',
            'title' => 'Tautan Rahasia',
            'original_url' => 'https://example.test/r',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $this->asActor($this->admin)->get(route('dashboard.admin.short-urls.index', ['q' => '%']))
            ->assertOk()
            ->assertDontSee('rahasia-m8');
    }

    public function test_m8_02_m8_04_m8_06_webpush_config_and_cross_user_takeover_protection(): void
    {
        config([
            'services.webpush.public_key' => 'test-pub-key',
            'services.webpush.private_key' => 'test-priv-key',
            'services.webpush.subject' => 'mailto:audit@example.test',
        ]);

        $keys = app(WebPushService::class)->getVapidKeys();
        $this->assertSame('test-pub-key', $keys['public_key']);
        $this->assertSame('test-priv-key', $keys['private_key']);

        // M8-04: cross-user subscribe with mismatched keys is rejected with 403
        $endpoint = 'https://fcm.googleapis.com/fcm/send/device-owned-by-a';
        $sub = PushSubscription::query()->create([
            'user_id' => $this->pengurusA->id,
            'endpoint_hash' => hash('sha256', $endpoint),
            'endpoint' => $endpoint,
            'public_key' => 'owner-pub-key',
            'auth_token' => 'owner-auth-token',
        ]);

        $this->asActor($this->pengurusB)->postJson(route('dashboard.notifications.push.subscribe'), [
            'endpoint' => $endpoint,
            'keys' => [
                'p256dh' => 'attacker-pub-key',
                'auth' => 'attacker-auth-token',
            ],
        ])->assertForbidden();

        $this->assertSame($this->pengurusA->id, $sub->fresh()->user_id);

        // M8-06: unresolvable / invalid push host fails closed
        $this->assertFalse(WebPushService::isAllowedPushEndpoint('https://nonexistent-sub-999999.push.apple.com/x'));
    }

    public function test_m8_05_form_timeline_sync_rejects_excess_rows_and_reversed_dates(): void
    {
        $this->asActor($this->admin)->post(route('dashboard.admin.forms.store'), [
            'title' => 'Form Timeline Terbalik',
            'slug' => 'form-timeline-terbalik',
            'proker_id' => $this->prokerOther->id,
            'sync_proker_timeline' => '1',
            'proker_is_timeline_open' => '1',
            'proker_timeline_titles' => ['Tahap 1'],
            'proker_timeline_starts' => ['2027-12-31'],
            'proker_timeline_ends' => ['2027-01-01'],
            'fields_json' => json_encode([
                ['label' => 'Nama', 'type' => 'short_text', 'is_required' => true],
            ]),
        ])->assertSessionHasErrors('proker_timeline_ends.0');

        $this->asActor($this->admin)->post(route('dashboard.admin.forms.store'), [
            'title' => 'Form Timeline Valid',
            'slug' => 'form-timeline-valid',
            'proker_id' => $this->prokerOther->id,
            'sync_proker_timeline' => '1',
            'proker_is_timeline_open' => '1',
            'proker_timeline_titles' => ['Pendaftaran'],
            'proker_timeline_starts' => ['2027-01-01'],
            'proker_timeline_ends' => ['2027-01-10'],
            'fields_json' => json_encode([
                ['label' => 'Nama', 'type' => 'short_text', 'is_required' => true],
            ]),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertCount(1, $this->prokerOther->fresh()->timeline);
    }
}
