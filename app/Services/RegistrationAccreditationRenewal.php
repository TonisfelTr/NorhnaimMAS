<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banned;
use App\Models\Doctor;
use App\Models\DoctorCredential;
use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Recheck a previously approved physician in the same specialty; never grant a role or license. */
final class RegistrationAccreditationRenewal
{
    public const TARGET = 'doctor_profile';

    public function __construct(private readonly RegistrationRegistryReview $registry) {}

    public function available(): bool
    {
        return (bool) config('registration_registry.enabled')
            && (bool) config('registration_registry.monitoring_enabled')
            && (bool) config('registration_registry.accreditation_renewal_enabled')
            && Schema::hasTable(RegistrationRegistryReview::TABLE);
    }

    public function authorize(User $actor): void
    {
        $this->registry->authorize($actor);
        abort_unless($this->available(),503,'Актуализация аккредитации пока не подключена.');
    }

    private function applications(Doctor $doctor, bool $lock = false)
    {
        $query=RegistrationRequest::query()->where('user_id',$doctor->user_id)
            ->where('status','approved')->whereIn('request_type',['doctor','private_doctor'])->orderBy('id');
        if ($lock) $query->lockForUpdate();
        return $query->get()->filter(fn ($row)=>(int)($row->payload['activation']['doctor_id'] ?? 0)===(int)$doctor->id)->values();
    }

    /** No change of identity, specialty, registration approval or membership is permitted here. */
    private function identityMatches(Doctor $doctor, RegistrationRequest $application): bool
    {
        try {
            $fields=PublicRegistrationService::privateFields($application);
        } catch (\Illuminate\Contracts\Encryption\DecryptException|\JsonException|\TypeError $e) {
            return false;
        }
        if ((int)$application->user_id !== (int)$doctor->user_id
            || (int)($application->payload['activation']['doctor_id'] ?? 0) !== (int)$doctor->id
            || $application->status !== 'approved') return false;
        foreach (['surname','name','patronym','profession'] as $field) {
            if (trim((string)$doctor->{$field}) !== trim((string)($fields[$field] ?? ''))) return false;
        }
        return filled($fields['profession'] ?? null)
            && (string)$doctor->accreditation_speciality === (string)$fields['profession']
            && filled($fields['birth_at'] ?? null)
            && (string)$doctor->getRawOriginal('birth_at') === (string)$fields['birth_at']
            && PublicRegistrationService::validSnils((string)($fields['snils'] ?? ''))
            && preg_replace('/\D/','',(string)$doctor->snils) === (string)$fields['snils'];
    }

    private function credential(Doctor $doctor, bool $lock = false): ?DoctorCredential
    {
        $query=$doctor->credentials()->where('kind','accreditation')->where('verification_status','verified')->whereNotNull('verified_at')
            ->where('registry_number',$doctor->accreditation_number)->where('speciality',$doctor->accreditation_speciality)
            ->where('valid_until',$doctor->getRawOriginal('accreditation_valid_until'))->orderByDesc('id');
        if ($lock) $query->lockForUpdate();
        return $query->first();
    }

    private function checks(int $id)
    {
        return DB::table(RegistrationRegistryReview::TABLE)->where('target_type',self::TARGET)
            ->where('target_id',$id)->where('source','accreditation');
    }

    private function fingerprint(Doctor $doctor, RegistrationRequest $application, ?DoctorCredential $credential): string
    {
        // Raw values are stable across Eloquent date accessors. Bind the evidence to the identity,
        // current accreditation, linked original application, and actual verified document.
        $doctorFields=array_intersect_key($doctor->getRawOriginal(),array_flip([
            'id','user_id','surname','name','patronym','birth_at','snils','profession','registration_status',
            'accreditation_status','accreditation_number','accreditation_speciality','accreditation_valid_from',
            'accreditation_valid_until','professional_verified_at','professional_verification_source',
        ]));
        $credentialFields=$credential ? array_intersect_key($credential->getRawOriginal(),array_flip([
            'id','doctor_id','kind','registry_number','speciality','issued_at','valid_until','verification_status',
            'verification_source','verified_at','verification_payload',
        ])) : null;
        ksort($doctorFields);
        if ($credentialFields !== null) ksort($credentialFields);
        return $this->hmac(['doctor'=>$doctorFields,'application_id'=>(int)$application->id,
            'application_type'=>$application->request_type,'activation'=>$application->payload['activation'] ?? [],
            'credential'=>$credentialFields]);
    }

    private function hmac(array $value): string
    {
        return hash_hmac('sha256',json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),app('encrypter')->getKey());
    }

    private function telemedicinePending(Doctor $doctor, bool $lock): bool
    {
        $links=DB::table('clinic_doctors')->where('doctor_id',$doctor->id)->whereIn('status',['active','suspended'])->orderBy('id');
        if ($lock) $links->lockForUpdate();
        $ready=$links->get()->contains(fn ($link)=>(bool)$link->ready_for_telemedicine);
        $grant=DB::table('private_telemedicine_permission_events')->where('doctor_id',$doctor->id)->orderByDesc('id')->first();
        return $ready || (bool)$doctor->ready_for_telemedicine || ($grant && $grant->decision==='grant');
    }

    private function state(User $actor,int $id,bool $lock=false): array
    {
        $this->authorize($actor);
        $initial=Doctor::query()->findOrFail($id);
        abort_if((int)$initial->user_id===(int)$actor->id,403);
        // Other registration services lock the application before the doctor. Keep that order.
        $applications=$this->applications($initial,$lock);
        abort_unless($applications->count()===1,409,'Нет однозначной одобренной заявки. Нужна отдельная сверка профиля.');
        $application=$applications->first();
        $query=Doctor::query()->whereKey($id);
        if ($lock) $query->lockForUpdate();
        $doctor=$query->firstOrFail();
        abort_if((int)$doctor->user_id===(int)$actor->id,403);
        $owner=$doctor->user;
        abort_unless($owner && $owner->hasRole('doctors') && $owner->hasVerifiedEmail()
            && !Banned::query()->active()->where('user_id',$owner->id)->exists()
            && $doctor->registration_status==='approved' && $doctor->accreditation_status==='verified'
            && filled($doctor->accreditation_number) && $doctor->getRawOriginal('accreditation_valid_until')
            && $doctor->professional_verified_at && $this->identityMatches($doctor,$application),409,
            'Изменена личность, специальность или профессиональный статус. Требуется отдельная проверка.');
        abort_unless(Doctor::query()->where('user_id',$owner->id)->count()===1,409,'У аккаунта несколько профилей врача.');
        $credential=$this->credential($doctor,$lock);
        abort_unless($credential,409,'Текущая аккредитация не подтверждена соответствующим документом.');
        $pending=$this->telemedicinePending($doctor,$lock);
        $latest=$this->checks($id)->orderByDesc('id')->first();
        $version=$this->hmac(['subject'=>$this->fingerprint($doctor,$application,$credential),
            'latest_id'=>(int)($latest->id ?? 0),'telemedicine_pending'=>$pending]);
        return compact('doctor','application','credential','pending','version');
    }

    /** Internal monitoring: historical initial evidence cannot confirm newly changed credentials. */
    public function currentChecklist(Doctor $doctor,RegistrationRequest $application): ?array
    {
        if (!$this->checks((int)$doctor->id)->exists()) return null;
        $credential=$this->credential($doctor);
        if (!$credential || !$this->identityMatches($doctor,$application)
            || $doctor->registration_status!=='approved' || $doctor->accreditation_status!=='verified') {
            return ['ready'=>false,'reason'=>'Текущие сведения не соответствуют актуализации.','check_id'=>null];
        }
        return $this->registry->approvalChecklist(['type'=>self::TARGET,'id'=>(int)$doctor->id,'sources'=>['accreditation'],
            'fingerprint'=>$this->fingerprint($doctor,$application,$credential),
            'display'=>['accreditation_valid_until'=>$doctor->getRawOriginal('accreditation_valid_until')]])['accreditation'];
    }

    public function inspect(User $actor,int $id): array
    {
        $state=$this->state($actor,$id);
        $history=$this->checks($id)->orderByDesc('id')->limit(20)->get()->map(function ($row) {
            try {
                $reference=Crypt::decryptString((string)$row->encrypted_reference);
            } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
                $reference='Основание недоступно. Требуется проверка целостности истории.';
            }
            return ['id'=>(int)$row->id,'at'=>$row->checked_at,'actor_id'=>(int)$row->reviewer_user_id,
                'reference'=>$reference];
        });
        return $state+['history'=>$history];
    }

    public function renew(User $actor,int $id,array $input): void
    {
        $this->authorize($actor);
        $data=Validator::make($input,[
            'version'=>'required|string|size:64','number'=>'required|string|max:255',
            'valid_from'=>'required|date_format:Y-m-d|before_or_equal:today',
            'valid_until'=>'required|date_format:Y-m-d|after_or_equal:today|after_or_equal:valid_from',
            'reference'=>'required|string|max:200','checked'=>'required|accepted',
        ])->validate();
        $number=trim($data['number']); $reference=trim($data['reference']);
        if ($number==='' || $reference==='') throw ValidationException::withMessages(['reference'=>'Укажите номер документа и основание проверки.']);
        DB::transaction(function () use ($actor,$id,$data,$number,$reference): void {
            $state=$this->state($actor,$id,true);
            abort_unless(hash_equals($state['version'],$data['version']),409,'Сведения изменились. Обновите страницу.');
            abort_if($state['pending'],409,'Сначала отзовите действующие разрешения на телемедицину.');
            $doctor=$state['doctor']; $application=$state['application']; $credential=$state['credential'];
            $before=['number'=>$doctor->accreditation_number,'valid_from'=>$doctor->getRawOriginal('accreditation_valid_from'),
                'valid_until'=>$doctor->getRawOriginal('accreditation_valid_until'),'credential_id'=>(int)$credential->id];
            $changed=$before['number']!==$number || $before['valid_from']!==$data['valid_from'] || $before['valid_until']!==$data['valid_until'];
            $clock=DB::raw("date_trunc('second', clock_timestamp())");
            if ($changed) {
                // The original verified document is retained, even if its validity has expired.
                DB::table('doctor_credentials')->insert([
                    'doctor_id'=>$doctor->id,'kind'=>'accreditation','title'=>'Актуализированная аккредитация специалиста',
                    'registry_number'=>$number,'speciality'=>$doctor->accreditation_speciality,'valid_until'=>$data['valid_until'],
                    'verification_status'=>'verified','verification_source'=>'manual','verified_at'=>$clock,
                    'verification_message'=>'Ручная сверка администратором платформы. История — в журнале проверок.',
                    'verification_payload'=>json_encode(['valid_from'=>$data['valid_from']],JSON_THROW_ON_ERROR),
                    'created_at'=>$clock,'updated_at'=>$clock,
                ]);
            }
            // Only accreditation fields change. Explicit audit below, with no duplicate model event.
            DB::table('doctors')->where('id',$id)->update([
                'accreditation_number'=>$number,'accreditation_valid_from'=>$data['valid_from'],
                'accreditation_valid_until'=>$data['valid_until'],'professional_verified_at'=>$clock,
                'professional_verification_source'=>'manual','updated_at'=>$clock,
            ]);
            $doctor->refresh();
            $newCredential=$this->credential($doctor,true);
            abort_unless($newCredential,409,'Не удалось сопоставить актуальный документ.');
            $checkId=DB::table(RegistrationRegistryReview::TABLE)->insertGetId([
                'target_type'=>self::TARGET,'target_id'=>$id,'reviewer_user_id'=>$actor->id,
                'source'=>'accreditation','method'=>'manual','result'=>'confirmed_by_reviewer',
                'subject_fingerprint'=>$this->fingerprint($doctor,$application,$newCredential),
                'encrypted_reference'=>Crypt::encryptString($reference),'checked_at'=>$clock,
            ]);
            app(DoctorProfileAuditService::class)->record($doctor,'accreditation_renewed','Актуализирована аккредитация',[
                'Номер аккредитации'=>['old'=>$before['number'],'new'=>$number],
                'Действует с'=>['old'=>$before['valid_from'],'new'=>$data['valid_from']],
                'Действует до'=>['old'=>$before['valid_until'],'new'=>$data['valid_until']],
                'Документ ID'=>['old'=>$before['credential_id'],'new'=>(int)$newCredential->id],
            ],['registry_check_id'=>$checkId,'reviewer_user_id'=>(int)$actor->id,'registration_request_id'=>(int)$application->id]);
        },3);
    }
}
