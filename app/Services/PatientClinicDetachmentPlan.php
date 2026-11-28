<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Clinic;
use App\Models\Patient;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Support\ClinicAppointmentTime;
use App\Support\TelemedicineJournalRules;
use Illuminate\Support\Facades\DB;

/** Internal self-service plan. Call only after locking the clinic, owned patient and link. */
final class PatientClinicDetachmentPlan
{
    private const FINAL = ['completed', 'not_held'];
    private const CONNECTION_EVENTS = ['participant_joined', 'participant_left', 'media_connected', 'connection_failed', 'call_ended'];

    public static function inspect(Patient $patient, Clinic $clinic, object $membership): array
    {
        abort_unless(DB::transactionLevel() > 0, 500);
        $now = now()->timestamp;
        $records = RegistryRecord::query()->withTrashed()
            ->where('patient_id', $patient->id)->where('clinic_id', $clinic->id)
            ->orderBy('id')->lockForUpdate()->get();
        // Read evidence in batches without a binding for every historical appointment.
        // A soft-deleted visit can still contain unfinished clinical work.
        $related = static fn (string $table) => DB::table($table)->whereIn('registry_record_id',
            DB::table('registry_records')->where('patient_id', $patient->id)
                ->where('clinic_id', $clinic->id)->select('id'));
        $encounters = $related('medical_encounters')->get(['registry_record_id', 'consultation_status'])->groupBy('registry_record_id');
        $confirmations = $related('medical_visit_confirmations')->get(['registry_record_id', 'outcome'])->groupBy('registry_record_id');
        $events = $related('medical_visit_events')->orderBy('occurred_at')->orderBy('id')
            ->get(['registry_record_id', 'source', 'event_type', 'room_id', 'participant_role'])->groupBy('registry_record_id');
        $rooms = $related('telemedicine_room_bindings')->pluck('registry_record_id')->flip();
        $sessions = $related('telemedicine_provider_sessions')->get(['registry_record_id', 'status'])->groupBy('registry_record_id');
        $cancellable = [];
        $blockers = [];
        foreach ($records as $record) {
            $id = (int) $record->id;
            $clinical = $encounters->get($id, collect());
            $confirmed = $confirmations->get($id, collect());
            $visitEvents = $events->get($id, collect());
            $provider = $sessions->get($id, collect());
            $final = ($clinical->isNotEmpty() || $confirmed->isNotEmpty())
                && !$clinical->contains(fn ($row) => !in_array($row->consultation_status, self::FINAL, true))
                && !$confirmed->contains(fn ($row) => !in_array($row->outcome, ['held', 'not_held'], true));
            $open = TelemedicineJournalRules::hasOpenConnection($visitEvents
                ->where('source', 'signaling')->whereIn('event_type', self::CONNECTION_EVENTS)->values());
            $reason = null;
            if ($clinical->contains(fn ($row) => !in_array($row->consultation_status, self::FINAL, true))
                || $confirmed->contains(fn ($row) => !in_array($row->outcome, ['held', 'not_held'], true))) {
                $reason = 'unfinished_clinical_record';
            } elseif ($open || $provider->contains('status', 'preparing')) {
                $reason = 'unresolved_video_session';
            } elseif ($record->trashed()) {
                continue;
            } else {
                $start = ClinicAppointmentTime::startInstant($record);
                $duration = (int) $record->getAttribute('appointment_duration_minutes');
                $format = (string) $record->getAttribute('appointment_format');
                if (!$start) {
                    if (!$final) $reason = 'unconfirmed_appointment_time';
                } else {
                    $epoch = $start->getTimestamp();
                    // No guessed short duration may turn an ongoing visit into history.
                    $end = $epoch + (($duration >= 5 && $duration <= 480) ? $duration : 480) * 60;
                    $opens = $epoch;
                    if ($format === 'telemedicine') {
                        $opens -= max(0, min(240, (int) config('clinic_telemedicine.join_before_minutes', 15))) * 60;
                        $end = max($end, $epoch + max(1, min(1440, (int) config('clinic_telemedicine.join_after_minutes', 120))) * 60);
                    }
                    if (!$final && $now >= $opens && $now < $end) {
                        $reason = 'appointment_in_progress';
                    } elseif ($epoch > $now) {
                        // A future reservation is automatically cancellable only if no medical or
                        // provider evidence exists. A plain scheduling event is not clinical work.
                        if (!in_array($format, ['in_person', 'telemedicine'], true) || $duration < 5 || $duration > 480
                            || (bool) $record->getAttribute('appointment') || $clinical->isNotEmpty() || $confirmed->isNotEmpty()
                            || $provider->isNotEmpty() || $rooms->has($id)
                            || $visitEvents->contains(fn ($row) => $row->event_type !== 'session_scheduled' || $row->source !== 'staff')) {
                            $reason = 'future_visit_requires_review';
                        } else {
                            $cancellable[] = ['record_id' => $id, 'doctor_id' => (int) $record->doctor_id,
                                'starts_at_epoch' => $epoch, 'duration_minutes' => $duration, 'format' => $format,
                                'updated_at' => $record->getRawOriginal('updated_at')];
                        }
                    }
                }
            }
            if ($reason !== null) $blockers[] = ['record_id' => $id, 'reason' => $reason];
        }
        // This is a stale-plan check, not an authorization credential. It binds the
        // confirmation to the exact patient/clinic/link and visible future reservations.
        $token = hash('sha256', json_encode([
            'patient_id' => (int) $patient->id, 'clinic_id' => (int) $clinic->id,
            'membership_id' => (int) $membership->id, 'membership_doctor_id' => $membership->doctor_id,
            'membership_active' => (bool) $membership->is_active,
            'membership_attached_at' => $membership->attached_at, 'membership_updated_at' => $membership->updated_at,
            'cancellable' => $cancellable, 'blockers' => $blockers,
        ], JSON_THROW_ON_ERROR));
        return ['cancellable' => $cancellable, 'blockers' => $blockers, 'confirmation_token' => $token];
    }

    public static function cancelConfirmed(User $user, Patient $patient, Clinic $clinic, array $plan, ?string $confirmationToken): void
    {
        abort_unless(DB::transactionLevel() > 0, 500);
        abort_if($plan['blockers'] !== [], 409,
            'Есть приёмы или видеосеансы, требующие урегулирования. Самостоятельное открепление пока недоступно.');
        if ($plan['cancellable'] !== [] || $confirmationToken !== null) {
            abort_unless($confirmationToken !== null && hash_equals($plan['confirmation_token'], $confirmationToken), 409,
                'Подтвердите отмену будущих приёмов по актуальному списку.');
        }
        foreach ($plan['cancellable'] as $item) {
            $record = RegistryRecord::query()->whereKey($item['record_id'])->where('patient_id', $patient->id)
                ->where('clinic_id', $clinic->id)->lockForUpdate()->firstOrFail();
            abort_unless($record->delete(), 409);
            DB::table('registry_scheduling_audits')->insert([
                'registry_record_id' => $record->id, 'clinic_id' => $clinic->id,
                'actor_user_id' => $user->id, 'action' => 'cancelled', 'created_at' => now(),
            ]);
        }
    }
}
