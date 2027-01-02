<?php

namespace Tests\Feature;

use App\Enums\DivisionPosition;
use App\Enums\ProkerAssignmentStatus;
use App\Enums\ProkerMemberLevel;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Division;
use App\Models\Period;
use App\Models\PeriodUser;
use App\Models\PlottingWindow;
use App\Models\Proker;
use App\Models\ProkerDivision;
use App\Models\ProkerDivisionQuota;
use App\Models\ProkerUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class AuditM7SecurityRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Period $activePeriod;

    private Period $otherPeriod;

    private Division $bphUmumDiv;

    private Division $pemtekDiv;

    private Division $medfoDiv;

    private User $admin;

    private User $ketum;

    private User $pemtekStaff;

    private User $memberP1;

    private User $memberP2;

    private User $bphProkerDirect;

    private Proker $directProker;

    private Proker $selfProker;

    private Proker $otherPeriodProker;

    private ProkerDivision $acaraDiv;

    private ProkerDivision $ketuaPanitiaDiv;

    private PlottingWindow $window;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activePeriod = Period::query()->create(['name' => 'Periode 2026/2027', 'slug' => '2026', 'is_active' => true]);
        $this->otherPeriod = Period::query()->create(['name' => 'Periode 2025/2026', 'slug' => '2025', 'is_active' => false]);

        $this->bphUmumDiv = Division::query()->create(['name' => 'BPH Umum', 'short_name' => 'BPH', 'slug' => 'bph-umum', 'is_active' => true]);
        $this->pemtekDiv = Division::query()->create(['name' => 'Pengembangan Teknologi', 'short_name' => 'PEMTEK', 'slug' => 'pengembangan-teknologi', 'is_active' => true]);
        $this->medfoDiv = Division::query()->create(['name' => 'Medfo', 'short_name' => 'MEDFO', 'slug' => 'medfo', 'is_active' => true]);

        $this->admin = $this->makeUser('Admin M7 Reg', '990000000077', 'admin-m7-reg@audit.test', UserRole::Admin);
        $this->ketum = $this->makeUser('Ketum M7 Reg', '232410102011', '232410102011@mail.unej.ac.id', UserRole::Pengurus);
        $this->pemtekStaff = $this->makeUser('Staff Pemtek Reg', '242410102013', '242410102013@mail.unej.ac.id', UserRole::Pengurus);
        $this->memberP1 = $this->makeUser('Anggota P1 Reg', '262410102014', '262410102014@mail.unej.ac.id', UserRole::Pengurus, 2026);
        $this->memberP2 = $this->makeUser('Anggota P2 Reg', '252410102016', '252410102016@mail.unej.ac.id', UserRole::Pengurus, 2025);
        $this->bphProkerDirect = $this->makeUser('Ketupel Direct Reg', '252410102015', '252410102015@mail.unej.ac.id', UserRole::Pengurus, 2025);

        $this->assignPeriod($this->ketum, $this->activePeriod, $this->bphUmumDiv, DivisionPosition::KetuaUmum);
        $this->assignPeriod($this->pemtekStaff, $this->activePeriod, $this->pemtekDiv, DivisionPosition::Anggota);
        $this->assignPeriod($this->memberP1, $this->activePeriod, $this->medfoDiv, DivisionPosition::Anggota);
        $this->assignPeriod($this->memberP2, $this->otherPeriod, $this->medfoDiv, DivisionPosition::Anggota);
        $this->assignPeriod($this->memberP2, $this->activePeriod, $this->medfoDiv, DivisionPosition::Anggota);
        $this->assignPeriod($this->bphProkerDirect, $this->activePeriod, $this->medfoDiv, DivisionPosition::Anggota);

        $this->acaraDiv = ProkerDivision::query()->firstOrCreate(['slug' => 'acara'], ['name' => 'Acara', 'is_bph_proker' => false]);
        $this->ketuaPanitiaDiv = ProkerDivision::query()->firstOrCreate(['slug' => 'ketua-panitia'], ['name' => 'Ketua Panitia', 'is_bph_proker' => true]);

        $this->directProker = Proker::query()->create([
            'name' => 'Direct Reg',
            'slug' => 'direct-reg',
            'period_id' => $this->activePeriod->id,
            'division_id' => $this->medfoDiv->id,
            'status' => true,
            'is_self_plotting_open' => false,
            'allows_external_committee' => false,
            'allow_first_period_co' => false,
            'counts_toward_plotting_limit' => true,
        ]);
        $this->selfProker = Proker::query()->create([
            'name' => 'Self Reg',
            'slug' => 'self-reg',
            'period_id' => $this->activePeriod->id,
            'division_id' => $this->medfoDiv->id,
            'status' => true,
            'is_self_plotting_open' => true,
            'allows_external_committee' => false,
            'allow_first_period_co' => false,
            'counts_toward_plotting_limit' => true,
        ]);
        $this->otherPeriodProker = Proker::query()->create([
            'name' => 'Other Period Reg',
            'slug' => 'other-period-reg',
            'period_id' => $this->otherPeriod->id,
            'division_id' => $this->medfoDiv->id,
            'status' => true,
            'is_self_plotting_open' => true,
            'counts_toward_plotting_limit' => true,
        ]);

        ProkerDivisionQuota::query()->create([
            'proker_id' => $this->directProker->id,
            'proker_division_id' => $this->acaraDiv->id,
            'quota' => 1,
            'external_quota' => 0,
        ]);
        ProkerDivisionQuota::query()->create([
            'proker_id' => $this->selfProker->id,
            'proker_division_id' => $this->acaraDiv->id,
            'quota' => 2,
            'external_quota' => 0,
        ]);
        ProkerDivisionQuota::query()->create([
            'proker_id' => $this->otherPeriodProker->id,
            'proker_division_id' => $this->acaraDiv->id,
            'quota' => 2,
            'external_quota' => 0,
        ]);

        ProkerUser::query()->create([
            'proker_id' => $this->directProker->id,
            'proker_division_id' => $this->ketuaPanitiaDiv->id,
            'user_id' => $this->bphProkerDirect->id,
            'name' => $this->bphProkerDirect->name,
            'nim' => $this->bphProkerDirect->nim,
            'level' => ProkerMemberLevel::BphProker,
            'status' => ProkerAssignmentStatus::Ditetapkan,
        ]);

        $this->window = PlottingWindow::query()->create([
            'period_id' => $this->activePeriod->id,
            'is_open' => false,
            'opened_at' => now()->subDay(),
            'is_finalized' => false,
            'max_same_division' => 1,
            'min_prokers' => 1,
            'max_prokers' => 1,
            'count_bph_proker_toward_limit' => true,
        ]);
    }

    private function makeUser(string $name, string $nim, string $email, UserRole $role, ?int $yearEntry = null): User
    {
        return User::query()->create([
            'name' => $name,
            'nim' => $nim,
            'email' => $email,
            'role' => $role,
            'year_entry' => $yearEntry,
            'password' => 'Password123',
            'is_active' => true,
            'onboarded_at' => now(),
            'password_set_at' => now(),
        ]);
    }

    private function assignPeriod(User $user, Period $period, Division $division, DivisionPosition $pos): void
    {
        PeriodUser::query()->create([
            'period_id' => $period->id,
            'user_id' => $user->id,
            'division_id' => $division->id,
            'position' => $pos,
        ]);
    }

    private function asActor(User $user): static
    {
        Auth::forgetGuards();
        $this->flushSession();

        return $this->actingAs($user);
    }

    public function test_m7_01_direct_committee_enforces_co_limit_and_max_prokers_while_allowing_valid_member(): void
    {
        // Rejects 1st-period CO when allow_first_period_co = false
        $this->asActor($this->bphProkerDirect)->post(route('dashboard.pengurus.prokers.committee.store', $this->directProker), [
            'user_id' => $this->memberP1->id,
            'proker_division_id' => $this->acaraDiv->id,
            'level' => ProkerMemberLevel::Co->value,
        ])->assertSessionHasErrors('committee');

        // Allows valid 2nd-period CO within quota=1 and max_prokers=1
        $this->asActor($this->bphProkerDirect)->post(route('dashboard.pengurus.prokers.committee.store', $this->directProker), [
            'user_id' => $this->memberP2->id,
            'proker_division_id' => $this->acaraDiv->id,
            'level' => ProkerMemberLevel::Co->value,
        ])->assertSessionHasNoErrors();

        // Rejects 2nd member because quota=1 is full
        $this->asActor($this->bphProkerDirect)->post(route('dashboard.pengurus.prokers.committee.store', $this->directProker), [
            'user_id' => $this->memberP1->id,
            'proker_division_id' => $this->acaraDiv->id,
            'level' => ProkerMemberLevel::Anggota->value,
        ])->assertSessionHasErrors('committee');
    }

    public function test_m7_02_admin_committee_respects_external_toggle_and_finalized_delete_guard(): void
    {
        $this->window->update(['is_finalized' => true, 'finalized_at' => now()]);

        $this->asActor($this->pemtekStaff)->post(route('dashboard.admin.prokers.committee.store', $this->selfProker), [
            'proker_division_id' => $this->acaraDiv->id,
            'name' => 'Eksternal Ditolak',
            'nim' => '252410102099',
        ])->assertSessionHasErrors('committee');
        $this->assertFalse((bool) $this->selfProker->fresh()->allows_external_committee);

        $bphRow = ProkerUser::query()->where('proker_id', $this->directProker->id)->where('level', ProkerMemberLevel::BphProker)->firstOrFail();
        $this->asActor($this->admin)->delete(route('dashboard.admin.prokers.committee.destroy', [$this->directProker, $bphRow]))
            ->assertSessionHasErrors('committee');
        $this->assertDatabaseHas('proker_users', ['id' => $bphRow->id]);
    }

    public function test_m7_03_m7_06_autofill_blocks_other_period_and_manual_assign_blocks_foreign_division(): void
    {
        // M7-03: cross-period proker skipped
        $res = $this->asActor($this->ketum)->postJson(route('dashboard.plotting.auto-fill.commit'), [
            'period_id' => $this->activePeriod->id,
            'placements' => [[
                'user_id' => $this->memberP1->id,
                'proker_id' => $this->otherPeriodProker->id,
                'proker_division_id' => $this->acaraDiv->id,
            ]],
        ])->assertOk();
        $this->assertSame(0, $res->json('applied'));
        $this->assertSame(1, $res->json('skipped'));

        // M7-06: custom division belonging to selfProker rejected on directProker
        $customDiv = ProkerDivision::query()->create([
            'proker_id' => $this->selfProker->id,
            'name' => 'SIE Khusus Self',
            'slug' => 'sie-khusus-self-reg',
            'is_bph_proker' => false,
            'is_active' => true,
        ]);
        ProkerDivisionQuota::query()->create([
            'proker_id' => $this->directProker->id,
            'proker_division_id' => $customDiv->id,
            'quota' => 2,
        ]);
        $this->asActor($this->ketum)->postJson(route('dashboard.plotting.manual-assign'), [
            'user_id' => $this->memberP1->id,
            'proker_id' => $this->directProker->id,
            'proker_division_id' => $customDiv->id,
        ])->assertStatus(422);
    }

    public function test_m7_04_bph_assign_after_finalized_requires_reason_and_logs_activity(): void
    {
        $this->window->update(['is_finalized' => true, 'finalized_at' => now()]);
        $logsBefore = ActivityLog::query()->count();

        $this->asActor($this->ketum)->post(route('dashboard.plotting.bph.assign', $this->directProker), [
            'ketua_pelaksana_id' => null,
            'sekretaris_id' => null,
            'bendahara_id' => null,
        ])->assertSessionHasErrors('plotting');

        $this->asActor($this->ketum)->post(route('dashboard.plotting.bph.assign', $this->directProker), [
            'ketua_pelaksana_id' => null,
            'sekretaris_id' => null,
            'bendahara_id' => null,
            'correction_reason' => 'Penggantian atas izin Ketum',
        ])->assertRedirect();

        $this->assertSame($logsBefore + 1, ActivityLog::query()->count());
        $this->assertDatabaseMissing('proker_users', [
            'proker_id' => $this->directProker->id,
            'level' => ProkerMemberLevel::BphProker->value,
        ]);
    }
}
