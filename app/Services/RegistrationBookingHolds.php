<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Doctor;
use App\Models\MedicalOrganization;
use App\Models\User;
use App\Support\ClinicAppointmentTime;
use App\Support\DoctorAppointmentTimezone;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Local administrative restriction of NEW bookings, not a license, credential or medical-access decision. */
class RegistrationBookingHolds
{
    protected const MANAGEMENT_FLAG = 'registration_registry.booking_hold_management_enabled';
    public const TABLE = 'registration_booking_hold_events';
    public const UNAVAILABLE = 'Новая запись временно ограничена администрацией платформы.';

    public function available(): bool
    {
        return config('registration_registry.enabled') && config('registration_registry.monitoring_enabled')
            && config(static::MANAGEMENT_FLAG) && Schema::hasTable(static::TABLE);
    }

    private static function events(string $type,int $id)
    {
        return DB::table(static::TABLE)->where('target_type',$type)->where('target_id',$id);
    }

    /** Existing decisions survive turning off the management UI and the strict credential flag. */
    public static function held(string $type,int $id): bool
    {
        if ($id<=0) return false;
        if (!Schema::hasTable(static::TABLE)) {
            abort_if(config(static::MANAGEMENT_FLAG),503,'Не выполнена миграция административных ограничений.');
            return false;
        }
        $decision=static::events($type,$id)->orderByDesc('id')->value('decision');
        return $decision!==null && $decision!=='release';
    }

    /** Call inside the existing booking transaction for save; in that case lock the decision targets. */
    public function clinicBlocked(int $doctorId,int $clinicId,bool $lock=false): bool
    {
        if (!Schema::hasTable(static::TABLE)) {
            abort_if(config(static::MANAGEMENT_FLAG),503);
            return false;
        }
        $lock=$lock && DB::transactionLevel()>0;
        if ($lock && !DB::table('doctors')->where('id',$doctorId)->lockForUpdate()->first(['id'])) return true;
        if (static::held('doctor',$doctorId)) return true;
        $query=DB::table('clinics')->where('id',$clinicId)->whereNull('deleted_at');
        if ($lock) $query->lockForUpdate();
        $clinic=$query->first(['medical_organization_id']);
        if (!$clinic) return true;
        $organizationId=(int)$clinic->medical_organization_id;
        // Legacy unlinked clinics remain governed by the separate strict-document gate.
        if ($organizationId<=0) return false;
        if ($lock && !DB::table('medical_organizations')->where('id',$organizationId)->lockForUpdate()->first(['id'])) return true;
        return static::held('organization',$organizationId);
    }

    /** Private booking already locks the actual doctor and owner organization before saving. Never use clinic 0. */
    public function privateBlocked(array $context): bool
    {
        return static::held('doctor',(int)$context['doctor']->id)
            || static::held('organization',(int)$context['organization']->id);
    }

    private function authorize(User $actor): void
    {
        abort_unless(RegistrationRegistryReview::canAdmin($actor),403);
        abort_unless($this->available(),503,'Управление административными ограничениями пока не подключено.');
    }

    /** Lock the target row before reading the latest event. Booking writers lock the same row. */
    private function state(User $actor,string $type,int $id,bool $lock=false): array
    {
        $this->authorize($actor);
        abort_unless(in_array($type,['doctor','organization'],true) && $id>0,404);
        if ($lock) abort_unless(DB::transactionLevel()>0,500);
        if ($type==='doctor') {
            $q=Doctor::query()->whereKey($id)->where(fn($q)=>$q->whereNull('registration_status')->orWhere('registration_status','approved'));
            if ($lock) $q->lockForUpdate();
            $target=$q->firstOrFail();
            abort_if((int)$target->user_id===(int)$actor->id,403);
            abort_unless($target->user && $target->user->hasRole('doctors'),409,'Профиль врача неактивен.');
            $identity=['user_id'=>(int)$target->user_id,'registration_status'=>$target->registration_status];
        } else {
            $q=MedicalOrganization::query()->whereKey($id)->active();
            if ($lock) $q->lockForUpdate();
            $target=$q->firstOrFail();
            abort_if((int)$target->created_by_user_id===(int)$actor->id
                || DB::table('organization_memberships')->where('medical_organization_id',$id)->where('user_id',$actor->id)->where('status','active')->exists()
                || DB::table('clinic_user_memberships as m')->join('clinics as c','c.id','=','m.clinic_id')
                    ->where('c.medical_organization_id',$id)->where('m.user_id',$actor->id)->where('m.status','active')->exists(),403);
            $identity=['owner_id'=>(int)$target->created_by_user_id,'organization_type'=>$target->organization_type,'inn'=>$target->inn,'ogrn'=>$target->ogrn];
        }
        $latest=static::events($type,$id)->orderByDesc('id')->first();
        $held=$latest!==null && $latest->decision!=='release';
        $version=hash_hmac('sha256',json_encode(['scope'=>static::TABLE,'type'=>$type,'id'=>$id,'identity'=>$identity,'last_event'=>(int)($latest->id??0)],JSON_THROW_ON_ERROR),app('encrypter')->getKey());
        return compact('type','id','target','held','version');
    }

    public function inspect(User $actor,string $type,int $id): array
    {
        $state=$this->state($actor,$type,$id);
        $history=static::events($type,$id)->orderByDesc('id')->simplePaginate(20);
        return $state+compact('history');
    }

    /** Lifting the administrative hold requires local documents now; it never sets any permission flag. */
    private function assertRelease(array $state): void
    {
        $eligibility=app(RegistrationBookingEligibility::class);
        $target=$state['target'];
        if ($state['type']==='doctor') {
            $today=now(DoctorAppointmentTimezone::resolve($target))->toDateString();
            if (!$eligibility->doctorAllows((int)$target->id,$today,$today,true)) $this->reject('Сначала подтвердите действующую аккредитацию врача.');
            return;
        }
        if ($target->organization_type==='individual_entrepreneur') {
            // Use the owner's approved private context, not the shared sentinel, without reversing lock order.
            $owner=$target->creator;
            if (!$owner) $this->reject('Нет подтверждённого владельца частной практики.');
            try {
                $context=app(RegisteredPrivateDoctorAccess::class)->context($owner);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
                if ($e->getStatusCode()===403) $this->reject('Сначала подтвердите лицензию и аккредитацию частного врача.');
                throw $e;
            }
            $today=now(DoctorAppointmentTimezone::resolve($context['doctor']))->toDateString();
            $license=$context['license'];
            if ((int)$context['organization']->id!==(int)$target->id
                || !$eligibility->doctorAllows((int)$context['doctor']->id,$today,$today)
                || trim((string)$license->license_number)===''
                || ($license->issued_at!==null && substr((string)$license->issued_at,0,10)>$today)
                || ($license->valid_until!==null && substr((string)$license->valid_until,0,10)<$today)) {
                $this->reject('Сначала подтвердите действующие документы частной практики.');
            }
            return;
        }
        if ($target->organization_type!=='legal_entity') $this->reject('Не определён тип медицинской организации.');
        $sites=$target->clinics()->where('registration_status','active')->get();
        if ($sites->isEmpty()) $this->reject('Нет действующих площадок организации.');
        foreach ($sites as $site) {
            $today=now(ClinicAppointmentTime::timezone($site))->toDateString();
            // The organization lock serializes new bookings. Avoid reversing clinic -> organization lock order.
            if (!$eligibility->clinicAllows((int)$site->id,$today,$today)) $this->reject('Сначала подтвердите действующую лицензию всех активных площадок.');
        }
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['decision'=>$message]);
    }

    public function decide(User $actor,string $type,int $id,array $input): void
    {
        $this->authorize($actor);
        $data=Validator::make($input,[
            'version'=>'required|string|size:64','decision'=>'required|in:hold,release',
            'reference'=>'required|string|min:5|max:300','checked'=>'accepted',
        ])->validate();
        DB::transaction(function () use ($actor,$type,$id,$data): void {
            $state=$this->state($actor,$type,$id,true);
            abort_unless(hash_equals($state['version'],$data['version']),409,'Сведения изменились. Обновите страницу.');
            $hold=$data['decision']==='hold';
            if ($state['held']===$hold) $this->reject('Такое состояние уже действует.');
            $reference=trim($data['reference']);
            if (mb_strlen($reference)<5) throw ValidationException::withMessages(['reference'=>'Укажите основание решения.']);
            if (!$hold) $this->assertRelease($state);
            DB::table(static::TABLE)->insert([
                'target_type'=>$type,'target_id'=>$id,'actor_user_id'=>$actor->id,'decision'=>$data['decision'],
                'subject_fingerprint'=>$state['version'],'encrypted_reference'=>Crypt::encryptString($reference),
                'decided_at'=>DB::raw("date_trunc('second', clock_timestamp())"),
            ]);
        },3);
    }
}
