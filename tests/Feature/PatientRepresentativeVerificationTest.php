<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\User;
use App\Services\PatientRepresentativeVerification as Verification;
use App\Services\PatientIdentityReviewAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class PatientRepresentativeVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['patient_representatives.verification_enabled'=>true, 'patient_identity_review.enabled'=>true]);
    }

    private function representativeUser(string ...$roles): User
    {
        $user = User::factory()->create(['email_verified_at'=>now()]);
        foreach ($roles as $role) $user->assignRole(Role::findOrCreate($role,'web'));
        return $user;
    }

    private function representativeClinic(): Clinic
    {
        return Clinic::query()->create(['name'=>'Synthetic representative site','address'=>'Synthetic address',
            'clinic_type'=>'outpatient','registration_status'=>'active','timezone'=>'UTC']);
    }

    private function representativeReviewer(Clinic $clinic, bool $grant = true): User
    {
        $staff = $this->representativeUser('clinic_admin');
        DB::table('clinic_user_memberships')->insert(['clinic_id'=>$clinic->id,'user_id'=>$staff->id,
            'role'=>'clinic_admin','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        if ($grant) {
            $staff->givePermissionTo(Permission::findOrCreate(PatientIdentityReviewAccess::PERMISSION,'web'));
            $admin = $this->representativeUser('admins');
            DB::table('patient_identity_review_grant_events')->insert(['subject_user_id'=>$staff->id,'actor_user_id'=>$admin->id,
                'clinic_id'=>$clinic->id,'target'=>'administration','action'=>'grant','reason_code'=>'appointment','occurred_at'=>now()]);
        }
        return $staff;
    }

    private function childFixture(?Clinic $clinic = null, string $number = '123456', ?string $birth = null): array
    {
        $clinic ??= $this->representativeClinic();
        $doctorUser = $this->representativeUser('doctors');
        $doctor = Doctor::factory()->create(['user_id'=>$doctorUser->id,'clinic_id'=>$clinic->id,'registration_status'=>null,'appointment_timezone'=>'UTC']);
        $birth ??= now('UTC')->subYears(10)->toDateString();
        $patient = DB::table('patients')->insertGetId(['surname'=>'Syntheticchild','name'=>'Child','birth_at'=>$birth,
            'gender'=>'F','clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'user_id'=>null,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('patient_clinics')->insert(['patient_id'=>$patient,'clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,
            'is_active'=>true,'is_primary'=>true,'attached_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        $document = DB::table('patient_identity_documents')->insertGetId(['patient_id'=>$patient,'document_type'=>'birth_certificate',
            'series'=>'II-НГ','number'=>$number,'issued_by'=>'Synthetic authority','issued_at'=>$birth,
            'is_primary'=>true,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        return compact('clinic','doctor','patient','document','birth','number');
    }

    private function parentFixture(array $child, string $type = 'mother', string $number = '654321', bool $primary = true): array
    {
        $birth = '1985-01-01';
        $representative = DB::table('patient_representatives')->insertGetId(['patient_id'=>$child['patient'],
            'representative_type'=>$type,'surname'=>'Syntheticparent','name'=>'Parent','birth_at'=>$birth,
            'is_active'=>true,'is_primary'=>$primary,'created_at'=>now(),'updated_at'=>now()]);
        $passport = DB::table('patient_representative_documents')->insertGetId(['representative_id'=>$representative,
            'document_purpose'=>'identity','document_type'=>'passport_rf','series'=>'1234','number'=>$number,
            'issued_by'=>'Synthetic authority','issued_at'=>'2010-01-01','is_active'=>true,'is_primary'=>true,
            'created_at'=>now(),'updated_at'=>now()]);
        $evidence = ['child_birth_at'=>$child['birth'],'child_series'=>'ii-нГ','child_number'=>$child['number'],
            'parent_birth_at'=>$birth,'parent_series'=>'12 34','parent_number'=>$number,'relationship'=>$type];
        return compact('representative','passport','evidence');
    }

    private function verificationService(): Verification
    {
        return app(Verification::class);
    }

    private function expectRepresentativeStatus(int $status, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected HTTP '.$status);
        } catch (HttpExceptionInterface $error) {
            $this->assertSame($status,$error->getStatusCode());
        }
    }

    private function verifyRepresentative(User $owner, User $staff, array $child, array $parent): int
    {
        $service = $this->verificationService(); $clinic = $child['clinic']->id;
        $request = $service->submit($owner,$clinic,$parent['evidence']);
        $preview = $service->preview($staff,$clinic,$request['request_id'],$request['code']);
        return $service->approve($staff,$clinic,$request['request_id'],$request['code'],$preview['version'],$parent['evidence'],true,true);
    }

    public function test_flag_and_eligible_account_are_required(): void
    {
        $child = $this->childFixture(); $parent = $this->parentFixture($child); $owner = $this->representativeUser('patients');
        config(['patient_representatives.verification_enabled'=>false]);
        $this->expectRepresentativeStatus(404,fn()=>$this->verificationService()->submit($owner,$child['clinic']->id,$parent['evidence']));
        config(['patient_representatives.verification_enabled'=>true]);
        $owner->forceFill(['email_verified_at'=>null])->save();
        $this->expectRepresentativeStatus(403,fn()=>$this->verificationService()->submit($owner,$child['clinic']->id,$parent['evidence']));
        $this->assertDatabaseCount(Verification::REQUESTS,0);
    }

    public function test_parent_with_own_chart_can_be_verified_without_changing_either_chart_or_documents(): void
    {
        $child=$this->childFixture(); $parent=$this->parentFixture($child); $owner=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($child['clinic']);
        $adult=DB::table('patients')->insertGetId(['surname'=>'Syntheticparent','name'=>'Parent','birth_at'=>'1985-01-01','gender'=>'F',
            'clinic_id'=>$child['clinic']->id,'doctor_id'=>$child['doctor']->id,'user_id'=>$owner->id,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('patient_identity_documents')->insert(['patient_id'=>$adult,'document_type'=>'passport_rf',
            'series'=>'1234','number'=>'654321','issued_by'=>'Synthetic authority','issued_at'=>'2010-01-01',
            'is_primary'=>true,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $before=DB::table('patients')->orderBy('id')->get()->all();
        $documents=DB::table('patient_identity_documents')->orderBy('id')->get()->all();
        $repDocuments=DB::table('patient_representative_documents')->orderBy('id')->get()->all();
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'user_id'=>$owner->id,'patient_id'=>$child['patient'],
            'representative_id'=>$parent['representative'],'verified_by_user_id'=>$staff->id,'status'=>'active']);
        $this->assertDatabaseHas('patients',['id'=>$adult,'user_id'=>$owner->id]);
        $this->assertDatabaseHas('patients',['id'=>$child['patient'],'user_id'=>null]);
        $this->assertEquals($before,DB::table('patients')->orderBy('id')->get()->all());
        $this->assertEquals($documents,DB::table('patient_identity_documents')->orderBy('id')->get()->all());
        $this->assertEquals($repDocuments,DB::table('patient_representative_documents')->orderBy('id')->get()->all());
        $this->assertSame($adult,(int)$owner->patient()->firstOrFail()->id);
    }

    public function test_two_parents_one_child_and_one_parent_two_children_are_independent(): void
    {
        $a=$this->childFixture();$b=$this->childFixture($a['clinic'],'123457');
        $motherA=$this->parentFixture($a);$motherB=$this->parentFixture($b);
        $fatherA=$this->parentFixture($a,'father','654322',false);
        $mother=$this->representativeUser('patients');$father=$this->representativeUser('patients');$staff=$this->representativeReviewer($a['clinic']);
        $idA=$this->verifyRepresentative($mother,$staff,$a,$motherA);
        $idB=$this->verifyRepresentative($mother,$staff,$b,$motherB);
        $idF=$this->verifyRepresentative($father,$staff,$a,$fatherA);
        $this->assertDatabaseCount(Verification::ACCOUNTS,3);
        $this->verificationService()->revoke($mother,$idA);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$idA,'status'=>'revoked','revoked_by_user_id'=>$mother->id]);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$idB,'status'=>'active']);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$idF,'status'=>'active']);
        $this->assertDatabaseHas('patient_representatives',['id'=>$motherA['representative'],'is_active'=>true]);
        $new=$this->verifyRepresentative($mother,$staff,$a,$motherA);
        $this->assertNotSame($idA,$new);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$idA,'status'=>'revoked']);
    }

    public function test_match_and_nonmatch_return_same_public_fields_and_never_grant_access(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();
        $valid=$service->submit($owner,$child['clinic']->id,$parent['evidence']);
        $invalid=$service->submit($owner,$child['clinic']->id,array_replace($parent['evidence'],['child_series'=>'II-XX']));
        $this->assertSame(array_keys($valid),array_keys($invalid));
        $this->assertSame(['request_id','code','expires_at'],array_keys($valid));
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$invalid['request_id'],'patient_id'=>null,'representative_id'=>null]);
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($staff,$child['clinic']->id,$invalid['request_id'],$invalid['code']));
        $this->assertDatabaseCount(Verification::ACCOUNTS,0);
        $stored=DB::table(Verification::REQUESTS)->where('id',$valid['request_id'])->first();
        $this->assertSame(hash('sha256',$valid['code']),$stored->code_hash);
        $this->assertFalse(property_exists($stored,'payload'));
        $this->assertFalse(property_exists($stored,'parent_number'));
    }

    public function test_duplicate_certificate_different_birth_date_is_not_resolved_by_selecting_first_chart(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$this->childFixture($child['clinic'],$child['number'],now('UTC')->subYears(9)->toDateString());
        $owner=$this->representativeUser('patients');$request=$this->verificationService()->submit($owner,$child['clinic']->id,$parent['evidence']);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$request['request_id'],'patient_id'=>null,'representative_id'=>null]);
        $this->assertDatabaseCount(Verification::ACCOUNTS,0);
    }

    public function test_platform_admin_wrong_clinic_missing_grant_and_wrong_code_are_denied(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($child['clinic']);$other=$this->representativeClinic();$otherStaff=$this->representativeReviewer($other);
        $notGranted=$this->representativeReviewer($child['clinic'],false);$platform=$this->representativeUser('admins','clinic_admin');
        $service=$this->verificationService();$request=$service->submit($owner,$child['clinic']->id,$parent['evidence']);
        $this->expectRepresentativeStatus(403,fn()=>$service->preview($platform,$child['clinic']->id,$request['request_id'],$request['code']));
        $this->expectRepresentativeStatus(403,fn()=>$service->preview($notGranted,$child['clinic']->id,$request['request_id'],$request['code']));
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($otherStaff,$other->id,$request['request_id'],$request['code']));
        $wrong=$request['code'][0]==='A'?'B':'A';$wrong .= substr($request['code'],1);
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($staff,$child['clinic']->id,$request['request_id'],$wrong));
        $this->assertDatabaseCount(Verification::ACCOUNTS,0);
    }

    public function test_approval_requires_both_attestations_and_matching_originals(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $request=$service->submit($owner,$clinic,$parent['evidence']);$preview=$service->preview($staff,$clinic,$request['request_id'],$request['code']);
        $this->assertArrayNotHasKey('patient_id',$preview);
        $this->assertSame('4321',$preview['parent_document_suffix']);
        $this->expectRepresentativeStatus(422,fn()=>$service->approve($staff,$clinic,$request['request_id'],$request['code'],$preview['version'],$parent['evidence'],true,false));
        $this->expectRepresentativeStatus(422,fn()=>$service->approve($staff,$clinic,$request['request_id'],$request['code'],$preview['version'],array_replace($parent['evidence'],['parent_number'=>'000000']),true,true));
        $this->assertDatabaseCount(Verification::ACCOUNTS,0);
        $service->approve($staff,$clinic,$request['request_id'],$request['code'],$preview['version'],$parent['evidence'],true,true);
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($staff,$clinic,$request['request_id'],$request['code']));
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$request['request_id'],'status'=>'approved','code_hash'=>null]);
    }

    public function test_document_change_and_detachment_invalidate_pending_request(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $a=$service->submit($owner,$clinic,$parent['evidence']);
        DB::table('patient_representative_documents')->where('id',$parent['passport'])->update(['issued_by'=>'Changed synthetic authority']);
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($staff,$clinic,$a['request_id'],$a['code']));
        $b=$service->submit($owner,$clinic,$parent['evidence']);
        DB::table('patient_clinics')->where('patient_id',$child['patient'])->where('clinic_id',$clinic)->update(['is_active'=>false,'is_primary'=>false,'detached_at'=>now()]);
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($staff,$clinic,$b['request_id'],$b['code']));
        $this->assertDatabaseCount(Verification::ACCOUNTS,0);
    }

    public function test_expired_or_withdrawn_challenge_cannot_be_used_and_other_account_cannot_withdraw(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');$other=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $a=$service->submit($owner,$clinic,$parent['evidence']);
        $this->expectRepresentativeStatus(404,fn()=>$service->withdraw($other,$a['request_id']));
        $service->withdraw($owner,$a['request_id']);
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($staff,$clinic,$a['request_id'],$a['code']));
        $b=$service->submit($owner,$clinic,$parent['evidence']);
        DB::table(Verification::REQUESTS)->where('id',$b['request_id'])->update(['expires_at'=>now('UTC')->subSecond()->toIso8601String()]);
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($staff,$clinic,$b['request_id'],$b['code']));
        $this->assertDatabaseCount(Verification::ACCOUNTS,0);
    }

    public function test_existing_verification_cannot_be_claimed_by_another_account(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');$other=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $a=$service->submit($other,$clinic,$parent['evidence']);$preview=$service->preview($staff,$clinic,$a['request_id'],$a['code']);
        $this->expectRepresentativeStatus(409,fn()=>$service->approve($staff,$clinic,$a['request_id'],$a['code'],$preview['version'],$parent['evidence'],true,true));
        $this->expectRepresentativeStatus(404,fn()=>$service->revoke($other,$id));
        $this->assertDatabaseCount(Verification::ACCOUNTS,1);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'user_id'=>$owner->id,'status'=>'active']);
    }

    public function test_adult_child_and_inactive_parent_do_not_match(): void
    {
        $adult=$this->childFixture(null,'123456',now('UTC')->subYears(18)->subDay()->toDateString());$parent=$this->parentFixture($adult);$owner=$this->representativeUser('patients');$service=$this->verificationService();
        $a=$service->submit($owner,$adult['clinic']->id,$parent['evidence']);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$a['request_id'],'patient_id'=>null]);
        $child=$this->childFixture($adult['clinic'],'123457');$parent=$this->parentFixture($child);
        DB::table('patient_representatives')->where('id',$parent['representative'])->update(['is_active'=>false,'is_primary'=>false]);
        $b=$service->submit($owner,$child['clinic']->id,$parent['evidence']);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$b['request_id'],'patient_id'=>null]);
    }

    public function test_revoked_then_regranted_staff_cannot_use_old_preview(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $a=$service->submit($owner,$clinic,$parent['evidence']);$preview=$service->preview($staff,$clinic,$a['request_id'],$a['code']);
        $admin=$this->representativeUser('admins');$event=['subject_user_id'=>$staff->id,'actor_user_id'=>$admin->id,'clinic_id'=>$clinic,'target'=>'administration','occurred_at'=>now()];
        DB::table('patient_identity_review_grant_events')->insert($event+['action'=>'revoke','reason_code'=>'security']);
        $this->expectRepresentativeStatus(403,fn()=>$service->approve($staff,$clinic,$a['request_id'],$a['code'],$preview['version'],$parent['evidence'],true,true));
        DB::table('patient_identity_review_grant_events')->insert($event+['action'=>'grant','reason_code'=>'appointment']);
        $this->expectRepresentativeStatus(409,fn()=>$service->approve($staff,$clinic,$a['request_id'],$a['code'],$preview['version'],$parent['evidence'],true,true));
        $this->assertDatabaseCount(Verification::ACCOUNTS,0);
    }

    public function test_account_cannot_verify_a_second_person_and_own_chart_must_match(): void
    {
        $a=$this->childFixture();$b=$this->childFixture($a['clinic'],'123457');
        $parentA=$this->parentFixture($a);$parentB=$this->parentFixture($b,'father','654322');
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($a['clinic']);
        $this->verifyRepresentative($owner,$staff,$a,$parentA);
        $service=$this->verificationService();$clinic=$a['clinic']->id;
        $request=$service->submit($owner,$clinic,$parentB['evidence']);
        $preview=$service->preview($staff,$clinic,$request['request_id'],$request['code']);
        $this->expectRepresentativeStatus(409,fn()=>$service->approve($staff,$clinic,$request['request_id'],$request['code'],$preview['version'],$parentB['evidence'],true,true));
        $other=$this->representativeUser('patients');
        DB::table('patients')->insert(['surname'=>'Different','name'=>'Person','birth_at'=>'1985-01-01','gender'=>'M',
            'clinic_id'=>$clinic,'doctor_id'=>$a['doctor']->id,'user_id'=>$other->id,'created_at'=>now(),'updated_at'=>now()]);
        $request=$service->submit($other,$clinic,$parentA['evidence']);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$request['request_id'],'patient_id'=>null]);
        $this->assertDatabaseCount(Verification::ACCOUNTS,1);
    }
    public function test_expired_active_account_is_expired_on_new_submission_and_can_be_reverified(): void
    {
        $clock = now('UTC')->startOfSecond();
        $this->travelTo($clock);
        try {
            $child = $this->childFixture();
            $parent = $this->parentFixture($child);
            $owner = $this->representativeUser('patients');
            $staff = $this->representativeReviewer($child['clinic']);
            $service = $this->verificationService();
            $firstId = $this->verifyRepresentative($owner, $staff, $child, $parent);
            $first = DB::table(Verification::ACCOUNTS)->where('id', $firstId)->first();

            // Advance time without changing the historical verification or expiry dates.
            $this->travelTo($clock->copy()->addDays(90)->addSecond());
            $request = $service->submit($owner, $child['clinic']->id, $parent['evidence']);
            $expired = DB::table(Verification::ACCOUNTS)->where('id', $firstId)->first();
            $this->assertSame('expired', $expired->status);
            $this->assertNotNull($expired->expired_at);
            $this->assertSame($first->verified_at, $expired->verified_at);
            $this->assertSame($first->valid_until, $expired->valid_until);
            $this->assertNull($expired->revoked_at);

            $preview = $service->preview($staff, $child['clinic']->id, $request['request_id'], $request['code']);
            $newId = $service->approve($staff, $child['clinic']->id, $request['request_id'],
                $request['code'], $preview['version'], $parent['evidence'], true, true);
            $this->assertNotSame($firstId, $newId);
            $this->assertDatabaseHas(Verification::ACCOUNTS, ['id'=>$firstId, 'status'=>'expired']);
            $this->assertDatabaseHas(Verification::ACCOUNTS, ['id'=>$newId, 'status'=>'active']);
            $this->assertDatabaseCount(Verification::ACCOUNTS, 2);
            $this->expectRepresentativeStatus(404, fn() => $service->approve($staff, $child['clinic']->id,
                $request['request_id'], $request['code'], $preview['version'], $parent['evidence'], true, true));
        } finally {
            $this->travelBack();
        }
    }

    public function test_account_expiring_between_preview_and_approval_is_expired_before_reapproval(): void
    {
        $clock = now('UTC')->startOfSecond();
        $this->travelTo($clock);
        try {
            $child = $this->childFixture();
            $parent = $this->parentFixture($child);
            $owner = $this->representativeUser('patients');
            $staff = $this->representativeReviewer($child['clinic']);
            $service = $this->verificationService();
            $firstId = $this->verifyRepresentative($owner, $staff, $child, $parent);
            $limit = $clock->copy()->addDays(90);
            $this->travelTo($limit->copy()->subMinute());
            $request = $service->submit($owner, $child['clinic']->id, $parent['evidence']);
            $preview = $service->preview($staff, $child['clinic']->id, $request['request_id'], $request['code']);
            $this->assertDatabaseHas(Verification::ACCOUNTS, ['id'=>$firstId, 'status'=>'active', 'expired_at'=>null]);
            $this->expectRepresentativeStatus(409, fn() => $service->approve($staff, $child['clinic']->id,
                $request['request_id'], $request['code'], $preview['version'], $parent['evidence'], true, true));

            // Exactly at the cutoff, the old verification expires but the fresh challenge is still valid.
            $this->travelTo($limit);
            $newId = $service->approve($staff, $child['clinic']->id, $request['request_id'],
                $request['code'], $preview['version'], $parent['evidence'], true, true);
            $expired = DB::table(Verification::ACCOUNTS)->where('id', $firstId)->first();
            $this->assertSame('expired', $expired->status);
            $this->assertNotNull($expired->expired_at);
            $this->assertDatabaseHas(Verification::ACCOUNTS, ['id'=>$newId, 'status'=>'active']);
            $this->assertDatabaseCount(Verification::ACCOUNTS, 2);
        } finally {
            $this->travelBack();
        }
    }

    public function test_owner_revoking_an_already_expired_account_records_expiry_not_revocation(): void
    {
        $clock = now('UTC')->startOfSecond();
        $this->travelTo($clock);
        try {
            $child = $this->childFixture();
            $parent = $this->parentFixture($child);
            $owner = $this->representativeUser('patients');
            $staff = $this->representativeReviewer($child['clinic']);
            $id = $this->verifyRepresentative($owner, $staff, $child, $parent);
            $this->travelTo($clock->copy()->addDays(90)->addSecond());
            $service = $this->verificationService();
            $service->revoke($owner, $id);
            $record = DB::table(Verification::ACCOUNTS)->where('id', $id)->first();
            $this->assertSame('expired', $record->status);
            $this->assertNotNull($record->expired_at);
            $this->assertNull($record->revoked_at);
            $this->assertNull($record->revoked_by_user_id);
            $this->assertNull($record->revocation_reason);
            $this->travelTo($clock->copy()->addDays(91));
            $service->revoke($owner, $id);
            $this->assertEquals($record, DB::table(Verification::ACCOUNTS)->where('id', $id)->first());
        } finally {
            $this->travelBack();
        }
    }

    public function test_portal_requires_both_flags_and_does_not_expose_navigation_when_disabled(): void
    {
        $child=$this->childFixture(); $owner=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($child['clinic']);
        config(['patient_representatives.verification_enabled'=>false]);
        $this->actingAs($owner)->get(route('patients.representatives.index'))->assertNotFound();
        $this->get(route('patients.identity-review.index'))->assertOk()->assertDontSee('Мои заявки представительства');
        $this->actingAs($staff)->get(route('registration.representatives.index'))->assertNotFound();
        $this->get(route('registration.identity-review.index',['clinic_id'=>$child['clinic']->id,'target'=>'administration']))->assertOk()->assertDontSee('К проверке представительства');
        config(['patient_representatives.verification_enabled'=>true,'patient_identity_review.enabled'=>false]);
        $this->actingAs($owner)->get(route('patients.representatives.index'))->assertNotFound();
        $this->actingAs($staff)->get(route('registration.representatives.index'))->assertNotFound();
        $this->assertDatabaseCount(Verification::REQUESTS,0);
    }

    public function test_portal_submit_preview_approve_and_owner_revoke_preserve_child_card(): void
    {
        $child=$this->childFixture(); $parent=$this->parentFixture($child); $clinic=$child['clinic']->id;
        $owner=$this->representativeUser('patients'); $staff=$this->representativeReviewer($child['clinic']);
        $this->actingAs($owner)->get(route('patients.representatives.index'))->assertOk()->assertSee('Законное представительство');
        $this->get(route('patients.identity-review.index'))->assertOk()->assertSee('Мои заявки представительства');
        $page=$this->post(route('patients.representatives.submit'),$parent['evidence']+['clinic_id'=>$clinic,'checked'=>'1'])
            ->assertOk()->assertViewIs('registration.representatives.code')->assertSessionMissing('_old_input');
        $challenge=$page->viewData('challenge');
        $this->assertStringContainsString('no-store',$page->headers->get('Cache-Control'));
        $page->assertHeader('Referrer-Policy','no-referrer')->assertSee($challenge['code']);
        $list=$this->get(route('patients.representatives.index'))->assertOk()->assertSee('Заявка №'.$challenge['request_id'])
            ->assertDontSee($challenge['code'])->assertDontSee('Syntheticchild')->assertDontSee('654321');
        $this->assertSame(['id','clinic_id','created_at','expires_at','display_status'],array_keys((array)$list->viewData('requests')->items()[0]));
        $form=['clinic_id'=>$clinic,'request_id'=>$challenge['request_id'],'code'=>$challenge['code']];
        $this->actingAs($staff)->get(route('registration.representatives.index'))->assertOk()->assertDontSee('Syntheticchild');
        $this->get(route('registration.identity-review.index',['clinic_id'=>$clinic,'target'=>'administration']))->assertOk()->assertSee('К проверке представительства');
        $preview=$this->post(route('registration.representatives.preview'),$form)->assertOk()->assertSee('Syntheticchild Child')
            ->assertSee('Syntheticparent Parent')->assertDontSee('654321')->assertDontSee('123456');
        $this->assertStringContainsString('no-store',$preview->headers->get('Cache-Control'));
        $decision=$form+$parent['evidence']+['version'=>$preview->viewData('preview')['version'],'identity_checked'=>'1','authority_checked'=>'1'];
        $before=DB::table('patients')->where('id',$child['patient'])->first();
        $this->post(route('registration.representatives.approve'),$decision)->assertRedirect(route('registration.representatives.index',['clinic_id'=>$clinic]));
        $this->post(route('registration.representatives.preview'),$form)->assertNotFound();
        $account=DB::table(Verification::ACCOUNTS)->where('request_id',$challenge['request_id'])->first();
        $this->assertSame('active',$account->status);
        $this->actingAs($owner)->get(route('patients.representatives.index'))->assertOk()->assertSee('Подтверждено, срок не истёк')->assertDontSee('Syntheticchild');
        $this->post(route('patients.representatives.revoke'),['account_id'=>$account->id,'checked'=>'1'])->assertRedirect(route('patients.representatives.index'));
        $this->get(route('patients.representatives.index'))->assertOk()->assertSee('Отозвано');
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$account->id,'status'=>'revoked','revoked_by_user_id'=>$owner->id]);
        $this->assertEquals($before,DB::table('patients')->where('id',$child['patient'])->first());
        $this->assertFalse($owner->patient()->exists());
    }

    public function test_portal_forbids_unmatched_preview_and_keeps_owner_status_indistinguishable(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$clinic=$child['clinic']->id;
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);
        $input=$parent['evidence']+['clinic_id'=>$clinic,'checked'=>'1'];
        $a=$this->actingAs($owner)->post(route('patients.representatives.submit'),$input)->assertOk()->viewData('challenge');
        $b=$this->post(route('patients.representatives.submit'),array_replace($input,['child_series'=>'XX-XX']))->assertOk()->viewData('challenge');
        $this->assertSame(array_keys($a),array_keys($b));
        $list=$this->get(route('patients.representatives.index'))->assertOk()->assertDontSee('Syntheticchild')->viewData('requests')->items();
        $this->assertCount(2,$list);$this->assertSame('pending',$list[0]->display_status);$this->assertSame('pending',$list[1]->display_status);
        $this->actingAs($staff)->post(route('registration.representatives.preview'),['clinic_id'=>$clinic,'request_id'=>$b['request_id'],'code'=>$b['code']])->assertNotFound()->assertDontSee('Syntheticchild');
        $this->assertDatabaseCount(Verification::ACCOUNTS,0);
    }

    public function test_portal_blocks_foreign_staff_platform_and_cross_account_withdrawal(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$clinic=$child['clinic']->id;
        $owner=$this->representativeUser('patients');$other=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);
        $foreignClinic=$this->representativeClinic();$foreign=$this->representativeReviewer($foreignClinic);
        $admin=$this->representativeUser('admins','clinic_admin','patients');
        $a=$this->verificationService()->submit($owner,$clinic,$parent['evidence']);
        $form=['clinic_id'=>$clinic,'request_id'=>$a['request_id'],'code'=>$a['code']];
        $this->actingAs($other)->get(route('patients.representatives.index'))->assertOk()->assertDontSee('Заявка №'.$a['request_id']);
        $this->post(route('patients.representatives.withdraw'),['request_id'=>$a['request_id'],'checked'=>'1'])->assertNotFound();
        $this->actingAs($foreign)->get(route('registration.representatives.index',['clinic_id'=>$clinic]))->assertNotFound();
        $this->post(route('registration.representatives.preview'),array_replace($form,['clinic_id'=>$foreignClinic->id]))->assertNotFound();
        $this->actingAs($admin)->get(route('patients.representatives.index'))->assertForbidden();
        $this->get(route('registration.representatives.index'))->assertForbidden();
        $this->post(route('registration.representatives.preview'),$form)->assertForbidden();
        $this->actingAs($owner)->post(route('patients.representatives.withdraw'),['request_id'=>$a['request_id'],'checked'=>'1'])->assertRedirect();
        $this->actingAs($staff)->post(route('registration.representatives.preview'),$form)->assertNotFound();
        $this->assertDatabaseCount(Verification::ACCOUNTS,0);
    }

    public function test_portal_rejects_bad_forms_and_query_secrets_without_flashing_identifiers(): void
    {
        config(['app.debug'=>true]);
        $child=$this->childFixture();$parent=$this->parentFixture($child);$clinic=$child['clinic']->id;
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);
        $input=$parent['evidence']+['clinic_id'=>$clinic,'checked'=>'1'];
        $this->actingAs($owner)->post(route('patients.representatives.submit'),array_replace($input,['parent_number'=>'987654321']))
            ->assertStatus(422)->assertHeader('Content-Type','text/plain; charset=UTF-8')
            ->assertHeader('Referrer-Policy','no-referrer')->assertDontSee('987654321')
            ->assertDontSee('Ignition')->assertSessionMissing('_old_input');
        $this->post(route('patients.representatives.submit',['parent_number'=>'987654']),$input)
            ->assertStatus(422)->assertSessionMissing('_old_input');
        $this->assertDatabaseCount(Verification::REQUESTS,0);
        $a=$this->verificationService()->submit($owner,$clinic,$parent['evidence']);
        $form=['clinic_id'=>$clinic,'request_id'=>$a['request_id'],'code'=>$a['code']];
        $this->actingAs($staff)->post(route('registration.representatives.preview',['code'=>$a['code']]),$form)
            ->assertStatus(422)->assertHeader('Content-Type','text/plain; charset=UTF-8')
            ->assertHeader('Referrer-Policy','no-referrer')->assertDontSee($a['code'])->assertSessionMissing('_old_input');
        $page=$this->post(route('registration.representatives.preview'),$form)->assertOk();
        $decision=$form+$parent['evidence']+['version'=>$page->viewData('preview')['version'],'identity_checked'=>'1'];
        $this->post(route('registration.representatives.approve'),$decision)->assertStatus(422)->assertSessionMissing('_old_input');
        $this->assertDatabaseCount(Verification::ACCOUNTS,0);
    }

    public function test_portal_displays_expired_account_without_rewriting_history_on_get(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$clinic=$child['clinic']->id;
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);
        $clock=now('UTC')->startOfSecond();$this->travelTo($clock);
        try {
            $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
            $before=DB::table(Verification::ACCOUNTS)->where('id',$id)->first();
            $this->travelTo($clock->copy()->addDays(90)->addSecond());
            $this->actingAs($owner)->get(route('patients.representatives.index'))->assertOk()->assertSee('Срок подтверждения истёк')->assertDontSee('Отозвать подтверждение');
            $this->assertEquals($before,DB::table(Verification::ACCOUNTS)->where('id',$id)->first());
        } finally { $this->travelBack(); }
    }

    public function test_portal_approval_rechecks_live_grant_and_version_after_regrant(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$clinic=$child['clinic']->id;
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);
        $a=$this->verificationService()->submit($owner,$clinic,$parent['evidence']);
        $form=['clinic_id'=>$clinic,'request_id'=>$a['request_id'],'code'=>$a['code']];
        $page=$this->actingAs($staff)->post(route('registration.representatives.preview'),$form)->assertOk();
        $decision=$form+$parent['evidence']+['version'=>$page->viewData('preview')['version'],'identity_checked'=>'1','authority_checked'=>'1'];
        $admin=$this->representativeUser('admins');$event=['subject_user_id'=>$staff->id,'actor_user_id'=>$admin->id,'clinic_id'=>$clinic,'target'=>'administration','occurred_at'=>now()];
        DB::table('patient_identity_review_grant_events')->insert($event+['action'=>'revoke','reason_code'=>'security']);
        $this->post(route('registration.representatives.approve'),$decision)->assertForbidden();
        DB::table('patient_identity_review_grant_events')->insert($event+['action'=>'grant','reason_code'=>'appointment']);
        $this->post(route('registration.representatives.approve'),$decision)->assertStatus(409);
        $this->assertDatabaseCount(Verification::ACCOUNTS,0);
    }


    public function test_portal_early_auth_and_throttle_errors_are_redacted_even_in_debug_mode(): void
    {
        config(['app.debug'=>true]);
        $secret = str_repeat('A', 24);
        $guest = $this->get(route('patients.representatives.index',['code'=>$secret]))
            ->assertStatus(401)->assertHeader('Content-Type','text/plain; charset=UTF-8')
            ->assertHeader('Referrer-Policy','no-referrer')->assertDontSee($secret)
            ->assertSessionMissing('url.intended')->assertSessionMissing('_old_input');
        $this->assertStringContainsString('no-store',$guest->headers->get('Cache-Control'));

        $child = $this->childFixture();
        $parent = $this->parentFixture($child);
        $owner = $this->representativeUser('patients');
        $input = array_replace($parent['evidence'],['parent_number'=>'987654321'])
            + ['clinic_id'=>$child['clinic']->id,'checked'=>'1'];
        $this->actingAs($owner);
        for ($i=0; $i<5; $i++) {
            $this->post(route('patients.representatives.submit'),$input)
                ->assertStatus(422)->assertDontSee('987654321');
        }
        $limited = $this->post(route('patients.representatives.submit'),$input)
            ->assertStatus(429)->assertHeader('Content-Type','text/plain; charset=UTF-8')
            ->assertHeader('Referrer-Policy','no-referrer')->assertHeader('Retry-After')
            ->assertDontSee('987654321')->assertDontSee('Ignition')->assertSessionMissing('_old_input');
        $this->assertStringContainsString('no-store',$limited->headers->get('Cache-Control'));
        $this->assertDatabaseCount(Verification::REQUESTS,0);
    }

    public function test_portal_unexpected_errors_are_redacted_and_renderer_is_not_global(): void
    {
        config(['app.debug'=>true]);
        // Registered in the test router only; no production diagnostic endpoint.
        \Illuminate\Support\Facades\Route::middleware('web')
            ->get('/patient/representatives/__test_render_failure', function () {
                throw new \RuntimeException('synthetic-sensitive-error-marker');
            });
        $failed = $this->get('/patient/representatives/__test_render_failure')
            ->assertStatus(500)->assertHeader('Content-Type','text/plain; charset=UTF-8')
            ->assertHeader('Referrer-Policy','no-referrer')->assertDontSee('synthetic-sensitive-error-marker')
            ->assertDontSee('Ignition');
        $this->assertStringContainsString('no-store',$failed->headers->get('Cache-Control'));

        $this->assertNull(\App\Http\Middleware\EnsurePatientRepresentativePortalEnabled::renderException(
            new \RuntimeException('outside-scope'),
            \Illuminate\Http\Request::create('/patient/calendar')
        ));
        $this->assertNull(\App\Http\Middleware\EnsurePatientRepresentativePortalEnabled::renderException(
            new \RuntimeException('outside-scope'),
            \Illuminate\Http\Request::create('/registration/identity-review-permissions')
        ));
    }

    public function test_owner_revocation_invalidates_open_challenges_and_requires_new_request(): void
    {
        $child = $this->childFixture();
        $parent = $this->parentFixture($child);
        $owner = $this->representativeUser('patients');
        $staff = $this->representativeReviewer($child['clinic']);
        $service = $this->verificationService();
        $clinic = $child['clinic']->id;
        $id = $this->verifyRepresentative($owner,$staff,$child,$parent);
        $pending = $service->submit($owner,$clinic,$parent['evidence']);
        $form = ['clinic_id'=>$clinic,'request_id'=>$pending['request_id'],'code'=>$pending['code']];
        $preview = $this->actingAs($staff)->post(route('registration.representatives.preview'),$form)->assertOk();
        $decision = $form + $parent['evidence'] + ['version'=>$preview->viewData('preview')['version'],
            'identity_checked'=>'1','authority_checked'=>'1'];
        $this->actingAs($owner)->post(route('patients.representatives.revoke'),['account_id'=>$id,'checked'=>'1'])->assertRedirect();
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'revoked','revoked_by_user_id'=>$owner->id]);
        $invalidated = DB::table(Verification::REQUESTS)->where('id',$pending['request_id'])->first();
        $this->assertSame('pending',$invalidated->status);
        $this->assertNull($invalidated->code_hash);
        $this->assertNotNull($invalidated->invalidated_at);
        $this->assertSame($id,(int)$invalidated->invalidated_by_account_id);
        $this->actingAs($staff)->post(route('registration.representatives.preview'),$form)->assertNotFound();
        $this->post(route('registration.representatives.approve'),$decision)->assertNotFound();
        $newId = $this->verifyRepresentative($owner,$staff,$child,$parent);
        $this->assertNotSame($id,$newId);
        $this->post(route('registration.representatives.approve'),$decision)->assertNotFound();
        $this->assertDatabaseCount(Verification::ACCOUNTS,2);
        $this->assertDatabaseHas('patients',['id'=>$child['patient'],'user_id'=>null]);
        $this->assertEquals($invalidated,DB::table(Verification::REQUESTS)->where('id',$pending['request_id'])->first());
    }

    public function test_revocation_invalidates_same_representative_across_accounts_and_clinics_only(): void
    {
        $a = $this->childFixture();
        $b = $this->childFixture($a['clinic'],'123457');
        $motherA = $this->parentFixture($a);
        $motherB = $this->parentFixture($b);
        $fatherA = $this->parentFixture($a,'father','654322',false);
        $mother = $this->representativeUser('patients');
        $father = $this->representativeUser('patients');
        $other = $this->representativeUser('patients');
        $staff = $this->representativeReviewer($a['clinic']);
        $foreign = $this->representativeClinic();
        $foreignStaff = $this->representativeReviewer($foreign);
        $clinic = $a['clinic']->id;
        DB::table('patient_clinics')->insert(['patient_id'=>$a['patient'],'clinic_id'=>$foreign->id,
            'doctor_id'=>null,'is_active'=>true,'is_primary'=>false,'attached_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        $service = $this->verificationService();
        $id = $this->verifyRepresentative($mother,$staff,$a,$motherA);
        $idB = $this->verifyRepresentative($mother,$staff,$b,$motherB);
        $idF = $this->verifyRepresentative($father,$staff,$a,$fatherA);
        $same = $service->submit($mother,$foreign->id,$motherA['evidence']);
        $competing = $service->submit($other,$clinic,$motherA['evidence']);
        $competitorPreview = $service->preview($staff,$clinic,$competing['request_id'],$competing['code']);
        $fatherPending = $service->submit($father,$clinic,$fatherA['evidence']);
        $siblingPending = $service->submit($mother,$clinic,$motherB['evidence']);
        $nonmatch = $service->submit($other,$clinic,array_replace($motherA['evidence'],['child_series'=>'XX-XX']));
        $service->preview($foreignStaff,$foreign->id,$same['request_id'],$same['code']);
        $before = DB::table(Verification::REQUESTS)->whereIn('id',[$fatherPending['request_id'],$siblingPending['request_id'],$nonmatch['request_id']])->orderBy('id')->get()->all();
        $service->revoke($mother,$id);
        foreach ([$same,$competing] as $pending) {
            $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$pending['request_id'],
                'status'=>'pending','code_hash'=>null,'invalidated_by_account_id'=>$id]);
        }
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($foreignStaff,$foreign->id,$same['request_id'],$same['code']));
        $this->expectRepresentativeStatus(404,fn()=>$service->approve($staff,$clinic,$competing['request_id'],$competing['code'],
            $competitorPreview['version'],$motherA['evidence'],true,true));
        $this->assertEquals($before,DB::table(Verification::REQUESTS)->whereIn('id',[$fatherPending['request_id'],$siblingPending['request_id'],$nonmatch['request_id']])->orderBy('id')->get()->all());
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$idB,'status'=>'active']);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$idF,'status'=>'active']);
        $service->preview($staff,$clinic,$fatherPending['request_id'],$fatherPending['code']);
        $service->preview($staff,$clinic,$siblingPending['request_id'],$siblingPending['code']);
        // Neither the public receipt nor withdrawal discloses the internal match to a competing applicant.
        $receipts = $this->actingAs($other)->get(route('patients.representatives.index'))->assertOk()->viewData('requests')->items();
        $this->assertCount(2,$receipts);
        foreach ($receipts as $receipt) {
            $this->assertSame('pending',$receipt->display_status);
            $this->assertSame(['id','clinic_id','created_at','expires_at','display_status'],array_keys((array)$receipt));
        }
        $this->post(route('patients.representatives.withdraw'),['request_id'=>$competing['request_id'],'checked'=>'1'])->assertRedirect();
        $this->post(route('patients.representatives.withdraw'),['request_id'=>$nonmatch['request_id'],'checked'=>'1'])->assertRedirect();
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$competing['request_id'],'status'=>'withdrawn','invalidated_by_account_id'=>$id]);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$nonmatch['request_id'],'status'=>'withdrawn','invalidated_by_account_id'=>null]);
    }

    public function test_repeated_revocation_of_old_record_does_not_invalidate_new_challenge(): void
    {
        $child = $this->childFixture();
        $parent = $this->parentFixture($child);
        $owner = $this->representativeUser('patients');
        $staff = $this->representativeReviewer($child['clinic']);
        $clinic = $child['clinic']->id;
        $service = $this->verificationService();
        $id = $this->verifyRepresentative($owner,$staff,$child,$parent);
        $old = $service->submit($owner,$clinic,$parent['evidence']);
        $service->revoke($owner,$id);
        $history = DB::table(Verification::ACCOUNTS)->where('id',$id)->first();
        $invalidated = DB::table(Verification::REQUESTS)->where('id',$old['request_id'])->first();
        $fresh = $service->submit($owner,$clinic,$parent['evidence']);
        $preview = $service->preview($staff,$clinic,$fresh['request_id'],$fresh['code']);
        $service->revoke($owner,$id);
        $this->assertEquals($history,DB::table(Verification::ACCOUNTS)->where('id',$id)->first());
        $this->assertEquals($invalidated,DB::table(Verification::REQUESTS)->where('id',$old['request_id'])->first());
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$fresh['request_id'],'invalidated_at'=>null,
            'code_hash'=>hash('sha256',$fresh['code'])]);
        $newId = $service->approve($staff,$clinic,$fresh['request_id'],$fresh['code'],$preview['version'],$parent['evidence'],true,true);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$newId,'status'=>'active']);
        $service->revoke($owner,$id);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$newId,'status'=>'active']);
    }

    public function test_database_rejects_restoring_code_or_approving_an_invalidated_request(): void
    {
        $child = $this->childFixture();
        $parent = $this->parentFixture($child);
        $owner = $this->representativeUser('patients');
        $staff = $this->representativeReviewer($child['clinic']);
        $service = $this->verificationService();
        $id = $this->verifyRepresentative($owner,$staff,$child,$parent);
        $pending = $service->submit($owner,$child['clinic']->id,$parent['evidence']);
        $service->revoke($owner,$id);
        foreach ([['code_hash'=>hash('sha256',$pending['code'])],
            ['status'=>'approved','reviewed_by_user_id'=>$staff->id,'decided_at'=>now()],
            ['invalidated_by_account_id'=>null]] as $changes) {
            try {
                DB::transaction(fn()=>DB::table(Verification::REQUESTS)->where('id',$pending['request_id'])->update($changes));
                $this->fail('Invalidated request must satisfy database checks');
            } catch (\Illuminate\Database\QueryException $error) {
                $this->assertSame('23514',(string)$error->getCode());
            }
        }
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$pending['request_id'],'status'=>'pending',
            'code_hash'=>null,'invalidated_by_account_id'=>$id]);
    }

    public function test_staff_revocation_portal_records_grant_reason_and_invalidates_old_codes(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $old=$service->submit($owner,$clinic,$parent['evidence']);
        $oldPreview=$service->preview($staff,$clinic,$old['request_id'],$old['code']);
        $before=DB::table('patients')->where('id',$child['patient'])->first();
        $grant=DB::table('patient_identity_review_grant_events')->where('subject_user_id',$staff->id)->value('id');
        $form=['clinic_id'=>$clinic,'patient_id'=>$child['patient'],'account_id'=>$id];
        $page=$this->actingAs($staff)->post(route('registration.representatives.revoke-preview'),$form)->assertOk()
            ->assertViewIs('registration.representatives.revoke-preview')->assertDontSee('Syntheticchild')->assertDontSee('654321');
        $this->assertStringContainsString('no-store',$page->headers->get('Cache-Control'));
        $decision=$form+['version'=>$page->viewData('preview')['version'],'reason'=>'document_invalid','checked'=>'1'];
        $this->post(route('registration.representatives.revoke'),array_replace($decision,['reason'=>'owner_withdrawal']))->assertStatus(422);
        $this->post(route('registration.representatives.revoke'),array_diff_key($decision,['checked'=>true]))->assertStatus(422);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'active']);
        $this->post(route('registration.representatives.revoke'),$decision)->assertRedirect(route('registration.representatives.index',['clinic_id'=>$clinic]));
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'revoked','revoked_by_user_id'=>$staff->id,
            'revocation_reason'=>'document_invalid','revocation_grant_event_id'=>$grant]);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$old['request_id'],'status'=>'pending','code_hash'=>null,'invalidated_by_account_id'=>$id]);
        $this->expectRepresentativeStatus(404,fn()=>$service->approve($staff,$clinic,$old['request_id'],$old['code'],$oldPreview['version'],$parent['evidence'],true,true));
        $history=DB::table(Verification::ACCOUNTS)->where('id',$id)->first();
        $this->post(route('registration.representatives.revoke'),$decision)->assertNotFound();
        $service->revoke($owner,$id);
        $this->assertEquals($history,DB::table(Verification::ACCOUNTS)->where('id',$id)->first());
        $this->assertEquals($before,DB::table('patients')->where('id',$child['patient'])->first());
        $this->actingAs($owner)->get(route('patients.representatives.index'))->assertOk()->assertSee('Отозвано');
    }

    public function test_staff_revocation_is_exact_local_scope_and_never_platform_authority(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $foreign=$this->representativeClinic();$otherStaff=$this->representativeReviewer($foreign);
        $ungranted=$this->representativeReviewer($child['clinic'],false);$platform=$this->representativeUser('admins','clinic_admin');
        $this->expectRepresentativeStatus(403,fn()=>$service->previewStaffRevocation($platform,$clinic,$child['patient'],$id));
        $this->expectRepresentativeStatus(403,fn()=>$service->previewStaffRevocation($ungranted,$clinic,$child['patient'],$id));
        $this->expectRepresentativeStatus(404,fn()=>$service->previewStaffRevocation($otherStaff,$foreign->id,$child['patient'],$id));
        $this->expectRepresentativeStatus(404,fn()=>$service->previewStaffRevocation($staff,$clinic,$child['patient']+1,$id));
        $this->expectRepresentativeStatus(403,fn()=>$service->previewStaffRevocation($owner,$clinic,$child['patient'],$id));
        $page=$service->previewStaffRevocation($staff,$clinic,$child['patient'],$id);
        $this->assertSame(['account_id','patient_id','request_id','clinic_id','verified_at','valid_until','version'],array_keys($page));
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'active']);
    }

    public function test_staff_revocation_rechecks_grant_generation_and_attachment(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $old=$service->previewStaffRevocation($staff,$clinic,$child['patient'],$id);
        $admin=$this->representativeUser('admins');$event=['subject_user_id'=>$staff->id,'actor_user_id'=>$admin->id,'clinic_id'=>$clinic,'target'=>'administration','occurred_at'=>now()];
        DB::table('patient_identity_review_grant_events')->insert($event+['action'=>'revoke','reason_code'=>'security']);
        $this->expectRepresentativeStatus(403,fn()=>$service->revokeByStaff($staff,$clinic,$child['patient'],$id,$old['version'],'security',true));
        DB::table('patient_identity_review_grant_events')->insert($event+['action'=>'grant','reason_code'=>'appointment']);
        $this->expectRepresentativeStatus(409,fn()=>$service->revokeByStaff($staff,$clinic,$child['patient'],$id,$old['version'],'security',true));
        $fresh=$service->previewStaffRevocation($staff,$clinic,$child['patient'],$id);
        DB::table('patient_clinics')->where('patient_id',$child['patient'])->where('clinic_id',$clinic)
            ->update(['is_active'=>false,'is_primary'=>false,'detached_at'=>now()]);
        $this->expectRepresentativeStatus(404,fn()=>$service->revokeByStaff($staff,$clinic,$child['patient'],$id,$fresh['version'],'security',true));
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'revoked','revocation_reason'=>'evidence_changed','revocation_grant_event_id'=>null]);
    }

    public function test_staff_revocation_hold_survives_new_request_and_preserves_other_parent_and_child(): void
    {
        $a=$this->childFixture();$b=$this->childFixture($a['clinic'],'123457');$clinic=$a['clinic']->id;
        $motherA=$this->parentFixture($a);$motherB=$this->parentFixture($b);$fatherA=$this->parentFixture($a,'father','654322',false);
        $mother=$this->representativeUser('patients');$father=$this->representativeUser('patients');$competitor=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($a['clinic']);$service=$this->verificationService();
        $id=$this->verifyRepresentative($mother,$staff,$a,$motherA);
        $idB=$this->verifyRepresentative($mother,$staff,$b,$motherB);$idF=$this->verifyRepresentative($father,$staff,$a,$fatherA);
        $foreign=$this->representativeClinic();$otherStaff=$this->representativeReviewer($foreign);
        DB::table('patient_clinics')->insert(['patient_id'=>$a['patient'],'clinic_id'=>$foreign->id,'doctor_id'=>null,
            'is_active'=>true,'is_primary'=>false,'attached_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        $pending=$service->submit($competitor,$foreign->id,$motherA['evidence']);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$pending['request_id'],'patient_id'=>$a['patient']]);
        $p=$service->previewStaffRevocation($staff,$clinic,$a['patient'],$id);
        $service->revokeByStaff($staff,$clinic,$a['patient'],$id,$p['version'],'authority_terminated',true);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$pending['request_id'],'code_hash'=>null,'invalidated_by_account_id'=>$id]);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$idB,'status'=>'active']);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$idF,'status'=>'active']);
        foreach ([[$mother,$staff,$clinic],[$competitor,$otherStaff,$foreign->id]] as [$owner,$reviewer,$site]) {
            $fresh=$service->submit($owner,$site,$motherA['evidence']);
            $this->assertSame(['request_id','code','expires_at'],array_keys($fresh));
            $this->expectRepresentativeStatus(404,fn()=>$service->preview($reviewer,$site,$fresh['request_id'],$fresh['code']));
        }
        $this->assertDatabaseCount(Verification::ACCOUNTS,3);
        $this->assertDatabaseHas('patient_representatives',['id'=>$motherA['representative'],'is_active'=>true]);
    }

    public function test_staff_revocation_requires_live_record_and_database_audit_fields(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $grant=DB::table('patient_identity_review_grant_events')->where('subject_user_id',$staff->id)->value('id');
        foreach ([['revoked_by_user_id'=>$staff->id,'revocation_reason'=>'security','revocation_grant_event_id'=>null],
            ['revoked_by_user_id'=>$owner->id,'revocation_reason'=>'security','revocation_grant_event_id'=>$grant],
            ['revoked_by_user_id'=>$staff->id,'revocation_reason'=>'owner_withdrawal','revocation_grant_event_id'=>null],
            ['revoked_by_user_id'=>$staff->id,'revocation_reason'=>null,'revocation_grant_event_id'=>$grant]] as $changes) {
            try {
                DB::transaction(fn()=>DB::table(Verification::ACCOUNTS)->where('id',$id)
                    ->update($changes+['status'=>'revoked','revoked_at'=>now()]));
                $this->fail('Invalid revocation audit');
            } catch (\Illuminate\Database\QueryException $error) { $this->assertSame('23514',(string)$error->getCode()); }
        }
        $old=$service->previewStaffRevocation($staff,$clinic,$child['patient'],$id);
        $until=DB::table(Verification::ACCOUNTS)->where('id',$id)->value('valid_until');
        try {
            $this->travelTo(\Carbon\Carbon::parse($until)->addMinute());
            $this->expectRepresentativeStatus(404,fn()=>$service->revokeByStaff($staff,$clinic,$child['patient'],$id,$old['version'],'security',true));
        } finally { $this->travelBack(); }
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'active','revocation_grant_event_id'=>null]);
    }

    public function test_evidence_mutation_invalidates_pending_code_even_when_restored_without_existing_account(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $pending=$service->submit($owner,$clinic,$parent['evidence']);
        $unmatched=$service->submit($owner,$clinic,array_replace($parent['evidence'],['child_number'=>'999999']));
        $preview=$service->preview($staff,$clinic,$pending['request_id'],$pending['code']);
        config(['patient_representatives.verification_enabled'=>false,'patient_identity_review.enabled'=>false]);
        DB::table('patient_representative_documents')->where('id',$parent['passport'])->update(['issued_by'=>'Changed authority']);
        DB::table('patient_representative_documents')->where('id',$parent['passport'])->update(['issued_by'=>'Synthetic authority']);
        config(['patient_representatives.verification_enabled'=>true,'patient_identity_review.enabled'=>true]);
        $row=DB::table(Verification::REQUESTS)->where('id',$pending['request_id'])->first();
        $this->assertSame('pending',$row->status);
        $this->assertNull($row->code_hash);
        $this->assertNull($row->invalidated_by_account_id);
        $this->assertNotNull($row->invalidated_at);
        $this->assertDatabaseHas('patient_representative_evidence_events',['id'=>$row->invalidation_event_id,
            'scope_type'=>'representative','scope_id'=>$parent['representative'],'reason_code'=>'representative_document_changed']);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$unmatched['request_id'],'status'=>'pending',
            'code_hash'=>hash('sha256',$unmatched['code']),'invalidation_event_id'=>null]);
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($staff,$clinic,$pending['request_id'],$pending['code']));
        $this->expectRepresentativeStatus(404,fn()=>$service->approve($staff,$clinic,$pending['request_id'],$pending['code'],$preview['version'],$parent['evidence'],true,true));
        $service->withdraw($owner,$pending['request_id']);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$pending['request_id'],'status'=>'withdrawn','invalidation_event_id'=>$row->invalidation_event_id]);
        $this->assertDatabaseCount('patient_representative_evidence_events',1);
        $new=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$new,'status'=>'active']);
    }

    public function test_representative_document_change_revokes_only_affected_rep_and_requires_new_approval(): void
    {
        $a=$this->childFixture();$b=$this->childFixture($a['clinic'],'123457');
        $motherA=$this->parentFixture($a);$motherB=$this->parentFixture($b);$fatherA=$this->parentFixture($a,'father','654322',false);
        $mother=$this->representativeUser('patients');$father=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($a['clinic']);$service=$this->verificationService();$clinic=$a['clinic']->id;
        $idA=$this->verifyRepresentative($mother,$staff,$a,$motherA);
        $idB=$this->verifyRepresentative($mother,$staff,$b,$motherB);
        $idF=$this->verifyRepresentative($father,$staff,$a,$fatherA);
        $old=$service->submit($mother,$clinic,$motherA['evidence']);
        DB::table('patient_representative_documents')->where('id',$motherA['passport'])->update(['number'=>'777777']);
        $revoked=DB::table(Verification::ACCOUNTS)->where('id',$idA)->first();
        $this->assertSame('revoked',$revoked->status);
        $this->assertSame('evidence_changed',$revoked->revocation_reason);
        $this->assertNull($revoked->revoked_by_user_id);
        $this->assertNull($revoked->revocation_grant_event_id);
        $this->assertNotNull($revoked->revocation_event_id);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$old['request_id'],'code_hash'=>null,'invalidation_event_id'=>$revoked->revocation_event_id]);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$idB,'status'=>'active']);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$idF,'status'=>'active']);
        DB::table('patient_representative_documents')->where('id',$motherA['passport'])->update(['number'=>'654321']);
        $this->assertEquals($revoked,DB::table(Verification::ACCOUNTS)->where('id',$idA)->first());
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($staff,$clinic,$old['request_id'],$old['code']));
        $new=$this->verifyRepresentative($mother,$staff,$a,$motherA);
        $this->assertNotSame($idA,$new);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$idA,'status'=>'revoked']);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$new,'status'=>'active']);
    }

    public function test_child_certificate_and_identity_changes_revoke_all_parent_verifications_for_child_only(): void
    {
        $a=$this->childFixture();$b=$this->childFixture($a['clinic'],'123457');
        $motherA=$this->parentFixture($a);$motherB=$this->parentFixture($b);$fatherA=$this->parentFixture($a,'father','654322',false);
        $mother=$this->representativeUser('patients');$father=$this->representativeUser('patients');$staff=$this->representativeReviewer($a['clinic']);
        $idA=$this->verifyRepresentative($mother,$staff,$a,$motherA);$idF=$this->verifyRepresentative($father,$staff,$a,$fatherA);
        $idB=$this->verifyRepresentative($mother,$staff,$b,$motherB);
        DB::table('patient_identity_documents')->where('id',$a['document'])->update(['number'=>'777777']);
        DB::table('patient_identity_documents')->where('id',$a['document'])->update(['number'=>$a['number']]);
        $event=DB::table('patient_representative_evidence_events')->where('scope_type','patient')->where('scope_id',$a['patient'])->first();
        $this->assertNotNull($event);
        $this->assertSame('child_document_changed',$event->reason_code);
        foreach ([$idA,$idF] as $id) $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'revoked','revocation_event_id'=>$event->id]);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$idB,'status'=>'active']);
        $new=$this->verifyRepresentative($mother,$staff,$a,$motherA);
        DB::table('patients')->where('id',$a['patient'])->update(['surname'=>'Changedchild']);
        DB::table('patients')->where('id',$a['patient'])->update(['surname'=>'Syntheticchild']);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$new,'status'=>'revoked','revocation_reason'=>'evidence_changed']);
        $this->assertDatabaseHas('patient_representative_evidence_events',['scope_type'=>'patient','scope_id'=>$a['patient'],'reason_code'=>'child_identity_changed']);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$idB,'status'=>'active']);
    }

    public function test_linking_own_chart_and_changes_to_own_passport_or_email_revoke_owner_verifications(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $adult=DB::table('patients')->insertGetId(['surname'=>'Syntheticparent','name'=>'Parent','birth_at'=>'1985-01-01','gender'=>'F',
            'clinic_id'=>$clinic,'doctor_id'=>$child['doctor']->id,'user_id'=>null,'created_at'=>now(),'updated_at'=>now()]);
        $passport=DB::table('patient_identity_documents')->insertGetId(['patient_id'=>$adult,'document_type'=>'passport_rf',
            'series'=>'1234','number'=>'654321','issued_by'=>'Synthetic authority','issued_at'=>'2010-01-01',
            'is_primary'=>true,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('patients')->where('id',$adult)->update(['user_id'=>$owner->id]);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'revoked']);
        $this->assertDatabaseHas('patient_representative_evidence_events',['scope_type'=>'user','scope_id'=>$owner->id,'reason_code'=>'owner_identity_changed']);
        $second=$this->verifyRepresentative($owner,$staff,$child,$parent);
        DB::table('patient_identity_documents')->where('id',$passport)->update(['issued_by'=>'Changed authority']);
        DB::table('patient_identity_documents')->where('id',$passport)->update(['issued_by'=>'Synthetic authority']);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$second,'status'=>'revoked']);
        $this->assertDatabaseHas('patient_representative_evidence_events',['scope_type'=>'user','scope_id'=>$owner->id,'reason_code'=>'owner_document_changed']);
        $third=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $pending=$service->submit($owner,$clinic,$parent['evidence']);
        DB::table('users')->where('id',$owner->id)->update(['email'=>'changed-'. $owner->id .'@example.test']);
        DB::table('users')->where('id',$owner->id)->update(['email'=>$owner->email]);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$third,'status'=>'revoked']);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$pending['request_id'],'code_hash'=>null]);
        $this->assertDatabaseHas('patient_representative_evidence_events',['scope_type'=>'user','scope_id'=>$owner->id,'reason_code'=>'account_identity_changed']);
        $this->assertDatabaseHas('patients',['id'=>$adult,'user_id'=>$owner->id]);
        $this->assertDatabaseHas('patients',['id'=>$child['patient'],'user_id'=>null]);
    }

    public function test_evidence_revocation_is_transactional_and_contact_or_timestamp_changes_do_not_revoke(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        DB::table('patient_representatives')->where('id',$parent['representative'])->update(['phone'=>'+70000000000','updated_at'=>now()]);
        DB::table('patient_representative_documents')->where('id',$parent['passport'])->update(['updated_at'=>now()]);
        DB::table('patients')->where('id',$child['patient'])->update(['phone'=>'+70000000001','updated_at'=>now()]);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'active']);
        $this->assertDatabaseCount('patient_representative_evidence_events',0);
        $pending=$service->submit($owner,$clinic,$parent['evidence']);
        DB::beginTransaction();
        try {
            DB::table('patient_representatives')->where('id',$parent['representative'])->update(['is_active'=>false,'is_primary'=>false]);
            $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'revoked']);
            $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$pending['request_id'],'code_hash'=>null]);
        } finally { DB::rollBack(); }
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'active']);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$pending['request_id'],'code_hash'=>hash('sha256',$pending['code'])]);
        $this->assertDatabaseCount('patient_representative_evidence_events',0);
        DB::table('patient_representatives')->where('id',$parent['representative'])->update(['is_active'=>false,'is_primary'=>false]);
        DB::table('patient_representatives')->where('id',$parent['representative'])->update(['is_active'=>true,'is_primary'=>true]);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'revoked']);
        $this->assertDatabaseHas('patient_representative_evidence_events',['scope_type'=>'representative','scope_id'=>$parent['representative'],'reason_code'=>'representative_changed']);
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($staff,$clinic,$pending['request_id'],$pending['code']));
    }

    public function test_automatic_revocation_history_and_invalidated_codes_cannot_be_reset_by_row_updates(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $pending=$service->submit($owner,$clinic,$parent['evidence']);
        DB::table('patient_representative_documents')->where('id',$parent['passport'])->update(['issued_by'=>'Changed authority']);
        $event=DB::table(Verification::ACCOUNTS)->where('id',$id)->value('revocation_event_id');
        $this->assertNotNull($event);
        $attempts=[
            fn()=>DB::table(Verification::ACCOUNTS)->where('id',$id)->update(['status'=>'active','revoked_at'=>null,'revocation_reason'=>null,'revocation_event_id'=>null]),
            fn()=>DB::table(Verification::REQUESTS)->where('id',$pending['request_id'])->update(['code_hash'=>hash('sha256',$pending['code']),'invalidated_at'=>null,'invalidation_event_id'=>null]),
            fn()=>DB::table('patient_representative_evidence_events')->where('id',$event)->update(['scope_id'=>999999]),
            fn()=>DB::table('patient_representative_evidence_events')->where('id',$event)->delete(),
        ];
        foreach ($attempts as $attempt) {
            try {
                DB::transaction($attempt);
                $this->fail('Evidence history was mutable');
            } catch (\Illuminate\Database\QueryException $error) { $this->assertSame('23514',(string)$error->getCode()); }
        }
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'revoked','revocation_event_id'=>$event]);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$pending['request_id'],'status'=>'pending','code_hash'=>null,'invalidation_event_id'=>$event]);
    }


    public function test_detachment_revokes_local_representative_but_preserves_other_clinic_and_child(): void
    {
        $a=$this->childFixture();$b=$this->representativeClinic();
        $other=$this->childFixture($a['clinic'],'123457');
        $mother=$this->representativeUser('patients');$father=$this->representativeUser('patients');
        $p=$this->parentFixture($a);$f=$this->parentFixture($a,'father','654322',false);
        $otherParent=$this->parentFixture($other);
        $staffA=$this->representativeReviewer($a['clinic']);$staffB=$this->representativeReviewer($b);
        $clinic=$a['clinic']->id;$service=$this->verificationService();
        DB::table('patient_clinics')->insert(['patient_id'=>$a['patient'],'clinic_id'=>$b->id,'doctor_id'=>null,
            'is_active'=>true,'is_primary'=>false,'attached_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        $aId=$this->verifyRepresentative($mother,$staffA,$a,$p);
        $bId=$this->verifyRepresentative($father,$staffB,array_replace($a,['clinic'=>$b]),$f);
        $otherId=$this->verifyRepresentative($mother,$staffA,$other,$otherParent);
        $local=$service->submit($mother,$clinic,$p['evidence']);
        $foreign=$service->submit($mother,$b->id,$p['evidence']);
        $stale=$service->preview($staffA,$clinic,$local['request_id'],$local['code']);
        $nonmatch=$service->submit($mother,$clinic,array_replace($p['evidence'],['child_number'=>'999999']));
        $link=DB::table('patient_clinics')->where('patient_id',$a['patient'])->where('clinic_id',$clinic);
        $original=(clone $link)->first();
        $link->update(['is_active'=>false,'is_primary'=>false,'detached_at'=>now()]);
        $event=DB::table(Verification::ACCOUNTS)->where('id',$aId)->value('revocation_event_id');
        $this->assertNotNull($event);
        $this->assertDatabaseHas('patient_representative_evidence_events',['id'=>$event,'scope_type'=>'attachment',
            'scope_id'=>$a['patient'],'clinic_id'=>$clinic,'reason_code'=>'clinic_attachment_changed']);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$aId,'status'=>'revoked','revocation_reason'=>'evidence_changed','revoked_by_user_id'=>null]);
        foreach ([$bId,$otherId] as $id) $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'active','revocation_event_id'=>null]);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$local['request_id'],'status'=>'pending','code_hash'=>null,'invalidation_event_id'=>$event]);
        foreach ([$foreign,$nonmatch] as $request) $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$request['request_id'],'invalidated_at'=>null,'code_hash'=>hash('sha256',$request['code'])]);
        // Restore the exact previous generation values, not just an updated timestamp.
        $link->update(['is_active'=>true,'is_primary'=>true,'detached_at'=>null,'attached_at'=>$original->attached_at]);
        $this->assertDatabaseCount('patient_representative_evidence_events',1);
        $this->expectRepresentativeStatus(404,fn()=>$service->approve($staffA,$clinic,$local['request_id'],$local['code'],$stale['version'],$p['evidence'],true,true));
        $new=$this->verifyRepresentative($mother,$staffA,$a,$p);
        $this->assertNotSame($aId,$new);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$new,'status'=>'active']);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$aId,'status'=>'revoked','revocation_event_id'=>$event]);
        $this->assertDatabaseHas('patients',['id'=>$a['patient'],'user_id'=>null]);
    }

    public function test_detachment_revokes_both_parents_verified_in_same_clinic(): void
    {
        $child=$this->childFixture();$p=$this->parentFixture($child);$f=$this->parentFixture($child,'father','654322',false);
        $mother=$this->representativeUser('patients');$father=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $motherId=$this->verifyRepresentative($mother,$staff,$child,$p);
        $fatherId=$this->verifyRepresentative($father,$staff,$child,$f);
        $motherRequest=$service->submit($mother,$clinic,$p['evidence']);
        $fatherRequest=$service->submit($father,$clinic,$f['evidence']);
        DB::table('patient_clinics')->where('patient_id',$child['patient'])->where('clinic_id',$clinic)
            ->update(['is_active'=>false,'is_primary'=>false,'detached_at'=>now()]);
        $event=DB::table(Verification::ACCOUNTS)->where('id',$motherId)->value('revocation_event_id');
        $this->assertNotNull($event);
        foreach ([$motherId,$fatherId] as $id) $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'revoked','revocation_event_id'=>$event]);
        foreach ([$motherRequest,$fatherRequest] as $request) $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$request['request_id'],'status'=>'pending','code_hash'=>null,'invalidation_event_id'=>$event]);
        $this->assertDatabaseCount('patient_representative_evidence_events',1);
    }

    public function test_attachment_loss_without_confirmation_permanently_invalidates_only_matching_codes(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $request=$service->submit($owner,$clinic,$parent['evidence']);
        $link=DB::table('patient_clinics')->where('patient_id',$child['patient'])->where('clinic_id',$clinic);
        $original=(array)(clone $link)->first();
        $link->delete();
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$request['request_id'],'code_hash'=>null,'status'=>'pending']);
        // No account ever existed; re-insertion, even using the old id, must not restore a code.
        DB::table('patient_clinics')->insert($original);
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($staff,$clinic,$request['request_id'],$request['code']));
        $this->assertDatabaseCount(Verification::ACCOUNTS,0);
        $this->assertDatabaseCount('patient_representative_evidence_events',1);
        $this->assertDatabaseHas('patient_representative_evidence_events',['scope_type'=>'attachment','scope_id'=>$child['patient'],'clinic_id'=>$clinic]);
        $service->withdraw($owner,$request['request_id']);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$request['request_id'],'status'=>'withdrawn','code_hash'=>null]);
        $this->assertGreaterThan(0,$this->verifyRepresentative($owner,$staff,$child,$parent));
    }

    public function test_existing_clinic_revocation_event_invalidates_active_link_and_pending_even_without_row_change(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $account=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $request=$service->submit($owner,$clinic,$parent['evidence']);
        $link=DB::table('patient_clinics')->where('patient_id',$child['patient'])->where('clinic_id',$clinic)->first();
        DB::table('patient_clinic_revocation_events')->insert(['patient_id'=>$child['patient'],'clinic_id'=>$clinic,
            'patient_clinic_id'=>$link->id,'actor_user_id'=>$owner->id,'action'=>'reattachment_guard',
            'previous_membership'=>json_encode(['id'=>$link->id]),'occurred_at'=>now()]);
        $event=DB::table(Verification::ACCOUNTS)->where('id',$account)->value('revocation_event_id');
        $this->assertNotNull($event);
        $this->assertDatabaseHas('patient_representative_evidence_events',['id'=>$event,'scope_type'=>'attachment',
            'scope_id'=>$child['patient'],'clinic_id'=>$clinic,'reason_code'=>'clinic_revocation_recorded']);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$request['request_id'],'code_hash'=>null,'invalidation_event_id'=>$event]);
        $this->assertDatabaseHas('patient_clinics',['id'=>$link->id,'is_active'=>true,'detached_at'=>null]);
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($staff,$clinic,$request['request_id'],$request['code']));
    }

    public function test_attachment_timestamp_generation_changes_revoke_but_ordinary_metadata_and_rollback_do_not(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $request=$service->submit($owner,$clinic,$parent['evidence']);
        $link=DB::table('patient_clinics')->where('patient_id',$child['patient'])->where('clinic_id',$clinic);
        $link->update(['updated_at'=>now()->addMinute(),'is_primary'=>false]);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'active']);
        $this->assertDatabaseCount('patient_representative_evidence_events',0);
        try {
            DB::transaction(function () use ($link,$id,$request): void {
                $link->update(['is_active'=>false,'detached_at'=>now()]);
                $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'revoked']);
                $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$request['request_id'],'code_hash'=>null]);
                throw new \RuntimeException('rollback synthetic detach');
            });
            $this->fail('Expected rollback');
        } catch (\RuntimeException $error) { $this->assertSame('rollback synthetic detach',$error->getMessage()); }
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'active']);
        $this->assertDatabaseCount('patient_representative_evidence_events',0);
        $service->preview($staff,$clinic,$request['request_id'],$request['code']);
        $link->update(['attached_at'=>now()->addDay()]);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'revoked']);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$request['request_id'],'code_hash'=>null]);
        $this->assertDatabaseCount('patient_representative_evidence_events',1);
    }

    public function test_attachment_revocation_audit_scope_and_terminal_history_are_protected(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();$clinic=$child['clinic']->id;
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $request=$service->submit($owner,$clinic,$parent['evidence']);
        config(['patient_representatives.verification_enabled'=>false,'patient_identity_review.enabled'=>false]);
        DB::table('patient_clinics')->where('patient_id',$child['patient'])->where('clinic_id',$clinic)
            ->update(['is_active'=>false,'is_primary'=>false,'detached_at'=>now()]);
        $event=DB::table(Verification::ACCOUNTS)->where('id',$id)->value('revocation_event_id');
        $this->assertNotNull($event);
        $attempts=[
            fn()=>DB::table('patient_representative_evidence_events')->where('id',$event)->update(['clinic_id'=>null]),
            fn()=>DB::table('patient_representative_evidence_events')->insert(['scope_type'=>'attachment','scope_id'=>$child['patient'],
                'clinic_id'=>null,'reason_code'=>'clinic_attachment_changed','occurred_at'=>now()]),
            fn()=>DB::table(Verification::ACCOUNTS)->where('id',$id)->update(['status'=>'active','revoked_at'=>null,'revocation_reason'=>null,'revocation_event_id'=>null]),
            fn()=>DB::table(Verification::REQUESTS)->where('id',$request['request_id'])->update(['invalidated_at'=>null,'invalidation_event_id'=>null,'code_hash'=>hash('sha256',$request['code'])]),
        ];
        foreach ($attempts as $attempt) {
            try { DB::transaction($attempt); $this->fail('Expected immutable and scoped history'); }
            catch (\Illuminate\Database\QueryException $error) { $this->assertSame('23514',(string)$error->getCode()); }
        }
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'revoked','revocation_event_id'=>$event]);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$request['request_id'],'code_hash'=>null,'invalidation_event_id'=>$event]);
    }


    private function guardianshipFixture(array $child, string $type = 'guardian', string $number = '654321'): array
    {
        $parent = $this->parentFixture($child, $type, $number);
        $issued = \Carbon\CarbonImmutable::parse($child['birth'])->addYear()->toDateString();
        $authority = DB::table('patient_representative_documents')->insertGetId([
            'representative_id' => $parent['representative'], 'document_purpose' => 'authority',
            'document_type' => 'guardianship_order', 'series' => null, 'number' => 'TEST-ORDER/12345',
            'issued_by' => 'Synthetic guardianship authority', 'issued_at' => $issued,
            'is_active' => true, 'is_primary' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $parent['evidence'] += ['authority_series' => null, 'authority_number' => 'TEST-ORDER/12345',
            'authority_issued_by' => 'Synthetic guardianship authority', 'authority_issued_at' => $issued];
        return $parent + ['authority' => $authority];
    }

    private function enableGuardianship(): void
    {
        config(['patient_representatives.guardianship_enabled' => true]);
    }

    private function approveGuardianship(User $owner, User $staff, array $child, array $rep, ?string $until = null): int
    {
        $service = $this->verificationService(); $clinic = $child['clinic']->id;
        $request = $service->submit($owner, $clinic, $rep['evidence']);
        $preview = $service->preview($staff, $clinic, $request['request_id'], $request['code']);
        return $service->approve($staff, $clinic, $request['request_id'], $request['code'], $preview['version'],
            $rep['evidence'], true, true, $until ?? now('UTC')->addDays(30)->toDateString());
    }

    public function test_guardianship_pilot_requires_separate_flag_and_blocks_old_preview_when_disabled(): void
    {
        config(['patient_representatives.guardianship_enabled' => false]);
        $child = $this->childFixture(); $rep = $this->guardianshipFixture($child);
        $owner = $this->representativeUser('patients'); $staff = $this->representativeReviewer($child['clinic']);
        $clinic = $child['clinic']->id; $service = $this->verificationService();
        $this->actingAs($owner)->get(route('patients.representatives.index'))->assertOk()->assertDontSee('value="guardian"', false);
        $this->post(route('patients.representatives.submit'), $rep['evidence'] + ['clinic_id' => $clinic, 'checked' => '1'])->assertStatus(422);
        $this->assertDatabaseCount(Verification::REQUESTS, 0);
        $this->enableGuardianship();
        $this->get(route('patients.representatives.index'))->assertOk()->assertSee('value="guardian"', false);
        $request = $service->submit($owner, $clinic, $rep['evidence']);
        $preview = $service->preview($staff, $clinic, $request['request_id'], $request['code']);
        config(['patient_representatives.guardianship_enabled' => false]);
        $this->expectRepresentativeStatus(404, fn() => $service->approve($staff, $clinic, $request['request_id'], $request['code'],
            $preview['version'], $rep['evidence'], true, true, now('UTC')->addDays(2)->toDateString()));
        $this->assertDatabaseCount(Verification::ACCOUNTS, 0);
    }

    public function test_guardian_portal_requires_original_order_and_review_cutoff_and_preserves_patient_owner(): void
    {
        $this->enableGuardianship();
        $child = $this->childFixture(); $rep = $this->guardianshipFixture($child);
        $owner = $this->representativeUser('patients'); $staff = $this->representativeReviewer($child['clinic']);
        $clinic = $child['clinic']->id; $until = now('UTC')->addDays(7)->toDateString();
        $page = $this->actingAs($owner)->post(route('patients.representatives.submit'), $rep['evidence'] + ['clinic_id' => $clinic, 'checked' => '1'])->assertOk();
        $request = $page->viewData('challenge');
        $page->assertDontSee('TEST-ORDER/12345')->assertSessionMissing('_old_input');
        $form = ['clinic_id' => $clinic, 'request_id' => $request['request_id'], 'code' => $request['code']];
        $preview = $this->actingAs($staff)->post(route('registration.representatives.preview'), $form)->assertOk()
            ->assertSee('Опекун')->assertDontSee('TEST-ORDER/12345')->assertDontSee('Synthetic guardianship authority');
        $decision = $form + $rep['evidence'] + ['version' => $preview->viewData('preview')['version'], 'identity_checked' => '1', 'authority_checked' => '1'];
        $this->post(route('registration.representatives.approve'), $decision)->assertStatus(422);
        $decision['authority_review_until'] = $until;
        $this->post(route('registration.representatives.approve'), array_replace($decision, ['authority_number' => 'WRONG-ORDER']))->assertStatus(422)->assertDontSee('WRONG-ORDER');
        $this->post(route('registration.representatives.approve'), array_replace($decision, ['authority_review_until' => now('UTC')->toDateString()]))->assertStatus(422);
        $this->post(route('registration.representatives.approve'), $decision)->assertRedirect(route('registration.representatives.index', ['clinic_id' => $clinic]));
        $record = DB::table(Verification::ACCOUNTS)->where('request_id', $request['request_id'])->first();
        $this->assertSame('active', $record->status);
        $this->assertSame($until.' 00:00:00', \Carbon\CarbonImmutable::parse($record->valid_until)->utc()->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('patients', ['id' => $child['patient'], 'user_id' => null]);
        $this->assertFalse($owner->patient()->exists());
        $this->assertFalse(property_exists($record, 'authority_number'));
    }

    public function test_guardianship_requires_exact_active_order_and_never_uses_other_or_power_of_attorney(): void
    {
        $this->enableGuardianship();
        $child = $this->childFixture(); $rep = $this->guardianshipFixture($child);
        $owner = $this->representativeUser('patients'); $staff = $this->representativeReviewer($child['clinic']);
        $service = $this->verificationService(); $clinic = $child['clinic']->id;
        $doc = DB::table('patient_representative_documents')->where('id', $rep['authority']);
        $nonmatch = function (array $data) use ($service, $owner, $staff, $clinic): void {
            $request = $service->submit($owner, $clinic, $data);
            $this->assertSame(['request_id', 'code', 'expires_at'], array_keys($request));
            $this->assertDatabaseHas(Verification::REQUESTS, ['id' => $request['request_id'], 'patient_id' => null]);
            $this->expectRepresentativeStatus(404, fn() => $service->preview($staff, $clinic, $request['request_id'], $request['code']));
        };
        $nonmatch(array_replace($rep['evidence'], ['authority_number' => 'TESTORDER/12345']));
        $nonmatch(array_replace($rep['evidence'], ['authority_series' => 'X']));
        $nonmatch(array_replace($rep['evidence'], ['authority_issued_by' => 'Wrong authority']));
        $nonmatch(array_replace($rep['evidence'], ['authority_issued_at' => '2010-01-01']));
        foreach (['other', 'power_of_attorney'] as $type) {
            $doc->update(['document_type' => $type]); $nonmatch($rep['evidence']);
        }
        $doc->update(['document_type' => 'guardianship_order', 'is_active' => false]); $nonmatch($rep['evidence']);
        $doc->update(['is_active' => true, 'is_primary' => false]); $nonmatch($rep['evidence']);
        $doc->update(['is_primary' => true]);
        $copy = (array) $doc->first(); unset($copy['id']); $copy['is_primary'] = false; $copy['number'] = 'AMBIGUOUS';
        DB::table('patient_representative_documents')->insert($copy); $nonmatch($rep['evidence']);
        $this->assertDatabaseCount(Verification::ACCOUNTS, 0);
    }

    public function test_guardian_and_trustee_pilot_age_boundaries_cap_confirmation(): void
    {
        $this->enableGuardianship();
        $clock = now('UTC');
        $a = $this->childFixture(null, '123456', $clock->copy()->subYears(14)->addDays(3)->toDateString());
        $b = $this->childFixture($a['clinic'], '123457', $clock->copy()->subYears(18)->addDays(4)->toDateString());
        $guardian = $this->guardianshipFixture($a); $trustee = $this->guardianshipFixture($b, 'trustee');
        $owner = $this->representativeUser('patients'); $staff = $this->representativeReviewer($a['clinic']);
        $idA = $this->approveGuardianship($owner, $staff, $a, $guardian);
        $idB = $this->approveGuardianship($owner, $staff, $b, $trustee);
        foreach ([[$idA, $a['birth'], 14], [$idB, $b['birth'], 18]] as [$id, $birth, $age]) {
            $actual = DB::table(Verification::ACCOUNTS)->where('id', $id)->value('valid_until');
            $this->assertSame(\Carbon\CarbonImmutable::parse($birth, 'UTC')->addYearsNoOverflow($age)->startOfDay()->timestamp,
                \Carbon\CarbonImmutable::parse($actual)->timestamp);
        }
        $c = $this->childFixture($a['clinic'], '123458', $clock->copy()->subYears(15)->toDateString());
        $wrongGuardian = $this->guardianshipFixture($c);
        $d = $this->childFixture($a['clinic'], '123459', $clock->copy()->subYears(10)->toDateString());
        $wrongTrustee = $this->guardianshipFixture($d, 'trustee');
        foreach ([$wrongGuardian, $wrongTrustee] as $wrong) {
            $request = $this->verificationService()->submit($owner, $a['clinic']->id, $wrong['evidence']);
            $this->assertDatabaseHas(Verification::REQUESTS, ['id' => $request['request_id'], 'patient_id' => null]);
        }
    }

    public function test_guardianship_cutoff_is_a_precise_instant_in_the_clinic_timezone(): void
    {
        $this->enableGuardianship();
        $clinic = $this->representativeClinic();
        $clinic->update(['timezone' => 'Asia/Tomsk']);
        $child = $this->childFixture($clinic); $rep = $this->guardianshipFixture($child);
        $owner = $this->representativeUser('patients'); $staff = $this->representativeReviewer($clinic);
        $until = now('Asia/Tomsk')->addDays(7)->toDateString();
        $id = $this->approveGuardianship($owner, $staff, $child, $rep, $until);
        $actual = DB::table(Verification::ACCOUNTS)->where('id', $id)->value('valid_until');
        $this->assertSame(\Carbon\CarbonImmutable::parse($until, 'Asia/Tomsk')->startOfDay()->timestamp,
            \Carbon\CarbonImmutable::parse($actual)->timestamp);
    }

    public function test_guardianship_change_and_restore_invalidates_confirmation_and_old_code(): void
    {
        $this->enableGuardianship();
        $child = $this->childFixture(); $rep = $this->guardianshipFixture($child);
        $owner = $this->representativeUser('patients'); $staff = $this->representativeReviewer($child['clinic']);
        $service = $this->verificationService(); $clinic = $child['clinic']->id;
        $id = $this->approveGuardianship($owner, $staff, $child, $rep);
        $request = $service->submit($owner, $clinic, $rep['evidence']);
        $preview = $service->preview($staff, $clinic, $request['request_id'], $request['code']);
        $doc = DB::table('patient_representative_documents')->where('id', $rep['authority']);
        $doc->update(['number' => 'REPLACED']); $doc->update(['number' => $rep['evidence']['authority_number']]);
        $this->assertDatabaseHas(Verification::ACCOUNTS, ['id' => $id, 'status' => 'revoked']);
        $this->assertDatabaseHas(Verification::REQUESTS, ['id' => $request['request_id'], 'code_hash' => null]);
        $this->expectRepresentativeStatus(404, fn() => $service->approve($staff, $clinic, $request['request_id'], $request['code'],
            $preview['version'], $rep['evidence'], true, true, now('UTC')->addDays(3)->toDateString()));
        $new = $this->approveGuardianship($owner, $staff, $child, $rep);
        $this->assertNotSame($id, $new);
        $this->assertDatabaseHas(Verification::ACCOUNTS, ['id' => $new, 'status' => 'active']);
    }

    public function test_guardianship_does_not_accept_ambiguous_relationship_or_unimplemented_types(): void
    {
        $this->enableGuardianship();
        $child = $this->childFixture(); $mother = $this->parentFixture($child);
        $other = $this->parentFixture($child, 'guardian', '654321', false);
        $owner = $this->representativeUser('patients'); $clinic = $child['clinic']->id;
        $request = $this->verificationService()->submit($owner, $clinic, $mother['evidence']);
        $this->assertDatabaseHas(Verification::REQUESTS, ['id' => $request['request_id'], 'patient_id' => null]);
        $this->actingAs($owner);
        foreach (['adoptive_parent', 'authorized', 'other'] as $type) {
            $this->post(route('patients.representatives.submit'), array_replace($mother['evidence'], ['relationship' => $type]) + ['clinic_id' => $clinic, 'checked' => '1'])->assertStatus(422);
        }
        $this->assertDatabaseCount(Verification::ACCOUNTS, 0);
    }

    private function withDifferentRepresentativeTimezones(callable $run): void
    {
        $original = date_default_timezone_get();
        $appZone = config('app.timezone');
        $dbZone = DB::selectOne("SELECT current_setting('TimeZone') AS zone")->zone;
        try {
            date_default_timezone_set('Asia/Tomsk');
            config(['app.timezone' => 'Asia/Tomsk']);
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $this->travelTo(now('UTC')->startOfSecond());
            $run();
        } finally {
            $this->travelBack();
            date_default_timezone_set($original);
            config(['app.timezone' => $appZone]);
            DB::selectOne("SELECT set_config('TimeZone', ?, true)", [$dbZone]);
        }
    }

    public function test_challenge_expiry_and_portal_status_use_absolute_instants_with_different_timezones(): void
    {
        $this->withDifferentRepresentativeTimezones(function (): void {
            $child = $this->childFixture(); $parent = $this->parentFixture($child);
            $owner = $this->representativeUser('patients'); $staff = $this->representativeReviewer($child['clinic']);
            $service = $this->verificationService(); $clinic = $child['clinic']->id;
            $clock = now('UTC')->startOfSecond();
            $request = $service->submit($owner, $clinic, $parent['evidence']);
            $row = DB::table(Verification::REQUESTS)->where('id', $request['request_id'])->first();
            $limit = $clock->copy()->addMinutes(15);
            $this->assertSame($clock->timestamp, \Carbon\CarbonImmutable::parse($row->created_at)->timestamp);
            $this->assertSame($limit->timestamp, \Carbon\CarbonImmutable::parse($row->expires_at)->timestamp);
            $this->assertSame($limit->timestamp, \Carbon\CarbonImmutable::parse($request['expires_at'])->timestamp);
            $this->travelTo($limit->copy()->subSecond());
            $preview = $service->preview($staff, $clinic, $request['request_id'], $request['code']);
            $this->actingAs($owner)->get(route('patients.representatives.index'))->assertOk()->assertSee('Ожидает очной проверки');
            $this->travelTo($limit);
            $this->expectRepresentativeStatus(404, fn() => $service->approve($staff, $clinic, $request['request_id'], $request['code'], $preview['version'], $parent['evidence'], true, true));
            $this->get(route('patients.representatives.index'))->assertOk()->assertSee('Срок кода истёк');
            $this->assertEquals($row, DB::table(Verification::REQUESTS)->where('id', $request['request_id'])->first());
            $this->assertDatabaseCount(Verification::ACCOUNTS, 0);
        });
    }

    public function test_account_expiry_reapproval_and_revocation_use_absolute_instants_with_different_timezones(): void
    {
        $this->withDifferentRepresentativeTimezones(function (): void {
            $child = $this->childFixture(); $parent = $this->parentFixture($child);
            $owner = $this->representativeUser('patients'); $staff = $this->representativeReviewer($child['clinic']);
            $service = $this->verificationService(); $clinic = $child['clinic']->id;
            $clock = now('UTC')->startOfSecond(); $limit = $clock->copy()->addDays(90);
            $id = $this->verifyRepresentative($owner, $staff, $child, $parent);
            $row = DB::table(Verification::ACCOUNTS)->where('id', $id)->first();
            $this->assertSame($clock->timestamp, \Carbon\CarbonImmutable::parse($row->verified_at)->timestamp);
            $this->assertSame($limit->timestamp, \Carbon\CarbonImmutable::parse($row->valid_until)->timestamp);
            $this->travelTo($limit->copy()->subSecond());
            $request = $service->submit($owner, $clinic, $parent['evidence']);
            $preview = $service->preview($staff, $clinic, $request['request_id'], $request['code']);
            $this->assertDatabaseHas(Verification::ACCOUNTS, ['id'=>$id, 'status'=>'active']);
            $this->actingAs($owner)->get(route('patients.representatives.index'))->assertOk()->assertSee('Подтверждено, срок не истёк');
            $staffPreview = $service->previewStaffRevocation($staff, $clinic, $child['patient'], $id);
            $this->travelTo($limit);
            $this->get(route('patients.representatives.index'))->assertOk()->assertSee('Срок подтверждения истёк');
            $this->expectRepresentativeStatus(404, fn() => $service->revokeByStaff($staff, $clinic, $child['patient'], $id, $staffPreview['version'], 'security', true));
            $newId = $service->approve($staff, $clinic, $request['request_id'], $request['code'], $preview['version'], $parent['evidence'], true, true);
            $old = DB::table(Verification::ACCOUNTS)->where('id', $id)->first();
            $this->assertSame('expired', $old->status);
            $this->assertSame($limit->timestamp, \Carbon\CarbonImmutable::parse($old->expired_at)->timestamp);
            $service->revoke($owner, $newId);
            $revoked = DB::table(Verification::ACCOUNTS)->where('id', $newId)->first();
            $this->assertSame('revoked', $revoked->status);
            $this->assertSame($limit->timestamp, \Carbon\CarbonImmutable::parse($revoked->revoked_at)->timestamp);
            $staffId = $this->verifyRepresentative($owner, $staff, $child, $parent);
            $review = $service->previewStaffRevocation($staff, $clinic, $child['patient'], $staffId);
            $service->revokeByStaff($staff, $clinic, $child['patient'], $staffId, $review['version'], 'security', true);
            $revoked = DB::table(Verification::ACCOUNTS)->where('id', $staffId)->first();
            $this->assertSame('revoked', $revoked->status);
            $this->assertSame($limit->timestamp, \Carbon\CarbonImmutable::parse($revoked->revoked_at)->timestamp);
        });
    }

    private function neutralParentFixture(array $child, string $type = 'adoptive_parent', string $number = '654321', bool $primary = true): array
    {
        $parent = $this->parentFixture($child, $type, $number, $primary);
        $parent['evidence']['relationship'] = 'parent';
        return $parent;
    }

    private function enableNeutralParentPilot(): void
    {
        config(['patient_representatives.adoption_enabled' => true]);
    }

    public function test_neutral_parent_pilot_is_opt_in_and_disabling_it_blocks_adoptive_challenges(): void
    {
        config(['patient_representatives.adoption_enabled' => false]);
        $child = $this->childFixture(); $parent = $this->neutralParentFixture($child);
        $owner = $this->representativeUser('patients'); $staff = $this->representativeReviewer($child['clinic']);
        $clinic = $child['clinic']->id; $service = $this->verificationService();
        $this->actingAs($owner)->get(route('patients.representatives.index'))->assertOk()
            ->assertDontSee('value="parent"', false)->assertDontSee('adoptive_parent');
        $body = $parent['evidence'] + ['clinic_id' => $clinic, 'checked' => '1'];
        $this->post(route('patients.representatives.submit'), $body)->assertStatus(422);
        $this->post(route('patients.representatives.submit'), array_replace($body, ['relationship' => 'adoptive_parent']))->assertStatus(422);
        $this->assertDatabaseCount(Verification::REQUESTS, 0);
        $legacy = $service->submit($owner, $clinic, array_replace($parent['evidence'], ['relationship' => 'mother']));
        $this->assertDatabaseHas(Verification::REQUESTS, ['id' => $legacy['request_id'], 'patient_id' => null]);
        $this->enableNeutralParentPilot();
        $this->get(route('patients.representatives.index'))->assertOk()->assertSee('value="parent"', false)
            ->assertDontSee('adoptive_parent')->assertDontSee('value="mother"', false)->assertDontSee('value="father"', false);
        $this->post(route('patients.representatives.submit'), array_replace($body, ['relationship' => 'adoptive_parent']))->assertStatus(422);
        $request = $service->submit($owner, $clinic, $parent['evidence']);
        $preview = $service->preview($staff, $clinic, $request['request_id'], $request['code']);
        config(['patient_representatives.adoption_enabled' => false]);
        $this->expectRepresentativeStatus(404, fn() => $service->approve($staff, $clinic, $request['request_id'], $request['code'], $preview['version'], $parent['evidence'], true, true));
        $this->assertDatabaseCount(Verification::ACCOUNTS, 0);
    }

    public function test_neutral_parent_portal_verifies_current_birth_certificate_without_disclosing_stored_parent_type(): void
    {
        $this->enableNeutralParentPilot();
        $child = $this->childFixture(); $parent = $this->neutralParentFixture($child);
        $owner = $this->representativeUser('patients'); $staff = $this->representativeReviewer($child['clinic']);
        $clinic = $child['clinic']->id;
        $before = DB::table('patients')->orderBy('id')->get()->all();
        $representatives = DB::table('patient_representatives')->orderBy('id')->get()->all();
        $docs = DB::table('patient_representative_documents')->orderBy('id')->get()->all();
        $page = $this->actingAs($owner)->post(route('patients.representatives.submit'), $parent['evidence'] + ['clinic_id' => $clinic, 'checked' => '1'])->assertOk();
        $request = $page->viewData('challenge');
        $this->assertSame(['request_id', 'code', 'expires_at'], array_keys($request));
        $page->assertDontSee('adoptive_parent')->assertDontSee('654321')->assertSessionMissing('_old_input');
        $form = ['clinic_id' => $clinic, 'request_id' => $request['request_id'], 'code' => $request['code']];
        $preview = $this->actingAs($staff)->post(route('registration.representatives.preview'), $form)->assertOk()
            ->assertSee('Родитель')->assertDontSee('adoptive_parent')->assertDontSee('Усыновитель')->assertDontSee('654321');
        $this->assertSame('parent', $preview->viewData('preview')['relationship']);
        $this->assertNull($preview->viewData('preview')['authority_document_suffix']);
        $decision = $form + $parent['evidence'] + ['version' => $preview->viewData('preview')['version'], 'identity_checked' => '1', 'authority_checked' => '1'];
        $this->post(route('registration.representatives.approve'), array_replace($decision, ['authority_checked' => '0']))->assertStatus(422);
        $this->post(route('registration.representatives.approve'), array_replace($decision, ['parent_number' => '123450']))->assertStatus(422)->assertDontSee('123450');
        $this->post(route('registration.representatives.approve'), array_replace($decision, ['authority_number' => 'NOT-AN-ADOPTION-DOCUMENT']))->assertStatus(422);
        $this->post(route('registration.representatives.approve'), $decision)->assertRedirect(route('registration.representatives.index', ['clinic_id' => $clinic]));
        $this->assertDatabaseHas(Verification::ACCOUNTS, ['request_id' => $request['request_id'], 'representative_id' => $parent['representative'], 'status' => 'active']);
        $this->assertEquals($before, DB::table('patients')->orderBy('id')->get()->all());
        $this->assertEquals($representatives, DB::table('patient_representatives')->orderBy('id')->get()->all());
        $this->assertEquals($docs, DB::table('patient_representative_documents')->orderBy('id')->get()->all());
        $this->actingAs($owner)->get(route('patients.representatives.index'))->assertOk()->assertDontSee('adoptive_parent')->assertDontSee('Усыновитель');
    }

    public function test_neutral_parent_preview_is_identical_in_shape_for_all_parent_record_types_and_old_codes_work(): void
    {
        config(['patient_representatives.adoption_enabled' => false]);
        $a = $this->childFixture(); $mother = $this->parentFixture($a);
        $owner = $this->representativeUser('patients'); $staff = $this->representativeReviewer($a['clinic']);
        $service = $this->verificationService(); $clinic = $a['clinic']->id;
        $old = $service->submit($owner, $clinic, $mother['evidence']);
        $this->assertSame('mother', $service->preview($staff, $clinic, $old['request_id'], $old['code'])['relationship']);
        $this->enableNeutralParentPilot();
        $first = $service->preview($staff, $clinic, $old['request_id'], $old['code']);
        $this->assertSame('parent', $first['relationship']);
        $service->approve($staff, $clinic, $old['request_id'], $old['code'], $first['version'], array_replace($mother['evidence'], ['relationship' => 'parent']), true, true);
        foreach (['father', 'adoptive_parent'] as $i => $type) {
            $child = $this->childFixture($a['clinic'], (string) (123457 + $i));
            $parent = $this->neutralParentFixture($child, $type);
            $request = $service->submit($owner, $clinic, $parent['evidence']);
            $preview = $service->preview($staff, $clinic, $request['request_id'], $request['code']);
            $this->assertSame(array_keys($first), array_keys($preview));
            $this->assertSame('parent', $preview['relationship']);
            $this->assertNull($preview['authority_document_suffix']);
            // Legacy form values are also neutral while the opt-in pilot is enabled.
            $service->approve($staff, $clinic, $request['request_id'], $request['code'], $preview['version'], array_replace($parent['evidence'], ['relationship' => 'father']), true, true);
        }
        $this->assertDatabaseCount(Verification::ACCOUNTS, 3);
    }

    public function test_neutral_parent_pilot_rejects_nonparents_ambiguous_evidence_and_unmatched_receipts(): void
    {
        $this->enableNeutralParentPilot(); $this->enableGuardianship();
        $child = $this->childFixture(); $parent = $this->neutralParentFixture($child);
        $owner = $this->representativeUser('patients'); $staff = $this->representativeReviewer($child['clinic']);
        $clinic = $child['clinic']->id; $service = $this->verificationService();
        $nonmatch = function (array $data) use ($service, $owner, $staff, $clinic): void {
            $r = $service->submit($owner, $clinic, $data);
            $this->assertSame(['request_id', 'code', 'expires_at'], array_keys($r));
            $this->assertDatabaseHas(Verification::REQUESTS, ['id' => $r['request_id'], 'patient_id' => null, 'representative_id' => null]);
            $this->expectRepresentativeStatus(404, fn() => $service->preview($staff, $clinic, $r['request_id'], $r['code']));
        };
        $nonmatch(array_replace($parent['evidence'], ['child_number' => '234567']));
        $nonmatch(array_replace($parent['evidence'], ['parent_number' => '234567']));
        $rep = DB::table('patient_representatives')->where('id', $parent['representative']);
        foreach (['guardian', 'trustee', 'authorized', 'other'] as $type) {
            $rep->update(['representative_type' => $type]); $nonmatch($parent['evidence']);
        }
        $rep->update(['representative_type' => 'adoptive_parent', 'is_active' => false]); $nonmatch($parent['evidence']);
        $rep->update(['is_active' => true]);
        $this->parentFixture($child, 'mother', '654321', false); $nonmatch($parent['evidence']);
        $this->assertDatabaseCount(Verification::ACCOUNTS, 0);
    }

    public function test_neutral_parent_evidence_changes_and_restoration_revoke_without_reopening_old_codes(): void
    {
        $this->enableNeutralParentPilot();
        $child = $this->childFixture(); $parent = $this->neutralParentFixture($child);
        $owner = $this->representativeUser('patients'); $staff = $this->representativeReviewer($child['clinic']);
        $clinic = $child['clinic']->id; $service = $this->verificationService();
        $id = $this->verifyRepresentative($owner, $staff, $child, $parent);
        $old = $service->submit($owner, $clinic, $parent['evidence']);
        $preview = $service->preview($staff, $clinic, $old['request_id'], $old['code']);
        $doc = DB::table('patient_identity_documents')->where('id', $child['document']);
        $doc->update(['number' => '123459']); $doc->update(['number' => $child['number']]);
        $this->assertDatabaseHas(Verification::ACCOUNTS, ['id' => $id, 'status' => 'revoked', 'revocation_reason' => 'evidence_changed']);
        $this->assertDatabaseHas(Verification::REQUESTS, ['id' => $old['request_id'], 'code_hash' => null]);
        $this->expectRepresentativeStatus(404, fn() => $service->approve($staff, $clinic, $old['request_id'], $old['code'], $preview['version'], $parent['evidence'], true, true));
        $new = $this->verifyRepresentative($owner, $staff, $child, $parent);
        $this->assertNotSame($id, $new);
        $this->assertDatabaseHas(Verification::ACCOUNTS, ['id' => $new, 'status' => 'active']);
        $this->assertDatabaseHas('patients', ['id' => $child['patient'], 'user_id' => null]);
    }

    public function test_neutral_parent_pilot_preserves_local_review_scope_and_staff_hold(): void
    {
        $this->enableNeutralParentPilot();
        $child = $this->childFixture(); $parent = $this->neutralParentFixture($child);
        $owner = $this->representativeUser('patients'); $staff = $this->representativeReviewer($child['clinic']);
        $otherClinic = $this->representativeClinic(); $other = $this->representativeReviewer($otherClinic);
        $platform = $this->representativeUser('admins');
        $clinic = $child['clinic']->id; $service = $this->verificationService();
        $r = $service->submit($owner, $clinic, $parent['evidence']);
        $this->expectRepresentativeStatus(403, fn() => $service->preview($other, $clinic, $r['request_id'], $r['code']));
        $this->expectRepresentativeStatus(403, fn() => $service->preview($platform, $clinic, $r['request_id'], $r['code']));
        $preview = $service->preview($staff, $clinic, $r['request_id'], $r['code']);
        $id = $service->approve($staff, $clinic, $r['request_id'], $r['code'], $preview['version'], $parent['evidence'], true, true);
        $revoke = $service->previewStaffRevocation($staff, $clinic, $child['patient'], $id);
        $service->revokeByStaff($staff, $clinic, $child['patient'], $id, $revoke['version'], 'security', true);
        $new = $service->submit($owner, $clinic, $parent['evidence']);
        $this->expectRepresentativeStatus(404, fn() => $service->preview($staff, $clinic, $new['request_id'], $new['code']));
        $this->assertDatabaseCount(Verification::ACCOUNTS, 1);
        $this->assertDatabaseHas(Verification::ACCOUNTS, ['id' => $id, 'status' => 'revoked', 'revocation_reason' => 'security']);
    }


    private function enableExceptionalRepresentativeReview(): void
    {
        config(['patient_representatives.passport_renewal_enabled'=>true,
            'patient_representatives.hold_review_enabled'=>true]);
    }

    private function replaceRepresentativePassport(array $parent, string $number = '765432'): array
    {
        DB::table('patient_representative_documents')->where('id',$parent['passport'])
            ->update(['number'=>$number,'issued_at'=>'2020-01-01']);
        $parent['evidence']['parent_number'] = $number;
        return $parent;
    }

    private function formerPassportProof(): array
    {
        return ['previous_passport_series'=>'12 34','previous_passport_number'=>'654321','renewal_checked'=>true];
    }

    private function staffHold(User $staff, array $child, int $account, string $reason = 'document_invalid'): void
    {
        $service = $this->verificationService(); $clinic = $child['clinic']->id;
        $preview = $service->previewStaffRevocation($staff,$clinic,$child['patient'],$account);
        $service->revokeByStaff($staff,$clinic,$child['patient'],$account,$preview['version'],$reason,true);
    }

    public function test_passport_renewal_requires_fresh_challenge_independent_review_and_previous_identity(): void
    {
        $this->enableExceptionalRepresentativeReview();
        $child=$this->childFixture(); $parent=$this->parentFixture($child); $clinic=$child['clinic']->id;
        $owner=$this->representativeUser('patients'); $staff=$this->representativeReviewer($child['clinic']);
        $reviewer=$this->representativeReviewer($child['clinic']); $service=$this->verificationService();
        $first=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $new=$this->replaceRepresentativePassport($parent);
        $history=DB::table(Verification::ACCOUNTS)->where('id',$first)->first();
        $this->assertSame('revoked',$history->status);
        $req=$service->submit($owner,$clinic,$new['evidence']);
        $ordinary=$service->preview($reviewer,$clinic,$req['request_id'],$req['code']);
        $this->expectRepresentativeStatus(409,fn()=>$service->approve($reviewer,$clinic,$req['request_id'],$req['code'],$ordinary['version'],$new['evidence'],true,true));
        $this->expectRepresentativeStatus(403,fn()=>$service->preview($staff,$clinic,$req['request_id'],$req['code'],true));
        $preview=$service->preview($reviewer,$clinic,$req['request_id'],$req['code'],true);
        $this->assertSame($first,$preview['exception_review']['renewal_account_id']);
        $this->assertNull($preview['exception_review']['hold_account_id']);
        $this->assertStringNotContainsString('654321',json_encode($preview));
        $this->assertStringNotContainsString($history->identity_digest,json_encode($preview));
        foreach ([[],array_replace($this->formerPassportProof(),['previous_passport_number'=>'999999'])] as $proof) {
            $this->expectRepresentativeStatus(422,fn()=>$service->approve($reviewer,$clinic,$req['request_id'],$req['code'],$preview['version'],$new['evidence'],true,true,null,true,$proof));
        }
        config(['patient_representatives.passport_renewal_enabled'=>false]);
        $this->expectRepresentativeStatus(404,fn()=>$service->approve($reviewer,$clinic,$req['request_id'],$req['code'],$preview['version'],$new['evidence'],true,true,null,true,$this->formerPassportProof()));
        config(['patient_representatives.passport_renewal_enabled'=>true]);
        $id=$service->approve($reviewer,$clinic,$req['request_id'],$req['code'],$preview['version'],$new['evidence'],true,true,null,true,$this->formerPassportProof());
        $this->assertDatabaseHas(Verification::REVIEW_EVENTS,['kind'=>'passport_renewal','previous_account_id'=>$first,'replacement_account_id'=>$id]);
        $this->assertEquals($history,DB::table(Verification::ACCOUNTS)->where('id',$first)->first());
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'active','verified_by_user_id'=>$reviewer->id]);
        $this->assertDatabaseHas('patients',['id'=>$child['patient'],'user_id'=>null]);
    }

    public function test_passport_renewal_revokes_all_other_old_identity_links_and_codes_but_not_other_parents(): void
    {
        $this->enableExceptionalRepresentativeReview();
        $a=$this->childFixture(); $b=$this->childFixture($a['clinic'],'123457'); $clinic=$a['clinic']->id;
        $parentA=$this->parentFixture($a); $parentB=$this->parentFixture($b); $father=$this->parentFixture($a,'father','654322',false);
        $owner=$this->representativeUser('patients'); $other=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($a['clinic']); $reviewer=$this->representativeReviewer($a['clinic']); $service=$this->verificationService();
        $oldA=$this->verifyRepresentative($owner,$staff,$a,$parentA);
        $oldB=$this->verifyRepresentative($owner,$staff,$b,$parentB);
        $fatherId=$this->verifyRepresentative($other,$staff,$a,$father);
        $pendingB=$service->submit($owner,$clinic,$parentB['evidence']);
        $new=$this->replaceRepresentativePassport($parentA);
        $req=$service->submit($owner,$clinic,$new['evidence']);
        $otherPending=$service->submit($owner,$clinic,$new['evidence']);
        $preview=$service->preview($reviewer,$clinic,$req['request_id'],$req['code'],true);
        $newA=$service->approve($reviewer,$clinic,$req['request_id'],$req['code'],$preview['version'],$new['evidence'],true,true,null,true,$this->formerPassportProof());
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$oldA,'status'=>'revoked']);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$oldB,'status'=>'revoked']);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$newA,'status'=>'active']);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$fatherId,'status'=>'active']);
        $this->assertDatabaseHas('patient_representative_evidence_events',['scope_type'=>'user','scope_id'=>$owner->id,'reason_code'=>'identity_renewed']);
        foreach ([$pendingB,$otherPending] as $p) {
            $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$p['request_id'],'status'=>'pending','code_hash'=>null]);
            $this->expectRepresentativeStatus(404,fn()=>$service->preview($reviewer,$clinic,$p['request_id'],$p['code']));
        }
        // Previously verified other child can be approved under the new identity without another rotation.
        $newB=$this->replaceRepresentativePassport($parentB);
        $replacement=$this->verifyRepresentative($owner,$staff,$b,$newB);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$replacement,'status'=>'active']);
        $this->assertDatabaseCount(Verification::REVIEW_EVENTS,1);
        // Changing back to a former passport does not roll back the identity generation.
        $old=$this->replaceRepresentativePassport($new,'654321');
        $req=$service->submit($owner,$clinic,$old['evidence']);
        $ordinary=$service->preview($reviewer,$clinic,$req['request_id'],$req['code']);
        $this->expectRepresentativeStatus(409,fn()=>$service->approve($reviewer,$clinic,$req['request_id'],$req['code'],$ordinary['version'],$old['evidence'],true,true));
        $this->expectRepresentativeStatus(409,fn()=>$service->preview($reviewer,$clinic,$req['request_id'],$req['code'],true));
        $this->assertDatabaseCount(Verification::REVIEW_EVENTS,1);
    }

    public function test_passport_renewal_does_not_allow_name_change_or_different_person_with_known_old_passport(): void
    {
        $this->enableExceptionalRepresentativeReview();
        $child=$this->childFixture(); $parent=$this->parentFixture($child); $clinic=$child['clinic']->id;
        $owner=$this->representativeUser('patients'); $staff=$this->representativeReviewer($child['clinic']);
        $reviewer=$this->representativeReviewer($child['clinic']); $service=$this->verificationService();
        $old=$this->verifyRepresentative($owner,$staff,$child,$parent);
        DB::table('patient_representatives')->where('id',$parent['representative'])->update(['surname'=>'Differentperson']);
        $new=$this->replaceRepresentativePassport($parent);
        $req=$service->submit($owner,$clinic,$new['evidence']);
        $preview=$service->preview($reviewer,$clinic,$req['request_id'],$req['code'],true);
        $this->expectRepresentativeStatus(422,fn()=>$service->approve($reviewer,$clinic,$req['request_id'],$req['code'],$preview['version'],$new['evidence'],true,true,null,true,$this->formerPassportProof()));
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$old,'status'=>'revoked']);
        $this->assertDatabaseCount(Verification::REVIEW_EVENTS,0);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$req['request_id'],'status'=>'pending']);
    }

    public function test_passport_renewal_requires_current_own_chart_and_exact_previously_verified_clinic(): void
    {
        $this->enableExceptionalRepresentativeReview();
        $child=$this->childFixture();$parent=$this->parentFixture($child);$clinic=$child['clinic']->id;
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);$reviewer=$this->representativeReviewer($child['clinic']);
        $service=$this->verificationService();
        $own=DB::table('patients')->insertGetId(['surname'=>'Syntheticparent','name'=>'Parent','birth_at'=>'1985-01-01','gender'=>'F',
            'clinic_id'=>$clinic,'doctor_id'=>$child['doctor']->id,'user_id'=>$owner->id,'created_at'=>now(),'updated_at'=>now()]);
        $ownPassport=DB::table('patient_identity_documents')->insertGetId(['patient_id'=>$own,'document_type'=>'passport_rf',
            'series'=>'1234','number'=>'654321','issued_by'=>'Synthetic authority','issued_at'=>'2010-01-01','is_primary'=>true,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $old=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $new=$this->replaceRepresentativePassport($parent);
        $unmatched=$service->submit($owner,$clinic,$new['evidence']);
        $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$unmatched['request_id'],'patient_id'=>null]);
        DB::table('patient_identity_documents')->where('id',$ownPassport)->update(['number'=>'765432','issued_at'=>'2020-01-01']);
        $foreign=$this->representativeClinic();$otherStaff=$this->representativeReviewer($foreign);
        DB::table('patient_clinics')->insert(['patient_id'=>$child['patient'],'clinic_id'=>$foreign->id,'doctor_id'=>null,
            'is_active'=>true,'is_primary'=>false,'attached_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        $f=$service->submit($owner,$foreign->id,$new['evidence']);
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($otherStaff,$foreign->id,$f['request_id'],$f['code'],true));
        $req=$service->submit($owner,$clinic,$new['evidence']);
        $preview=$service->preview($reviewer,$clinic,$req['request_id'],$req['code'],true);
        $id=$service->approve($reviewer,$clinic,$req['request_id'],$req['code'],$preview['version'],$new['evidence'],true,true,null,true,$this->formerPassportProof());
        $this->assertDatabaseHas(Verification::REVIEW_EVENTS,['kind'=>'passport_renewal','previous_account_id'=>$old,'replacement_account_id'=>$id]);
        $this->assertDatabaseHas('patients',['id'=>$own,'user_id'=>$owner->id]);
        $this->assertDatabaseHas('patients',['id'=>$child['patient'],'user_id'=>null]);
    }

    public function test_staff_hold_release_uses_fresh_http_form_and_preserves_history_and_other_links(): void
    {
        $this->enableExceptionalRepresentativeReview();
        $a=$this->childFixture();$b=$this->childFixture($a['clinic'],'123457');$clinic=$a['clinic']->id;
        $parent=$this->parentFixture($a);$sibling=$this->parentFixture($b);$father=$this->parentFixture($a,'father','654322',false);
        $owner=$this->representativeUser('patients');$other=$this->representativeUser('patients');
        $staff=$this->representativeReviewer($a['clinic']);$reviewer=$this->representativeReviewer($a['clinic']);$service=$this->verificationService();
        $old=$this->verifyRepresentative($owner,$staff,$a,$parent);
        $siblingId=$this->verifyRepresentative($owner,$staff,$b,$sibling);
        $fatherId=$this->verifyRepresentative($other,$staff,$a,$father);
        $oldReq=$service->submit($owner,$clinic,$parent['evidence']);
        $this->staffHold($staff,$a,$old);
        $history=DB::table(Verification::ACCOUNTS)->where('id',$old)->first();
        $fresh=$service->submit($owner,$clinic,$parent['evidence']);
        $otherPending=$service->submit($owner,$clinic,$parent['evidence']);
        $form=['clinic_id'=>$clinic,'request_id'=>$fresh['request_id'],'code'=>$fresh['code']];
        $this->actingAs($reviewer)->post(route('registration.representatives.preview'),$form)->assertNotFound();
        $preview=$this->post(route('registration.representatives.preview'),$form+['exception_review'=>'1'])->assertOk()
            ->assertSee('Дополнительная очная проверка')->assertSee('Недействительные документы')->assertDontSee('654321');
        $this->assertSame($old,$preview->viewData('preview')['exception_review']['hold_account_id']);
        $decision=$form+$parent['evidence']+['version'=>$preview->viewData('preview')['version'],'exception_review'=>'1','identity_checked'=>'1','authority_checked'=>'1'];
        $this->post(route('registration.representatives.approve'),$decision)->assertStatus(422)->assertSessionMissing('_old_input');
        $this->post(route('registration.representatives.approve'),$decision+['hold_checked'=>'1'])->assertRedirect(route('registration.representatives.index',['clinic_id'=>$clinic]));
        $new=(int)DB::table(Verification::ACCOUNTS)->where('request_id',$fresh['request_id'])->value('id');
        $this->assertDatabaseHas(Verification::REVIEW_EVENTS,['kind'=>'hold_release','previous_account_id'=>$old,'replacement_account_id'=>$new]);
        $this->assertEquals($history,DB::table(Verification::ACCOUNTS)->where('id',$old)->first());
        foreach ([$siblingId,$fatherId,$new] as $id) $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'active']);
        foreach ([$oldReq,$otherPending] as $p) $this->assertDatabaseHas(Verification::REQUESTS,['id'=>$p['request_id'],'code_hash'=>null]);
        // Disabling new review decisions does not undo a past release, and old codes never reopen.
        config(['patient_representatives.hold_review_enabled'=>false]);
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($reviewer,$clinic,$oldReq['request_id'],$oldReq['code']));
        $service->revoke($owner,$new);
        $again=$this->verifyRepresentative($owner,$staff,$a,$parent);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$again,'status'=>'active']);
        $this->assertDatabaseCount(Verification::REVIEW_EVENTS,1);
    }

    public function test_staff_hold_release_denies_revoker_wrong_clinic_other_account_platform_and_stale_grant(): void
    {
        $this->enableExceptionalRepresentativeReview();
        $child=$this->childFixture();$parent=$this->parentFixture($child);$clinic=$child['clinic']->id;
        $owner=$this->representativeUser('patients');$other=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);$reviewer=$this->representativeReviewer($child['clinic']);
        $platform=$this->representativeUser('admins');$service=$this->verificationService();
        $old=$this->verifyRepresentative($owner,$staff,$child,$parent);$this->staffHold($staff,$child,$old,'security');
        $req=$service->submit($owner,$clinic,$parent['evidence']);
        $this->expectRepresentativeStatus(403,fn()=>$service->preview($staff,$clinic,$req['request_id'],$req['code'],true));
        $this->expectRepresentativeStatus(403,fn()=>$service->preview($platform,$clinic,$req['request_id'],$req['code'],true));
        $competitor=$service->submit($other,$clinic,$parent['evidence']);
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($reviewer,$clinic,$competitor['request_id'],$competitor['code'],true));
        $foreign=$this->representativeClinic();$foreignStaff=$this->representativeReviewer($foreign);
        DB::table('patient_clinics')->insert(['patient_id'=>$child['patient'],'clinic_id'=>$foreign->id,'doctor_id'=>null,
            'is_active'=>true,'is_primary'=>false,'attached_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        $f=$service->submit($owner,$foreign->id,$parent['evidence']);
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($foreignStaff,$foreign->id,$f['request_id'],$f['code'],true));
        $preview=$service->preview($reviewer,$clinic,$req['request_id'],$req['code'],true);
        $grant=['subject_user_id'=>$reviewer->id,'actor_user_id'=>$platform->id,'clinic_id'=>$clinic,'target'=>'administration','occurred_at'=>now()];
        DB::table('patient_identity_review_grant_events')->insert($grant+['action'=>'revoke','reason_code'=>'security']);
        $this->expectRepresentativeStatus(403,fn()=>$service->approve($reviewer,$clinic,$req['request_id'],$req['code'],$preview['version'],$parent['evidence'],true,true,null,true,['hold_checked'=>true]));
        DB::table('patient_identity_review_grant_events')->insert($grant+['action'=>'grant','reason_code'=>'appointment']);
        $this->expectRepresentativeStatus(409,fn()=>$service->approve($reviewer,$clinic,$req['request_id'],$req['code'],$preview['version'],$parent['evidence'],true,true,null,true,['hold_checked'=>true]));
        $this->assertDatabaseCount(Verification::REVIEW_EVENTS,0);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$old,'status'=>'revoked','revocation_reason'=>'security']);
    }

    public function test_combined_passport_renewal_and_hold_release_requires_both_flags_and_both_attestations(): void
    {
        $this->enableExceptionalRepresentativeReview();
        $child=$this->childFixture();$parent=$this->parentFixture($child);$clinic=$child['clinic']->id;
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);$reviewer=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();
        $old=$this->verifyRepresentative($owner,$staff,$child,$parent);$this->staffHold($staff,$child,$old);
        $new=$this->replaceRepresentativePassport($parent);$req=$service->submit($owner,$clinic,$new['evidence']);
        foreach (['passport_renewal_enabled','hold_review_enabled'] as $flag) {
            config(['patient_representatives.'.$flag=>false]);
            $this->expectRepresentativeStatus(404,fn()=>$service->preview($reviewer,$clinic,$req['request_id'],$req['code'],true));
            config(['patient_representatives.'.$flag=>true]);
        }
        $preview=$service->preview($reviewer,$clinic,$req['request_id'],$req['code'],true);
        $this->assertSame($old,$preview['exception_review']['renewal_account_id']);
        $this->assertSame($old,$preview['exception_review']['hold_account_id']);
        foreach ([$this->formerPassportProof(),['hold_checked'=>true]] as $proof) {
            $this->expectRepresentativeStatus(422,fn()=>$service->approve($reviewer,$clinic,$req['request_id'],$req['code'],$preview['version'],$new['evidence'],true,true,null,true,$proof));
        }
        $id=$service->approve($reviewer,$clinic,$req['request_id'],$req['code'],$preview['version'],$new['evidence'],true,true,null,true,$this->formerPassportProof()+['hold_checked'=>true]);
        foreach (['passport_renewal','hold_release'] as $kind) $this->assertDatabaseHas(Verification::REVIEW_EVENTS,['kind'=>$kind,'previous_account_id'=>$old,'replacement_account_id'=>$id]);
        $this->assertDatabaseCount(Verification::REVIEW_EVENTS,2);
    }

    public function test_review_history_is_append_only_and_a_new_hold_is_not_released_by_old_decision(): void
    {
        $this->enableExceptionalRepresentativeReview();
        $child=$this->childFixture();$parent=$this->parentFixture($child);$clinic=$child['clinic']->id;
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);$reviewer=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();
        $old=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $this->staffHold($staff,$child,$old);
        $req=$service->submit($owner,$clinic,$parent['evidence']);
        $preview=$service->preview($reviewer,$clinic,$req['request_id'],$req['code'],true);
        $id=$service->approve($reviewer,$clinic,$req['request_id'],$req['code'],$preview['version'],$parent['evidence'],true,true,null,true,['hold_checked'=>true]);
        $event=DB::table(Verification::REVIEW_EVENTS)->first();
        $attempts=[
            fn()=>DB::table(Verification::REVIEW_EVENTS)->where('id',$event->id)->delete(),
            fn()=>DB::table(Verification::REVIEW_EVENTS)->where('id',$event->id)->update(['kind'=>'passport_renewal']),
            fn()=>DB::table(Verification::ACCOUNTS)->where('id',$old)->update(['revocation_reason'=>'security']),
            fn()=>DB::table(Verification::ACCOUNTS)->where('id',$id)->update(['identity_digest'=>str_repeat('a',64)]),
            fn()=>DB::table(Verification::REQUESTS)->where('id',$req['request_id'])->update(['status'=>'pending','code_hash'=>hash('sha256',$req['code']),'reviewed_by_user_id'=>null,'decided_at'=>null]),
        ];
        $b=$this->childFixture($child['clinic'],'123457');$sibling=$this->parentFixture($b);
        $idB=$this->verifyRepresentative($owner,$staff,$b,$sibling);
        $attempts[]=fn()=>DB::table(Verification::REVIEW_EVENTS)->insert(['kind'=>'passport_renewal','previous_account_id'=>$old,
            'replacement_account_id'=>$idB,'occurred_at'=>DB::table(Verification::ACCOUNTS)->where('id',$idB)->value('verified_at')]);
        foreach ($attempts as $attempt) {
            try { DB::transaction($attempt); $this->fail('Review history was mutable or forged'); }
            catch (\Illuminate\Database\QueryException $error) { $this->assertSame('23514',(string)$error->getCode()); }
        }
        $this->staffHold($staff,$child,$id,'security');
        $fresh=$service->submit($owner,$clinic,$parent['evidence']);
        $this->expectRepresentativeStatus(404,fn()=>$service->preview($reviewer,$clinic,$fresh['request_id'],$fresh['code']));
        $next=$service->preview($reviewer,$clinic,$fresh['request_id'],$fresh['code'],true);
        $this->assertSame($id,$next['exception_review']['hold_account_id']);
        $this->assertDatabaseCount(Verification::REVIEW_EVENTS,1);
    }

    public function test_revoked_historical_representation_cannot_be_transferred_to_another_account(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);$clinic=$child['clinic']->id;
        $owner=$this->representativeUser('patients');$other=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);$service=$this->verificationService();
        $old=$this->verifyRepresentative($owner,$staff,$child,$parent);$service->revoke($owner,$old);
        $req=$service->submit($other,$clinic,$parent['evidence']);
        $preview=$service->preview($staff,$clinic,$req['request_id'],$req['code']);
        $this->expectRepresentativeStatus(409,fn()=>$service->approve($staff,$clinic,$req['request_id'],$req['code'],$preview['version'],$parent['evidence'],true,true));
        $this->assertDatabaseCount(Verification::ACCOUNTS,1);
    }


    public function test_cabinet_is_separately_disabled_and_contains_no_child_summary_on_verification_index(): void
    {
        $child=$this->childFixture();$parent=$this->parentFixture($child);
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        config(['patient_representatives.cabinet_enabled'=>false]);
        $this->actingAs($owner)->get(route('patients.representatives.index'))->assertOk()
            ->assertDontSee('Открыть кабинет ребёнка')->assertDontSee('Syntheticchild');
        $this->post(route('patients.representatives.cabinet'),['account_id'=>$id])->assertNotFound();
        config(['patient_representatives.cabinet_enabled'=>true]);
        $this->get(route('patients.representatives.index'))->assertOk()->assertSee('Открыть кабинет ребёнка')->assertDontSee('Syntheticchild');
        config(['patient_identity_review.enabled'=>false]);
        $this->post(route('patients.representatives.cabinet'),['account_id'=>$id])->assertNotFound();
        $this->assertDatabaseCount(Verification::CABINET_EVENTS,0);
    }

    public function test_cabinet_shows_only_owned_child_summary_and_records_access_without_switching_patient(): void
    {
        config(['patient_representatives.cabinet_enabled'=>true]);
        $child=$this->childFixture();$parent=$this->parentFixture($child);
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $before=DB::table('patients')->where('id',$child['patient'])->first();
        $page=$this->actingAs($owner)->post(route('patients.representatives.cabinet'),['account_id'=>$id]);
        $page->assertOk()->assertViewIs('registration.representatives.cabinet')->assertSee('Syntheticchild Child')
            ->assertSee($child['birth'])->assertDontSee('654321')->assertDontSee('123456')
            ->assertDontSee('Syntheticparent')->assertHeader('Referrer-Policy','no-referrer')->assertSessionMissing('_old_input');
        $this->assertSame(['account_id','child_name','birth_at','clinic_name','valid_until'],array_keys($page->viewData('summary')));
        $this->assertStringContainsString('no-store',$page->headers->get('Cache-Control'));
        $this->assertDatabaseHas(Verification::CABINET_EVENTS,['account_id'=>$id,'action'=>'identity_summary_opened']);
        $this->assertDatabaseCount(Verification::CABINET_EVENTS,1);
        $this->assertEquals($before,DB::table('patients')->where('id',$child['patient'])->first());
        $this->assertFalse($owner->patient()->exists());
        $this->assertSame($owner->id,auth()->id());
    }

    public function test_cabinet_blocks_foreign_account_platform_staff_and_query_parameters(): void
    {
        config(['patient_representatives.cabinet_enabled'=>true,'app.debug'=>true]);
        $child=$this->childFixture();$parent=$this->parentFixture($child);
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $other=$this->representativeUser('patients');$admin=$this->representativeUser('patients','admins');
        $url=route('patients.representatives.cabinet');
        $this->actingAs($other)->post($url,['account_id'=>$id])->assertNotFound()->assertDontSee('Syntheticchild');
        $this->actingAs($admin)->post($url,['account_id'=>$id])->assertForbidden()->assertDontSee('Syntheticchild');
        $this->actingAs($staff)->post($url,['account_id'=>$id])->assertForbidden()->assertDontSee('Syntheticchild');
        $this->actingAs($owner)->post($url.'?account_id=987654321',['account_id'=>$id])->assertStatus(422)->assertDontSee('987654321');
        $this->assertDatabaseCount(Verification::CABINET_EVENTS,0);
    }

    public function test_cabinet_revocation_and_restoring_document_do_not_resurrect_access(): void
    {
        config(['patient_representatives.cabinet_enabled'=>true]);
        $child=$this->childFixture();$parent=$this->parentFixture($child);
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $this->verificationService()->openCabinet($owner,$id);
        DB::table('patient_representative_documents')->where('id',$parent['passport'])->update(['issued_by'=>'Changed authority']);
        DB::table('patient_representative_documents')->where('id',$parent['passport'])->update(['issued_by'=>'Synthetic authority']);
        $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'revoked']);
        $this->expectRepresentativeStatus(404,fn()=>$this->verificationService()->openCabinet($owner,$id));
        $new=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $this->verificationService()->revoke($owner,$new);
        $this->expectRepresentativeStatus(404,fn()=>$this->verificationService()->openCabinet($owner,$new));
        $this->assertDatabaseCount(Verification::CABINET_EVENTS,1);
    }

    public function test_cabinet_live_scope_rejects_disabled_clinic_and_detachment_with_restoration(): void
    {
        config(['patient_representatives.cabinet_enabled'=>true]);
        $child=$this->childFixture();$parent=$this->parentFixture($child);
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $link=DB::table('patient_clinics')->where('patient_id',$child['patient'])->where('clinic_id',$child['clinic']->id)->first();
        DB::table('patient_clinics')->where('id',$link->id)->update(['is_active'=>false,'detached_at'=>now('UTC')->toIso8601String()]);
        DB::table('patient_clinics')->where('id',$link->id)->update(['is_active'=>true,'detached_at'=>null,'attached_at'=>$link->attached_at]);
        $this->expectRepresentativeStatus(404,fn()=>$this->verificationService()->openCabinet($owner,$id));
        $this->assertDatabaseCount(Verification::CABINET_EVENTS,0);
        $new=$this->verifyRepresentative($owner,$staff,$child,$parent);
        // Soft deletion is a live clinic gate, independent of status values.
        DB::table('clinics')->where('id',$child['clinic']->id)->update(['deleted_at'=>now('UTC')->toIso8601String()]);
        $this->actingAs($owner)->post(route('patients.representatives.cabinet'),['account_id'=>$new])->assertNotFound();
        $this->assertDatabaseCount(Verification::CABINET_EVENTS,0);
    }

    public function test_cabinet_age_boundary_is_independent_of_representation_expiry(): void
    {
        config(['patient_representatives.cabinet_enabled'=>true]);
        $clock=now('UTC')->startOfSecond();
        $child=$this->childFixture(null,'123456',$clock->copy()->subYears(14)->addDay()->toDateString());
        $parent=$this->parentFixture($child);$owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $this->verificationService()->openCabinet($owner,$id);
        $this->travelTo($clock->copy()->addDays(2));
        try {
            $this->expectRepresentativeStatus(404,fn()=>$this->verificationService()->openCabinet($owner,$id));
            $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'active']);
            $this->assertDatabaseCount(Verification::CABINET_EVENTS,1);
        } finally { $this->travelBack(); }
    }

    public function test_cabinet_live_validation_blocks_duplicate_birth_certificate_and_separate_child_account(): void
    {
        config(['patient_representatives.cabinet_enabled'=>true]);
        $child=$this->childFixture();$parent=$this->parentFixture($child);
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $this->childFixture($child['clinic'],$child['number'],$child['birth']);
        $this->expectRepresentativeStatus(404,fn()=>$this->verificationService()->openCabinet($owner,$id));
        $other=$this->childFixture($child['clinic'],'123458');$rep=$this->parentFixture($other);
        $otherUser=$this->representativeUser('patients');
        // Existing separate child ownership is deliberately unsupported by this pilot.
        DB::table('patients')->where('id',$other['patient'])->update(['user_id'=>$otherUser->id]);
        $owned=$this->verifyRepresentative($owner,$staff,$other,$rep);
        $this->expectRepresentativeStatus(404,fn()=>$this->verificationService()->openCabinet($owner,$owned));
        $this->assertDatabaseCount(Verification::CABINET_EVENTS,0);
    }

    public function test_cabinet_guardianship_and_neutral_parent_flags_are_checked_on_every_read(): void
    {
        config(['patient_representatives.cabinet_enabled'=>true,'patient_representatives.guardianship_enabled'=>true,
            'patient_representatives.adoption_enabled'=>true]);
        $child=$this->childFixture();$other=$this->childFixture($child['clinic'],'123457');
        $rep=$this->guardianshipFixture($child);$parent=$this->parentFixture($other,'adoptive_parent');
        $parent['evidence']['relationship']='parent';
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);
        $guardian=$this->approveGuardianship($owner,$staff,$child,$rep);
        $adoptive=$this->verifyRepresentative($owner,$staff,$other,$parent);
        $this->verificationService()->openCabinet($owner,$guardian);
        $this->actingAs($owner)->post(route('patients.representatives.cabinet'),['account_id'=>$adoptive])->assertOk()->assertDontSee('adoptive_parent')->assertDontSee('усынов');
        config(['patient_representatives.guardianship_enabled'=>false,'patient_representatives.adoption_enabled'=>false]);
        $this->expectRepresentativeStatus(404,fn()=>$this->verificationService()->openCabinet($owner,$guardian));
        $this->expectRepresentativeStatus(404,fn()=>$this->verificationService()->openCabinet($owner,$adoptive));
        $this->assertDatabaseCount(Verification::CABINET_EVENTS,2);
    }

    public function test_cabinet_audit_is_append_only_and_cannot_be_added_for_revoked_account(): void
    {
        config(['patient_representatives.cabinet_enabled'=>true]);
        $child=$this->childFixture();$parent=$this->parentFixture($child);
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $this->verificationService()->openCabinet($owner,$id);
        $event=DB::table(Verification::CABINET_EVENTS)->first();
        $this->verificationService()->revoke($owner,$id);
        foreach ([fn()=>DB::table(Verification::CABINET_EVENTS)->where('id',$event->id)->delete(),
            fn()=>DB::table(Verification::CABINET_EVENTS)->where('id',$event->id)->update(['occurred_at'=>$event->occurred_at]),
            fn()=>DB::table(Verification::CABINET_EVENTS)->insert(['account_id'=>$id,'action'=>'identity_summary_opened','occurred_at'=>$event->occurred_at])
        ] as $attempt) {
            try { DB::transaction($attempt); $this->fail('Cabinet audit accepted invalid mutation'); }
            catch (\Illuminate\Database\QueryException $error) { $this->assertSame('23514',(string)$error->getCode()); }
        }
        $this->assertDatabaseCount(Verification::CABINET_EVENTS,1);
    }


    public function test_cabinet_keeps_sibling_summaries_and_own_patient_context_separate(): void
    {
        config(['patient_representatives.cabinet_enabled'=>true]);
        $a=$this->childFixture();$b=$this->childFixture($a['clinic'],'123457');
        DB::table('patients')->where('id',$b['patient'])->update(['name'=>'SecondChild']);
        $parentA=$this->parentFixture($a);$parentB=$this->parentFixture($b);
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($a['clinic']);
        $adult=DB::table('patients')->insertGetId(['surname'=>'Syntheticparent','name'=>'Parent','birth_at'=>'1985-01-01','gender'=>'F',
            'clinic_id'=>$a['clinic']->id,'doctor_id'=>$a['doctor']->id,'user_id'=>$owner->id,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('patient_identity_documents')->insert(['patient_id'=>$adult,'document_type'=>'passport_rf',
            'series'=>'1234','number'=>'654321','issued_by'=>'Synthetic authority','issued_at'=>'2010-01-01',
            'is_primary'=>true,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $idA=$this->verifyRepresentative($owner,$staff,$a,$parentA);$idB=$this->verifyRepresentative($owner,$staff,$b,$parentB);
        $this->assertSame('Syntheticchild Child',$this->verificationService()->openCabinet($owner,$idA)['child_name']);
        $this->assertSame('Syntheticchild SecondChild',$this->verificationService()->openCabinet($owner,$idB)['child_name']);
        $this->verificationService()->revoke($owner,$idA);
        $this->expectRepresentativeStatus(404,fn()=>$this->verificationService()->openCabinet($owner,$idA));
        $this->assertSame('Syntheticchild SecondChild',$this->verificationService()->openCabinet($owner,$idB)['child_name']);
        $this->assertSame($adult,(int)$owner->patient()->firstOrFail()->id);
        $this->assertDatabaseCount(Verification::CABINET_EVENTS,3);
    }

    public function test_cabinet_checks_expiry_before_read_without_rewriting_history(): void
    {
        config(['patient_representatives.cabinet_enabled'=>true]);
        $child=$this->childFixture();$parent=$this->parentFixture($child);
        $owner=$this->representativeUser('patients');$staff=$this->representativeReviewer($child['clinic']);
        $id=$this->verifyRepresentative($owner,$staff,$child,$parent);
        $until=DB::table(Verification::ACCOUNTS)->where('id',$id)->value('valid_until');
        $this->travelTo(\Carbon\CarbonImmutable::parse($until)->addSecond());
        try {
            $this->expectRepresentativeStatus(404,fn()=>$this->verificationService()->openCabinet($owner,$id));
            $this->assertDatabaseHas(Verification::ACCOUNTS,['id'=>$id,'status'=>'active','expired_at'=>null]);
            $this->assertDatabaseCount(Verification::CABINET_EVENTS,0);
        } finally { $this->travelBack(); }
    }

}
