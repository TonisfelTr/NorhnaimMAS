<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Doctor;
use App\Models\MedicalOrganization;
use App\Models\MedicalOrganizationLicense;
use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Recheck one existing active license, without changing its identity, scope or operational grants. */
final class RegistrationLicenseRenewal
{
    public const TARGET = 'license_profile';

    public function __construct(private readonly RegistrationRegistryReview $registry) {}

    public function available(): bool
    {
        return (bool) config('registration_registry.enabled')
            && (bool) config('registration_registry.monitoring_enabled')
            && (bool) config('registration_registry.license_renewal_enabled')
            && Schema::hasTable(RegistrationRegistryReview::TABLE);
    }

    public function authorize(User $actor): void
    {
        $this->registry->authorize($actor);
        abort_unless($this->available(),503,'Актуализация лицензии пока не подключена.');
    }

    private function checks(int $id)
    {
        return DB::table(RegistrationRegistryReview::TABLE)->where('target_type',self::TARGET)
            ->where('target_id',$id)->where('source','license');
    }

    private function hmac(array $payload): string
    {
        return hash_hmac('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),app('encrypter')->getKey());
    }

    private function scope(MedicalOrganization $org,bool $lock=false): array
    {
        $places=DB::table('medical_organization_license_clinics')->where('medical_organization_id',$org->id)->orderBy('id')
            ->select('id','medical_organization_license_id','clinic_id','activity_address','activity_types');
        $clinics=DB::table('clinics')->where('medical_organization_id',$org->id)->whereNull('deleted_at')->orderBy('id')
            ->select('id','name','address','registration_status');
        if ($lock) { $places->lockForUpdate(); $clinics->lockForUpdate(); }
        return ['places'=>$places->get()->all(),'clinics'=>$clinics->get()->all()];
    }

    private function subject(MedicalOrganization $org,MedicalOrganizationLicense $license,array $scope): array
    {
        $identity=array_intersect_key($org->getRawOriginal(),array_flip([
            'id','name','organization_type','inn','ogrn','kpp','legal_address','status','created_by_user_id',
        ]));
        $document=array_intersect_key($license->getRawOriginal(),array_flip([
            'id','medical_organization_id','license_number','registry_number','issuer','issued_at','valid_until',
            'status','verified_at','verified_by_user_id','verification_source','verification_payload',
        ]));
        ksort($identity); ksort($document);
        return ['organization'=>$identity,'license'=>$document,'scope'=>$scope];
    }

    /** Used by the report, never grants access. A changed scope or document invalidates its new evidence. */
    public function currentChecklist(MedicalOrganization $org,MedicalOrganizationLicense $license): ?array
    {
        if (!$this->checks((int)$license->id)->exists()) return null;
        if ($org->status!=='active' || $license->status!=='active' || !$license->verified_at
            || (int)$license->medical_organization_id!==(int)$org->id) {
            return ['ready'=>false,'reason'=>'Организация или лицензия больше не активна.','check_id'=>null];
        }
        return $this->registry->approvalChecklist(['type'=>self::TARGET,'id'=>(int)$license->id,
            'sources'=>['license'],'fingerprint'=>$this->hmac($this->subject($org,$license,$this->scope($org))),
            'display'=>['license_valid_until'=>$license->getRawOriginal('valid_until')]])['license'];
    }

    private function state(User $actor,int $orgId,bool $lock=false): array
    {
        $this->authorize($actor);
        $initial=MedicalOrganization::query()->findOrFail($orgId);
        abort_if((int)$initial->created_by_user_id===(int)$actor->id,403);
        $private=$initial->organization_type==='individual_entrepreneur';
        $application=null; $doctor=null; $pending=false;
        // Private practice permission and clinical access lock application -> doctor -> links -> organization -> license.
        if ($private) {
            $q=RegistrationRequest::query()->where('user_id',$initial->created_by_user_id)->where('request_type','private_doctor')
                ->where('status','approved')->whereNull('clinic_id')->orderBy('id');
            if ($lock) $q->lockForUpdate();
            $apps=$q->get()->filter(fn($a)=>(int)($a->payload['activation']['medical_organization_id']??0)===$orgId)->values();
            abort_unless($apps->count()===1,409,'Нет однозначной одобренной заявки ИП.');
            $application=$apps->first(); $activation=$application->payload['activation'];
            $dq=Doctor::query()->whereKey((int)($activation['doctor_id']??0));
            if ($lock) $dq->lockForUpdate();
            $doctor=$dq->first();
            abort_unless($doctor && (int)$doctor->user_id===(int)$application->user_id,409,'Профиль ИП не совпадает с заявкой.');
            $links=DB::table('clinic_doctors')->where('doctor_id',$doctor->id)->whereIn('status',['active','suspended'])->orderBy('id');
            if ($lock) $links->lockForUpdate();
            $linked=$links->get();
            abort_unless($linked->where('clinic_id',0)->where('status','active')->count()===1,409,'Нет однозначного активного контекста частной практики.');
            $latest=DB::table('private_telemedicine_permission_events')->where('doctor_id',$doctor->id)->orderByDesc('id')->first();
            $pending=$linked->contains(fn($r)=>(bool)$r->ready_for_telemedicine) || (bool)$doctor->ready_for_telemedicine
                || (bool)$doctor->private_telemedicine_booking_enabled || ($latest && $latest->decision==='grant');
        }
        $oq=MedicalOrganization::query()->whereKey($orgId);
        if ($lock) $oq->lockForUpdate();
        $org=$oq->firstOrFail();
        abort_if((int)$org->created_by_user_id===(int)$actor->id,403);
        abort_unless($org->status==='active' && $org->reviewed_at && $org->organization_type===$initial->organization_type
            && (int)$org->created_by_user_id===(int)$initial->created_by_user_id
            && in_array($org->organization_type,['legal_entity','individual_entrepreneur'],true)
            && filled($org->name) && filled($org->inn) && filled($org->ogrn),409,'Организация не подходит для актуализации.');
        $members=DB::table('organization_memberships')->where('medical_organization_id',$orgId)->orderBy('id');
        if ($lock) $members->lockForUpdate();
        $memberships=$members->get();
        abort_if($memberships->where('user_id',$actor->id)->where('status','active')->isNotEmpty(),403,'Нельзя проверять собственную организацию.');
        $lq=$org->licenses()->orderBy('id');
        if ($lock) $lq->lockForUpdate();
        $licenses=$lq->get();
        abort_unless($licenses->count()===1,409,'Актуализация нескольких лицензий требует отдельной сверки.');
        $license=$licenses->first();
        abort_unless($license->status==='active' && $license->verified_at && filled($license->license_number),409,'Приостановленная или неподтверждённая лицензия требует отдельного решения.');
        $scope=$this->scope($org,$lock);
        if ($private) {
            $fields=PublicRegistrationService::privateFields($application);
            $payload=$license->verification_payload??[];
            abort_unless((int)($activation['license_id']??0)===(int)$license->id
                && $memberships->where('user_id',$application->user_id)->where('role','owner')->where('status','active')->count()===1
                && (string)$org->inn===(string)($fields['inn']??'') && (string)$org->ogrn===(string)($fields['ogrn']??'')
                && (string)$license->license_number===(string)($fields['license_number']??'')
                && filled($payload['activity_address']??null) && (string)$payload['activity_address']===(string)($fields['practice_address']??'')
                && filled($payload['speciality']??null) && (string)$payload['speciality']===(string)($fields['profession']??'')
                && !$scope['places'] && !$scope['clinics'],409,'Изменился лицензионный контекст частной практики.');
        } else {
            abort_unless(count($scope['places'])>0 && count($scope['clinics'])>0,409,'Не указаны лицензионные площадки.');
            $clinicIds=array_map(fn($r)=>(int)$r->id,$scope['clinics']);
            abort_if(DB::table('clinic_user_memberships')->whereIn('clinic_id',$clinicIds)->where('user_id',$actor->id)->where('status','active')->exists(),403);
            foreach ($scope['places'] as $p) {
                $types=is_array($p->activity_types) ? $p->activity_types : json_decode((string)$p->activity_types,true);
                abort_unless((int)$p->medical_organization_license_id===(int)$license->id && in_array((int)$p->clinic_id,$clinicIds,true)
                    && filled($p->activity_address) && is_array($types) && count($types)>0,409,'Состав лицензионных площадок требует проверки.');
            }
            foreach ($scope['clinics'] as $clinic) {
                abort_unless(collect($scope['places'])->contains(fn($p)=>(int)$p->clinic_id===(int)$clinic->id),409,'У клиники отсутствует лицензионная площадка.');
            }
        }
        $subject=$this->subject($org,$license,$scope);
        $latest=$this->checks((int)$license->id)->orderByDesc('id')->first();
        $version=$this->hmac(['subject'=>$subject,'latest'=>(int)($latest->id??0),'pending'=>$pending,
            'application_id'=>$application?->id,'activation'=>$application?->payload['activation']??null]);
        return compact('org','license','scope','private','pending','version','subject');
    }

    public function inspect(User $actor,int $orgId): array
    {
        $state=$this->state($actor,$orgId);
        $history=$this->checks((int)$state['license']->id)->orderByDesc('id')->limit(20)->get()->map(function ($row) {
            try {
                $snapshot=json_decode(Crypt::decryptString((string)$row->encrypted_reference),true,512,JSON_THROW_ON_ERROR);
                return ['id'=>$row->id,'at'=>$row->checked_at,'actor_id'=>$row->reviewer_user_id,'reference'=>$snapshot['reference'],
                    'before'=>$snapshot['before']['license'],'after'=>$snapshot['after']['license']];
            } catch (\Illuminate\Contracts\Encryption\DecryptException|\JsonException $e) {
                return ['id'=>$row->id,'at'=>$row->checked_at,'actor_id'=>$row->reviewer_user_id,'reference'=>'Не удалось прочитать историю.','before'=>[],'after'=>[]];
            }
        });
        return $state+['history'=>$history];
    }

    public function renew(User $actor,int $orgId,array $input): void
    {
        $this->authorize($actor);
        $data=Validator::make($input,[
            'version'=>'required|string|size:64','registry_number'=>'required|string|max:100','issuer'=>'required|string|max:500',
            'issued_at'=>'required|date_format:Y-m-d|before_or_equal:today',
            'valid_until'=>'nullable|date_format:Y-m-d|after_or_equal:today|after_or_equal:issued_at',
            'no_end'=>'nullable|boolean','reference'=>'required|string|max:200','checked'=>'required|accepted',
        ])->validate();
        $until=$data['valid_until']??null;
        if (($until===null)!==(bool)($data['no_end']??false)) throw ValidationException::withMessages(['valid_until'=>'Укажите дату окончания либо явно подтвердите отсутствие срока.']);
        $registry=trim($data['registry_number']); $issuer=trim($data['issuer']); $reference=trim($data['reference']);
        if ($registry==='' || $issuer==='' || $reference==='') throw ValidationException::withMessages(['reference'=>'Заполните реквизиты и основание проверки.']);
        DB::transaction(function () use ($actor,$orgId,$input,$data,$until,$registry,$issuer,$reference): void {
            $state=$this->state($actor,$orgId,true);
            abort_unless(hash_equals($state['version'],$data['version']),409,'Сведения изменились. Обновите страницу.');
            abort_if($state['pending'],409,'Сначала отзовите разрешения частного врача на телемедицину.');
            $org=$state['org']; $license=$state['license'];
            foreach (['registry_number'=>$registry,'issuer'=>$issuer,'issued_at'=>$data['issued_at']] as $key=>$value) {
                $old=$license->getRawOriginal($key);
                abort_if(filled($old) && (string)$old!==$value,409,'Изменение уже заполненных идентифицирующих реквизитов требует отдельной проверки.');
            }
            // A legal-entity approval fingerprint includes license dates. Do not silently carry over FNS evidence.
            $fnsReference='';
            if (!$state['private']) {
                // `accepted` is implicit in Laravel; `nullable|accepted` does not make it optional.
                // Decide from the locked server-side organization, never from a submitted type.
                $fns=Validator::make($input,[
                    'fns_reference'=>'required|string|max:200',
                    'fns_checked'=>'required|accepted',
                ]);
                if ($fns->fails()) {
                    throw ValidationException::withMessages(['fns_reference'=>'Отдельно подтвердите актуальные сведения ФНС.']);
                }
                $fnsReference=trim($fns->validated()['fns_reference']);
                if ($fnsReference==='') {
                    throw ValidationException::withMessages(['fns_reference'=>'Отдельно подтвердите актуальные сведения ФНС.']);
                }
            }
            $clock=DB::raw("date_trunc('second', clock_timestamp())");
            DB::table('medical_organization_licenses')->where('id',$license->id)->where('medical_organization_id',$orgId)->update([
                'registry_number'=>$registry,'issuer'=>$issuer,'issued_at'=>$data['issued_at'],'valid_until'=>$until,
                'verification_source'=>'manual_review','verified_by_user_id'=>$actor->id,'verified_at'=>$clock,'updated_at'=>$clock,
            ]);
            $license->refresh();
            $after=$this->subject($org,$license,$state['scope']);
            DB::table(RegistrationRegistryReview::TABLE)->insert([
                'target_type'=>self::TARGET,'target_id'=>$license->id,'reviewer_user_id'=>$actor->id,'source'=>'license',
                'method'=>'manual','result'=>'confirmed_by_reviewer','subject_fingerprint'=>$this->hmac($after),
                'encrypted_reference'=>Crypt::encryptString(json_encode(['reference'=>$reference,'before'=>$state['subject'],'after'=>$after],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)),
                'checked_at'=>$clock,
            ]);
            if (!$state['private']) {
                $subject=$this->registry->subject($actor,'organization',$orgId);
                foreach (['fns'=>$fnsReference,'license'=>$reference] as $source=>$ref) {
                    DB::table(RegistrationRegistryReview::TABLE)->insert([
                        'target_type'=>'organization','target_id'=>$orgId,'reviewer_user_id'=>$actor->id,'source'=>$source,
                        'method'=>'manual','result'=>'confirmed_by_reviewer','subject_fingerprint'=>$subject['fingerprint'],
                        'encrypted_reference'=>Crypt::encryptString($ref),'checked_at'=>$clock,
                    ]);
                }
            }
        },3);
    }
}
