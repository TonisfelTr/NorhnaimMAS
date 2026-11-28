<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banned;
use App\Models\MedicalOrganization;
use App\Models\RegistrationRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Evidence only. This service never grants roles, licenses or registration approval. */
final class RegistrationRegistryReview
{
    public const TABLE = 'registration_registry_checks';
    public const APPROVAL_MAX_AGE_DAYS = 30;
    public const SOURCES = [
        'fns' => ['label'=>'ФНС — ЕГРЮЛ / ЕГРИП', 'url'=>'https://egrul.nalog.ru/'],
        'license' => ['label'=>'Росздравнадзор — медицинская лицензия', 'url'=>'https://roszdravnadzor.gov.ru/services/licenses/registry'],
        'accreditation' => ['label'=>'ФРМР / ЕГИСЗ — аккредитация', 'url'=>'https://fmza.ru/faq/voprosy-o-svidetelstve/'],
        'education' => ['label'=>'ФИС ФРДО — образование', 'url'=>'https://obrnadzor.gov.ru/'],
    ];
    public const MANUAL_RESULTS = ['confirmed_by_reviewer','mismatch','not_found','unavailable','manual_review'];
    public const LABELS = [
        'confirmed_by_reviewer'=>'Сведения сверены администратором (ручная проверка)',
        'matched_identifiers'=>'ИНН и ОГРН/ОГРНИП совпали в загруженном XML',
        'mismatch'=>'Обнаружено расхождение', 'not_found'=>'Администратор не нашёл сведения в источнике',
        'not_in_file'=>'Сведения не найдены в этом файле; это не означает отсутствия в реестре',
        'unavailable'=>'Источник недоступен', 'manual_review'=>'Нужна дополнительная проверка',
        'ambiguous'=>'Несколько подходящих или противоречивых записей', 'stale'=>'Сведения XML старше 30 дней',
        'not_in_archive'=>'Сведения не найдены в проверенном архиве; это не означает отсутствия в реестре',
    ];

    public static function canAdmin(User $actor): bool
    {
        return $actor->hasRole('admins') && $actor->hasVerifiedEmail()
            && !Banned::query()->active()->where('user_id',$actor->id)->exists();
    }

    public function authorize(User $actor): void
    {
        abort_unless(self::canAdmin($actor),403);
        abort_unless(config('registration_registry.enabled') && Schema::hasTable(self::TABLE),503,
            'Раздел проверки реестров пока не подключён.');
    }

    public function subject(User $actor, string $type, int $id, bool $write = false): array
    {
        $this->authorize($actor);
        return $this->snapshot($type,$id,$write,(int)$actor->id);
    }

    /** Internal snapshot. The public subject method remains administrator-only. */
    private function snapshot(string $type,int $id,bool $write,?int $excludeOwner = null): array
    {
        if ($write) abort_unless(DB::transactionLevel() > 0,500);
        if ($type === 'application') {
            $query = RegistrationRequest::query()->whereIn('request_type',['doctor','private_doctor']);
            if ($write) $query->lockForUpdate();
            $row = $query->findOrFail($id);
            abort_if($excludeOwner !== null && (int)$row->user_id === $excludeOwner,403);
            $editable = in_array($row->status,['manual_review','professional_confirmed'],true)
                || ($row->request_type === 'doctor' && in_array($row->status,['awaiting_clinic','clinic_confirmed'],true));
            abort_unless($editable || in_array($row->status,['awaiting_clinic','clinic_confirmed','approved','rejected'],true),404);
            $fields = PublicRegistrationService::privateFields($row);
            $data = array_intersect_key($fields, array_flip(['surname','name','patronym','birth_at','profession','snils',
                'accreditation_number','accreditation_valid_until','inn','ogrn','license_number',
                'license_valid_until','practice_address','practice_timezone']));
            ksort($data);
            $private = $row->request_type === 'private_doctor';
            $subject = ['type'=>$type, 'id'=>$id, 'owner_id'=>(int)$row->user_id,
                'request_type'=>$row->request_type,'clinic_id'=>$row->clinic_id,'fields'=>$data];
            $display = array_intersect_key($data,array_flip(['surname','name','patronym','birth_at','profession',
                'accreditation_number','accreditation_valid_until','inn','ogrn','license_number','license_valid_until','practice_address']));
            $sources = $private ? ['fns','license','accreditation','education'] : ['accreditation','education'];
            $kind = $private ? 'individual_entrepreneur' : null;
        } elseif ($type === 'organization') {
            $query = MedicalOrganization::query();
            if ($write) $query->lockForUpdate();
            $row = $query->findOrFail($id);
            abort_if($excludeOwner !== null && (int)$row->created_by_user_id === $excludeOwner,403);
            $editable = $row->status === MedicalOrganization::STATUS_PENDING_REVIEW;
            abort_unless($editable || in_array($row->status,['active','suspended','rejected'],true),404);
            $licenses = DB::table('medical_organization_licenses')->where('medical_organization_id',$id)->orderBy('id')
                ->select('id','license_number','registry_number','issuer','issued_at','valid_until');
            $places = DB::table('medical_organization_license_clinics')->where('medical_organization_id',$id)->orderBy('id')
                ->select('id','medical_organization_license_id','clinic_id','activity_address','activity_types');
            $clinics = DB::table('clinics')->where('medical_organization_id',$id)->whereNull('deleted_at')->orderBy('id')
                ->select('id','name','address');
            if ($write) { $licenses->lockForUpdate(); $places->lockForUpdate(); $clinics->lockForUpdate(); }
            $data = $row->only(['name','organization_type','inn','ogrn','kpp','legal_address']);
            $display = $data;
            $subject = ['type'=>$type,'id'=>$id,'owner_id'=>$row->created_by_user_id,'fields'=>$data,
                'licenses'=>$licenses->get()->all(),'places'=>$places->get()->all(),'clinics'=>$clinics->get()->all()];
            $sources = ['fns','license'];
            $kind = $row->organization_type;
        } else { abort(404); }
        if ($write) abort_unless($editable,409,'Заявка уже рассмотрена.');
        $fingerprint = hash_hmac('sha256',json_encode($subject,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),app('encrypter')->getKey());
        return ['type'=>$type,'id'=>$id,'editable'=>$editable,'status'=>$row->status,
            'request_type'=>$type === 'application' ? $row->request_type : null,
            'decision_version'=>$type === 'application' ? RegistrationReviewService::registryDecisionVersion($row) : null,
            'display'=>$display,'sources'=>$sources,
            'kind'=>$kind,'inn'=>(string)($data['inn'] ?? ''),'ogrn'=>(string)($data['ogrn'] ?? ''),
            'fingerprint'=>$fingerprint,'licenses'=>$subject['licenses'] ?? [],'places'=>$subject['places'] ?? []];
    }

    /**
     * An operator's comparison is not proof of official origin or scope.
     * The most recent manual confirmation must match the current snapshot and be fresh.
     * A later nonmatching or inconclusive result requires another manual review.
     * This method never changes a role, a license or a registration status.
     */
    public function approvalChecklist(array $subject): array
    {
        $checks = [];
        // CURRENT_TIMESTAMP is fixed at the start of a PostgreSQL transaction.
        // Use wall-clock time at the precision of the stored timestamp.
        $now = CarbonImmutable::parse(DB::selectOne(
            "SELECT date_trunc('second', clock_timestamp()) AS registry_now"
        )->registry_now, 'UTC');
        $cutoff = $now->subDays(self::APPROVAL_MAX_AGE_DAYS);
        foreach ($subject['sources'] as $source) {
            $query = DB::table(self::TABLE)->where('target_type',$subject['type'])
                ->where('target_id',$subject['id'])->where('source',$source);
            $manual = (clone $query)->where('method','manual')->orderByDesc('id')->first();
            $reason = null;
            if (!$manual || $manual->result !== 'confirmed_by_reviewer' || !$manual->encrypted_reference) {
                $reason = 'Необходима положительная ручная проверка официального источника.';
            } elseif (!hash_equals($subject['fingerprint'],(string)$manual->subject_fingerprint)) {
                $reason = 'Реквизиты изменились. Проведите проверку заново.';
            } else {
                try {
                    $checkedAt = CarbonImmutable::parse($manual->checked_at, 'UTC');
                    if ($checkedAt->lt($cutoff) || $checkedAt->gt($now)) {
                        $reason = 'Срок актуальности проверки истёк или дата проверки некорректна.';
                    }
                } catch (\Exception) {
                    $reason = 'Дата проверки некорректна.';
                }
                if ($reason === null && (clone $query)->where('id','>',$manual->id)
                    ->where(function ($q) use ($subject) {
                        $q->where('result','<>','matched_identifiers')
                            ->orWhere('subject_fingerprint','<>',$subject['fingerprint']);
                    })->exists()) {
                    $reason = 'После подтверждения получен неоднозначный результат или расхождение. Требуется повторная ручная проверка.';
                }
            }
            if ($reason === null && $source === 'accreditation'
                && !$this->currentDate($subject['display']['accreditation_valid_until'] ?? null)) {
                $reason = 'Срок аккредитации истёк или не указан.';
            }
            if ($reason === null && $source === 'license') {
                if ($subject['type'] === 'organization') {
                    if (!$subject['licenses']) $reason = 'В заявке отсутствуют лицензии.';
                    foreach ($subject['licenses'] as $license) {
                        if ($license->valid_until !== null && !$this->currentDate((string)$license->valid_until)) {
                            $reason = 'Одна из лицензий просрочена или содержит некорректную дату.';
                        }
                    }
                } else {
                    $validUntil = $subject['display']['license_valid_until'] ?? null;
                    if ($validUntil !== null && $validUntil !== '' && !$this->currentDate($validUntil)) {
                        $reason = 'Срок лицензии истёк или указан некорректно.';
                    }
                }
            }
            $checks[$source] = ['ready'=>$reason === null,'reason'=>$reason,
                'check_id'=>$reason === null ? (int)$manual->id : null];
        }
        return $checks;
    }

    /** Internal monitoring use only; returns reasons and check IDs, never the decrypted subject. */
    public function activeChecklist(string $type,int $id): array
    {
        $subject = $this->snapshot($type,$id,false);
        abort_unless(($type === 'application' && $subject['status'] === 'approved')
            || ($type === 'organization' && $subject['status'] === 'active'),409);
        return $this->approvalChecklist($subject);
    }

    private function currentDate(mixed $date): bool
    {
        if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$m)) return false;
        return checkdate((int)$m[2],(int)$m[3],(int)$m[1]) && $date >= today()->toDateString();
    }

    /** Called only within the authorized approval transaction. Locks the same target as saveManual. */
    public function evidenceForApproval(string $type,int $id): array
    {
        if (!config('registration_registry.approval_required')) return [];
        if (DB::transactionLevel() <= 0) throw new DomainException('Проверка должна выполняться в транзакции одобрения.');
        if (!config('registration_registry.enabled') || !Schema::hasTable(self::TABLE)) {
            throw new DomainException('Обязательная проверка реестров недоступна. Одобрение приостановлено.');
        }
        $subject = $this->snapshot($type,$id,true);
        $ready = []; $problems = [];
        foreach ($this->approvalChecklist($subject) as $source=>$check) {
            if ($check['ready']) $ready[$source] = $check['check_id'];
            else $problems[] = self::SOURCES[$source]['label'].': '.$check['reason'];
        }
        if ($problems) throw new DomainException('Одобрение невозможно. '.implode(' ', $problems));
        return ['check_ids'=>$ready,'fingerprint'=>$subject['fingerprint']];
    }

    public function history(array $subject)
    {
        return DB::table(self::TABLE)->where('target_type',$subject['type'])->where('target_id',$subject['id'])
            ->orderByDesc('id')->paginate(20)->through(function ($row) use ($subject) {
                $row->current = hash_equals($subject['fingerprint'],$row->subject_fingerprint);
                $row->reference = $row->encrypted_reference !== null ? Crypt::decryptString($row->encrypted_reference) : null;
                return $row;
            });
    }

    public function saveManual(User $actor, string $type, int $id, array $data): void
    {
        DB::transaction(function () use ($actor,$type,$id,$data) {
            $s = $this->subject($actor,$type,$id,true);
            $this->assertVersion($s,$data['fingerprint']);
            abort_unless(in_array($data['source'],$s['sources'],true),422);
            abort_unless(in_array($data['result'],self::MANUAL_RESULTS,true),422);
            if ($data['result'] === 'confirmed_by_reviewer' && !($data['checked'] ?? false)) {
                throw ValidationException::withMessages(['checked'=>'Подтвердите сверку официальных сведений.']);
            }
            $reference = trim($data['reference']);
            if ($reference === '') throw ValidationException::withMessages(['reference'=>'Укажите основание проверки.']);
            $this->insert($actor,$s,$data['source'],'manual',$data['result'],[
                'encrypted_reference'=>Crypt::encryptString($reference),
            ]);
        });
    }

    public function saveXml(User $actor,string $type,int $id,string $fingerprint,string $xml): void
    {
        $s = $this->subject($actor,$type,$id);
        $this->assertVersion($s,$fingerprint);
        abort_unless($s['editable'] && in_array('fns',$s['sources'],true) && $s['kind'],422);
        abort_unless(class_exists(\DOMDocument::class),503,'Расширение PHP DOM не установлено.');
        try {
            $comparison = app(FnsRegistryXmlComparison::class)->compare($xml,$s['inn'],$s['ogrn'],$s['kind'],today()->toDateString());
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['xml'=>$e->getMessage()]);
        }
        DB::transaction(function () use ($actor,$type,$id,$fingerprint,$comparison) {
            $s = $this->subject($actor,$type,$id,true);
            $this->assertVersion($s,$fingerprint);
            $this->insert($actor,$s,'fns','operator_xml',$comparison['status'],[
                'document_hash'=>$comparison['document_hash'],'export_date'=>$comparison['export_date'],
                'record_date'=>$comparison['record_date'],
            ]);
        });
    }

    public function saveArchive(User $actor,string $type,int $id,string $fingerprint): void
    {
        $s = $this->subject($actor,$type,$id);
        $this->assertVersion($s,$fingerprint);
        abort_unless($s['editable'],409,'Заявка уже рассмотрена.');
        abort_unless(in_array('fns',$s['sources'],true) && in_array($s['kind'],['legal_entity','individual_entrepreneur'],true),422);
        abort_unless(config('registration_registry.archive_enabled'),503,'Серверная сверка архивов не подключена.');
        abort_unless(class_exists(\ZipArchive::class) && class_exists(\DOMDocument::class),503,'Необходимы расширения PHP ZIP и DOM.');
        $file = $s['kind'] === 'legal_entity' ? 'EGRUL.zip' : 'EGRIP.zip';
        $storage = realpath(storage_path());
        $directory = (string)config('registration_registry.archive_directory');
        $resolved = realpath($directory);
        // Only a direct child of the private storage directory. No paths from the HTTP request.
        abort_unless($storage !== false && $resolved !== false
            && $resolved === $storage.'/app/private/'.basename($directory)
            && !is_link($directory),503,'Закрытый каталог реестров не настроен.');
        $path = $resolved.'/'.$file;
        abort_unless(is_file($path) && !is_link($path) && is_readable($path) && realpath($path) === $path,
            503,'Серверный архив для этого реестра отсутствует.');
        try {
            $comparison = app(FnsRegistryArchiveComparison::class)->compare($path,$s['inn'],$s['ogrn'],$s['kind'],today()->toDateString());
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['archive'=>$e->getMessage()]);
        }
        DB::transaction(function () use ($actor,$type,$id,$fingerprint,$comparison) {
            $s = $this->subject($actor,$type,$id,true);
            $this->assertVersion($s,$fingerprint);
            abort_unless(config('registration_registry.archive_enabled'),503);
            $this->insert($actor,$s,'fns','server_archive',$comparison['status'],[
                'document_hash'=>$comparison['document_hash'],'export_date'=>$comparison['export_date'],
                'record_date'=>$comparison['record_date'],
            ]);
        });
    }

    private function assertVersion(array $subject,string $fingerprint): void
    {
        abort_unless(hash_equals($subject['fingerprint'],$fingerprint),409,'Сведения заявки изменились. Обновите страницу.');
    }

    private function insert(User $actor,array $s,string $source,string $method,string $result,array $extra): void
    {
        DB::table(self::TABLE)->insert(array_merge([
            'target_type'=>$s['type'],'target_id'=>$s['id'],'reviewer_user_id'=>$actor->id,
            'source'=>$source,'method'=>$method,'result'=>$result,'subject_fingerprint'=>$s['fingerprint'],
            // Truncate rather than let timestamp(0) round into the future.
            'checked_at'=>DB::raw("date_trunc('second', clock_timestamp())"),
        ],$extra));
    }
}
