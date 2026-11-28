<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Banned;
use App\Models\Clinic;
use App\Models\MedicalEncounter;
use App\Models\Patient;
use App\Models\RegistrationRequest;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Services\RegisteredVisitDocumentDrafts;
use App\Support\ClinicAppointmentTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Legacy, read-only access to an unsigned draft from an explicitly owned visit.
 * No reuse of the unscoped medical-document AI pipeline. No outbound requests.
 */
final class LegacyVisitDocumentDraftController extends Controller
{
    public function index(Request $request, int $patient, int $record, RegisteredVisitDocumentDrafts $drafts)
    {
        abort_unless(config('registered_clinical.legacy_document_drafts_enabled') === true, 403);
        $kind = $request->query('kind', 'visit_extract');
        abort_unless(is_string($kind) && isset(RegisteredVisitDocumentDrafts::KINDS[$kind]), 404);

        return DB::transaction(function () use ($request, $patient, $record, $kind, $drafts) {
            $actor = User::query()->whereKey($request->user()?->id)->lockForUpdate()->first();
            abort_unless($actor && $actor->hasRole('doctors') && $actor->hasVerifiedEmail(), 403);
            abort_if(Banned::query()->active()->where('user_id', $actor->id)->exists(), 403);
            // Registered accounts must use their own verified workspace, never this transitional path.
            abort_if(RegistrationRequest::query()->where('user_id', $actor->id)->exists(), 403);
            $doctor = $actor->doctor()->lockForUpdate()->first();
            abort_unless($doctor && $doctor->clinic_id !== null
                && in_array($doctor->registration_status, [null, 'approved'], true), 403);
            $clinicId = (int) $doctor->clinic_id;
            $clinic = Clinic::query()->whereKey($clinicId)->whereNull('deleted_at')
                ->where('registration_status', 'active')->where('clinic_type', Clinic::TYPE_OUTPATIENT)
                ->lockForUpdate()->first();
            abort_unless($clinic && ($clinicId !== 0 || $clinic->system_code === 'private_practice'), 403);
            if ($clinic->medical_organization_id !== null) {
                abort_unless(DB::table('medical_organizations')->where('id', $clinic->medical_organization_id)
                    ->where('status', 'active')->whereNull('deleted_at')->lockForUpdate()->first(), 403);
            }
            // No fallback to role or legacy clinic_id alone after membership has been revoked.
            $today = now(ClinicAppointmentTime::timezone($clinic))->toDateString();
            abort_unless(DB::table('clinic_doctors')->where('doctor_id', $doctor->id)->where('clinic_id', $clinicId)
                ->where('status', 'active')
                ->where(fn ($q) => $q->whereNull('started_at')->orWhereDate('started_at', '<=', $today))
                ->where(fn ($q) => $q->whereNull('ended_at')->orWhereDate('ended_at', '>=', $today))
                ->lockForUpdate()->first(), 403);

            // This compatibility route is deliberately narrower than general legacy card reading.
            $profile = Patient::query()->without('doctor')->whereKey($patient)->where('doctor_id', $doctor->id)
                ->where(fn ($q) => $q->where('clinic_id', $clinicId)->orWhereNull('clinic_id'))
                ->lockForUpdate()->firstOrFail();
            // An explicit link, if present, takes precedence over a historical direct pointer.
            $links = DB::table('patient_clinics')->where('patient_id', $profile->id)->where('clinic_id', $clinicId)
                ->lockForUpdate()->get();
            foreach ($links as $link) {
                abort_unless($link->is_active && $link->doctor_id !== null && (int) $link->doctor_id === (int) $doctor->id, 404);
            }
            if ($clinicId === 0) {
                $privateLink = DB::table('private_practice_patients')->where('patient_id', $profile->id)
                    ->where('doctor_id', $doctor->id)->lockForUpdate()->first();
                abort_if($privateLink && !$privateLink->is_active, 404);
            }
            $visit = RegistryRecord::query()->whereKey($record)->where('patient_id', $profile->id)
                ->where('doctor_id', $doctor->id)->where('clinic_id', $clinicId)
                ->where('appointment_format', 'in_person')->lockForUpdate()->firstOrFail();
            $encounter = MedicalEncounter::query()->where('registry_record_id', $visit->id)
                ->where('created_by_user_id', $actor->id)->where('updated_by_user_id', $actor->id)
                ->where('attendance_status', 'present')->where('consultation_status', 'completed')
                ->whereNotNull('completed_at')->lockForUpdate()->firstOrFail();
            $start = ClinicAppointmentTime::startInstant($visit);
            $scheduled = ClinicAppointmentTime::displayDate($visit);
            abort_unless($start && $scheduled && filled($encounter->conclusion)
                && !$encounter->completed_at->isFuture()
                && $encounter->completed_at->getTimestamp() >= $start->getTimestamp(), 409,
                'Не удалось подтвердить время и завершение приёма.');
            // If an explicit encounter origin exists, it must agree with the visit. Never reattribute it.
            $origin = DB::table('clinical_record_origins')->where('record_type', MedicalEncounter::class)
                ->where('record_id', $encounter->id)->lockForUpdate()->first();
            if ($origin) {
                abort_unless($origin->source === 'created' && $origin->clinic_id !== null && (int) $origin->clinic_id === $clinicId
                    && $origin->patient_id !== null && (int) $origin->patient_id === (int) $profile->id
                    && $origin->doctor_id !== null && (int) $origin->doctor_id === (int) $doctor->id
                    && $origin->user_id !== null && (int) $origin->user_id === (int) $actor->id
                    && $origin->captured_at !== null
                    && ($origin->registry_record_id === null || (int) $origin->registry_record_id === (int) $visit->id), 404);
            }
            $label = $clinicId === 0 ? 'Частная практика' : $clinic->name;
            $draft = [
                'kind' => $kind, 'record_id' => (int) $visit->id,
                'patient_name' => trim($profile->surname.' '.$profile->name.' '.$profile->patronym),
                'birth_date' => $profile->getRawOriginal('birth_at') ? $profile->birth_at : 'Не указана',
                'doctor_name' => trim($doctor->surname.' '.$doctor->name.' '.$doctor->patronym),
                'context_label' => $label, 'scheduled_at' => $scheduled->format('d.m.Y H:i P'),
                'completed_at' => $encounter->completed_at->copy()->setTimezone($scheduled->getTimezone())->format('d.m.Y H:i P'),
                'visit_type' => $encounter->visit_type, 'sections' => $drafts->sections($encounter, $kind),
            ];
            DB::table('hospital_medcard_view_audits')->insert([
                'user_id' => $actor->id, 'doctor_id' => $doctor->id, 'clinic_id' => $clinicId,
                'patient_id' => $profile->id, 'mode' => 'legacy-visit-draft', 'accessed_at' => now(),
            ]);
            return response()->view('registration.clinical.document-drafts', [
                'label' => $label, 'clinicId' => $clinicId, 'patient' => $profile, 'record' => $visit,
                'draft' => $draft, 'kinds' => RegisteredVisitDocumentDrafts::KINDS,
                'text' => $drafts->text($draft), 'selectable' => [], 'aiAttempted' => false, 'highlights' => null,
                'legacyPreview' => true,
            ])->header('Cache-Control', 'private, no-store, max-age=0')->header('Referrer-Policy', 'no-referrer');
        });
    }
}
