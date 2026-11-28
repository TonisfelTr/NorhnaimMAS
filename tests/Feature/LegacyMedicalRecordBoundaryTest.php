<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\LabResearch;
use App\Models\MedicalPrescription;
use App\Models\MedicineDocument;
use App\Models\Patient;
use App\Models\User;
use App\Support\LegacyMedicalRecordAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class LegacyMedicalRecordBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function clinic(string $name): Clinic
    {
        return Clinic::query()->create(['name'=>$name,'address'=>'Тестовый адрес','clinic_type'=>'outpatient',
            'registration_status'=>'active','timezone'=>'Asia/Tomsk']);
    }

    private function doctor(Clinic $clinic): array
    {
        $user=User::factory()->create();
        $user->assignRole(Role::findOrCreate('doctors','web'));
        return [$user,Doctor::factory()->create(['user_id'=>$user->id,'clinic_id'=>$clinic->id])];
    }

    private function patient(Doctor $doctor): Patient
    {
        $id=DB::table('patients')->insertGetId(['surname'=>'Тестовый','name'=>'Пациент',
            'birth_at'=>'1990-01-01','clinic_id'=>$doctor->clinic_id,'doctor_id'=>$doctor->id,
            'created_at'=>now(),'updated_at'=>now()]);
        return Patient::query()->findOrFail($id);
    }

    private function origin(string $type, int $id, Patient $patient, Doctor $doctor, int $clinicId, string $source='created'): void
    {
        DB::table('clinical_record_origins')->updateOrInsert(['record_type'=>$type,'record_id'=>$id], [
            'patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'clinic_id'=>$clinicId,'user_id'=>$doctor->user_id,
            'source'=>$source,'captured_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
    }

    private function document(Patient $patient, Doctor $doctor, string $name): int
    {
        return DB::table('medicine_documents')->insertGetId(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,
            'name'=>$name,'storage_path'=>'private/documents/'.$name.'.txt','medical_file'=>true,
            'source'=>'clinic','created_at'=>now(),'updated_at'=>now()]);
    }

    private function lab(Patient $patient, Doctor $doctor): int
    {
        return DB::table('lab_researches')->insertGetId(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,
            'research_date'=>today()->toDateString(),'planned_at'=>today()->toDateString(),
            'status'=>'ready','priority'=>'normal','parameters'=>'[]','sample_type'=>'кровь','created_at'=>now(),'updated_at'=>now()]);
    }

    public function test_direct_document_download_checks_historical_scope_and_patient(): void
    {
        Storage::fake();
        $a=$this->clinic('А'); $b=$this->clinic('Б'); [$u,$d]=$this->doctor($a); [, $other]=$this->doctor($b);
        $p=$this->patient($d); $different=$this->patient($d);
        $own=$this->document($p,$other,'allowed'); $foreign=$this->document($p,$d,'foreign');
        $registered=$this->document($p,$d,'registered'); $unknown=$this->document($p,$d,'unknown');
        $this->origin(MedicineDocument::class,$own,$p,$other,$a->id);
        $this->origin(MedicineDocument::class,$foreign,$p,$d,$b->id);
        $this->origin(MedicineDocument::class,$registered,$p,$d,$a->id,'registered_context');
        Storage::put('private/documents/allowed.txt','fixture');
        $this->actingAs($u)->get(route('doctors.patients.documents.download',[$p->id,$own]))->assertOk()->assertDownload();
        foreach ([$foreign,$registered,$unknown] as $id) {
            $this->get(route('doctors.patients.documents.download',[$p->id,$id]))->assertNotFound();
            $this->get(route('doctors.patients.documents.preview',[$p->id,$id]))->assertNotFound();
        }
        $this->get(route('doctors.patients.documents.download',[$different->id,$own]))->assertNotFound();
    }

    public function test_document_delete_requires_author_and_captured_clinic(): void
    {
        $a=$this->clinic('А'); $b=$this->clinic('Б'); [$u,$d]=$this->doctor($a); [, $colleague]=$this->doctor($a);
        $p=$this->patient($d); $own=$this->document($p,$d,'own'); $foreign=$this->document($p,$d,'foreign'); $team=$this->document($p,$colleague,'team');
        $this->origin(MedicineDocument::class,$own,$p,$d,$a->id);
        $this->origin(MedicineDocument::class,$foreign,$p,$d,$b->id);
        $this->origin(MedicineDocument::class,$team,$p,$colleague,$a->id);
        $this->actingAs($u)->post(route('doctors.patients.documents.delete',[$p->id,$foreign]))->assertNotFound();
        $this->post(route('doctors.patients.documents.delete',[$p->id,$team]))->assertForbidden();
        $this->assertDatabaseHas('medicine_documents',['id'=>$foreign,'deleted_at'=>null]);
        $this->assertDatabaseHas('medicine_documents',['id'=>$team,'deleted_at'=>null]);
        $this->post(route('doctors.patients.documents.delete',[$p->id,$own]))->assertRedirect();
        $this->assertSoftDeleted('medicine_documents',['id'=>$own]);
    }

    public function test_lab_direct_routes_block_other_clinic_and_registered_origin(): void
    {
        $a=$this->clinic('А'); $b=$this->clinic('Б'); [$u,$d]=$this->doctor($a);
        $p=$this->patient($d); $different=$this->patient($d);
        $own=$this->lab($p,$d); $foreign=$this->lab($p,$d); $registered=$this->lab($p,$d);
        $this->origin(LabResearch::class,$own,$p,$d,$a->id);
        $this->origin(LabResearch::class,$foreign,$p,$d,$b->id);
        $this->origin(LabResearch::class,$registered,$p,$d,$a->id,'registered_context');
        $this->actingAs($u)->postJson(route('doctors.patients.researches.show',$own))->assertOk()->assertJsonPath('marked_now',true);
        foreach ([$foreign,$registered] as $id) {
            $this->postJson(route('doctors.patients.researches.show',$id))->assertNotFound();
            $this->postJson(route('doctors.patients.researches.delete',$id))->assertNotFound();
            $this->getJson(route('doctors.patients.researches.print',['labResearch'=>$id,'patient'=>$p->id]))->assertNotFound();
            $this->assertDatabaseHas('lab_researches',['id'=>$id,'result_showed_at'=>null]);
        }
        $this->postJson(route('doctors.patients.researches.update',['patient'=>$different->id,'labResearch'=>$own]),['params'=>[]])->assertNotFound();
    }

    public function test_lab_with_inconsistent_child_is_not_printed_or_deleted(): void
    {
        $a=$this->clinic('А'); [$u,$d]=$this->doctor($a); $p=$this->patient($d); $different=$this->patient($d);
        $id=$this->lab($p,$d); $this->origin(LabResearch::class,$id,$p,$d,$a->id);
        $parameter=DB::table('lab_parameters')->insertGetId(['name'=>'Тестовый показатель','unit'=>'ед.','data_type'=>'text','sample_type'=>'кровь','group'=>'Тест','created_at'=>now(),'updated_at'=>now()]);
        DB::table('lab_research_results')->insert(['lab_research_id'=>$id,'patient_id'=>$different->id,'lab_parameter_id'=>$parameter,'value'=>'Чужой результат','created_at'=>now(),'updated_at'=>now()]);
        $this->actingAs($u)->getJson(route('doctors.patients.researches.print',['labResearch'=>$id,'patient'=>$p->id]))->assertStatus(409);
        $this->postJson(route('doctors.patients.researches.delete',$id))->assertStatus(409);
        $this->assertDatabaseHas('lab_research_results',['lab_research_id'=>$id,'patient_id'=>$different->id]);
    }

    public function test_historical_print_clinic_is_not_current_doctor_workplace(): void
    {
        $a=$this->clinic('А'); $b=$this->clinic('Б'); [, $d]=$this->doctor($b); $p=$this->patient($d);
        $id=$this->lab($p,$d);$this->origin(LabResearch::class,$id,$p,$d,$a->id);
        $this->assertSame((int)$a->id,(int)app(LegacyMedicalRecordAccess::class)->historicalLabClinic(LabResearch::findOrFail($id))->id);
    }

    public function test_saving_historical_prescription_does_not_infer_current_clinic(): void
    {
        $a=$this->clinic('А'); [, $d]=$this->doctor($a); $p=$this->patient($d);
        $rx=MedicalPrescription::query()->create(['doctor_id'=>$d->id,'clinic_id'=>$a->id,
            'patient_id'=>$p->id,'doctor_name'=>'Тестовый врач','patient_name'=>'Тестовый пациент',
            'generic_name'=>'Fixture','drug_form'=>'Таблетки','dosage'=>'1','quantity'=>1,'standards'=>1,
            'usage_instructions'=>'Тестовая запись','prescription_form'=>'№ 107-1/у','issued_at'=>today()->toDateString(),
            'validity_period'=>'30','birth_at'=>'1990-01-01','is_strict'=>false]);
        DB::table('medical_prescriptions')->where('id',$rx->id)->update(['clinic_id'=>null]);
        $rx->refresh(); $rx->update(['quantity'=>2]);
        $this->assertDatabaseHas('medical_prescriptions',['id'=>$rx->id,'clinic_id'=>null,'quantity'=>2]);
    }

    public function test_clinical_hold_blocks_legacy_author_mutation_but_preserves_read_scope(): void
    {
        Storage::fake();
        $clinic=$this->clinic('А'); [$user,$doctor]=$this->doctor($clinic);
        $patient=$this->patient($doctor);
        $document=$this->document($patient,$doctor,'held');
        $lab=$this->lab($patient,$doctor);
        $this->origin(MedicineDocument::class,$document,$patient,$doctor,$clinic->id);
        $this->origin(LabResearch::class,$lab,$patient,$doctor,$clinic->id);
        Storage::put('private/documents/held.txt','fixture');
        config(['registration_registry.clinical_hold_management_enabled'=>false]);
        DB::table('registration_clinical_hold_events')->insert([
            'target_type'=>'doctor','target_id'=>$doctor->id,'actor_user_id'=>User::factory()->create()->id,
            'decision'=>'hold','encrypted_reference'=>\Illuminate\Support\Facades\Crypt::encryptString('Тестовый акт'),
            'subject_fingerprint'=>str_repeat('a',64),'decided_at'=>now()]);
        $this->actingAs($user)->get(route('doctors.patients.documents.download',[$patient->id,$document]))
            ->assertOk()->assertDownload();
        $this->postJson(route('doctors.patients.documents.delete',[$patient->id,$document]))->assertForbidden();
        $this->postJson(route('doctors.patients.researches.delete',$lab))->assertForbidden();
        $this->postJson(route('doctors.patients.researches.show',$lab))->assertOk()->assertJsonPath('marked_now',true);
        $this->assertDatabaseHas('medicine_documents',['id'=>$document,'deleted_at'=>null]);
        $this->assertDatabaseHas('lab_researches',['id'=>$lab]);
        Storage::assertExists('private/documents/held.txt');
    }
}
