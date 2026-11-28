<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Epicrisis;
use App\Models\MedicineDocument;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class LegacyClinicalWriteBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $name): array
    {
        $clinic = Clinic::query()->create(['name' => $name, 'address' => 'Тестовый адрес',
            'clinic_type' => 'outpatient', 'registration_status' => 'active', 'timezone' => 'Asia/Tomsk']);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('doctors', 'web'));
        foreach (['doctor_document_upload', 'create-epicrisis'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $doctor = Doctor::factory()->create(['user_id' => $user->id, 'clinic_id' => $clinic->id]);
        $id = DB::table('patients')->insertGetId(['surname' => 'Тестовый', 'name' => 'Пациент',
            'birth_at' => '1990-01-01', 'clinic_id' => $clinic->id, 'doctor_id' => $doctor->id,
            'created_at' => now(), 'updated_at' => now()]);
        return [$user, $doctor, $clinic, Patient::query()->findOrFail($id)];
    }

    public function test_all_five_creation_routes_deny_foreign_patient_before_writing(): void
    {
        [$user] = $this->fixture('А'); [, , , $patient] = $this->fixture('Б');
        $this->actingAs($user);
        foreach (['anamneses.store','documents.upload','epicrisis.store','researches.store','instrumentals.store'] as $route) {
            $this->postJson(route('doctors.patients.'.$route, $patient->id), [])->assertNotFound();
        }
        foreach (['anamneses','medicine_documents','epicrises','lab_researches','instrumental_researches'] as $table) {
            $this->assertDatabaseMissing($table, ['patient_id' => $patient->id]);
        }
    }

    public function test_upload_rejects_conflicting_form_ids(): void
    {
        Storage::fake();
        [$user, $doctor, $clinic, $patient] = $this->fixture('А'); [, $otherDoctor, $otherClinic, $otherPatient] = $this->fixture('Б');
        $this->actingAs($user);
        foreach ([['doctor_id' => $otherDoctor->id], ['patient_id' => $otherPatient->id], ['clinic_id' => $otherClinic->id]] as $body) {
            $this->postJson(route('doctors.patients.documents.upload', $patient->id), $body)->assertForbidden();
        }
        $this->assertDatabaseMissing('medicine_documents', ['patient_id' => $patient->id]);
        $this->assertSame([], Storage::allFiles('private/documents'));
    }

    public function test_upload_uses_authenticated_author_and_captures_origin(): void
    {
        Storage::fake();
        [$user, $doctor, $clinic, $patient] = $this->fixture('А');
        $this->actingAs($user)->post(route('doctors.patients.documents.upload', $patient->id), [
            'name' => 'Тестовый документ', 'medical_file' => '1',
            'document_upload' => UploadedFile::fake()->createWithContent('test.txt', 'test document content'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $document = MedicineDocument::query()->where('patient_id', $patient->id)->sole();
        $this->assertSame((int) $doctor->id, (int) $document->doctor_id);
        $this->assertSame((int) $user->id, (int) $document->uploaded_by_user_id);
        Storage::assertExists($document->storage_path);
        $this->assertDatabaseHas('clinical_record_origins', ['record_type' => MedicineDocument::class,
            'record_id' => $document->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id, 'user_id' => $user->id, 'source' => 'created']);
    }

    public function test_epicrisis_captures_origin_and_rejects_invalid_diagnosis(): void
    {
        [$user, $doctor, $clinic, $patient] = $this->fixture('А');
        $this->actingAs($user);
        $url = route('doctors.patients.epicrisis.store', $patient->id);
        $this->postJson($url, ['text' => 'Тест', 'diagnose_id' => 0, 'created_at' => today()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('diagnose_id');
        $diagnose = \App\Models\Diagnose::query()->firstOrCreate(['code' => 'F99'], ['title' => 'Тестовый диагноз']);
        $this->post($url, ['text' => 'Тестовый эпикриз', 'diagnose_id' => $diagnose->id, 'created_at' => today()->toDateString()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $record = Epicrisis::query()->where('patient_id', $patient->id)->sole();
        $this->assertDatabaseHas('clinical_record_origins', ['record_type' => Epicrisis::class,
            'record_id' => $record->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id, 'user_id' => $user->id, 'source' => 'created']);
    }

    public function test_suspended_membership_blocks_creation(): void
    {
        [$user, $doctor, $clinic, $patient] = $this->fixture('А');
        DB::table('clinic_doctors')->insert(['clinic_id' => $clinic->id, 'doctor_id' => $doctor->id,
            'status' => 'suspended', 'is_primary' => false, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($user)->postJson(route('doctors.patients.epicrisis.store', $patient->id), [])->assertForbidden();
        $this->assertDatabaseMissing('epicrises', ['patient_id' => $patient->id]);
    }

    private function holdEvent(string $type,int $id,string $decision='hold',string $table='registration_clinical_hold_events'): void
    {
        DB::table($table)->insert(['target_type'=>$type,'target_id'=>$id,
            'actor_user_id'=>User::factory()->create()->id,'decision'=>$decision,
            'encrypted_reference'=>\Illuminate\Support\Facades\Crypt::encryptString('Тестовый акт'),
            'subject_fingerprint'=>str_repeat('a',64),'decided_at'=>now()]);
    }

    public function test_clinical_hold_blocks_all_six_legacy_creation_routes_even_with_management_disabled(): void
    {
        config(['registration_registry.clinical_hold_management_enabled'=>false,
            'registration_registry.booking_eligibility_required'=>false]);
        [$user,$doctor,,$patient]=$this->fixture('А');
        $this->holdEvent('doctor',(int)$doctor->id);
        Storage::fake();
        $this->actingAs($user);
        foreach (['anamneses.store','documents.upload','medication-assignments.store','epicrisis.store','researches.store','instrumentals.store'] as $route) {
            $this->postJson(route('doctors.patients.'.$route,$patient->id),[])->assertForbidden();
        }
        foreach (['anamneses','medicine_documents','patient_medication_assignments','epicrises','lab_researches','instrumental_researches','clinical_record_origins'] as $table) {
            $this->assertDatabaseMissing($table,['patient_id'=>$patient->id]);
        }
        $this->assertSame([],Storage::allFiles('private/documents'));
    }

    public function test_organization_hold_is_scoped_and_booking_only_hold_does_not_block_medical_creation(): void
    {
        [$user,$doctor,$clinic,$patient]=$this->fixture('А');
        [$other,$otherDoctor,,$otherPatient]=$this->fixture('Б');
        $organization=\App\Models\MedicalOrganization::query()->create([
            'organization_type'=>'legal_entity','name'=>'Тестовая организация','status'=>'active']);
        DB::table('clinics')->where('id',$clinic->id)->update(['medical_organization_id'=>$organization->id]);
        $this->holdEvent('organization',(int)$organization->id);
        $diagnose=\App\Models\Diagnose::query()->firstOrCreate(['code'=>'F99'],['title'=>'Тестовый диагноз']);
        $input=['text'=>'Тестовый эпикриз','diagnose_id'=>$diagnose->id,'created_at'=>today()->toDateString()];
        $url=route('doctors.patients.epicrisis.store',$patient->id);
        $this->actingAs($user)->postJson($url,$input)->assertForbidden();
        $this->assertDatabaseMissing('epicrises',['patient_id'=>$patient->id]);
        $this->actingAs($other)->post(route('doctors.patients.epicrisis.store',$otherPatient->id),$input)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('epicrises',['patient_id'=>$otherPatient->id]);
        $this->holdEvent('organization',(int)$organization->id,'release');
        $this->holdEvent('doctor',(int)$doctor->id,'hold','registration_booking_hold_events');
        $this->actingAs($user)->post($url,$input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('epicrises',['patient_id'=>$patient->id]);
    }

    public function test_legacy_private_doctor_hold_does_not_block_other_private_doctor(): void
    {
        DB::table('clinics')->updateOrInsert(['id'=>0],['name'=>'Частная практика','address'=>'Системный контекст',
            'clinic_type'=>'outpatient','registration_status'=>'active','system_code'=>'private_practice',
            'medical_organization_id'=>null,'created_at'=>now(),'updated_at'=>now()]);
        [$u1,$d1,,$p1]=$this->fixture('А'); [$u2,$d2,,$p2]=$this->fixture('Б');
        DB::table('doctors')->whereIn('id',[$d1->id,$d2->id])->update(['clinic_id'=>0]);
        DB::table('patients')->whereIn('id',[$p1->id,$p2->id])->update(['clinic_id'=>0]);
        $this->holdEvent('doctor',(int)$d1->id);
        $diagnose=\App\Models\Diagnose::query()->firstOrCreate(['code'=>'F99'],['title'=>'Тестовый диагноз']);
        $input=['text'=>'Тестовый эпикриз','diagnose_id'=>$diagnose->id,'created_at'=>today()->toDateString()];
        $this->actingAs($u1)->postJson(route('doctors.patients.epicrisis.store',$p1->id),$input)->assertForbidden();
        $this->actingAs($u2)->post(route('doctors.patients.epicrisis.store',$p2->id),$input)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('epicrises',['patient_id'=>$p1->id]);
        $this->assertDatabaseHas('epicrises',['patient_id'=>$p2->id]);
    }
}
