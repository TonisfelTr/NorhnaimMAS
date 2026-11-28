<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Banned;
use App\Models\RegistrationRequest;
use App\Models\RegistryRecord;
use App\Services\PrivatePracticeRegistration;
use App\Services\PrivatePracticeBooking;
use App\Services\PublicRegistrationService;
use App\Services\RegisteredPrivateDoctorAccess;
use App\Support\ClinicAppointmentTime;
use App\Support\DoctorAppointmentTimezone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RegisteredPrivateDoctorController extends Controller
{
    public function details(Request $request, PrivatePracticeRegistration $registration)
    {
        $user = $request->user();
        abort_unless($user->hasVerifiedEmail(),403);
        abort_if(Banned::query()->active()->where('user_id',$user->id)->exists(),403);
        try {
            $data = $registration->validateDetails($request->only(['inn','ogrn','license_number','license_valid_until','practice_address','practice_timezone']));
        } catch (ValidationException $e) {
            return redirect()->route('registration.status')->withErrors($e->errors());
        }
        DB::transaction(function () use ($user,$data): void {
            $a = RegistrationRequest::query()->where('user_id',$user->id)->oldest('id')->lockForUpdate()->firstOrFail();
            abort_unless($a->request_type === 'private_doctor' && $a->clinic_id === null && in_array($a->status,['manual_review','professional_confirmed'],true),403);
            $fields = array_replace(PublicRegistrationService::privateFields($a),$data);
            $payload = $a->payload;
            $payload['private'] = Crypt::encryptString(json_encode($fields,JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            unset($payload['platform_review']);
            $a->forceFill(['payload'=>$payload,'status'=>'manual_review','reviewed_by'=>null,'reviewed_at'=>null,'review_comment'=>null])->save();
        });
        return redirect()->route('registration.status')->with('success','Сведения сохранены и переданы на проверку.');
    }

    public function index(Request $request, RegisteredPrivateDoctorAccess $access, PrivatePracticeBooking $booking)
    {
        $context = $access->context($request->user());
        $doctor = $context['doctor'];
        $timezone = DoctorAppointmentTimezone::resolve($doctor);
        $data = $request->validate(['q'=>'nullable|string|max:100']);
        $q = trim($data['q'] ?? '');
        $patientsQuery = $access->patients($doctor);
        foreach (preg_split('/\s+/u',$q,-1,PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $patientsQuery->where(fn ($x)=>$x->where('p.surname','ilike','%'.$part.'%')->orWhere('p.name','ilike','%'.$part.'%')->orWhere('p.patronym','ilike','%'.$part.'%'));
        }
        $patients = $patientsQuery->orderBy('p.surname')->orderBy('p.name')->orderBy('p.id')
            ->paginate(20,['p.id','p.surname','p.name','p.patronym','p.birth_at'],'patients_page')->withQueryString();
        $appointments = RegistryRecord::query()->where('registry_records.clinic_id',0)->where('registry_records.doctor_id',$doctor->id)
            ->join('patients as p','p.id','=','registry_records.patient_id')->whereExists(function ($x) use ($doctor) {
                $x->selectRaw('1')->from('private_practice_patients as pc')->whereColumn('pc.patient_id','registry_records.patient_id')
                    ->where('pc.doctor_id',$doctor->id)->where('pc.is_active',true);
            });
        if (config('private_telemedicine.video_enabled') && config('private_telemedicine.webrtc_gate_verified')) {
            $appointments->where(function ($q): void {
                $q->where(function ($future): void { ClinicAppointmentTime::whereComparedToNow($future,'>'); })
                    ->orWhere(function ($recent): void {
                        $recent->where('registry_records.private_online_booking',true)->where('registry_records.appointment_format','telemedicine');
                        ClinicAppointmentTime::whereComparedToNow($recent,'>',now()->subMinutes(195));
                    });
            });
        } else {
            ClinicAppointmentTime::whereComparedToNow($appointments,'>');
        }
        ClinicAppointmentTime::orderByStart($appointments);
        $appointments = $appointments->paginate(20,['registry_records.id','registry_records.clinic_id','registry_records.for_datetime',
            'registry_records.appointment_starts_at_utc','registry_records.appointment_timezone','registry_records.appointment_format','registry_records.private_online_booking','p.surname','p.name','p.patronym'],'appointments_page')->withQueryString();
        $schedule = $access->schedules($doctor)->get()->keyBy('day_number');
        $telemedicinePermitted=$booking->telemedicinePermission($doctor);
        return response()->view('registration.private.index',$context+compact('timezone','patients','appointments','q','schedule','telemedicinePermitted'))
            ->header('Cache-Control','private, no-store');
    }

    public function bookingSettings(Request $request, RegisteredPrivateDoctorAccess $access, PrivatePracticeBooking $booking)
    {
        $data=$request->validate(['enabled'=>'required|boolean','telemedicine_enabled'=>'sometimes|required|boolean']);
        DB::transaction(function () use ($request,$access,$data,$booking): void {
            $doctor=$access->context($request->user(),true)['doctor'];
            $enabled=(bool)$data['enabled'];
            if (!empty($data['telemedicine_enabled'])) {
                abort_unless($enabled && $booking->telemedicinePermission($doctor),403,'Нет разрешения на дистанционную запись.');
            }
            $remote=$enabled && $booking->telemedicinePermission($doctor)
                && (bool)($data['telemedicine_enabled'] ?? $doctor->private_telemedicine_booking_enabled);
            DB::table('doctors')->where('id',$doctor->id)->update([
                'private_booking_enabled'=>$enabled,'private_telemedicine_booking_enabled'=>$remote,'updated_at'=>now(),
            ]);
        });
        return redirect()->route('registration.private.index')->with('success','Настройки онлайн-записи сохранены.');
    }

    public function schedule(Request $request, RegisteredPrivateDoctorAccess $access)
    {
        // Only known day keys are accepted. Never accept doctor_id/clinic_id from the request.
        $rules = ['days'=>'required|array:1,2,3,4,5,6,7'];
        for ($day=1;$day<=7;$day++) {
            $rules["days.$day"] = 'required|array:enabled,start,end';
            $rules["days.$day.enabled"] = 'nullable|boolean';
            $rules["days.$day.start"] = 'nullable|date_format:H:i';
            $rules["days.$day.end"] = 'nullable|date_format:H:i';
        }
        $data = $request->validate($rules);
        $days = [];
        foreach ($data['days'] as $day=>$row) {
            $enabled = (bool)($row['enabled'] ?? false);
            if ($enabled && (empty($row['start']) || empty($row['end']) || $row['start'] >= $row['end'])) {
                throw ValidationException::withMessages(["days.$day.start"=>'Укажите корректный интервал в пределах одного дня.']);
            }
            $days[$day] = ['enabled'=>$enabled,'start_time'=>$enabled?$row['start']:null,'end_time'=>$enabled?$row['end']:null];
        }
        DB::transaction(function () use ($request,$access,$days): void {
            $doctor = $access->context($request->user(),true)['doctor'];
            $now = now();
            foreach ($days as $day=>$row) {
                $key = ['clinic_id'=>0,'employee_type'=>'doctor','employee_id'=>$doctor->id,'day_number'=>$day];
                $existing = DB::table('employee_work_schedules')->where($key)->first();
                if ($existing) DB::table('employee_work_schedules')->where($key)->update($row+['updated_at'=>$now]);
                else DB::table('employee_work_schedules')->insert($key+$row+['created_at'=>$now,'updated_at'=>$now]);
            }
        });
        return redirect()->route('registration.private.index')->with('success','Рабочие часы сохранены. Существующие приёмы не изменены.');
    }
}
