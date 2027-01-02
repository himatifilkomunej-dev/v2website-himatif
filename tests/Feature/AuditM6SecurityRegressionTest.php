<?php

namespace Tests\Feature;

use App\Enums\DivisionPosition;
use App\Enums\ProkerAssignmentStatus;
use App\Enums\ProkerMemberLevel;
use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Mail\CertificateMail;
use App\Models\Certificate;
use App\Models\CustomForm;
use App\Models\CustomFormField;
use App\Models\CustomFormSubmission;
use App\Models\Division;
use App\Models\NimRecord;
use App\Models\Period;
use App\Models\PeriodUser;
use App\Models\Proker;
use App\Models\ProkerDivision;
use App\Models\ProkerUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;
use ZipArchive;

class AuditM6SecurityRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Period $activePeriod;

    private Period $oldPeriod;

    private Division $medfo;

    private User $admin;

    private User $bphProkerA;

    private User $externalB;

    private Proker $prokerA;

    private Proker $prokerB;

    private Proker $inactiveProker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activePeriod = Period::query()->create([
            'name' => 'Periode 2026/2027',
            'slug' => '2026',
            'is_active' => true,
        ]);
        $this->oldPeriod = Period::query()->create([
            'name' => 'Periode 2020/2021',
            'slug' => '2020',
            'is_active' => false,
        ]);

        $this->medfo = Division::query()->create(['name' => 'Medfo', 'slug' => 'medfo', 'is_active' => true]);

        $this->admin = $this->makeUser('Admin Rahasia M6', '990000000099', 'admin-reg-m6@audit.test', UserRole::Admin);
        $this->bphProkerA = $this->makeUser('BPH Proker A Reg', '242410102011', '242410102011@mail.unej.ac.id', UserRole::Pengurus);
        $this->externalB = $this->makeUser('Eksternal Proker B', '242410102012', '242410102012@mail.unej.ac.id', UserRole::External);

        PeriodUser::query()->create([
            'period_id' => $this->activePeriod->id,
            'user_id' => $this->bphProkerA->id,
            'division_id' => $this->medfo->id,
            'position' => DivisionPosition::Anggota,
        ]);

        $this->prokerA = Proker::query()->create([
            'name' => 'Proker A Reg',
            'slug' => 'proker-a-reg',
            'period_id' => $this->activePeriod->id,
            'division_id' => $this->medfo->id,
            'status' => true,
        ]);
        $this->prokerB = Proker::query()->create([
            'name' => 'Proker B Reg',
            'slug' => 'proker-b-reg',
            'period_id' => $this->activePeriod->id,
            'division_id' => $this->medfo->id,
            'status' => true,
        ]);
        $this->inactiveProker = Proker::query()->create([
            'name' => 'Proker Nonaktif Reg',
            'slug' => 'proker-nonaktif-reg',
            'period_id' => $this->activePeriod->id,
            'division_id' => $this->medfo->id,
            'status' => false,
        ]);

        $bphDiv = ProkerDivision::query()->firstOrCreate(
            ['slug' => 'ketua-panitia'],
            ['name' => 'Ketua Panitia', 'is_bph_proker' => true]
        );
        ProkerUser::query()->create([
            'proker_id' => $this->prokerA->id,
            'proker_division_id' => $bphDiv->id,
            'user_id' => $this->bphProkerA->id,
            'name' => $this->bphProkerA->name,
            'nim' => $this->bphProkerA->nim,
            'level' => ProkerMemberLevel::BphProker,
            'status' => ProkerAssignmentStatus::Ditetapkan,
        ]);

        $acaraDiv = ProkerDivision::query()->firstOrCreate(
            ['slug' => 'acara'],
            ['name' => 'Acara', 'is_bph_proker' => false]
        );
        ProkerUser::query()->create([
            'proker_id' => $this->prokerB->id,
            'proker_division_id' => $acaraDiv->id,
            'user_id' => $this->externalB->id,
            'name' => $this->externalB->name,
            'nim' => $this->externalB->nim,
            'level' => ProkerMemberLevel::Anggota,
            'status' => ProkerAssignmentStatus::Ditetapkan,
            'assigned_by' => 'external',
        ]);
    }

    private function makeUser(string $name, string $nim, string $email, UserRole $role, bool $active = true): User
    {
        return User::query()->create([
            'name' => $name,
            'nim' => $nim,
            'email' => $email,
            'role' => $role,
            'password' => 'Password123',
            'is_active' => $active,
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

    public function test_m6_01_send_email_rejects_unregistered_and_rate_limits_while_allowing_registered(): void
    {
        Mail::fake();

        $noEmailCert = Certificate::query()->create([
            'title' => 'Lomba Eksternal Tanpa Email',
            'category' => 'Juara',
            'recipient_name' => 'Peserta Luar',
            'nim' => null,
            'recipient_email' => null,
        ]);

        $this->post(route('frontpage.certificates.send-email', $noEmailCert), [
            'email' => 'sembarang@example.test',
        ])->assertRedirect()->assertSessionHas('error');

        Mail::assertNothingSent();

        // Registered email succeeds up to 3 attempts, 4th is throttled
        $registeredCert = Certificate::query()->create([
            'title' => 'Seminar Terdaftar',
            'category' => 'Peserta',
            'recipient_name' => 'Peserta Sah',
            'nim' => '242410102050',
            'recipient_email' => 'sah-m6@example.test',
        ]);

        for ($i = 1; $i <= 3; $i++) {
            $this->post(route('frontpage.certificates.send-email', $registeredCert), [
                'email' => 'sah-m6@example.test',
            ])->assertRedirect()->assertSessionHas('success');
        }

        $this->post(route('frontpage.certificates.send-email', $registeredCert), [
            'email' => 'sah-m6@example.test',
        ])->assertRedirect()->assertSessionHas('error');

        Mail::assertSent(CertificateMail::class, 3);
    }

    public function test_m6_02_m6_03_nim_checker_and_certificate_search_block_wildcards_and_short_queries(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            NimRecord::query()->create([
                'nim' => '242410102'.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'name' => "Mahasiswa Reg {$i}",
                'angkatan' => '2024',
                'status' => StudentStatus::Aktif,
            ]);
        }

        // Wildcard and short queries return zero items
        $this->assertSame(0, substr_count((string) $this->get(route('frontpage.nim-checker', ['q' => '%', 'limit' => 100]))->getContent(), 'class="nim-item"'));
        $this->assertSame(0, substr_count((string) $this->get(route('frontpage.nim-checker', ['q' => '2', 'limit' => 100]))->getContent(), 'class="nim-item"'));
        $this->assertSame(0, substr_count((string) $this->get(route('frontpage.nim-checker', ['q' => '242', 'limit' => 100]))->getContent(), 'class="nim-item"'));

        // Legitimate 4+ char query works and caps at 24
        $okNim = $this->get(route('frontpage.nim-checker', ['q' => '2424', 'limit' => 100]))->assertOk();
        $this->assertSame(24, substr_count((string) $okNim->getContent(), 'class="nim-item"'));

        // Certificate search blocks wildcard %%% and allows legitimate search
        $cert = Certificate::query()->create([
            'title' => 'Seminar Regresi M6',
            'category' => 'Peserta',
            'recipient_name' => 'Penerima Khusus',
            'nim' => '242410102077',
            'recipient_email' => 'khusus@example.test',
        ]);

        $this->get(route('frontpage.certificates.index', ['q' => '%%%']))
            ->assertOk()
            ->assertDontSee('Penerima Khusus')
            ->assertDontSee($cert->public_token);

        $this->get(route('frontpage.certificates.index', ['q' => 'Penerima Khusus']))
            ->assertOk()
            ->assertSee('Penerima Khusus');
    }

    public function test_m6_04_admin_certificates_hides_admin_and_unrelated_external_users(): void
    {
        $bphRes = $this->asActor($this->bphProkerA)->get(route('dashboard.admin.certificates.index'));
        $bphRes->assertOk();
        $bphRes->assertSee('BPH Proker A Reg');
        $bphRes->assertDontSee('Admin Rahasia M6');
        $bphRes->assertDontSee('Eksternal Proker B');

        $adminRes = $this->asActor($this->admin)->get(route('dashboard.admin.certificates.index'));
        $adminRes->assertOk();
        $adminRes->assertViewHas('users', function ($users): bool {
            return ! $users->contains('id', $this->admin->id)
                && ! $users->contains('id', $this->externalB->id)
                && $users->contains('id', $this->bphProkerA->id);
        });
    }

    public function test_m6_05_xlsx_export_neutralizes_formula_prefixes_while_preserving_placeholders(): void
    {
        $form = CustomForm::query()->create([
            'title' => 'Form Formula Reg',
            'slug' => 'form-formula-reg',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $field = CustomFormField::query()->create([
            'custom_form_id' => $form->id,
            'label' => 'Isian',
            'type' => 'short_text',
            'sort_order' => 1,
        ]);
        $sub1 = CustomFormSubmission::query()->create(['custom_form_id' => $form->id, 'submitted_at' => now()]);
        $sub1->answers()->create(['field_id' => $field->id, 'value' => '=SUM(1+1)']);
        $sub2 = CustomFormSubmission::query()->create(['custom_form_id' => $form->id, 'submitted_at' => now()]);
        $sub2->answers()->create(['field_id' => $field->id, 'value' => '-1+2']);
        $sub3 = CustomFormSubmission::query()->create(['custom_form_id' => $form->id, 'submitted_at' => now()]);
        $sub3->answers()->create(['field_id' => $field->id, 'value' => '- Item Normal']);

        $xlsxRes = $this->asActor($this->admin)->get(route('dashboard.admin.forms.export', ['customForm' => $form, 'format' => 'xlsx']));
        $xlsxRes->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'm6reg_');
        file_put_contents($tmp, $xlsxRes->streamedContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmp) === true);
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($tmp);

        $this->assertStringContainsString("'=SUM(1+1)", $xml);
        $this->assertStringContainsString("'-1+2", $xml);
        $this->assertStringContainsString('<t xml:space="preserve">- Item Normal</t>', $xml);
    }

    public function test_m6_06_m6_07_m6_08_pengurus_cutoff_inactive_proker_and_nim_validation(): void
    {
        $oldUser = $this->makeUser('Alumni 2020 Reg', '202410102001', '202410102001@mail.unej.ac.id', UserRole::Pengurus, false);
        PeriodUser::query()->create([
            'period_id' => $this->oldPeriod->id,
            'user_id' => $oldUser->id,
            'division_id' => $this->medfo->id,
            'position' => DivisionPosition::Anggota,
        ]);

        // M6-06: < 2023 returns empty data array
        $this->getJson(route('frontpage.pengurus.filter', ['year' => '2020']))
            ->assertOk()
            ->assertJsonPath('data', []);

        // M6-07: inactive proker returns 404; active proker still returns 200
        $this->get(route('frontpage.proker.show', $this->inactiveProker->id))->assertNotFound();
        $this->get(route('frontpage.proker.show', $this->inactiveProker->slug))->assertNotFound();
        $this->get(route('frontpage.proker.show', $this->prokerA->slug))->assertOk();

        // M6-08: invalid NIM rejected; valid alphanumeric NIM accepted
        $this->asActor($this->admin)->post(route('dashboard.admin.nim-records.store'), [
            'nim' => '=1+1',
            'name' => 'Formula Invalid',
            'angkatan' => '2024',
            'status' => StudentStatus::Aktif->value,
        ])->assertSessionHasErrors('nim');

        $this->asActor($this->admin)->post(route('dashboard.admin.nim-records.store'), [
            'nim' => '242410102088',
            'name' => 'Mahasiswa Valid',
            'angkatan' => '2024',
            'status' => StudentStatus::Aktif->value,
        ])->assertRedirect();
        $this->assertDatabaseHas('nim_records', ['nim' => '242410102088']);
    }
}
