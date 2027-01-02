<?php

namespace Tests\Feature;

use App\Enums\DivisionPosition;
use App\Enums\ProkerAssignmentStatus;
use App\Enums\ProkerMemberLevel;
use App\Enums\PublicationTicketStatus;
use App\Enums\UserRole;
use App\Models\Division;
use App\Models\Period;
use App\Models\PeriodUser;
use App\Models\Proker;
use App\Models\ProkerDivision;
use App\Models\ProkerUser;
use App\Models\PublicationSchedule;
use App\Models\PublicationTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class AuditM9ASecurityRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Period $oldPeriod;

    private Period $activePeriod;

    private Division $medsosDiv;

    private Division $kpsdmDiv;

    private User $admin;

    private User $medsosUser;

    private User $bphProkerA;

    private User $coHumasOld;

    private Proker $prokerA;

    private Proker $prokerB;

    private Proker $oldProker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->oldPeriod = Period::query()->create(['name' => 'Periode 2025/2026', 'slug' => '2025', 'is_active' => false]);
        $this->activePeriod = Period::query()->create(['name' => 'Periode 2026/2027', 'slug' => '2026', 'is_active' => true]);

        $this->medsosDiv = Division::query()->create(['name' => 'Media Sosial', 'short_name' => 'MEDSOS', 'slug' => 'media-sosial', 'is_active' => true]);
        $this->kpsdmDiv = Division::query()->create(['name' => 'KPSDM', 'short_name' => 'KPSDM', 'slug' => 'kpsdm', 'is_active' => true]);

        $this->admin = $this->makeUser('Admin M9A Reg', '990000000191', 'admin-m9a-reg@audit.test', UserRole::Admin);
        $this->medsosUser = $this->makeUser('Medsos M9A Reg', '252410102030', '252410102030@mail.unej.ac.id', UserRole::Pengurus);
        $this->bphProkerA = $this->makeUser('BPH Proker A Reg', '252410102031', '252410102031@mail.unej.ac.id', UserRole::Pengurus);
        $this->coHumasOld = $this->makeUser('CO Humas Old Reg', '242410102032', '242410102032@mail.unej.ac.id', UserRole::Pengurus);

        PeriodUser::query()->create(['period_id' => $this->activePeriod->id, 'user_id' => $this->medsosUser->id, 'division_id' => $this->medsosDiv->id, 'position' => DivisionPosition::Anggota]);
        PeriodUser::query()->create(['period_id' => $this->activePeriod->id, 'user_id' => $this->bphProkerA->id, 'division_id' => $this->kpsdmDiv->id, 'position' => DivisionPosition::Anggota]);
        PeriodUser::query()->create(['period_id' => $this->activePeriod->id, 'user_id' => $this->coHumasOld->id, 'division_id' => $this->kpsdmDiv->id, 'position' => DivisionPosition::Anggota]);

        $this->prokerA = Proker::query()->create(['name' => 'Proker A Reg M9A', 'slug' => 'proker-a-reg-m9a', 'period_id' => $this->activePeriod->id, 'division_id' => $this->kpsdmDiv->id, 'status' => true]);
        $this->prokerB = Proker::query()->create(['name' => 'Proker B Reg M9A', 'slug' => 'proker-b-reg-m9a', 'period_id' => $this->activePeriod->id, 'division_id' => $this->kpsdmDiv->id, 'status' => true]);
        $this->oldProker = Proker::query()->create(['name' => 'Proker Lama Reg M9A', 'slug' => 'proker-lama-reg-m9a', 'period_id' => $this->oldPeriod->id, 'division_id' => $this->kpsdmDiv->id, 'status' => false]);

        $bphDiv = ProkerDivision::query()->firstOrCreate(['slug' => 'ketua-panitia'], ['name' => 'Ketua Panitia', 'is_bph_proker' => true]);
        $humasDiv = ProkerDivision::query()->firstOrCreate(['slug' => 'humas'], ['name' => 'Humas', 'is_bph_proker' => false]);

        ProkerUser::query()->create([
            'proker_id' => $this->prokerA->id,
            'proker_division_id' => $bphDiv->id,
            'user_id' => $this->bphProkerA->id,
            'name' => $this->bphProkerA->name,
            'nim' => $this->bphProkerA->nim,
            'level' => ProkerMemberLevel::BphProker,
            'status' => ProkerAssignmentStatus::Ditetapkan,
        ]);

        ProkerUser::query()->create([
            'proker_id' => $this->oldProker->id,
            'proker_division_id' => $humasDiv->id,
            'user_id' => $this->coHumasOld->id,
            'name' => $this->coHumasOld->name,
            'nim' => $this->coHumasOld->nim,
            'level' => ProkerMemberLevel::Co,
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

    public function test_m9a_01_timeline_hides_foreign_ticket_script_while_medsos_sees_all(): void
    {
        $ticketB = PublicationTicket::query()->create([
            'proker_id' => $this->prokerB->id,
            'created_by' => $this->admin->id,
            'title' => 'Pengumuman B Reg',
            'content_type' => 'Poster',
            'status' => PublicationTicketStatus::DraftScript,
            'script_content' => 'SKRIP_RAHASIA_B_REG',
            'design_url' => 'https://drive.google.com/file/d/RAHASIA_B_REG/view',
        ]);

        PublicationSchedule::query()->create([
            'proker_id' => $this->prokerB->id,
            'ticket_id' => $ticketB->id,
            'created_by' => $this->admin->id,
            'channel' => 'instagram',
            'publish_date' => now()->addDays(7)->toDateString(),
            'content_type' => 'FEED',
            'notes' => 'Slot Proker B Reg',
            'status' => 'pending',
        ]);

        // BPH Proker A sees schedule slot for clash coordination, NOT foreign script/design
        $this->asActor($this->bphProkerA)->get(route('dashboard.publications.timeline.index'))
            ->assertOk()
            ->assertSee('Slot Proker B Reg')
            ->assertDontSee('SKRIP_RAHASIA_B_REG')
            ->assertDontSee('RAHASIA_B_REG');

        // Medsos still sees full linked content
        $this->asActor($this->medsosUser)->get(route('dashboard.publications.timeline.index'))
            ->assertOk()
            ->assertSee('SKRIP_RAHASIA_B_REG');
    }

    public function test_m9a_02_m9a_03_m9a_04_m9a_05_guards(): void
    {
        // M9A-02: inactive past-period CO Humas cannot create ticket on oldProker
        $this->assertFalse(PublicationTicket::userCanCreateForProker($this->coHumasOld, $this->oldProker));
        $this->asActor($this->coHumasOld)->post(route('dashboard.publications.store'), [
            'proker_id' => $this->oldProker->id,
            'title' => 'Ditolak',
            'content_type' => 'Poster',
        ])->assertForbidden();

        // M9A-03: BPH Proker cannot delete Published/ReadyToPublish ticket; Admin can
        $ticketA = PublicationTicket::query()->create([
            'proker_id' => $this->prokerA->id,
            'created_by' => $this->bphProkerA->id,
            'title' => 'Tayang A Reg',
            'content_type' => 'Poster',
            'status' => PublicationTicketStatus::Published,
            'published_at' => now(),
        ]);
        $this->asActor($this->bphProkerA)->delete(route('dashboard.publications.destroy', $ticketA))->assertForbidden();
        $this->assertDatabaseHas('publication_tickets', ['id' => $ticketA->id]);

        // M9A-04: pending schedule cannot skip directly to published
        $pendingSchedule = PublicationSchedule::query()->create([
            'proker_id' => $this->prokerA->id,
            'created_by' => $this->bphProkerA->id,
            'channel' => 'instagram',
            'publish_date' => now()->addDays(7)->toDateString(),
            'content_type' => 'FEED',
            'notes' => 'Pending Skip',
            'status' => 'pending',
        ]);
        $this->asActor($this->medsosUser)->patch(route('dashboard.publications.timeline.review', $pendingSchedule), [
            'decision' => 'published',
        ])->assertSessionHasErrors('review_note');
        $this->assertSame('pending', $pendingSchedule->fresh()->status);

        // M9A-05: wildcard '%' search does not match unrelated tickets
        $this->asActor($this->admin)->get(route('dashboard.publications.index', ['q' => '%']))
            ->assertOk()
            ->assertDontSee('Tayang A Reg');
    }
}
