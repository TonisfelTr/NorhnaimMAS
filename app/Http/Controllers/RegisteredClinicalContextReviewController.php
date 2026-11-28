<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\MedicalEncounter;
use App\Models\User;
use App\Services\RegisteredClinicalAccess;
use App\Services\RegisteredClinicalContextReview;
use App\Services\RegisteredMedicationReview;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class RegisteredClinicalContextReviewController extends Controller
{
    private function scoped(Request $request, int $clinic, int $patient, int $record, RegisteredClinicalAccess $access, RegisteredClinicalContextReview $review): array
    {
        abort_unless(config('registered_clinical.context_review_enabled') === true, 403);
        $actor = User::query()->find($request->user()?->id);
        abort_unless($actor,403);
        $context = $access->context($actor, $clinic, true);
        $profile = $access->patient($context, $patient, true);
        $visit = $access->record($context, $profile, $record, true);
        if (!$request->isMethodSafe()) $access->assertMedicalAction($context);
        $uid = $context['doctor']->user_id;
        $encounter = MedicalEncounter::query()->where('registry_record_id',$visit->id)
            ->where('created_by_user_id',$uid)->where('updated_by_user_id',$uid)
            ->where('attendance_status','present')->where('consultation_status','completed')
            ->whereNotNull('completed_at')->lockForUpdate()->first();
        abort_unless($encounter,409,'Сначала сохраните состоявшийся приём.');
        return $context + ['patient'=>$profile,'record'=>$visit,'snapshot'=>$review->snapshot($context,$profile,$encounter)];
    }

    private function render(array $data, ?array $order, bool $attempted, ?array $medication = null)
    {
        $reference = config('registered_clinical.medication_review_enabled') === true
            ? app(RegisteredMedicationReview::class)->candidates($data['snapshot']) : null;
        DB::table('hospital_medcard_view_audits')->insert([
            'user_id'=>$data['doctor']->user_id,'doctor_id'=>$data['doctor']->id,
            'clinic_id'=>$data['clinicId'],'patient_id'=>$data['patient']->id,
            'mode'=>$medication === null ? 'clinical-context-review' : 'medication-context','accessed_at'=>now(),
        ]);
        return response()->view('registration.clinical.context-review',$data+[
            'checks'=>RegisteredClinicalContextReview::CHECKS,
            'order'=>$order??array_keys(RegisteredClinicalContextReview::CHECKS),
            'aiAttempted'=>$attempted,'aiAccepted'=>$order!==null,
            'medicationReference'=>$reference,'medicationAssessment'=>$medication,
        ])->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
    }

    public function index(Request $request, int $clinic, int $patient, int $record, RegisteredClinicalAccess $access, RegisteredClinicalContextReview $review)
    {
        return DB::transaction(fn ()=>$this->render($this->scoped($request,$clinic,$patient,$record,$access,$review),null,false));
    }

    public function medication(Request $request, int $clinic, int $patient, int $record, RegisteredClinicalAccess $access, RegisteredClinicalContextReview $review, RegisteredMedicationReview $medication)
    {
        abort_unless(config('registered_clinical.medication_review_enabled') === true,403);
        $withAi = $request->routeIs('registration.clinical.context-review.medication-ai');
        if ($withAi) abort_unless(config('registered_clinical.medication_review_ai_enabled') === true,403);
        $rules = ['drug_id'=>['required','integer','min:1']];
        if ($withAi) $rules['medication_review_confirmed'] = ['accepted'];
        $input = $request->validate($rules);
        $drugId = (int)$input['drug_id'];
        $capture = function () use ($request,$clinic,$patient,$record,$access,$review,$medication,$drugId): array {
            abort_unless(config('registered_clinical.medication_review_enabled') === true,403);
            $data = $this->scoped($request,$clinic,$patient,$record,$access,$review);
            return [$data,$medication->assess($data['snapshot'],$drugId)];
        };
        if (!$withAi) {
            return DB::transaction(function () use ($capture) {
                [$data,$assessment] = $capture();
                return $this->render($data,null,false,$assessment);
            });
        }
        [$before,$assessment] = DB::transaction($capture);
        $order = $review->checklistOrder($before['snapshot'],$assessment['flags']);
        return DB::transaction(function () use ($capture,$before,$assessment,$order) {
            abort_unless(config('registered_clinical.medication_review_ai_enabled') === true,403);
            [$current,$currentAssessment] = $capture();
            if ($before['snapshot'] !== $current['snapshot'] || $assessment !== $currentAssessment
                || $before['doctor']->id !== $current['doctor']->id) $order = null;
            return $this->render($current,$order,true,$currentAssessment);
        });
    }

    public function ai(Request $request, int $clinic, int $patient, int $record, RegisteredClinicalAccess $access, RegisteredClinicalContextReview $review)
    {
        abort_unless(config('registered_clinical.context_review_ai_enabled') === true,403);
        $request->validate(['review_confirmed'=>['accepted']]);
        $before = DB::transaction(fn ()=>$this->scoped($request,$clinic,$patient,$record,$access,$review));
        $order = $review->checklistOrder($before['snapshot']);
        // Reauthorize and compare current evidence after the network request.
        return DB::transaction(function () use ($request,$clinic,$patient,$record,$access,$review,$before,$order) {
            abort_unless(config('registered_clinical.context_review_ai_enabled') === true,403);
            $current = $this->scoped($request,$clinic,$patient,$record,$access,$review);
            if ($before['snapshot'] !== $current['snapshot'] || $before['doctor']->id !== $current['doctor']->id) $order = null;
            return $this->render($current,$order,true);
        });
    }
}
