<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MedicalOrganization;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Services\RegistrationRegistryReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class RegistrationRegistryReviewTest extends TestCase
{
    use RefreshDatabase;

    private ?string $serverRegistryTestDirectory = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->serverRegistryTestDirectory = storage_path('app/private/fns-registry-test-'.bin2hex(random_bytes(8)));
        config(['registration_registry.enabled'=>true,'registration_registry.archive_enabled'=>false,'registration_registry.approval_required'=>false,
            'registration_registry.archive_directory'=>$this->serverRegistryTestDirectory]);
        Role::findOrCreate('admins','web');
        Role::findOrCreate('clinic_admin','web');
        Http::fake();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->serverRegistryTestDirectory !== null && is_dir($this->serverRegistryTestDirectory)) {
                \Illuminate\Support\Facades\File::deleteDirectory($this->serverRegistryTestDirectory);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole('admins');
        return $user;
    }

    private function makeRegistryApplication(string $type = 'private_doctor', ?User $user = null): RegistrationRequest
    {
        $user ??= User::factory()->create();
        return RegistrationRequest::query()->create([
            'user_id'=>$user->id,'request_type'=>$type,'status'=>'manual_review','submitted_at'=>now(),
            'payload'=>['private'=>Crypt::encryptString(json_encode([
                'surname'=>'Тестов','name'=>'Тест','profession'=>'Психиатрия','birth_at'=>'1980-01-01',
                'inn'=>'700123456787','ogrn'=>'326700000000002','license_number'=>'TEST-LICENSE',
                'accreditation_number'=>'TEST-CREDENTIAL','accreditation_valid_until'=>today()->addYear()->toDateString(),
                'practice_address'=>'Тестовый адрес медицинской деятельности',
            ],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))],
        ]);
    }

    private function makeRegistryOrganization(): MedicalOrganization
    {
        $owner = User::factory()->create();
        return MedicalOrganization::query()->create([
            'name'=>'Тестовая организация','organization_type'=>'legal_entity','inn'=>'7701234560',
            'ogrn'=>'1027000000004','status'=>'pending_review','created_by_user_id'=>$owner->id,
            'legal_address'=>'Тестовый адрес',
        ]);
    }

    private function registryFingerprint(User $admin,string $type,int $id): string
    {
        return app(RegistrationRegistryReview::class)->subject($admin,$type,$id)['fingerprint'];
    }

    private function manualInput(string $fingerprint,string $source='accreditation'): array
    {
        return ['fingerprint'=>$fingerprint,'source'=>$source,'result'=>'confirmed_by_reviewer',
            'reference'=>'Акт проверки № TEST-1','checked'=>'1'];
    }

    private function fnsFile(string $root,string $rows,?string $date=null): UploadedFile
    {
        $date ??= today()->toDateString();
        return UploadedFile::fake()->createWithContent('registry.xml',
            '<?xml version="1.0" encoding="UTF-8"?><'.$root.' ДатаВыг="'.$date.'">'.$rows.'</'.$root.'>');
    }

    private function ipRow(string $inn='700123456787',string $ogrn='326700000000002',?string $date=null): string
    {
        return '<СвИП ИННФЛ="'.$inn.'" ОГРНИП="'.$ogrn.'" ДатаВып="'.($date ?? today()->toDateString()).'"/>';
    }

    public function test_only_verified_platform_administrator_can_access_enabled_registry_review(): void
    {
        $url = route('registration.review.registry.index');
        $clinicAdmin=User::factory()->create(); $clinicAdmin->assignRole('clinic_admin');
        $this->actingAs($clinicAdmin)->get($url)->assertForbidden();
        $unverified=User::factory()->unverified()->create(); $unverified->assignRole('admins');
        $this->actingAs($unverified)->get($url)->assertForbidden();
        $admin=$this->administrator();
        config(['registration_registry.enabled'=>false]);
        $this->actingAs($admin)->get($url)->assertStatus(503);
        config(['registration_registry.enabled'=>true]);
        $this->actingAs($admin)->get($url)->assertOk();
    }

    public function test_manual_evidence_requires_attestation_and_does_not_approve_or_grant_roles(): void
    {
        $admin=$this->administrator(); $application=$this->makeRegistryApplication('doctor');
        $url=route('registration.review.registry.manual',['application',$application->id]);
        $data=$this->manualInput($this->registryFingerprint($admin,'application',$application->id));
        $this->actingAs($admin)->post($url,array_diff_key($data,['checked'=>true]))->assertSessionHasErrors('checked');
        $this->assertDatabaseCount('registration_registry_checks',0);
        $this->post($url,$data)->assertRedirect(route('registration.review.registry.show',['application',$application->id]));
        $row=DB::table('registration_registry_checks')->first();
        $this->assertSame('confirmed_by_reviewer',$row->result);
        $this->assertSame('manual',$row->method);
        $this->assertSame($admin->id,(int)$row->reviewer_user_id);
        $this->assertNotSame($data['reference'],$row->encrypted_reference);
        $this->assertSame($data['reference'],Crypt::decryptString($row->encrypted_reference));
        $this->assertSame('manual_review',$application->fresh()->status);
        $this->assertFalse($application->user->hasRole('doctors'));
        Http::assertNothingSent();
    }

    public function test_self_review_wrong_source_and_changed_application_are_rejected(): void
    {
        $admin=$this->administrator(); $self=$this->makeRegistryApplication('doctor',$admin);
        try {
            app(RegistrationRegistryReview::class)->subject($admin,'application',$self->id);
            $this->fail('Self review must be forbidden.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            $this->assertSame(403,$e->getStatusCode());
        }
        // Use a different account: the pending applicant's registration middleware must not be bypassed.
        $admin=$this->administrator(); $application=$this->makeRegistryApplication('doctor');
        $fingerprint=$this->registryFingerprint($admin,'application',$application->id);
        $url=route('registration.review.registry.manual',['application',$application->id]);
        $this->actingAs($admin)->post($url,$this->manualInput($fingerprint,'license'))->assertStatus(422);
        $fields=\App\Services\PublicRegistrationService::privateFields($application);
        $fields['accreditation_number']='CHANGED';
        $application->update(['payload'=>['private'=>Crypt::encryptString(json_encode($fields,JSON_THROW_ON_ERROR))]]);
        $this->post($url,$this->manualInput($fingerprint))->assertStatus(409);
        $this->assertDatabaseCount('registration_registry_checks',0);
    }

    public function test_organization_xml_matches_only_identifiers_and_never_approves(): void
    {
        $admin=$this->administrator(); $org=$this->makeRegistryOrganization();
        $date=today()->toDateString();
        $xml=$this->fnsFile('EGRUL','<СвЮЛ ИНН="7701234560" ОГРН="1027000000004" ДатаВып="'.$date.'"/>');
        $digest=hash('sha256',$xml->get());
        $this->actingAs($admin)->post(route('registration.review.registry.xml',['organization',$org->id]),[
            'fingerprint'=>$this->registryFingerprint($admin,'organization',$org->id),'xml'=>$xml,
        ])->assertRedirect();
        $this->assertDatabaseHas('registration_registry_checks',[
            'target_type'=>'organization','target_id'=>$org->id,'source'=>'fns','method'=>'operator_xml',
            'result'=>'matched_identifiers','document_hash'=>$digest,'record_date'=>$date,
        ]);
        $this->assertSame('pending_review',$org->fresh()->status);
        $this->assertFalse($org->creator->hasRole('clinic_admin'));
        $this->get(route('registration.review.registry.show',['organization',$org->id]))->assertOk()
            ->assertSee('подлинность не проверена');
        Http::assertNothingSent();
    }

    public function test_ip_xml_distinguishes_mismatch_missing_stale_and_duplicate_rows(): void
    {
        $admin=$this->administrator(); $app=$this->makeRegistryApplication();
        $url=route('registration.review.registry.xml',['application',$app->id]);
        $version=$this->registryFingerprint($admin,'application',$app->id);
        $old=today()->subDays(31)->toDateString();
        $cases=[
            [$this->fnsFile('EGRIP',$this->ipRow()),'matched_identifiers'],
            [$this->fnsFile('EGRIP',$this->ipRow('700123456788')),'mismatch'],
            [$this->fnsFile('EGRIP',$this->ipRow('700123456788','326700000000003')),'not_in_file'],
            [$this->fnsFile('EGRIP',$this->ipRow(date:$old)),'stale'],
            [$this->fnsFile('EGRIP',$this->ipRow().$this->ipRow()),'ambiguous'],
        ];
        $this->actingAs($admin);
        foreach($cases as [$xml,$result]) {
            $this->post($url,['fingerprint'=>$version,'xml'=>$xml])->assertRedirect();
            $this->assertSame($result,DB::table('registration_registry_checks')->latest('id')->value('result'));
        }
        $this->assertDatabaseCount('registration_registry_checks',5);
        $this->assertSame('manual_review',$app->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_invalid_xml_and_doctype_are_rejected_without_recording_result(): void
    {
        $admin=$this->administrator(); $app=$this->makeRegistryApplication();
        $url=route('registration.review.registry.xml',['application',$app->id]);
        $version=$this->registryFingerprint($admin,'application',$app->id);
        $this->actingAs($admin);
        foreach (['<wrong/>','<!DOCTYPE EGRIP [<!ENTITY ext SYSTEM "file:///etc/passwd">]><EGRIP>&ext;</EGRIP>',
            '<EGRIP ДатаВыг="2026-02-31"/>'] as $text) {
            $this->post($url,['fingerprint'=>$version,'xml'=>UploadedFile::fake()->createWithContent('data.xml',$text)])
                ->assertSessionHasErrors('xml');
        }
        $this->assertDatabaseCount('registration_registry_checks',0);
        Http::assertNothingSent();
    }

    public function test_history_marks_changed_requisites_and_reviewed_subject_is_read_only(): void
    {
        $admin=$this->administrator(); $org=$this->makeRegistryOrganization();
        $url=route('registration.review.registry.manual',['organization',$org->id]);
        $show=route('registration.review.registry.show',['organization',$org->id]);
        $this->actingAs($admin)->post($url,$this->manualInput($this->registryFingerprint($admin,'organization',$org->id),'license'))->assertRedirect();
        $org->update(['legal_address'=>'Новый адрес']);
        $this->get($show)->assertOk()->assertSee('Реквизиты изменились');
        $org->update(['status'=>'active']);
        $this->get($show)->assertOk()->assertSee('журнал доступен только для просмотра');
        $this->post($url,$this->manualInput($this->registryFingerprint($admin,'organization',$org->id),'license'))->assertStatus(409);
        $this->assertDatabaseCount('registration_registry_checks',1);
    }

    private function makeServerRegistryArchive(string $kind, array $entries): string
    {
        $directory = (string)config('registration_registry.archive_directory');
        if (!is_dir($directory)) mkdir($directory,0700,true);
        $path = $directory.'/'.$kind.'.zip';
        $this->assertTrue(class_exists(\ZipArchive::class),'PHP ZIP extension is required for archive tests.');
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path,\ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        foreach ($entries as $name=>$xml) $this->assertTrue($zip->addFromString($name,$xml));
        $this->assertTrue($zip->close());
        return $path;
    }

    private function archiveFileName(string $prefix,int $sequence=1): string
    {
        return $prefix.'_'.today()->toDateString().'_'.$sequence.'.xml';
    }

    private function serverXml(string $root,string $rows,?string $date=null): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><'.$root.' ДатаВыг="'.($date ?? today()->toDateString()).'">'.$rows.'</'.$root.'>';
    }

    public function test_server_archive_compares_ip_windows_1251_and_does_not_approve(): void
    {
        $admin=$this->administrator(); $application=$this->makeRegistryApplication();
        config(['registration_registry.archive_enabled'=>true]);
        $xml = iconv('UTF-8','Windows-1251',str_replace('encoding="UTF-8"','encoding="windows-1251"',
            $this->serverXml('EGRIP',$this->ipRow())));
        $path=$this->makeServerRegistryArchive('EGRIP',[
            $this->archiveFileName('EGRIP')=>$xml,
            $this->archiveFileName('EGRIP',2)=>$this->serverXml('EGRIP',$this->ipRow('700123456788','326700000000003')),
        ]);
        $url=route('registration.review.registry.archive',['application',$application->id]);
        $this->actingAs($admin)->post($url,[
            'fingerprint'=>$this->registryFingerprint($admin,'application',$application->id),
            'path'=>'/etc/passwd', // Never used: only the server's fixed archive is read.
        ])->assertRedirect();
        $this->assertDatabaseHas('registration_registry_checks',[
            'target_type'=>'application','target_id'=>$application->id,'source'=>'fns','method'=>'server_archive',
            'result'=>'matched_identifiers','document_hash'=>hash_file('sha256',$path),'record_date'=>today()->toDateString(),
        ]);
        $this->assertSame('manual_review',$application->fresh()->status);
        $this->assertFalse($application->user->hasRole('doctors'));
        $this->get(route('registration.review.registry.show',['application',$application->id]))->assertOk()
            ->assertSee('Сверка одного серверного ZIP')->assertSee('SHA-256 архива');
        Http::assertNothingSent();
    }

    public function test_server_archive_compares_organization_using_only_legal_entity_file(): void
    {
        $admin=$this->administrator(); $org=$this->makeRegistryOrganization();
        config(['registration_registry.archive_enabled'=>true]);
        $date=today()->toDateString();
        $this->makeServerRegistryArchive('EGRUL',[$this->archiveFileName('EGRUL')=>
            $this->serverXml('EGRUL','<СвЮЛ ИНН="7701234560" ОГРН="1027000000004" ДатаВып="'.$date.'"/>')]);
        $this->actingAs($admin)->post(route('registration.review.registry.archive',['organization',$org->id]),[
            'fingerprint'=>$this->registryFingerprint($admin,'organization',$org->id),
        ])->assertRedirect();
        $this->assertDatabaseHas('registration_registry_checks',[
            'target_type'=>'organization','target_id'=>$org->id,'method'=>'server_archive','result'=>'matched_identifiers',
        ]);
        $this->assertSame('pending_review',$org->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_server_archive_uses_newest_record_and_conflicting_same_date_is_ambiguous(): void
    {
        $admin=$this->administrator(); $app=$this->makeRegistryApplication();
        config(['registration_registry.archive_enabled'=>true]);
        $url=route('registration.review.registry.archive',['application',$app->id]);
        $version=$this->registryFingerprint($admin,'application',$app->id);
        $old=today()->subDay()->toDateString();
        $this->makeServerRegistryArchive('EGRIP',[
            $this->archiveFileName('EGRIP')=>$this->serverXml('EGRIP',$this->ipRow(date:$old),$old),
            $this->archiveFileName('EGRIP',2)=>$this->serverXml('EGRIP',$this->ipRow('700123456788')),
        ]);
        $this->actingAs($admin)->post($url,['fingerprint'=>$version])->assertRedirect();
        $this->assertSame('mismatch',DB::table('registration_registry_checks')->latest('id')->value('result'));
        $this->makeServerRegistryArchive('EGRIP',[
            $this->archiveFileName('EGRIP')=>$this->serverXml('EGRIP',$this->ipRow()),
            $this->archiveFileName('EGRIP',2)=>$this->serverXml('EGRIP',$this->ipRow('700123456788')),
        ]);
        $this->post($url,['fingerprint'=>$version])->assertRedirect();
        $this->assertSame('ambiguous',DB::table('registration_registry_checks')->latest('id')->value('result'));
        $this->assertDatabaseCount('registration_registry_checks',2);
    }

    public function test_server_archive_absence_is_not_registry_absence_and_stale_records_are_flagged(): void
    {
        $admin=$this->administrator(); $app=$this->makeRegistryApplication();
        config(['registration_registry.archive_enabled'=>true]);
        $url=route('registration.review.registry.archive',['application',$app->id]);
        $version=$this->registryFingerprint($admin,'application',$app->id);
        $this->makeServerRegistryArchive('EGRIP',[
            $this->archiveFileName('EGRIP')=>$this->serverXml('EGRIP',$this->ipRow('700123456788','326700000000003')),
        ]);
        $this->actingAs($admin)->post($url,['fingerprint'=>$version])->assertRedirect();
        $this->assertSame('not_in_archive',DB::table('registration_registry_checks')->latest('id')->value('result'));
        $this->makeServerRegistryArchive('EGRIP',[
            $this->archiveFileName('EGRIP')=>$this->serverXml('EGRIP',$this->ipRow(date:today()->subDays(31)->toDateString())),
        ]);
        $this->post($url,['fingerprint'=>$version])->assertRedirect();
        $this->assertSame('stale',DB::table('registration_registry_checks')->latest('id')->value('result'));
        $this->assertSame('manual_review',$app->fresh()->status);
    }

    public function test_server_archive_requires_admin_feature_and_available_file(): void
    {
        $admin=$this->administrator(); $app=$this->makeRegistryApplication();
        $url=route('registration.review.registry.archive',['application',$app->id]);
        $version=$this->registryFingerprint($admin,'application',$app->id);
        $staff=User::factory()->create(); $staff->assignRole('clinic_admin');
        $this->actingAs($staff)->post($url,['fingerprint'=>$version])->assertForbidden();
        config(['registration_registry.archive_enabled'=>false]);
        $this->actingAs($admin)->post($url,['fingerprint'=>$version])->assertStatus(503);
        config(['registration_registry.archive_enabled'=>true]);
        $this->post($url,['fingerprint'=>$version])->assertStatus(503);
        $this->assertDatabaseCount('registration_registry_checks',0);
        Http::assertNothingSent();
    }

    public function test_server_archive_rejects_unsafe_members_and_invalid_xml_without_partial_result(): void
    {
        $admin=$this->administrator(); $app=$this->makeRegistryApplication();
        config(['registration_registry.archive_enabled'=>true]);
        $url=route('registration.review.registry.archive',['application',$app->id]);
        $version=$this->registryFingerprint($admin,'application',$app->id);
        $this->actingAs($admin);
        foreach ([
            ['nested/'.$this->archiveFileName('EGRIP',2)=>'<wrong/>'],
            [$this->archiveFileName('EGRIP',2)=>'<!DOCTYPE EGRIP [<!ENTITY ext SYSTEM "file:///etc/passwd">]><EGRIP>&ext;</EGRIP>'],
            [$this->archiveFileName('EGRIP',2)=>str_repeat('x',2097153)],
        ] as $bad) {
            $this->makeServerRegistryArchive('EGRIP',[
                $this->archiveFileName('EGRIP')=>$this->serverXml('EGRIP',$this->ipRow()),
            ]+$bad);
            $this->post($url,['fingerprint'=>$version])->assertSessionHasErrors('archive');
        }
        $this->assertDatabaseCount('registration_registry_checks',0);
        Http::assertNothingSent();
    }

    public function test_server_archive_rejects_changed_or_ineligible_subject(): void
    {
        $admin=$this->administrator(); $app=$this->makeRegistryApplication();
        config(['registration_registry.archive_enabled'=>true]);
        $url=route('registration.review.registry.archive',['application',$app->id]);
        $version=$this->registryFingerprint($admin,'application',$app->id);
        $fields=\App\Services\PublicRegistrationService::privateFields($app);
        $fields['practice_address']='Изменённый адрес';
        $app->update(['payload'=>['private'=>Crypt::encryptString(json_encode($fields,JSON_THROW_ON_ERROR))]]);
        $this->actingAs($admin)->post($url,['fingerprint'=>$version])->assertStatus(409);
        $other=$this->makeRegistryApplication('doctor');
        $this->post(route('registration.review.registry.archive',['application',$other->id]),[
            'fingerprint'=>$this->registryFingerprint($admin,'application',$other->id),
        ])->assertStatus(422);
        $app->update(['status'=>'approved']);
        $this->post($url,['fingerprint'=>$this->registryFingerprint($admin,'application',$app->id)])->assertStatus(409);
        $this->assertDatabaseCount('registration_registry_checks',0);
    }

    private function approvalFixture(string $type='doctor',array $overrides=[]): array
    {
        \Illuminate\Support\Facades\Notification::fake();
        $app=$this->makeRegistryApplication($type);
        $fields=array_replace(\App\Services\PublicRegistrationService::privateFields($app),[
            'phone'=>'+70000000000','snils'=>'11223344595','inn'=>'123456789047','ogrn'=>'326770000000016',
            'practice_address'=>'Тестовый адрес приёма','practice_timezone'=>'Asia/Tomsk',
            'license_valid_until'=>today()->addYear()->toDateString(),
        ],$overrides);
        $payload=$app->payload;
        $payload['private']=Crypt::encryptString(json_encode($fields,JSON_THROW_ON_ERROR));
        $app->update(['payload'=>$payload]);
        $clinicAdmin=null;
        if ($type==='doctor') {
            $clinic=\App\Models\Clinic::query()->create(['name'=>'Тестовая клиника','address'=>'Адрес','clinic_type'=>'outpatient','registration_status'=>'active']);
            $clinicAdmin=User::factory()->create(); $clinicAdmin->assignRole('clinic_admin');
            DB::table('clinic_user_memberships')->insert(['clinic_id'=>$clinic->id,'user_id'=>$clinicAdmin->id,'role'=>'clinic_admin','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
            $app->update(['clinic_id'=>$clinic->id]);
        } else {
            DB::table('clinics')->updateOrInsert(['id'=>0],[
                'name'=>'Частная практика','address'=>'Системный контекст','clinic_type'=>'outpatient',
                'registration_status'=>'active','system_code'=>'private_practice','medical_organization_id'=>null,
                'created_at'=>now(),'updated_at'=>now(),
            ]);
        }
        return [$app,$clinicAdmin];
    }

    private function recordRegistryManual(User $admin,string $type,int $id,string $source,string $result='confirmed_by_reviewer'): void
    {
        $data=$this->manualInput($this->registryFingerprint($admin,$type,$id),$source);
        $data['result']=$result;
        $this->actingAs($admin)->post(route('registration.review.registry.manual',[$type,$id]),$data)
            ->assertRedirect(route('registration.review.registry.show',[$type,$id]));
    }

    private function decideRegistryApplication(User $actor,RegistrationRequest $application,string $decision='confirm')
    {
        return $this->actingAs($actor)->post(route('registration.review.decide',$application->id),[
            'decision'=>$decision,'checked'=>'1','comment'=>'Тестовое решение',
            'registry_decision_version'=>\App\Services\RegistrationReviewService::registryDecisionVersion($application->fresh()),
            'review_version'=>$application->request_type==='private_doctor'
                ? \App\Services\PrivatePracticeRegistration::reviewVersion($application->fresh()) : null,
        ]);
    }

    public function test_mandatory_registry_checks_gate_both_clinic_doctor_approval_stages(): void
    {
        config(['registration_registry.approval_required'=>true]);
        $admin=$this->administrator(); [$app,$clinicAdmin]=$this->approvalFixture();
        $this->decideRegistryApplication($admin,$app)->assertSessionHasErrors('checked');
        $this->assertSame('manual_review',$app->fresh()->status);
        $this->recordRegistryManual($admin,'application',$app->id,'accreditation');
        $this->decideRegistryApplication($admin,$app)->assertSessionHasErrors('checked');
        $this->recordRegistryManual($admin,'application',$app->id,'education');
        $this->actingAs($admin)->post(route('registration.review.decide',$app->id),[
            'decision'=>'confirm','checked'=>'1','registry_decision_version'=>str_repeat('0',64),
        ])->assertSessionHasErrors('checked');
        $this->assertSame('manual_review',$app->fresh()->status);
        $this->decideRegistryApplication($admin,$app)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('awaiting_clinic',$app->fresh()->status);
        $ids=$app->fresh()->payload['platform_review']['registry_check_ids'];
        $this->assertEqualsCanonicalizing(['accreditation','education'],array_keys($ids));
        $this->assertDatabaseMissing('doctors',['user_id'=>$app->user_id]);
        $this->decideRegistryApplication($clinicAdmin,$app)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved',$app->fresh()->status);
        $this->assertSame($ids,$app->fresh()->payload['clinic_review']['registry_check_ids']);
        $this->assertTrue($app->user->fresh()->hasRole('doctors'));
    }

    public function test_stale_or_changed_evidence_blocks_clinic_activation_until_platform_rechecks(): void
    {
        config(['registration_registry.approval_required'=>true]);
        $admin=$this->administrator(); [$app,$clinicAdmin]=$this->approvalFixture();
        foreach (['accreditation','education'] as $source) $this->recordRegistryManual($admin,'application',$app->id,$source);
        $this->decideRegistryApplication($admin,$app)->assertRedirect()->assertSessionHasNoErrors();
        DB::table('registration_registry_checks')->where('target_id',$app->id)->where('source','education')->update(['checked_at'=>now()->subDays(31)]);
        $this->decideRegistryApplication($clinicAdmin,$app)->assertSessionHasErrors('checked');
        $this->assertSame('awaiting_clinic',$app->fresh()->status);
        $this->actingAs($clinicAdmin)->get(route('registration.review.registry.show',['application',$app->id]))->assertForbidden();
        $this->actingAs($admin)->get(route('registration.review.registry.index'))->assertOk()
            ->assertSee(route('registration.review.registry.show',['application',$app->id]),false);
        $this->get(route('registration.review.registry.show',['application',$app->id]))->assertOk()->assertSee('Срок актуальности проверки истёк');
        $payload=$app->fresh()->payload;
        $fields=\App\Services\PublicRegistrationService::privateFields($app->fresh());
        $fields['accreditation_number']='TEST-CHANGED';
        $payload['private']=Crypt::encryptString(json_encode($fields,JSON_THROW_ON_ERROR));
        $app->update(['payload'=>$payload]);
        $this->recordRegistryManual($admin,'application',$app->id,'education');
        $this->decideRegistryApplication($clinicAdmin,$app)->assertSessionHasErrors('checked');
        $this->assertDatabaseMissing('doctors',['user_id'=>$app->user_id]);
        $this->recordRegistryManual($admin,'application',$app->id,'accreditation');
        $this->decideRegistryApplication($clinicAdmin,$app)->assertSessionHasErrors('checked');
        $this->decideRegistryApplication($clinicAdmin,$app,'reconfirm_platform')->assertForbidden();
        $this->decideRegistryApplication($admin,$app,'reconfirm_platform')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('awaiting_clinic',$app->fresh()->status);
        $this->assertNotEmpty($app->fresh()->payload['review_history']);
        $this->decideRegistryApplication($clinicAdmin,$app)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved',$app->fresh()->status);
    }

    public function test_private_practice_requires_four_manual_checks_and_reconciles_later_xml_discrepancy(): void
    {
        config(['registration_registry.approval_required'=>true]);
        $admin=$this->administrator(); [$app]=$this->approvalFixture('private_doctor');
        foreach (['license','accreditation','education'] as $source) $this->recordRegistryManual($admin,'application',$app->id,$source);
        $url=route('registration.review.registry.xml',['application',$app->id]);
        $version=$this->registryFingerprint($admin,'application',$app->id);
        $matched=$this->ipRow('123456789047','326770000000016');
        $this->actingAs($admin)->post($url,['fingerprint'=>$version,'xml'=>$this->fnsFile('EGRIP',$matched)])->assertRedirect();
        $this->decideRegistryApplication($admin,$app)->assertSessionHasErrors('checked');
        $this->recordRegistryManual($admin,'application',$app->id,'fns');
        $wrong=$this->ipRow('700123456788','326770000000016');
        $this->post($url,['fingerprint'=>$version,'xml'=>$this->fnsFile('EGRIP',$wrong)])->assertRedirect();
        $this->post($url,['fingerprint'=>$version,'xml'=>$this->fnsFile('EGRIP',$matched)])->assertRedirect();
        $this->decideRegistryApplication($admin,$app)->assertSessionHasErrors('checked');
        $this->assertSame('manual_review',$app->fresh()->status);
        $this->assertDatabaseMissing('doctors',['user_id'=>$app->user_id]);
        $this->recordRegistryManual($admin,'application',$app->id,'fns');
        $this->decideRegistryApplication($admin,$app)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved',$app->fresh()->status);
        $this->assertCount(4,$app->fresh()->payload['platform_review']['registry_check_ids']);
    }

    public function test_latest_negative_manual_check_and_expired_accreditation_deny_approval(): void
    {
        config(['registration_registry.approval_required'=>true]);
        $admin=$this->administrator(); [$app]=$this->approvalFixture(overrides:['accreditation_valid_until'=>today()->subDay()->toDateString()]);
        foreach (['accreditation','education'] as $source) $this->recordRegistryManual($admin,'application',$app->id,$source);
        $this->decideRegistryApplication($admin,$app)->assertSessionHasErrors('checked');
        $this->get(route('registration.review.registry.show',['application',$app->id]))->assertOk()->assertSee('Срок аккредитации истёк');
        $fields=\App\Services\PublicRegistrationService::privateFields($app->fresh());
        $fields['accreditation_valid_until']=today()->addYear()->toDateString();
        $payload=$app->fresh()->payload;
        $payload['private']=Crypt::encryptString(json_encode($fields,JSON_THROW_ON_ERROR));
        $app->update(['payload'=>$payload]);
        foreach (['accreditation','education'] as $source) $this->recordRegistryManual($admin,'application',$app->id,$source);
        $this->recordRegistryManual($admin,'application',$app->id,'education','unavailable');
        $this->decideRegistryApplication($admin,$app)->assertSessionHasErrors('checked');
        $this->assertSame('manual_review',$app->fresh()->status);
        $this->recordRegistryManual($admin,'application',$app->id,'education');
        $this->decideRegistryApplication($admin,$app)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('awaiting_clinic',$app->fresh()->status);
    }

    public function test_required_review_fails_closed_if_review_module_is_disabled_but_rejection_is_possible(): void
    {
        config(['registration_registry.approval_required'=>true,'registration_registry.enabled'=>false]);
        $admin=$this->administrator(); [$app]=$this->approvalFixture();
        $this->decideRegistryApplication($admin,$app)->assertSessionHasErrors('checked');
        $this->assertSame('manual_review',$app->fresh()->status);
        $this->decideRegistryApplication($admin,$app,'reject')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('rejected',$app->fresh()->status);
        $this->assertDatabaseMissing('doctors',['user_id'=>$app->user_id]);
    }

    private function completeRegistryOrganization(): MedicalOrganization
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        return app(\App\Services\MedicalOrganizationRegistrationService::class)->register(
            User::factory()->create(),[
                'organization_type'=>'legal_entity','name'=>'ООО Медицинский центр','short_name'=>'Медцентр',
                'inn'=>'7701234560','ogrn'=>'1027700132195','kpp'=>'770101001',
                'legal_address'=>'г. Томск, ул. Примерная, д. 1','contact_phone'=>'+7 3822 00-00-00','contact_email'=>'office@example.test',
                'license_number'=>'ЛО-77-01-000001','license_registry_number'=>'Л041-01137-77/00345678',
                'license_issuer'=>'Уполномоченный лицензирующий орган','license_issued_at'=>'2024-01-15','license_valid_until'=>null,
                'activity_address'=>'г. Томск, ул. Примерная, д. 1','activity_types'=>"Психиатрия\nПсихотерапия",
                'clinic_name'=>'Первая клиника','clinic_city'=>'Томск','clinic_address'=>'г. Томск, ул. Примерная, д. 1',
                'clinic_phone'=>'+7 3822 00-00-01','clinic_description'=>'Первая площадка организации',
            ],UploadedFile::fake()->createWithContent('license.pdf',"%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n")
        );
    }

    private function assertOrganizationApprovalBlocked(MedicalOrganization $org,User $admin): void
    {
        try {
            app(\App\Services\MedicalOrganizationReviewService::class)->approve($org,$admin);
            $this->fail('Approval must fail without current registry evidence.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Одобрение невозможно',$e->getMessage());
        }
        $this->assertSame('pending_review',$org->fresh()->status);
        $this->assertFalse($org->creator->fresh()->hasRole('clinic_admin'));
    }

    public function test_organization_approval_requires_current_fns_and_license_manual_evidence(): void
    {
        config(['registration_registry.approval_required'=>true]);
        $admin=$this->administrator(); $org=$this->completeRegistryOrganization();
        $this->assertOrganizationApprovalBlocked($org,$admin);
        $this->recordRegistryManual($admin,'organization',$org->id,'fns');
        $this->assertOrganizationApprovalBlocked($org,$admin);
        $this->recordRegistryManual($admin,'organization',$org->id,'license');
        $org->update(['legal_address'=>'Новый юридический адрес']);
        $this->assertOrganizationApprovalBlocked($org,$admin);
        foreach (['fns','license'] as $source) $this->recordRegistryManual($admin,'organization',$org->id,$source);
        $approved=app(\App\Services\MedicalOrganizationReviewService::class)->approve($org,$admin);
        $this->assertSame('active',$approved->status);
        $this->assertTrue($org->creator->fresh()->hasRole('clinic_admin'));
        $this->assertEqualsCanonicalizing(['fns','license'],array_keys($approved->licenses->first()->verification_payload['registration_registry_check_ids']));
        $this->assertDatabaseHas('medical_organization_licenses',['medical_organization_id'=>$org->id,'status'=>'active','verification_source'=>'manual_review']);
    }

    public function test_registry_evidence_uses_wall_clock_and_rejects_future_or_stale_timestamps(): void
    {
        config(['registration_registry.approval_required'=>true]);
        $admin=$this->administrator(); [$app]=$this->approvalFixture();
        $service=app(RegistrationRegistryReview::class);
        // RefreshDatabase holds a transaction open. Make its timestamp
        // observably different from the actual time of the manual check.
        DB::select('SELECT pg_sleep(2)');
        $before=\Carbon\CarbonImmutable::parse(DB::selectOne(
            "SELECT date_trunc('second', clock_timestamp()) AS ts"
        )->ts, 'UTC');
        $this->recordRegistryManual($admin,'application',$app->id,'accreditation');
        $query=DB::table('registration_registry_checks')->where('target_type','application')
            ->where('target_id',$app->id)->where('source','accreditation');
        $row=$query->first();
        $this->assertNotNull($row);
        $this->assertTrue(\Carbon\CarbonImmutable::parse($row->checked_at,'UTC')->gte($before));
        $subject=$service->subject($admin,'application',$app->id);
        $this->assertTrue($service->approvalChecklist($subject)['accreditation']['ready']);
        $query->update(['checked_at'=>DB::raw("date_trunc('second', clock_timestamp()) + interval '1 minute'")]);
        $this->assertFalse($service->approvalChecklist($subject)['accreditation']['ready']);
        $query->update(['checked_at'=>DB::raw("date_trunc('second', clock_timestamp()) - interval '31 days'")]);
        $this->assertFalse($service->approvalChecklist($subject)['accreditation']['ready']);
        $query->update(['checked_at'=>DB::raw("date_trunc('second', clock_timestamp()) - interval '29 days'")]);
        $this->assertTrue($service->approvalChecklist($subject)['accreditation']['ready']);
    }

    public function test_enabled_requirement_does_not_retroactively_change_active_status_or_allow_new_manual_evidence_for_approved_applications(): void
    {
        config(['registration_registry.approval_required'=>false]);
        $admin=$this->administrator(); [$app,$clinicAdmin]=$this->approvalFixture();
        $this->decideRegistryApplication($admin,$app)->assertRedirect()->assertSessionHasNoErrors();
        $this->decideRegistryApplication($clinicAdmin,$app)->assertRedirect()->assertSessionHasNoErrors();
        config(['registration_registry.approval_required'=>true]);
        $this->assertSame('approved',$app->fresh()->status);
        $this->assertTrue($app->user->fresh()->hasRole('doctors'));
        $this->actingAs($admin)->post(route('registration.review.registry.manual',['application',$app->id]),
            $this->manualInput($this->registryFingerprint($admin,'application',$app->id)))->assertStatus(409);
        $this->assertDatabaseCount('registration_registry_checks',0);
    }

    private function monitoringEnabled(): \App\Services\RegistrationRegistryMonitoring
    {
        config(['registration_registry.monitoring_enabled'=>true,'registration_registry.monitoring_notifications_enabled'=>false]);
        return app(\App\Services\RegistrationRegistryMonitoring::class);
    }

    private function monitoredDoctor(User $admin,string $type='doctor'): array
    {
        config(['registration_registry.approval_required'=>true]);
        [$application,$clinicAdmin]=$this->approvalFixture($type);
        foreach ($type==='private_doctor' ? ['fns','license','accreditation','education'] : ['accreditation','education'] as $source) {
            $this->recordRegistryManual($admin,'application',$application->id,$source);
        }
        $this->decideRegistryApplication($admin,$application)->assertRedirect()->assertSessionHasNoErrors();
        if ($clinicAdmin) $this->decideRegistryApplication($clinicAdmin,$application)->assertRedirect()->assertSessionHasNoErrors();
        $application->refresh();
        $this->assertSame('approved',$application->status);
        return [$application,$application->user->doctor()->firstOrFail()];
    }

    public function test_monitoring_is_opt_in_and_only_verified_platform_admin_can_open_report(): void
    {
        config(['registration_registry.monitoring_enabled'=>false]);
        $admin=$this->administrator();
        $url=route('registration.review.registry.monitoring');
        $this->actingAs($admin)->get($url)->assertStatus(503);
        $this->monitoringEnabled();
        $clinicAdmin=User::factory()->create(); $clinicAdmin->assignRole('clinic_admin');
        $this->actingAs($clinicAdmin)->get($url)->assertForbidden();
        $unverified=User::factory()->unverified()->create(); $unverified->assignRole('admins');
        $this->actingAs($unverified)->get($url)->assertForbidden();
        $response=$this->actingAs($admin)->get($url)->assertOk()->assertSee('Контроль действующих аккаунтов');
        $this->assertStringContainsString('no-store',(string)$response->headers->get('Cache-Control'));
        config(['registration_registry.enabled'=>false]);
        $this->get($url)->assertStatus(503);
    }

    public function test_monitoring_distinguishes_current_profile_from_historical_registry_evidence(): void
    {
        $monitor=$this->monitoringEnabled(); $admin=$this->administrator();
        [$application,$doctor]=$this->monitoredDoctor($admin);
        $this->assertSame([], $monitor->doctorReport($doctor)['issues']);
        DB::table('registration_registry_checks')->where('target_type','application')->where('target_id',$application->id)
            ->where('source','education')->update(['checked_at'=>DB::raw("date_trunc('second', clock_timestamp()) - interval '31 days'")]);
        $this->assertStringContainsString('Срок актуальности проверки истёк',implode(' ',$monitor->doctorReport($doctor)['issues']));
        DB::table('doctors')->where('id',$doctor->id)->update(['accreditation_valid_until'=>today()->subDay()->toDateString()]);
        $issues=implode(' ',$monitor->doctorReport($doctor->fresh())['issues']);
        $this->assertStringContainsString('Аккредитация: срок истёк',$issues);
        $this->assertStringContainsString('Нет подтверждённой записи документа',$issues);
        $this->assertStringContainsString('отличается от первоначальных сведений',$issues);
        $this->actingAs($admin)->get(route('registration.review.registry.monitoring'))->assertOk()->assertSee('Аккредитация: срок истёк');
        $this->assertSame('approved',$application->fresh()->status);
        $this->assertTrue($application->user->fresh()->hasRole('doctors'));
    }

    public function test_monitoring_checks_private_license_from_activated_organization_not_shared_clinic_zero(): void
    {
        $monitor=$this->monitoringEnabled(); $admin=$this->administrator();
        [$application,$doctor]=$this->monitoredDoctor($admin,'private_doctor');
        $org=MedicalOrganization::query()->findOrFail($application->payload['activation']['medical_organization_id']);
        $licenseId=$application->payload['activation']['license_id'];
        $this->assertSame([],$monitor->doctorReport($doctor)['issues']);
        $this->assertSame([],$monitor->organizationReport($org)['issues']);
        DB::table('medical_organization_licenses')->where('id',$licenseId)->update(['valid_until'=>today()->subDay()->toDateString()]);
        foreach ([$monitor->doctorReport($doctor),$monitor->organizationReport($org)] as $report) {
            $text=implode(' ',$report['issues']);
            $this->assertStringContainsString('срок истёк',$text);
            $this->assertStringContainsString('отличаются от заявки',$text);
        }
        $this->assertSame('active',$org->fresh()->status);
        $this->assertDatabaseHas('clinic_doctors',['doctor_id'=>$doctor->id,'clinic_id'=>0,'status'=>'active']);
    }

    public function test_monitoring_detects_changed_and_expired_organization_license_without_suspending(): void
    {
        $monitor=$this->monitoringEnabled(); $admin=$this->administrator();
        config(['registration_registry.approval_required'=>true]);
        $org=$this->completeRegistryOrganization();
        foreach (['fns','license'] as $source) $this->recordRegistryManual($admin,'organization',$org->id,$source);
        $org=app(\App\Services\MedicalOrganizationReviewService::class)->approve($org,$admin);
        $this->assertSame([],$monitor->organizationReport($org)['issues']);
        $licenseId=$org->licenses()->firstOrFail()->id;
        DB::table('medical_organization_licenses')->where('id',$licenseId)->update(['valid_until'=>today()->subDay()->toDateString()]);
        $issues=implode(' ',$monitor->organizationReport($org)['issues']);
        $this->assertStringContainsString('срок истёк',$issues);
        $this->assertStringContainsString('Реквизиты изменились',$issues);
        $this->assertSame('active',$org->fresh()->status);
        $this->assertTrue($org->creator->fresh()->hasRole('clinic_admin'));
    }

    private function monitoringLegacyDoctor(?User $user=null): \App\Models\Doctor
    {
        $user ??= User::factory()->create();
        $user->assignRole(Role::findOrCreate('doctors','web'));
        return \App\Models\Doctor::factory()->create(['user_id'=>$user->id,'clinic_id'=>null,'registration_status'=>null,
            'surname'=>'ТестКонтрольКонфиденциальности']);
    }

    public function test_monitoring_includes_legacy_profiles_and_warns_at_30_day_boundary(): void
    {
        $monitor=$this->monitoringEnabled(); $admin=$this->administrator();
        $doctor=$this->monitoringLegacyDoctor();
        $this->assertStringContainsString('Нет однозначной одобренной заявки',implode(' ',$monitor->doctorReport($doctor)['issues']));
        foreach ([31,30,0] as $days) {
            DB::table('doctors')->where('id',$doctor->id)->update(['accreditation_valid_until'=>today()->addDays($days)->toDateString()]);
            $text=implode(' ',$monitor->doctorReport($doctor->fresh())['issues']);
            if ($days===31) $this->assertStringNotContainsString('срок заканчивается',$text);
            else $this->assertStringContainsString('срок заканчивается',$text);
            $this->assertStringNotContainsString('срок истёк',$text);
        }
        $own=$this->monitoringLegacyDoctor($admin);
        $this->assertTrue($monitor->doctors($admin)->whereKey($doctor->id)->exists());
        $this->assertFalse($monitor->doctors($admin)->whereKey($own->id)->exists());
        $this->assertNull($doctor->fresh()->registration_status);
        $this->assertTrue($doctor->user->hasRole('doctors'));
    }

    public function test_monitoring_damaged_application_is_reported_without_disclosing_raw_payload(): void
    {
        $monitor=$this->monitoringEnabled(); $admin=$this->administrator();
        [$application,$doctor]=$this->monitoredDoctor($admin);
        $payload=$application->payload; $payload['private']='BAD-ENCRYPTED-FIXTURE';
        $application->update(['payload'=>$payload]);
        $this->assertStringContainsString('Не удалось сопоставить регистрационные сведения',implode(' ',$monitor->doctorReport($doctor)['issues']));
        $this->actingAs($admin)->get(route('registration.review.registry.monitoring'))->assertOk()
            ->assertDontSee('BAD-ENCRYPTED-FIXTURE');
        $this->assertSame('approved',$application->fresh()->status);
    }

    public function test_monitoring_notifies_only_eligible_administrators_once_per_day_when_enabled(): void
    {
        $monitor=$this->monitoringEnabled(); $admin=$this->administrator();
        $unverified=User::factory()->unverified()->create(); $unverified->assignRole('admins');
        $clinicAdmin=User::factory()->create(); $clinicAdmin->assignRole('clinic_admin');
        $doctor=$this->monitoringLegacyDoctor();
        $type=\App\Services\RegistrationRegistryMonitoring::NOTICE_TYPE;
        $this->artisan('registry:monitor',['--notify'=>true])->assertExitCode(0);
        $this->assertSame(0,DB::table('notifications')->where('type',$type)->count());
        config(['registration_registry.monitoring_notifications_enabled'=>true]);
        $this->artisan('registry:monitor')->assertExitCode(0);
        $this->assertSame(0,DB::table('notifications')->where('type',$type)->count());
        $this->artisan('registry:monitor',['--notify'=>true])->assertExitCode(0);
        $this->artisan('registry:monitor',['--notify'=>true])->assertExitCode(0);
        $notices=$admin->notifications()->where('type',$type)->get();
        $this->assertCount(1,$notices);
        $this->assertGreaterThanOrEqual(1,$notices->first()->data['summary']['doctors_attention']);
        $this->assertStringNotContainsString($doctor->surname,json_encode($notices->first()->data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        $this->assertFalse($unverified->notifications()->where('type',$type)->exists());
        $this->assertFalse($clinicAdmin->notifications()->where('type',$type)->exists());
        $this->assertFalse($doctor->user->notifications()->where('type',$type)->exists());
        $this->assertNull($doctor->fresh()->registration_status);
        $this->actingAs($admin)->get(route('registration.review.registry.monitoring'))->assertOk()->assertSee('Последнее системное уведомление');
        $this->assertDatabaseCount('registration_registry_checks',0);
    }

    private function renewalEnabled(): \App\Services\RegistrationAccreditationRenewal
    {
        $this->monitoringEnabled();
        config(['registration_registry.accreditation_renewal_enabled'=>true]);
        return app(\App\Services\RegistrationAccreditationRenewal::class);
    }

    private function renewalInput(User $admin,\App\Models\Doctor $doctor,array $overrides=[]): array
    {
        $state=app(\App\Services\RegistrationAccreditationRenewal::class)->inspect($admin,$doctor->id);
        return array_replace(['version'=>$state['version'],'number'=>'TEST-RENEWED',
            'valid_from'=>today()->toDateString(),'valid_until'=>today()->addYears(2)->toDateString(),
            'reference'=>'Акт актуализации TEST-2','checked'=>'1'],$overrides);
    }

    public function test_accreditation_renewal_is_opt_in_and_only_platform_admin_can_review_another_doctor(): void
    {
        $renewal=$this->renewalEnabled(); $admin=$this->administrator();
        [$application,$doctor]=$this->monitoredDoctor($admin);
        $url=route('registration.review.registry.accreditation.show',$doctor->id);
        config(['registration_registry.accreditation_renewal_enabled'=>false]);
        $this->actingAs($admin)->get($url)->assertStatus(503);
        config(['registration_registry.accreditation_renewal_enabled'=>true]);
        $clinicAdmin=User::factory()->create(); $clinicAdmin->assignRole('clinic_admin');
        $this->actingAs($clinicAdmin)->get($url)->assertForbidden();
        $this->actingAs($clinicAdmin)->post(route('registration.review.registry.accreditation.store',$doctor->id),[])->assertForbidden();
        $doctor->user->assignRole('admins');
        $this->actingAs($doctor->user)->get($url)->assertForbidden();
        $unverified=User::factory()->unverified()->create(); $unverified->assignRole('admins');
        $this->actingAs($unverified)->get($url)->assertForbidden();
        $response=$this->actingAs($admin)->get($url)->assertOk()->assertSee('Актуализация аккредитации врача');
        $this->assertStringContainsString('no-store',(string)$response->headers->get('Cache-Control'));
    }

    public function test_accreditation_renewal_preserves_initial_application_old_document_and_memberships(): void
    {
        $renewal=$this->renewalEnabled(); $admin=$this->administrator();
        [$application,$doctor]=$this->monitoredDoctor($admin);
        $initial=$application->getRawOriginal('payload');
        $old=$doctor->credentials()->firstOrFail();
        $memberships=DB::table('clinic_doctors')->where('doctor_id',$doctor->id)->orderBy('id')->get()->toJson();
        $input=$this->renewalInput($admin,$doctor,['profession'=>'ПОДМЕНА','doctor_id'=>999999,'registration_status'=>'rejected']);
        $this->actingAs($admin)->post(route('registration.review.registry.accreditation.store',$doctor->id),$input)
            ->assertRedirect()->assertSessionHasNoErrors();
        $doctor->refresh();
        $this->assertSame('TEST-RENEWED',$doctor->accreditation_number);
        $this->assertSame($input['valid_until'],$doctor->getRawOriginal('accreditation_valid_until'));
        $this->assertSame('Психиатрия',$doctor->profession);
        $this->assertSame('approved',$doctor->registration_status);
        $this->assertSame($initial,$application->fresh()->getRawOriginal('payload'));
        $this->assertSame('TEST-CREDENTIAL',$old->fresh()->registry_number);
        $this->assertSame(2,$doctor->credentials()->where('kind','accreditation')->count());
        $this->assertSame($memberships,DB::table('clinic_doctors')->where('doctor_id',$doctor->id)->orderBy('id')->get()->toJson());
        $this->assertTrue($doctor->user->hasRole('doctors'));
        $row=DB::table('registration_registry_checks')->where('target_type','doctor_profile')->where('target_id',$doctor->id)->sole();
        $this->assertSame((int)$admin->id,(int)$row->reviewer_user_id);
        $this->assertNotSame($input['reference'],$row->encrypted_reference);
        $this->assertSame($input['reference'],Crypt::decryptString($row->encrypted_reference));
        $this->assertDatabaseHas('doctor_profile_events',['doctor_id'=>$doctor->id,'event_type'=>'accreditation_renewed']);
        $this->assertTrue($renewal->currentChecklist($doctor,$application->fresh())['ready']);
        $this->assertSame([],app(\App\Services\RegistrationRegistryMonitoring::class)->doctorReport($doctor)['issues']);
    }

    public function test_accreditation_renewal_rejects_stale_form_and_recheck_does_not_duplicate_document(): void
    {
        $this->renewalEnabled(); $admin=$this->administrator();
        [$application,$doctor]=$this->monitoredDoctor($admin);
        $url=route('registration.review.registry.accreditation.store',$doctor->id);
        $input=$this->renewalInput($admin,$doctor);
        $this->actingAs($admin)->post($url,$input)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url,$input)->assertStatus(409);
        $next=$this->renewalInput($admin,$doctor->fresh());
        $this->post($url,$next)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2,$doctor->credentials()->where('kind','accreditation')->count());
        $this->assertSame(2,DB::table('registration_registry_checks')->where('target_type','doctor_profile')->where('target_id',$doctor->id)->count());
    }

    public function test_accreditation_renewal_validates_dates_attestation_and_unchanged_identity(): void
    {
        $this->renewalEnabled(); $admin=$this->administrator();
        [$application,$doctor]=$this->monitoredDoctor($admin);
        $url=route('registration.review.registry.accreditation.store',$doctor->id);
        $input=$this->renewalInput($admin,$doctor);
        $this->actingAs($admin)->post($url,array_replace($input,['checked'=>'0','valid_until'=>today()->subDay()->toDateString()]))
            ->assertSessionHasErrors(['checked','valid_until']);
        DB::table('doctors')->where('id',$doctor->id)->update(['surname'=>'Изменённая фамилия']);
        $this->post($url,$input)->assertStatus(409);
        $this->assertSame('TEST-CREDENTIAL',$doctor->fresh()->accreditation_number);
        $this->assertSame(0,DB::table('registration_registry_checks')->where('target_type','doctor_profile')->count());
    }

    public function test_accreditation_renewal_evidence_expires_and_does_not_replace_other_checks(): void
    {
        $renewal=$this->renewalEnabled(); $admin=$this->administrator();
        [$application,$doctor]=$this->monitoredDoctor($admin);
        $this->actingAs($admin)->post(route('registration.review.registry.accreditation.store',$doctor->id),$this->renewalInput($admin,$doctor))
            ->assertRedirect()->assertSessionHasNoErrors();
        $doctor->refresh();
        $monitor=app(\App\Services\RegistrationRegistryMonitoring::class);
        DB::table('registration_registry_checks')->where('target_type','application')->where('target_id',$application->id)
            ->where('source','education')->update(['checked_at'=>DB::raw("date_trunc('second', clock_timestamp()) - interval '31 days'")]);
        $this->assertStringContainsString('ФИС ФРДО',implode(' ',$monitor->doctorReport($doctor)['issues']));
        $this->assertTrue($renewal->currentChecklist($doctor,$application)['ready']);
        DB::table('registration_registry_checks')->where('target_type','doctor_profile')->where('target_id',$doctor->id)
            ->update(['checked_at'=>DB::raw("date_trunc('second', clock_timestamp()) - interval '31 days'")]);
        $this->assertFalse($renewal->currentChecklist($doctor,$application)['ready']);
        $this->assertStringContainsString('Актуализация аккредитации',implode(' ',$monitor->doctorReport($doctor)['issues']));
        DB::table('doctor_credentials')->where('doctor_id',$doctor->id)->where('registry_number','TEST-RENEWED')->update(['verification_status'=>'mismatch']);
        $this->assertFalse($renewal->currentChecklist($doctor,$application)['ready']);
        $this->assertStringContainsString('Нет подтверждённой записи документа',implode(' ',$monitor->doctorReport($doctor)['issues']));
    }

    public function test_private_accreditation_renewal_requires_revocation_of_old_video_permission(): void
    {
        $this->renewalEnabled(); $admin=$this->administrator();
        [$application,$doctor]=$this->monitoredDoctor($admin,'private_doctor');
        $activation=$application->payload['activation'];
        $link=DB::table('clinic_doctors')->where('doctor_id',$doctor->id)->where('clinic_id',0)->sole();
        $grant=['doctor_id'=>$doctor->id,'doctor_user_id'=>$doctor->user_id,'registration_request_id'=>$application->id,
            'clinic_doctor_id'=>$link->id,'medical_organization_id'=>$activation['medical_organization_id'],
            'license_id'=>$activation['license_id'],'actor_user_id'=>$admin->id,'decision'=>'grant',
            'reason_code'=>'manual_verification','decided_at'=>now()];
        DB::table('private_telemedicine_permission_events')->insert($grant);
        $url=route('registration.review.registry.accreditation.store',$doctor->id);
        $this->actingAs($admin)->post($url,$this->renewalInput($admin,$doctor))->assertStatus(409);
        DB::table('private_telemedicine_permission_events')->insert(array_replace($grant,['decision'=>'revoke','reason_code'=>'manual_revocation']));
        DB::table('clinic_doctors')->where('id',$link->id)->update(['ready_for_telemedicine'=>true]);
        $this->post($url,$this->renewalInput($admin,$doctor))->assertStatus(409);
        DB::table('clinic_doctors')->where('id',$link->id)->update(['ready_for_telemedicine'=>false]);
        $this->post($url,$this->renewalInput($admin,$doctor))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('TEST-RENEWED',$doctor->fresh()->accreditation_number);
        $this->assertSame('revoke',DB::table('private_telemedicine_permission_events')->where('doctor_id',$doctor->id)->orderByDesc('id')->value('decision'));
        $this->assertNull(\App\Services\PrivateTelemedicinePermissions::activeGrantId($doctor->fresh()));
    }

    private function licenseRenewalEnabled(): \App\Services\RegistrationLicenseRenewal
    {
        $this->monitoringEnabled();
        config(['registration_registry.license_renewal_enabled'=>true]);
        return app(\App\Services\RegistrationLicenseRenewal::class);
    }

    private function activeLicenseOrganization(User $admin): MedicalOrganization
    {
        config(['registration_registry.approval_required'=>true]);
        $org=$this->completeRegistryOrganization();
        foreach (['fns','license'] as $source) $this->recordRegistryManual($admin,'organization',$org->id,$source);
        return app(\App\Services\MedicalOrganizationReviewService::class)->approve($org,$admin);
    }

    private function licenseRenewalInput(User $admin,MedicalOrganization $org,array $overrides=[]): array
    {
        $state=app(\App\Services\RegistrationLicenseRenewal::class)->inspect($admin,(int)$org->id);
        $license=$state['license'];
        return array_replace(['version'=>$state['version'],'registry_number'=>$license->registry_number??$license->license_number,
            'issuer'=>$license->issuer??'Тестовый лицензирующий орган','issued_at'=>$license->getRawOriginal('issued_at')??today()->subYear()->toDateString(),
            'valid_until'=>today()->addYears(2)->toDateString(),'no_end'=>'0','checked'=>'1','reference'=>'Тестовая выписка Л-2',
            'fns_reference'=>'Тестовая выписка ЕГРЮЛ-2','fns_checked'=>'1'],$overrides);
    }

    public function test_license_renewal_requires_opt_in_platform_admin_and_not_own_organization(): void
    {
        $this->monitoringEnabled(); $admin=$this->administrator();
        $org=$this->activeLicenseOrganization($admin);
        $url=route('registration.review.registry.license.show',$org->id);
        $this->actingAs($admin)->get($url)->assertStatus(503);
        $this->licenseRenewalEnabled();
        $owner=$org->creator; $this->actingAs($owner)->get($url)->assertStatus(403);
        $owner->assignRole('admins');
        $this->actingAs($owner->fresh())->get($url)->assertStatus(403);
        $this->actingAs($admin)->get($url)->assertOk()->assertSee('Актуализация медицинской лицензии');
    }

    public function test_legal_license_renewal_preserves_scope_and_requires_separate_fns_attestation(): void
    {
        $renewal=$this->licenseRenewalEnabled(); $admin=$this->administrator(); $org=$this->activeLicenseOrganization($admin);
        $license=$org->licenses()->sole(); $old=$license->getRawOriginal();
        $places=DB::table('medical_organization_license_clinics')->where('medical_organization_id',$org->id)->orderBy('id')->get()->toJson();
        $members=DB::table('clinic_user_memberships')->whereIn('clinic_id',$org->clinics()->pluck('id'))->orderBy('id')->get()->toJson();
        $url=route('registration.review.registry.license.store',$org->id);
        $input=$this->licenseRenewalInput($admin,$org);
        $this->actingAs($admin)->post($url,array_replace($input,['fns_checked'=>null,'fns_reference'=>null]))->assertSessionHasErrors('fns_reference');
        $this->assertSame($old,$license->fresh()->getRawOriginal());
        $this->post($url,$input)->assertRedirect()->assertSessionHasNoErrors();
        $license->refresh();
        $this->assertSame($old['license_number'],$license->license_number);
        $this->assertSame($input['valid_until'],$license->getRawOriginal('valid_until'));
        $this->assertSame($places,DB::table('medical_organization_license_clinics')->where('medical_organization_id',$org->id)->orderBy('id')->get()->toJson());
        $this->assertSame($members,DB::table('clinic_user_memberships')->whereIn('clinic_id',$org->clinics()->pluck('id'))->orderBy('id')->get()->toJson());
        $this->assertTrue($org->creator->fresh()->hasRole('clinic_admin'));
        $this->assertSame('active',$org->fresh()->status);
        $this->assertSame(1,$org->licenses()->count());
        $row=DB::table('registration_registry_checks')->where('target_type','license_profile')->where('target_id',$license->id)->sole();
        $this->assertStringNotContainsString($input['reference'],$row->encrypted_reference);
        $snapshot=json_decode(Crypt::decryptString($row->encrypted_reference),true,512,JSON_THROW_ON_ERROR);
        $this->assertSame($input['reference'],$snapshot['reference']);
        $this->assertSame($old['valid_until'],$snapshot['before']['license']['valid_until']);
        $this->assertSame($input['valid_until'],$snapshot['after']['license']['valid_until']);
        $this->assertTrue($renewal->currentChecklist($org->fresh(),$license)['ready']);
        $this->assertSame([],app(\App\Services\RegistrationRegistryMonitoring::class)->organizationReport($org->fresh())['issues']);
        $this->assertSame(4,DB::table('registration_registry_checks')->where('target_type','organization')->where('target_id',$org->id)->count());
        $this->get(route('registration.review.registry.license.show',$org->id))->assertOk()->assertSee($input['reference']);
    }

    public function test_license_renewal_rejects_wrong_identity_stale_form_and_ambiguous_dates(): void
    {
        $this->licenseRenewalEnabled(); $admin=$this->administrator(); $org=$this->activeLicenseOrganization($admin);
        $license=$org->licenses()->sole(); $url=route('registration.review.registry.license.store',$org->id);
        $input=$this->licenseRenewalInput($admin,$org);
        $this->actingAs($admin)->post($url,array_replace($input,['registry_number'=>'OTHER']))->assertStatus(409);
        $this->post($url,array_replace($input,['valid_until'=>null,'no_end'=>'0']))->assertSessionHasErrors('valid_until');
        $this->post($url,array_replace($input,['valid_until'=>today()->subDay()->toDateString()]))->assertSessionHasErrors('valid_until');
        $this->post($url,$input)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url,$input)->assertStatus(409);
        DB::table('medical_organization_licenses')->where('id',$license->id)->update(['status'=>'suspended']);
        $this->get(route('registration.review.registry.license.show',$org->id))->assertStatus(409);
        $this->assertDatabaseHas('medical_organization_licenses',['id'=>$license->id,'status'=>'suspended']);
        $this->assertSame(1,DB::table('registration_registry_checks')->where('target_type','license_profile')->count());
    }

    public function test_private_license_renewal_keeps_application_and_does_not_replace_other_registry_checks(): void
    {
        $renewal=$this->licenseRenewalEnabled(); $admin=$this->administrator();
        [$application,$doctor]=$this->monitoredDoctor($admin,'private_doctor');
        $org=MedicalOrganization::query()->findOrFail($application->payload['activation']['medical_organization_id']);
        $license=$org->licenses()->sole(); $initial=$application->getRawOriginal('payload');
        $input=$this->licenseRenewalInput($admin,$org,['fns_reference'=>null,'fns_checked'=>null]);
        $this->actingAs($admin)->post(route('registration.review.registry.license.store',$org->id),$input)->assertRedirect()->assertSessionHasNoErrors();
        $license->refresh();
        $this->assertSame($initial,$application->fresh()->getRawOriginal('payload'));
        $this->assertSame($input['issuer'],$license->issuer);
        $this->assertSame($input['issued_at'],$license->getRawOriginal('issued_at'));
        $this->assertSame($input['valid_until'],$license->getRawOriginal('valid_until'));
        $this->assertTrue($renewal->currentChecklist($org->fresh(),$license)['ready']);
        $this->assertNull(\App\Services\PrivateTelemedicinePermissions::activeGrantId($doctor->fresh()));
        $monitor=app(\App\Services\RegistrationRegistryMonitoring::class);
        $this->assertSame([],$monitor->doctorReport($doctor->fresh())['issues']);
        $this->assertSame([],$monitor->organizationReport($org->fresh())['issues']);
        DB::table('registration_registry_checks')->where('target_type','application')->where('target_id',$application->id)->where('source','fns')
            ->update(['checked_at'=>DB::raw("date_trunc('second', clock_timestamp()) - interval '31 days'")]);
        $this->assertStringContainsString('ФНС',implode(' ',$monitor->doctorReport($doctor->fresh())['issues']));
        $this->assertStringContainsString('ФНС',implode(' ',$monitor->organizationReport($org->fresh())['issues']));
        DB::table('registration_registry_checks')->where('target_type','license_profile')->where('target_id',$license->id)
            ->update(['checked_at'=>DB::raw("date_trunc('second', clock_timestamp()) - interval '31 days'")]);
        $this->assertFalse($renewal->currentChecklist($org->fresh(),$license)['ready']);
        $this->assertStringContainsString('актуализация лицензии',implode(' ',$monitor->doctorReport($doctor->fresh())['issues']));
    }

    public function test_private_license_renewal_requires_old_telemedicine_grant_and_publication_to_be_revoked(): void
    {
        $this->licenseRenewalEnabled(); $admin=$this->administrator();
        [$application,$doctor]=$this->monitoredDoctor($admin,'private_doctor');
        $activation=$application->payload['activation'];
        $org=MedicalOrganization::query()->findOrFail($activation['medical_organization_id']);
        $link=DB::table('clinic_doctors')->where('doctor_id',$doctor->id)->where('clinic_id',0)->sole();
        $grant=['doctor_id'=>$doctor->id,'doctor_user_id'=>$doctor->user_id,'registration_request_id'=>$application->id,
            'clinic_doctor_id'=>$link->id,'medical_organization_id'=>$activation['medical_organization_id'],
            'license_id'=>$activation['license_id'],'actor_user_id'=>$admin->id,'decision'=>'grant',
            'reason_code'=>'manual_verification','decided_at'=>now()];
        DB::table('private_telemedicine_permission_events')->insert($grant);
        $url=route('registration.review.registry.license.store',$org->id);
        $this->actingAs($admin)->post($url,$this->licenseRenewalInput($admin,$org))->assertStatus(409);
        DB::table('private_telemedicine_permission_events')->insert(array_replace($grant,['decision'=>'revoke','reason_code'=>'manual_revocation']));
        DB::table('doctors')->where('id',$doctor->id)->update(['private_telemedicine_booking_enabled'=>true]);
        $this->post($url,$this->licenseRenewalInput($admin,$org))->assertStatus(409);
        DB::table('doctors')->where('id',$doctor->id)->update(['private_telemedicine_booking_enabled'=>false]);
        $this->post($url,$this->licenseRenewalInput($admin,$org))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('revoke',DB::table('private_telemedicine_permission_events')->where('doctor_id',$doctor->id)->orderByDesc('id')->value('decision'));
        $this->assertNull(\App\Services\PrivateTelemedicinePermissions::activeGrantId($doctor->fresh()));
    }

    public function test_license_renewal_check_becomes_invalid_when_scope_changes(): void
    {
        $renewal=$this->licenseRenewalEnabled(); $admin=$this->administrator(); $org=$this->activeLicenseOrganization($admin);
        $license=$org->licenses()->sole();
        $input=$this->licenseRenewalInput($admin,$org,['valid_until'=>null,'no_end'=>'1']);
        $this->actingAs($admin)->post(route('registration.review.registry.license.store',$org->id),$input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($renewal->currentChecklist($org->fresh(),$license->fresh())['ready']);
        DB::table('medical_organization_license_clinics')->where('medical_organization_id',$org->id)->update(['activity_address'=>'Другой адрес']);
        $this->assertFalse($renewal->currentChecklist($org->fresh(),$license->fresh())['ready']);
        $this->assertStringContainsString('актуализация лицензии',implode(' ',app(\App\Services\RegistrationRegistryMonitoring::class)->organizationReport($org->fresh())['issues']));
    }
    public function test_legal_license_renewal_rejects_missing_and_false_fns_attestation_without_writes(): void
    {
        $this->licenseRenewalEnabled(); $admin=$this->administrator(); $org=$this->activeLicenseOrganization($admin);
        $license=$org->licenses()->sole(); $old=$license->getRawOriginal();
        $url=route('registration.review.registry.license.store',$org->id);
        $input=$this->licenseRenewalInput($admin,$org);
        $checks=DB::table('registration_registry_checks')->count();
        $this->actingAs($admin);
        // Nine invalid requests plus one valid request fit the real 10/minute limit.
        $missing=$input; unset($missing['fns_checked']);
        $this->post($url,$missing)->assertRedirect()->assertSessionHasErrors('fns_reference');
        foreach ([null,false,0,'0','false','no','invalid',['1']] as $value) {
            $this->post($url,array_replace($input,['fns_checked'=>$value]))->assertRedirect()->assertSessionHasErrors('fns_reference');
        }
        $this->assertSame($old,$license->fresh()->getRawOriginal());
        $this->assertSame($checks,DB::table('registration_registry_checks')->count());
        $this->post($url,$input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($checks+3,DB::table('registration_registry_checks')->count());
    }

    public function test_legal_license_renewal_rejects_invalid_fns_reference_without_writes(): void
    {
        $this->licenseRenewalEnabled(); $admin=$this->administrator(); $org=$this->activeLicenseOrganization($admin);
        $license=$org->licenses()->sole(); $old=$license->getRawOriginal();
        $url=route('registration.review.registry.license.store',$org->id);
        $input=$this->licenseRenewalInput($admin,$org);
        $checks=DB::table('registration_registry_checks')->count();
        $this->actingAs($admin);
        $missing=$input; unset($missing['fns_reference']);
        $this->post($url,$missing)->assertRedirect()->assertSessionHasErrors('fns_reference');
        foreach ([null,'','   ',str_repeat('x',201),['reference']] as $value) {
            $this->post($url,array_replace($input,['fns_reference'=>$value]))->assertRedirect()->assertSessionHasErrors('fns_reference');
        }
        $this->assertSame($old,$license->fresh()->getRawOriginal());
        $this->assertSame($checks,DB::table('registration_registry_checks')->count());
        $this->post($url,$input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($checks+3,DB::table('registration_registry_checks')->count());
    }

    public function test_legal_license_renewal_rate_limit_blocks_eleventh_request_without_writes(): void
    {
        $this->licenseRenewalEnabled(); $admin=$this->administrator(); $org=$this->activeLicenseOrganization($admin);
        $license=$org->licenses()->sole(); $old=$license->getRawOriginal();
        $url=route('registration.review.registry.license.store',$org->id);
        $input=$this->licenseRenewalInput($admin,$org);
        $checks=DB::table('registration_registry_checks')->count();
        $this->actingAs($admin);
        for ($i=0; $i<10; $i++) {
            $this->post($url,array_replace($input,['fns_checked'=>'0']))->assertRedirect()->assertSessionHasErrors('fns_reference');
        }
        $this->post($url,$input)->assertStatus(429);
        $this->assertSame($old,$license->fresh()->getRawOriginal());
        $this->assertSame($checks,DB::table('registration_registry_checks')->count());
    }

    public function test_private_license_renewal_accepts_absent_fns_fields_and_never_creates_fns_evidence(): void
    {
        $this->licenseRenewalEnabled(); $admin=$this->administrator();
        [$application,$doctor]=$this->monitoredDoctor($admin,'private_doctor');
        $org=MedicalOrganization::query()->findOrFail($application->payload['activation']['medical_organization_id']);
        $license=$org->licenses()->sole();
        $url=route('registration.review.registry.license.store',$org->id);
        $input=$this->licenseRenewalInput($admin,$org);
        unset($input['fns_reference'],$input['fns_checked']);
        $fns=DB::table('registration_registry_checks')->where('source','fns')->orderBy('id')->get()->toJson();
        $this->actingAs($admin)->post($url,$input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($fns,DB::table('registration_registry_checks')->where('source','fns')->orderBy('id')->get()->toJson());
        $this->assertSame(1,DB::table('registration_registry_checks')->where('target_type','license_profile')->where('target_id',$license->id)->count());
        $input=$this->licenseRenewalInput($admin,$org,['fns_reference'=>'Игнорируемое поле','fns_checked'=>'1']);
        $this->post($url,$input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($fns,DB::table('registration_registry_checks')->where('source','fns')->orderBy('id')->get()->toJson());
        $this->assertSame(2,DB::table('registration_registry_checks')->where('target_type','license_profile')->where('target_id',$license->id)->count());
    }

    private function bookingHoldsEnabled(): \App\Services\RegistrationBookingHolds
    {
        $this->monitoringEnabled();
        config(['registration_registry.booking_hold_management_enabled'=>true]);
        return app(\App\Services\RegistrationBookingHolds::class);
    }

    private function bookingHoldInput(User $admin,string $type,int $id,string $decision): array
    {
        $state=app(\App\Services\RegistrationBookingHolds::class)->inspect($admin,$type,$id);
        return ['version'=>$state['version'],'decision'=>$decision,'reference'=>'Акт ограничения TEST-1','checked'=>'1'];
    }

    public function test_booking_hold_management_requires_verified_platform_admin_and_excludes_own_targets(): void
    {
        $admin=$this->administrator();
        $doctor=$this->monitoringLegacyDoctor();
        $url=route('registration.review.registry.booking-holds.show',['doctor',$doctor->id]);
        config(['registration_registry.booking_hold_management_enabled'=>false]);
        $this->actingAs($admin)->get($url)->assertStatus(503);
        $this->bookingHoldsEnabled();
        $clinicAdmin=User::factory()->create(); $clinicAdmin->assignRole('clinic_admin');
        $this->actingAs($clinicAdmin)->get($url)->assertForbidden();
        $unverified=$this->administrator(); $unverified->forceFill(['email_verified_at'=>null])->save();
        $this->actingAs($unverified)->get($url)->assertForbidden();
        $own=$this->monitoringLegacyDoctor($admin);
        $this->actingAs($admin)->get(route('registration.review.registry.booking-holds.show',['doctor',$own->id]))->assertForbidden();
        $this->get($url)->assertOk()->assertSee('Управление новой записью');
        $this->assertDatabaseCount('registration_booking_hold_events',0);
    }

    public function test_doctor_booking_hold_requires_fresh_form_and_valid_document_for_release(): void
    {
        $holds=$this->bookingHoldsEnabled(); $admin=$this->administrator();
        [$application,$doctor]=$this->monitoredDoctor($admin);
        $url=route('registration.review.registry.booking-holds.decide',['doctor',$doctor->id]);
        $input=$this->bookingHoldInput($admin,'doctor',$doctor->id,'hold');
        $this->actingAs($admin)->post($url,array_replace($input,['checked'=>'0']))->assertSessionHasErrors('checked');
        $this->post($url,$input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($holds::held('doctor',$doctor->id));
        $this->assertStringContainsString('Новая запись ограничена',implode(' ',app(\App\Services\RegistrationRegistryMonitoring::class)->doctorReport($doctor)['issues']));
        $row=DB::table($holds::TABLE)->sole();
        $this->assertSame($input['reference'],Crypt::decryptString($row->encrypted_reference));
        $this->assertStringNotContainsString($input['reference'],$row->encrypted_reference);
        $this->post($url,$input)->assertStatus(409);
        $this->assertDatabaseCount($holds::TABLE,1);
        $old=$doctor->getRawOriginal('accreditation_valid_until');
        DB::table('doctors')->where('id',$doctor->id)->update(['accreditation_valid_until'=>today()->subDay()->toDateString()]);
        $this->post($url,$this->bookingHoldInput($admin,'doctor',$doctor->id,'release'))->assertSessionHasErrors('decision');
        $this->assertTrue($holds::held('doctor',$doctor->id));
        DB::table('doctors')->where('id',$doctor->id)->update(['accreditation_valid_until'=>$old]);
        $this->assertTrue($holds::held('doctor',$doctor->id)); // document update alone cannot release
        config(['registration_registry.booking_hold_management_enabled'=>false,'registration_registry.booking_eligibility_required'=>false]);
        $this->assertTrue($holds::held('doctor',$doctor->id));
        $this->post($url,$input)->assertStatus(503);
        config(['registration_registry.booking_hold_management_enabled'=>true]);
        $this->post($url,$this->bookingHoldInput($admin,'doctor',$doctor->id,'release'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($holds::held('doctor',$doctor->id));
        $this->assertDatabaseCount($holds::TABLE,2);
        $this->assertSame('approved',$application->fresh()->status);
        $this->assertTrue($doctor->user->fresh()->hasRole('doctors'));
    }

    public function test_organization_booking_hold_requires_current_site_license_and_keeps_original_status(): void
    {
        $holds=$this->bookingHoldsEnabled(); $admin=$this->administrator(); $org=$this->activeLicenseOrganization($admin);
        $license=$org->licenses()->sole(); $site=$org->clinics()->firstOrFail();
        $url=route('registration.review.registry.booking-holds.decide',['organization',$org->id]);
        $owner=$org->creator; $owner->assignRole('admins');
        $this->actingAs($owner)->get(route('registration.review.registry.booking-holds.show',['organization',$org->id]))->assertForbidden();
        $this->actingAs($admin)->post($url,$this->bookingHoldInput($admin,'organization',$org->id,'hold'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($holds::held('organization',$org->id));
        $this->assertStringContainsString('Новая запись ограничена',implode(' ',app(\App\Services\RegistrationRegistryMonitoring::class)->organizationReport($org)['issues']));
        $this->assertSame('active',$org->fresh()->status);
        $this->assertSame('active',$site->fresh()->registration_status);
        $this->assertSame('active',$license->fresh()->status);
        $previous=$license->getRawOriginal('valid_until');
        DB::table('medical_organization_licenses')->where('id',$license->id)->update(['valid_until'=>today()->subDay()->toDateString()]);
        $this->post($url,$this->bookingHoldInput($admin,'organization',$org->id,'release'))->assertSessionHasErrors('decision');
        $this->assertTrue($holds::held('organization',$org->id));
        DB::table('medical_organization_licenses')->where('id',$license->id)->update(['valid_until'=>$previous]);
        $this->post($url,$this->bookingHoldInput($admin,'organization',$org->id,'release'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($holds::held('organization',$org->id));
        $this->assertDatabaseCount($holds::TABLE,2);
    }

    public function test_clinical_hold_is_independent_of_booking_hold_and_requires_current_documents_for_release(): void
    {
        $this->bookingHoldsEnabled();
        config(['registration_registry.clinical_hold_management_enabled'=>true]);
        $admin=$this->administrator(); [$application,$doctor]=$this->monitoredDoctor($admin);
        $clinical=app(\App\Services\RegistrationClinicalHolds::class);
        $booking=app(\App\Services\RegistrationBookingHolds::class);
        $id=(int)$doctor->id;
        $url=route('registration.review.registry.clinical-holds.decide',['doctor',$id]);
        $show=route('registration.review.registry.clinical-holds.show',['doctor',$id]);
        $input=fn(string $decision)=>['version'=>$clinical->inspect($admin,'doctor',$id)['version'],
            'decision'=>$decision,'reference'=>'Акт ограничения TEST-2','checked'=>'1'];
        $this->actingAs($doctor->user)->get($show)->assertForbidden();
        $this->actingAs($admin)->get($show)->assertOk()->assertSee('Управление медицинскими действиями');
        $this->post($url,$this->bookingHoldInput($admin,'doctor',$id,'hold'))->assertStatus(409);
        $hold=$input('hold');
        $this->post($url,$hold)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($clinical::held('doctor',$id));
        $this->assertFalse($booking::held('doctor',$id));
        $this->post($url,$hold)->assertStatus(409);
        $this->assertSame($hold['reference'],Crypt::decryptString(DB::table($clinical::TABLE)->sole()->encrypted_reference));
        $booking->decide($admin,'doctor',$id,$this->bookingHoldInput($admin,'doctor',$id,'hold'));
        $old=$doctor->getRawOriginal('accreditation_valid_until');
        DB::table('doctors')->where('id',$id)->update(['accreditation_valid_until'=>today()->subDay()->toDateString()]);
        $this->post($url,$input('release'))->assertSessionHasErrors('decision');
        DB::table('doctors')->where('id',$id)->update(['accreditation_valid_until'=>$old]);
        config(['registration_registry.clinical_hold_management_enabled'=>false]);
        $this->assertTrue($clinical::held('doctor',$id));
        $this->get($show)->assertStatus(503);
        config(['registration_registry.clinical_hold_management_enabled'=>true]);
        $this->post($url,$input('release'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($clinical::held('doctor',$id));
        $this->assertTrue($booking::held('doctor',$id));
        $this->assertDatabaseCount($clinical::TABLE,2);
        $this->assertDatabaseCount($booking::TABLE,1);
        $this->assertSame('approved',$application->fresh()->status);
    }
}
