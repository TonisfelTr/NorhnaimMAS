<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Doctor;
use App\Models\MedicalOrganization;
use App\Models\MedicalOrganizationLicense;
use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Local monitoring only: no external lookup, approval, suspension or credential updates. */
final class RegistrationRegistryMonitoring
{
    public const NOTICE_TYPE = 'registration.registry-monitoring';
    public const WARNING_DAYS = 30;

    public function available(): bool
    {
        return (bool) config('registration_registry.enabled')
            && (bool) config('registration_registry.monitoring_enabled')
            && Schema::hasTable(RegistrationRegistryReview::TABLE);
    }

    public function doctors(?User $actor = null): Builder
    {
        $query = Doctor::query()->where(fn ($q) => $q->whereNull('registration_status')
            ->orWhere('registration_status','approved'))
            ->whereHas('user',fn ($q) => $q->whereHas('roles',fn ($r) => $r->where('name','doctors')->where('guard_name','web')));
        if ($actor) $query->where('user_id','<>',$actor->id);
        return $query;
    }

    public function organizations(?User $actor = null): Builder
    {
        $query = MedicalOrganization::query()->active();
        if ($actor) $query->where(fn ($q) => $q->whereNull('created_by_user_id')->orWhere('created_by_user_id','<>',$actor->id));
        return $query;
    }

    public function doctorReport(Doctor $doctor): array
    {
        $issues = [];
        $id = (int) $doctor->id;
        if (RegistrationClinicalHolds::held('doctor',$id)) $issues[] = RegistrationClinicalHolds::UNAVAILABLE;
        if (RegistrationBookingHolds::held('doctor',$id)) $issues[] = 'Новая запись ограничена администрацией платформы.';
        $until = $this->rawDate($doctor->getRawOriginal('accreditation_valid_until'));
        $this->checkDate($issues,$until,'Аккредитация',false);
        if ($doctor->accreditation_status !== 'verified' || !filled($doctor->accreditation_number) || !$doctor->professional_verified_at) {
            $issues[] = 'Профессиональный статус или номер аккредитации требует проверки.';
        }
        if (!filled($doctor->accreditation_number) || !filled($doctor->accreditation_speciality) || $until === null
            || !$doctor->credentials()->where('kind','accreditation')->where('verification_status','verified')
                ->where('registry_number',$doctor->accreditation_number)
                ->where('speciality',$doctor->accreditation_speciality)->where('valid_until',$until)->exists()) {
            $issues[] = 'Нет подтверждённой записи документа, совпадающей с текущей аккредитацией профиля.';
        }
        $applications = $this->applications((int)$doctor->user_id)
            ->filter(fn ($a) => (int)($a->payload['activation']['doctor_id'] ?? 0) === $id)->values();
        $application = $applications->count() === 1 ? $applications->first() : null;
        $type = 'Существующий профиль';
        if (!$application) {
            $issues[] = 'Нет однозначной одобренной заявки для этого профиля. Нужна ручная сверка.';
        } else {
            $type = $application->request_type === 'private_doctor' ? 'Частный врач' : 'Врач клиники';
            try {
                $fields = $this->fields($application);
                $current=app(RegistrationAccreditationRenewal::class)->currentChecklist($doctor,$application);
                $renewed=$current !== null && $current['ready'];
                foreach ($renewed ? ['surname','name','patronym','profession'] : ['surname','name','patronym','profession','accreditation_number'] as $field) {
                    if (trim((string)$doctor->{$field}) !== trim((string)($fields[$field] ?? ''))) {
                        $issues[] = 'Текущие сведения профиля отличаются от одобренной заявки.';
                        break;
                    }
                }
                if ((!$renewed && $until !== ($fields['accreditation_valid_until'] ?? null))
                    || (string)$doctor->accreditation_speciality !== (string)($fields['profession'] ?? '')
                    || $this->rawDate($doctor->getRawOriginal('birth_at')) !== ($fields['birth_at'] ?? null)
                    || preg_replace('/\D/','',(string)$doctor->snils) !== (string)($fields['snils'] ?? '')) {
                    $issues[] = 'Личность или актуальная аккредитация отличается от первоначальных сведений.';
                }
                $sources=$current === null ? ['fns','license','accreditation','education'] : ['fns','license','education'];
                if ($application->request_type === 'private_doctor') {
                    $org = MedicalOrganization::query()->find((int)($application->payload['activation']['medical_organization_id'] ?? 0));
                    if ($this->privateOrganizationIssues($issues,$application,$fields,$org)) {
                        $sources=array_values(array_diff($sources,['license']));
                    }
                }
                $this->appendChecks($issues,'application',(int)$application->id,$sources);
                if ($current !== null && !$current['ready']) $issues[] = 'Актуализация аккредитации: '.$current['reason'];
            } catch (DecryptException|\JsonException|\TypeError|\UnexpectedValueException|ModelNotFoundException|HttpException $e) {
                $issues[] = 'Не удалось сопоставить регистрационные сведения. Нужна ручная проверка.';
            }
        }
        return ['id'=>$id,'kind'=>$type,'until'=>$until,'application_id'=>$application?->id,'issues'=>array_values(array_unique($issues))];
    }

    public function organizationReport(MedicalOrganization $org): array
    {
        $issues = [];
        if (RegistrationClinicalHolds::held('organization',(int)$org->id)) $issues[] = RegistrationClinicalHolds::UNAVAILABLE;
        if (RegistrationBookingHolds::held('organization',(int)$org->id)) $issues[] = 'Новая запись ограничена администрацией платформы.';
        $licenses = $org->licenses()->orderBy('id')->get();
        if ($licenses->isEmpty()) $issues[] = 'В организации нет записей о лицензии.';
        foreach ($licenses as $license) $this->licenseIssues($issues,$license,$org);
        // Private practices activated through a doctor application have their evidence on that application.
        $applications = $this->applications((int)$org->created_by_user_id,'private_doctor')
            ->filter(fn ($a) => (int)($a->payload['activation']['medical_organization_id'] ?? 0) === (int)$org->id)->values();
        $app = $applications->count() === 1 ? $applications->first() : null;
        try {
            if ($app) {
                $rechecked=$this->privateOrganizationIssues($issues,$app,$this->fields($app),$org);
                $this->appendChecks($issues,'application',(int)$app->id,$rechecked?['fns']:['fns','license']);
                if ($licenses->count() !== 1) $issues[] = 'Состав лицензий ИП изменился. Нужна отдельная проверка.';
            } elseif ($applications->count() > 1) {
                $issues[] = 'Неоднозначная связь ИП с заявками врачей.';
            } else {
                $this->appendChecks($issues,'organization',(int)$org->id);
            }
        } catch (DecryptException|\JsonException|\TypeError|\UnexpectedValueException|ModelNotFoundException|HttpException $e) {
            $issues[] = 'Не удалось сопоставить регистрационные сведения. Нужна ручная проверка.';
        }
        return ['id'=>(int)$org->id,'kind'=>$org->organization_type === 'individual_entrepreneur' ? 'ИП' : 'Организация',
            'application_id'=>$app?->id,'issues'=>array_values(array_unique($issues)),
            'licenses'=>$licenses->map(fn ($l) => ['id'=>(int)$l->id,'until'=>$this->rawDate($l->getRawOriginal('valid_until')),'status'=>$l->status])->all()];
    }

    private function fields(RegistrationRequest $application): array
    {
        if (!is_string($application->payload['private'] ?? null)) {
            throw new \UnexpectedValueException('Missing registration evidence.');
        }
        return PublicRegistrationService::privateFields($application);
    }

    private function applications(int $userId,?string $type=null)
    {
        return RegistrationRequest::query()->where('user_id',$userId)->where('status','approved')
            ->whereIn('request_type',$type ? [$type] : ['doctor','private_doctor'])->orderBy('id')->get();
    }

    private function appendChecks(array &$issues,string $type,int $id,?array $only=null): void
    {
        foreach (app(RegistrationRegistryReview::class)->activeChecklist($type,$id) as $source=>$check) {
            if (($only === null || in_array($source,$only,true)) && !$check['ready']) {
                $issues[] = RegistrationRegistryReview::SOURCES[$source]['label'].': '.$check['reason'];
            }
        }
    }

    private function privateOrganizationIssues(array &$issues,RegistrationRequest $app,array $fields,?MedicalOrganization $org): bool
    {
        if (!$org || $org->status !== 'active' || $org->organization_type !== 'individual_entrepreneur'
            || (int)$org->created_by_user_id !== (int)$app->user_id
            || (string)$org->inn !== (string)($fields['inn'] ?? '') || (string)$org->ogrn !== (string)($fields['ogrn'] ?? '')) {
            $issues[] = 'Текущая организация частной практики отсутствует, неактивна или отличается от заявки.';
            return false;
        }
        $license = $org->licenses()->find((int)($app->payload['activation']['license_id'] ?? 0));
        if (!$license) {
            $issues[] = 'Не найдена лицензия частной практики, указанная при активации.';
            return false;
        }
        $this->licenseIssues($issues,$license,$org);
        $current=app(RegistrationLicenseRenewal::class)->currentChecklist($org,$license);
        $payload = $license->verification_payload ?? [];
        if ((string)$license->license_number !== (string)($fields['license_number'] ?? '')
            || (($current === null || !$current['ready']) && $this->rawDate($license->getRawOriginal('valid_until')) !== (($fields['license_valid_until'] ?? null) ?: null))
            || (string)($payload['activity_address'] ?? '') !== (string)($fields['practice_address'] ?? '')
            || (string)($payload['speciality'] ?? '') !== (string)($fields['profession'] ?? '')) {
            $issues[] = 'Текущие сведения лицензии частной практики отличаются от заявки.';
        }
        return $current !== null;
    }

    private function licenseIssues(array &$issues,MedicalOrganizationLicense $license,MedicalOrganization $org): void
    {
        $label = 'Лицензия № ID '.$license->id;
        if ($license->status !== 'active' || !filled($license->license_number) || !$license->verified_at) {
            $issues[] = $label.': статус, номер или подтверждение требует проверки.';
        }
        $this->checkDate($issues,$this->rawDate($license->getRawOriginal('valid_until')),$label,true);
        $current=app(RegistrationLicenseRenewal::class)->currentChecklist($org,$license);
        if ($current !== null && !$current['ready']) $issues[] = $label.': актуализация лицензии: '.$current['reason'];
    }

    private function rawDate(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string)$value;
    }

    private function checkDate(array &$issues,?string $date,string $label,bool $nullable): void
    {
        if ($date === null && $nullable) return; // No end date recorded is not proof of a valid license.
        if ($date === null || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$m) || !checkdate((int)$m[2],(int)$m[3],(int)$m[1])) {
            $issues[] = $label.': срок не указан или некорректен.';
        } elseif ($date < today()->toDateString()) {
            $issues[] = $label.': срок истёк.';
        } elseif ($date <= today()->addDays(self::WARNING_DAYS)->toDateString()) {
            $issues[] = $label.': срок заканчивается в ближайшие '.self::WARNING_DAYS.' дней (включая сегодня).';
        }
    }

    public function summary(): array
    {
        if (!$this->available()) throw new \DomainException('Registry monitoring is disabled.');
        $summary=['doctors'=>0,'doctors_attention'=>0,'organizations'=>0,'organizations_attention'=>0];
        $this->doctors()->chunkById(100,function ($rows) use (&$summary): void {
            foreach ($rows as $row) { $summary['doctors']++; if ($this->doctorReport($row)['issues']) $summary['doctors_attention']++; }
        });
        $this->organizations()->chunkById(100,function ($rows) use (&$summary): void {
            foreach ($rows as $row) { $summary['organizations']++; if ($this->organizationReport($row)['issues']) $summary['organizations_attention']++; }
        });
        return $summary;
    }

    /** One aggregate database notice per eligible admin and calendar day. No medical or personal data. */
    public function notifyAdministrators(array $summary): int
    {
        if (!$this->available() || !config('registration_registry.monitoring_notifications_enabled')
            || !Schema::hasTable('notifications') || (!$summary['doctors_attention'] && !$summary['organizations_attention'])) return 0;
        $count=0; $day=today()->toDateString();
        User::query()->whereHas('roles',fn ($q)=>$q->where('name','admins')->where('guard_name','web'))
            ->whereNotNull('email_verified_at')->chunkById(100,function ($users) use (&$count,$summary,$day): void {
                foreach ($users as $user) {
                    if (!RegistrationRegistryReview::canAdmin($user)) continue;
                    $hash=hash('sha256',self::NOTICE_TYPE.':'.$user->getMorphClass().':'.$user->id.':'.$day);
                    $uuid=substr($hash,0,8).'-'.substr($hash,8,4).'-4'.substr($hash,13,3).'-8'.substr($hash,17,3).'-'.substr($hash,20,12);
                    $now=now();
                    $count+=DB::table('notifications')->insertOrIgnore([
                        'id'=>$uuid,'type'=>self::NOTICE_TYPE,'notifiable_type'=>$user->getMorphClass(),'notifiable_id'=>$user->id,
                        'data'=>json_encode(['category'=>'registration','title'=>'Контроль регистрационных сведений',
                            'message'=>'Требуется проверка регистрационных сведений.','date'=>$day,'summary'=>$summary,
                            'url'=>route('registration.review.registry.monitoring',[],false)],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
                        'read_at'=>null,'created_at'=>$now,'updated_at'=>$now,
                    ]);
                }
            });
        return $count;
    }
}
