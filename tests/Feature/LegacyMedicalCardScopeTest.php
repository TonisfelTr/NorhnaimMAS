<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Anamnesis;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\MedicalPrescription;
use App\Models\Patient;
use App\Models\User;
use App\Support\LegacyMedicalCardScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class LegacyMedicalCardScopeTest extends TestCase
{
    use RefreshDatabase;

    private function clinic(string $name): Clinic
    {
        return Clinic::query()->create(['name'=>$name,'address'=>'Тестовый адрес',
            'clinic_type'=>'outpatient','registration_status'=>'active','timezone'=>'Asia/Tomsk']);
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

    private function anamnesis(Patient $p, Doctor $d): int
    {
        $diagnose = \App\Models\Diagnose::query()->firstOrCreate(
            ['code' => 'F99'],
            ['title' => 'Тестовый диагноз']
        );

        return DB::table('anamneses')->insertGetId(['patient_id'=>$p->id,'doctor_id'=>$d->id,
            'diagnose_id' => $diagnose->id,
            'title'=>'Тест','text'=>'Тест','category'=>1,'source'=>'manual','is_current'=>false,
            'created_at'=>now(),'updated_at'=>now()]);
    }

    private function origin(string $type, int $id, Patient $p, Doctor $d, ?int $clinicId, string $source='created'): void
    {
        DB::table('clinical_record_origins')->updateOrInsert(['record_type'=>$type,'record_id'=>$id], [
            'patient_id'=>$p->id,'doctor_id'=>$d->id,'clinic_id'=>$clinicId,'user_id'=>$d->user_id,
            'source'=>$source,'captured_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
    }

    private function prescription(Patient $p, Doctor $d, ?int $cid): int
    {
        $rx=MedicalPrescription::query()->create(['doctor_id'=>$d->id,'clinic_id'=>$cid,
            'patient_id'=>$p->id,'doctor_name'=>'Тестовый врач','patient_name'=>'Тестовый пациент',
            'generic_name'=>'Fixture','drug_form'=>'Таблетки','dosage'=>'1','quantity'=>1,'standards'=>1,
            'usage_instructions'=>'Тестовая запись','prescription_form'=>'№ 107-1/у',
            'issued_at'=>today()->toDateString(),'validity_period'=>'30','birth_at'=>'1990-01-01','is_strict'=>false]);
        // Preserve the intended historical fixture, bypassing the saving hook.
        DB::table('medical_prescriptions')->where('id', $rx->id)
            ->update(['clinic_id' => $cid]);
        $this->assertSame($cid, DB::table('medical_prescriptions')
            ->where('id', $rx->id)->value('clinic_id'));

        DB::table('clinical_record_origins')->where('record_type',MedicalPrescription::class)->where('record_id',$rx->id)->delete();
        return (int)$rx->id;
    }

    public function test_anamnesis_requires_matching_historical_clinic_not_current_author_workplace(): void
    {
        $a=$this->clinic('А'); $b=$this->clinic('Б'); [$u,$d]=$this->doctor($a);
        $p=$this->patient($d); [, $other]=$this->doctor($b);
        $own=$this->anamnesis($p,$d); $old=$this->anamnesis($p,$d); $unknown=$this->anamnesis($p,$d);
        $team=$this->anamnesis($p,$other);
        $this->origin(Anamnesis::class,$own,$p,$d,$a->id);
        $this->origin(Anamnesis::class,$old,$p,$d,$b->id);
        // Colleague has since moved to B; historical origin, not current employment, is authoritative here.
        $this->origin(Anamnesis::class,$team,$p,$other,$a->id);
        $scope=new LegacyMedicalCardScope($u,$p);
        $this->assertSame([$own,$team],$scope->apply($p->anamneses()->getQuery())->reorder('id')->pluck('id')->map(fn($v)=>(int)$v)->all());
    }

    public function test_registered_records_and_conflicting_origins_do_not_appear_even_in_same_clinic(): void
    {
        $a=$this->clinic('А'); $b=$this->clinic('Б'); [$u,$d]=$this->doctor($a); $p=$this->patient($d);
        $legacy=$this->prescription($p,$d,$a->id); $foreign=$this->prescription($p,$d,$b->id);
        $registered=$this->prescription($p,$d,$a->id); $conflict=$this->prescription($p,$d,$a->id);
        $null=$this->prescription($p,$d,null);
        $this->origin(MedicalPrescription::class,$registered,$p,$d,$a->id,'registered_context');
        $this->origin(MedicalPrescription::class,$conflict,$p,$d,$b->id);
        $scope=new LegacyMedicalCardScope($u,$p);
        $this->assertSame([$legacy],$scope->apply($p->prescriptions()->getQuery())->pluck('id')->map(fn($v)=>(int)$v)->all());
        $this->assertSame(1,$scope->apply($p->prescriptions()->getQuery())->count());
    }

    public function test_private_context_never_exposes_another_private_doctors_prescription(): void
    {
        DB::table('clinics')->updateOrInsert(['id'=>0], [
            'name'=>'Частная практика','address'=>'Системный контекст','clinic_type'=>'outpatient',
            'registration_status'=>'active','system_code'=>'private_practice','medical_organization_id'=>null,
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $private=Clinic::query()->findOrFail(0); [$u,$d]=$this->doctor($private); [, $other]=$this->doctor($private);
        $p=$this->patient($d);
        $own=$this->prescription($p,$d,0); $foreign=$this->prescription($p,$other,0); $unknown=$this->prescription($p,$d,null);
        $scope=new LegacyMedicalCardScope($u,$p);
        $this->assertSame([$own],$scope->apply($p->prescriptions()->getQuery())->pluck('id')->map(fn($v)=>(int)$v)->all());
    }

    public function test_inconsistent_patient_or_author_provenance_is_not_used(): void
    {
        $a=$this->clinic('А'); [$u,$d]=$this->doctor($a); [, $other]=$this->doctor($a);
        $p=$this->patient($d); $p2=$this->patient($other);
        $wrongPatient=$this->anamnesis($p,$d); $wrongDoctor=$this->anamnesis($p,$d);
        $this->origin(Anamnesis::class,$wrongPatient,$p2,$d,$a->id);
        $this->origin(Anamnesis::class,$wrongDoctor,$p,$other,$a->id);
        $scope=new LegacyMedicalCardScope($u,$p);
        $this->assertSame(0,$scope->apply($p->anamneses()->getQuery())->count());
    }
}
