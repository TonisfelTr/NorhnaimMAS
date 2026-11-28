<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banned;
use App\Models\Clinic;
use App\Models\MedicalOrganizationLicense;
use App\Models\User;
use App\Support\DevelopmentAuthAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** An additional outpatient site is not created until an independent platform review. */
final class OrganizationSiteRegistration
{
    public const TABLE = 'organization_site_registration_requests';

    public static function enabled(): bool
    {
        return config('registration.additional_sites_enabled') === true && Schema::hasTable(self::TABLE);
    }

    private function account(User $user): void
    {
        abort_unless(self::enabled(),404);
        abort_unless($user->hasVerifiedEmail() && DevelopmentAuthAccess::allowsAccount($user->email)
            && !Banned::isActiveFor($user->id),403);
    }

    public function assertReviewer(User $actor): void
    {
        $this->account($actor);
        abort_unless($actor->hasRole('admins'),403);
    }

    public function organizations(User $user): array
    {
        $this->account($user);
        abort_unless($user->hasRole('clinic_admin') && !$user->hasAnyRole(['admins','doctors','patients','registrar','laborant']),403);
        return DB::table('organization_memberships as m')->join('medical_organizations as o','o.id','=','m.medical_organization_id')
            ->where('m.user_id',$user->id)->where('m.status','active')->whereIn('m.role',['owner','admin','manager'])
            ->where('o.status','active')->where('o.organization_type','legal_entity')->whereNull('o.deleted_at')
            ->whereExists(function ($q) use ($user) {
                $q->selectRaw('1')->from('clinic_user_memberships as cm')->join('clinics as c','c.id','=','cm.clinic_id')
                    ->whereColumn('c.medical_organization_id','o.id')->where('c.id','>',0)->whereNull('c.deleted_at')
                    ->where('c.registration_status','active')->where('cm.user_id',$user->id)->where('cm.role','clinic_admin')->where('cm.status','active');
            })->pluck('o.id')->map(fn ($id)=>(int)$id)->unique()->values()->all();
    }

    private function manager(User $user,int $id): object
    {
        abort_unless(DB::transactionLevel()>0,500);
        abort_unless(in_array($id,$this->organizations($user),true),403);
        $org=DB::table('medical_organizations')->where('id',$id)->where('status','active')
            ->where('organization_type','legal_entity')->whereNull('deleted_at')->lockForUpdate()->first();
        abort_unless($org,409);
        abort_unless(DB::table('organization_memberships')->where('medical_organization_id',$id)->where('user_id',$user->id)
            ->where('status','active')->whereIn('role',['owner','admin','manager'])->lockForUpdate()->first(['id']),403);
        $scope=DB::table('clinic_user_memberships as cm')->join('clinics as c','c.id','=','cm.clinic_id')
            ->where('c.medical_organization_id',$id)->where('c.id','>',0)->where('c.registration_status','active')->whereNull('c.deleted_at')
            ->where('cm.user_id',$user->id)->where('cm.role','clinic_admin')->where('cm.status','active')->orderBy('cm.id')->lockForUpdate()->first(['cm.id']);
        abort_unless($scope,403);
        return $org;
    }

    private function payload(array $data): array
    {
        $v=Validator::make($data,[
            'organization_id'=>'required|integer|min:1','license_id'=>'required|integer|min:1',
            'name'=>'required|string|max:200','city'=>'required|string|max:100','address'=>'required|string|max:500',
            'kpp'=>'nullable|string|regex:/^[0-9]{9}$/D','timezone'=>['required',Rule::in(\DateTimeZone::listIdentifiers())],
            'activity_types'=>'required|string|max:3000',
        ])->validate();
        $activities=array_values(array_unique(array_filter(array_map('trim',preg_split('/\R/u',$v['activity_types']) ?: []),fn ($s)=>$s!=='')));
        abort_unless(count($activities)>0 && count($activities)<=30 && !array_filter($activities,fn ($s)=>mb_strlen($s)>200),422);
        foreach (['name','city','address'] as $k) {
            $v[$k]=trim($v[$k]); abort_if($v[$k]==='',422);
        }
        $v['kpp']=$v['kpp'] ?? null;
        $v['activity_types']=$activities;
        return $v;
    }

    private function addressKey(string $address): string
    {
        return hash('sha256',mb_strtolower(trim(preg_replace('/\s+/u',' ',$address) ?? $address)));
    }

    private function assertUnusedAddress(int $orgId,string $key,?int $requestId=null): void
    {
        // Organization row is locked before checking existing sites or pending requests.
        $sites=DB::table('clinics')->where('medical_organization_id',$orgId)->where('id','>',0)->orderBy('id')->lockForUpdate()->get(['address']);
        abort_if($sites->contains(fn ($c)=>$this->addressKey((string)$c->address)===$key),409);
        $q=DB::table(self::TABLE)->where('organization_id',$orgId)->where('address_key',$key)->whereIn('status',['pending','approved']);
        if ($requestId!==null) $q->where('id','<>',$requestId);
        abort_if($q->exists(),409);
    }

    private function evidence(object $org,User $applicant,int $licenseId,string $timezone): string
    {
        $day=now($timezone)->toDateString();
        $license=MedicalOrganizationLicense::query()->whereKey($licenseId)->where('medical_organization_id',$org->id)
            ->where('status','active')->whereNotNull('verified_at')->whereRaw("trim(license_number) <> ''")
            ->where(fn ($q)=>$q->whereNull('issued_at')->orWhereDate('issued_at','<=',$day))
            ->where(fn ($q)=>$q->whereNull('valid_until')->orWhereDate('valid_until','>=',$day))->lockForUpdate()->first();
        abort_unless($license,409);
        $media=$license->licenseDocument();
        abort_unless($media && is_file($media->getPath()) && filesize($media->getPath())<=20*1024*1024,409);
        $fileHash=hash_file('sha256',$media->getPath()); abort_unless(is_string($fileHash),409);
        return hash_hmac('sha256',json_encode([
            $org->id,$org->name,$org->inn,$org->ogrn,$org->status,$applicant->id,$applicant->email,$applicant->getRawOriginal('email_verified_at'),
            array_intersect_key($license->getRawOriginal(),array_flip(['id','medical_organization_id','license_number','registry_number','issuer','issued_at','valid_until','status','verified_at','verified_by_user_id','verification_source','verification_payload','updated_at'])),
            $media->id,$fileHash,
        ],JSON_THROW_ON_ERROR),app('encrypter')->getKey());
    }

    public function submit(User $user,array $data): int
    {
        $v=$this->payload($data);
        return DB::transaction(function () use ($user,$v): int {
            $user=User::query()->lockForUpdate()->findOrFail($user->id);
            $org=$this->manager($user,(int)$v['organization_id']);
            $key=$this->addressKey($v['address']);
            $this->assertUnusedAddress((int)$org->id,$key);
            abort_if(DB::table(self::TABLE)->where('organization_id',$org->id)->where('status','pending')->count()>=10,429);
            $digest=$this->evidence($org,$user,(int)$v['license_id'],$v['timezone']);
            return (int)DB::table(self::TABLE)->insertGetId([
                'organization_id'=>$org->id,'license_id'=>$v['license_id'],'user_id'=>$user->id,'address_key'=>$key,
                'name'=>$v['name'],'city'=>$v['city'],'address'=>$v['address'],'kpp'=>$v['kpp'],'timezone'=>$v['timezone'],
                'activity_types'=>json_encode($v['activity_types'],JSON_THROW_ON_ERROR),'evidence_digest'=>$digest,
                'status'=>'pending','created_at'=>now()->utc()->toIso8601String(),
            ]);
        },3);
    }

    public function version(object $row): string
    {
        return hash_hmac('sha256',json_encode([(int)$row->id,(int)$row->organization_id,(int)$row->user_id,(int)$row->license_id,$row->address_key,$row->name,$row->city,$row->address,$row->kpp,$row->timezone,$row->activity_types,$row->status,$row->evidence_digest],JSON_THROW_ON_ERROR),app('encrypter')->getKey());
    }

    public function decide(User $actor,int $id,string $decision,string $version,bool $checked,?string $reference=null): void
    {
        $this->assertReviewer($actor);
        abort_unless(in_array($decision,['approve','reject'],true)&&$checked,422);
        $reference=trim((string)$reference);
        abort_if(mb_strlen($reference)>255 || ($decision==='approve' && $reference===''),422);
        DB::transaction(function () use ($actor,$id,$decision,$version,$reference): void {
            $hint=DB::table(self::TABLE)->where('id',$id)->first(); abort_unless($hint,404);
            abort_if((int)$hint->user_id===(int)$actor->id,403);
            $users=User::query()->whereIn('id',[$actor->id,$hint->user_id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor=$users->get($actor->id);$user=$users->get($hint->user_id);
            abort_unless($actor && $user,409); $this->assertReviewer($actor);
            // No reviewer belonging to this organization may authorize a new workplace.
            abort_if(DB::table('organization_memberships')->where('medical_organization_id',$hint->organization_id)->where('user_id',$actor->id)->where('status','active')->lockForUpdate()->first(['id']),403);
            abort_if(DB::table('clinic_user_memberships as m')->join('clinics as c','c.id','=','m.clinic_id')
                ->where('c.medical_organization_id',$hint->organization_id)->where('m.user_id',$actor->id)->where('m.status','active')->lockForUpdate()->first(['m.id']),403);
            $org=DB::table('medical_organizations')->where('id',$hint->organization_id)->lockForUpdate()->first(); abort_unless($org,409);
            $row=DB::table(self::TABLE)->where('id',$id)->lockForUpdate()->first();
            abort_unless($row && $row->status==='pending' && hash_equals($this->version($row),$version),409);
            $now=now()->utc()->toIso8601String();$clinicId=null;
            if ($decision==='approve') {
                // The existing mandatory registry check is organization-wide, not a proof of this new address.
                abort_if(config('registration_registry.approval_required')===true,409,'Необходима отдельная проверка новой площадки по реестрам.');
                $org=$this->manager($user,(int)$row->organization_id);
                $this->assertUnusedAddress((int)$org->id,$row->address_key,(int)$row->id);
                abort_unless(hash_equals($row->evidence_digest,$this->evidence($org,$user,(int)$row->license_id,$row->timezone)),409);
                $clinic=Clinic::query()->create([
                    'medical_organization_id'=>$org->id,'name'=>$row->name,'city'=>$row->city,'address'=>$row->address,
                    'kpp'=>$row->kpp,'timezone'=>$row->timezone,'clinic_type'=>Clinic::TYPE_OUTPATIENT,'parent_clinic_id'=>null,
                    'phones'=>[],'services'=>['in_person'],'registration_status'=>'active','registered_by_user_id'=>$user->id,
                    'registration_submitted_at'=>$row->created_at,'registration_reviewed_by_user_id'=>$actor->id,'registration_reviewed_at'=>$now,
                ]);
                $clinicId=(int)$clinic->id;
                DB::table('medical_organization_license_clinics')->insert([
                    'medical_organization_id'=>$org->id,'medical_organization_license_id'=>$row->license_id,'clinic_id'=>$clinicId,
                    'activity_address'=>$row->address,'activity_types'=>$row->activity_types,'created_at'=>$now,'updated_at'=>$now,
                ]);
                // Explicitly give this new site only to its approved applicant. No patient data or staff copied.
                DB::table('clinic_user_memberships')->insert(['clinic_id'=>$clinicId,'user_id'=>$user->id,'role'=>'clinic_admin','status'=>'active',
                    'granted_by_user_id'=>$actor->id,'accepted_at'=>$now,'created_at'=>$now,'updated_at'=>$now]);
            }
            DB::table(self::TABLE)->where('id',$id)->update(['status'=>$decision==='approve'?'approved':'rejected','clinic_id'=>$clinicId,
                'reviewed_by_user_id'=>$actor->id,'review_reference'=>$reference!==''?$reference:null,'decided_at'=>$now]);
        },3);
    }

    public function withdraw(User $user,int $id): void
    {
        DB::transaction(function () use ($user,$id): void {
            $user=User::query()->lockForUpdate()->findOrFail($user->id); $this->account($user);
            $row=DB::table(self::TABLE)->where('id',$id)->where('user_id',$user->id)->lockForUpdate()->first();
            abort_unless($row,404);abort_unless($row->status==='pending',409);
            DB::table(self::TABLE)->where('id',$id)->update(['status'=>'withdrawn','decided_at'=>now()->utc()->toIso8601String()]);
        },3);
    }
}
