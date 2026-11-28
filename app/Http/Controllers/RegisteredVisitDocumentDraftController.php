<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\MedicalEncounter;
use App\Models\User;
use App\Services\RegisteredClinicalAccess;
use App\Services\RegisteredVisitDocumentDrafts;
use App\Support\ClinicAppointmentTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class RegisteredVisitDocumentDraftController extends Controller
{
    public function __construct(private readonly RegisteredClinicalAccess $access, private readonly RegisteredVisitDocumentDrafts $drafts) {}

    private function scoped(Request $request, int $clinic, int $patient, int $record, string $kind): array
    {
        abort_unless(config('registered_clinical.document_drafts_enabled') === true,403);
        abort_unless(isset(RegisteredVisitDocumentDrafts::KINDS[$kind]),404);
        $actor = User::query()->find($request->user()?->id);
        abort_unless($actor,403);
        $context = $this->access->context($actor,$clinic,true);
        $profile = $this->access->patient($context,$patient,true);
        $visit = $this->access->record($context,$profile,$record,true);
        if (!$request->isMethodSafe()) $this->access->assertMedicalAction($context);
        abort_unless($this->access->canEdit($visit),409,'Не подтверждено время состоявшегося приёма.');
        $uid = $context['doctor']->user_id;
        $encounter = MedicalEncounter::query()->where('registry_record_id',$visit->id)
            ->where('created_by_user_id',$uid)->where('updated_by_user_id',$uid)
            ->where('attendance_status','present')->where('consultation_status','completed')
            ->whereNotNull('completed_at')->lockForUpdate()->first();
        abort_unless($encounter,409,'Сначала сохраните состоявшийся приём.');
        abort_if($encounter->completed_at->isFuture() || trim((string) $encounter->conclusion)==='',409,'Протокол не завершён корректно.');
        $scheduled = ClinicAppointmentTime::displayDate($visit);
        abort_unless($scheduled && $encounter->completed_at->getTimestamp() >= $scheduled->getTimestamp(),409,'Не подтверждено время приёма.');
        $zone = $scheduled->getTimezone();
        $doctor = $context['doctor'];
        $draft = [
            'kind'=>$kind,'record_id'=>(int)$visit->id,'patient_id'=>(int)$profile->id,
            'doctor_id'=>(int)$doctor->id,'clinic_id'=>$clinic,'actor_id'=>(int)$uid,
            'context_label'=>$context['label'],
            'patient_name'=>trim($profile->surname.' '.$profile->name.' '.$profile->patronym),
            'birth_date'=>$profile->getRawOriginal('birth_at') ? $profile->birth_at : 'Не указана',
            'doctor_name'=>trim($doctor->surname.' '.$doctor->name.' '.$doctor->patronym),
            'scheduled_at'=>$scheduled->format('d.m.Y H:i P'),
            'completed_at'=>$encounter->completed_at->copy()->setTimezone($zone)->format('d.m.Y H:i P'),
            'visit_type'=>$encounter->visit_type,
            'encounter_version'=>(string)$encounter->getRawOriginal('updated_at'),
            'sections'=>$this->drafts->sections($encounter,$kind),
        ];
        // Bind the confirmation to the exact displayed source, including actor and scope.
        $key = (string)config('app.key');
        abort_if($key === '',500);
        $token = hash_hmac('sha256',serialize($draft),$key);
        return $context+['patient'=>$profile,'record'=>$visit,'draft'=>$draft,'snapshotToken'=>$token];
    }

    private function audit(array $data, string $mode): void
    {
        DB::table('hospital_medcard_view_audits')->insert([
            'user_id'=>$data['doctor']->user_id,'doctor_id'=>$data['doctor']->id,
            'clinic_id'=>$data['clinicId'],'patient_id'=>$data['patient']->id,'mode'=>$mode,'accessed_at'=>now(),
        ]);
    }

    private function render(array $data, bool $attempted=false, ?array $highlights=null)
    {
        $this->audit($data,$attempted?'visit-draft-ai-result':'visit-draft-preview');
        return response()->view('registration.clinical.document-drafts',$data+[
            'kinds'=>RegisteredVisitDocumentDrafts::KINDS,'text'=>$this->drafts->text($data['draft']),
            'selectable'=>$this->drafts->selectable($data['draft']['sections']),
            'aiAttempted'=>$attempted,'highlights'=>$highlights,
        ])->header('Cache-Control','private, no-store, max-age=0')->header('Referrer-Policy','no-referrer');
    }

    public function index(Request $request, int $clinic, int $patient, int $record)
    {
        $kind = $request->query('kind','visit_extract');
        abort_unless(is_string($kind),404);
        return DB::transaction(fn ()=>$this->render($this->scoped($request,$clinic,$patient,$record,$kind)));
    }

    public function ai(Request $request, int $clinic, int $patient, int $record)
    {
        abort_unless(config('registered_clinical.document_drafts_ai_enabled') === true,403);
        $kind = $request->input('kind');
        abort_unless(is_string($kind) && in_array($kind,['visit_extract','visit_conclusion'],true),422);
        // No validation errors echo submitted data or flash clinical content into sessions.
        abort_unless(in_array($request->input('review_confirmed'),['1',1,true,'on'],true),422,'Подтвердите выбор фрагментов и локальную обработку.');
        $token = $request->input('snapshot_token');
        abort_unless(is_string($token) && preg_match('/\A[a-f0-9]{64}\z/',$token),409,'Сначала откройте актуальный черновик.');
        [$before,$fragments] = DB::transaction(function () use ($request,$clinic,$patient,$record,$kind,$token) {
            $data = $this->scoped($request,$clinic,$patient,$record,$kind);
            abort_unless(hash_equals($data['snapshotToken'],$token),409,'Протокол изменился. Откройте черновик заново.');
            $fragments = $this->drafts->fragments($data['draft']['sections'],$request->input('selected'));
            $this->audit($data,'visit-draft-ai-request');
            return [$data,$fragments];
        });
        // Do not hold DB locks during inference. The request goes only to the configured local endpoint.
        $ids = $this->drafts->highlightIds($fragments);
        return DB::transaction(function () use ($request,$clinic,$patient,$record,$kind,$before,$fragments,$ids) {
            abort_unless(config('registered_clinical.document_drafts_ai_enabled') === true,403);
            $current = $this->scoped($request,$clinic,$patient,$record,$kind);
            abort_unless(hash_equals($current['snapshotToken'],$before['snapshotToken']),409,'Протокол изменился. Откройте черновик заново.');
            $highlights = $ids === null ? null : array_map(fn ($id)=>$fragments[$id],$ids);
            return $this->render($current,true,$highlights);
        });
    }
}
