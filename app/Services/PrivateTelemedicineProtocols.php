<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Isolated, manually attested pilot record. No automatic clinical outcomes, AI or prescriptions. */
final class PrivateTelemedicineProtocols
{
    public const TABLE = 'private_telemedicine_protocols';
    private const FIELDS = ['complaints','consultation_summary','recommendations','noncompletion_reason'];

    public function __construct(
        private readonly PrivateTelemedicineSessions $sessions,
        private readonly RegisteredPrivateDoctorAccess $access,
        private readonly MedicalVisitAuditService $audit,
    ) {}

    private function enabled(): void
    {
        abort_unless(config('private_telemedicine.protocol_enabled') === true
            && Schema::hasTable(self::TABLE),503,'Дистанционный протокол пока недоступен.');
    }

    private function identity(array $context): array
    {
        $session = $context['session'];
        return [
            'version'=>1, 'session_id'=>(int)$session->id,
            'registry_record_id'=>(int)$context['record']->id,
            'doctor_id'=>(int)$context['doctor']->id, 'patient_id'=>(int)$context['patient']->id,
            'doctor_user_id'=>$context['doctorUserId'], 'patient_user_id'=>$context['patientUserId'],
            'organization_id'=>(int)$session->organization_id, 'license_id'=>(int)$session->license_id,
            'appointment_start_epoch'=>$context['epoch'], 'duration_minutes'=>$context['duration'],
            'appointment_timezone'=>$context['zone'],
        ];
    }

    private function existing(array $context, bool $lock = false): ?object
    {
        $query = DB::table(self::TABLE)->where('registry_record_id',$context['record']->id);
        if ($lock) $query->lockForUpdate();
        $row = $query->first();
        abort_if($row && ((int)$row->private_telemedicine_session_id !== (int)$context['session']->id
            || (int)$row->doctor_user_id !== $context['doctorUserId']),409,'Протокол не соответствует сеансу.');
        return $row;
    }

    private function decode(object $row, array $context): array
    {
        try {
            $data=json_decode(Crypt::decryptString($row->encrypted_payload),true,512,JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            abort(409,'Не удалось проверить сохранённый протокол.');
        }
        abort_unless(is_array($data) && ($data['identity'] ?? null)===$this->identity($context)
            && in_array($data['outcome'] ?? null,['completed','not_held'],true)
            && is_array($data['fields'] ?? null),409,'Протокол не соответствует сеансу.');
        return $data;
    }

    private function page(array $context): array
    {
        return ['recordId'=>(int)$context['record']->id,
            'patientName'=>trim($context['patient']->surname.' '.$context['patient']->name.' '.$context['patient']->patronym),
            'start'=>$context['epoch'],'timezone'=>$context['zone']];
    }

    public function history(User $actor): array
    {
        $this->enabled();
        $provider=$this->access->context($actor);
        // Never list another private physician's sessions. Recheck each candidate before revealing identity.
        $sessions=DB::table('private_telemedicine_sessions')->where('doctor_user_id',$actor->id)
            ->where('doctor_id',$provider['doctor']->id)->where('organization_id',$provider['organization']->id)
            ->where('license_id',$provider['license']->id)->orderByDesc('appointment_start_epoch')->orderByDesc('id')
            ->simplePaginate(20,['registry_record_id']);
        $items=[];
        foreach ($sessions as $candidate) {
            try {
                $context=$this->sessions->protocolContext($actor,(int)$candidate->registry_record_id);
                $items[]=$this->page($context)+['saved'=>$this->existing($context)!==null];
            } catch (HttpExceptionInterface $e) {
                if (!in_array($e->getStatusCode(),[403,404,409],true)) throw $e;
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
                // Deleted or no longer authorized record: omit, never disclose its metadata.
            }
        }
        return ['items'=>$items,'pagination'=>$sessions];
    }

    public function view(User $actor, int $recordId): array
    {
        $this->enabled();
        return DB::transaction(function () use ($actor,$recordId): array {
            $context=$this->sessions->protocolContext($actor,$recordId,true);
            $row=$this->existing($context,true);
            $saved=$row ? $this->decode($row,$context) : null;
            $canWrite=!$row && !RegistrationClinicalHolds::blocked((int)$context['doctor']->id,(int)$context['provider']['organization']->id)
                && $context['epoch']<=time()
                && config('private_telemedicine.video_enabled') === true
                && config('private_telemedicine.webrtc_gate_verified') === true;
            if ($row) $this->audit->appendEvent($recordId,(int)$context['patient']->id,'private_protocol_viewed',
                'clinician','doctor',(int)$actor->id,null,['scope'=>'private_practice']);
            return $this->page($context)+compact('saved','canWrite');
        },3);
    }

    public function store(User $actor, int $recordId, array $input): void
    {
        $this->enabled();
        abort_unless(config('private_telemedicine.video_enabled') === true
            && config('private_telemedicine.webrtc_gate_verified') === true,503);
        DB::transaction(function () use ($actor,$recordId,$input): void {
            $context=$this->sessions->protocolContext($actor,$recordId,true);
            RegistrationClinicalHolds::assertAllowed((int)$context['doctor']->id,(int)$context['provider']['organization']->id);
            abort_unless($context['epoch']<=time(),409,'До начала приёма протокол недоступен.');
            abort_if($this->existing($context,true),409,'Протокол уже зафиксирован. Повторная запись запрещена.');
            // Fixed field allowlist. Never accept IDs, room tokens or author from form data.
            $data=Validator::make($input,[
                'outcome'=>'required|in:completed,not_held',
                'attested'=>'required|accepted',
                'identity_confirmed'=>'required_if:outcome,completed|accepted_if:outcome,completed|prohibited_unless:outcome,completed',
                'consent_confirmed'=>'required_if:outcome,completed|accepted_if:outcome,completed|prohibited_unless:outcome,completed',
                'complaints'=>'nullable|string|max:10000|prohibited_unless:outcome,completed',
                'consultation_summary'=>'required_if:outcome,completed|nullable|string|max:15000|prohibited_unless:outcome,completed',
                'recommendations'=>'nullable|string|max:10000|prohibited_unless:outcome,completed',
                'noncompletion_reason'=>'required_if:outcome,not_held|nullable|string|max:1000|prohibited_unless:outcome,not_held',
            ])->validate();
            $fields=[];
            foreach (self::FIELDS as $name) $fields[$name]=$data[$name] ?? null;
            $recordedAt=now('UTC');
            $snapshot=['identity'=>$this->identity($context),'outcome'=>$data['outcome'],'fields'=>$fields,
                'attested'=>true,'identity_confirmed'=>$data['outcome']==='completed',
                'consent_confirmed'=>$data['outcome']==='completed','recorded_at'=>$recordedAt->toIso8601String()];
            DB::table(self::TABLE)->insert([
                'private_telemedicine_session_id'=>$context['session']->id,'registry_record_id'=>$recordId,
                'doctor_user_id'=>$actor->id,'encrypted_payload'=>Crypt::encryptString(json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)),
                'recorded_at'=>$recordedAt,
            ]);
            $this->audit->appendEvent($recordId,(int)$context['patient']->id,'private_protocol_recorded',
                'clinician','doctor',(int)$actor->id,null,['scope'=>'private_practice']);
            // No registry appointment flag, legacy encounter, prescription, or patient-issued document.
        },3);
    }
}
