<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\RegistryRecord;
use App\Services\RegisteredDoctorAccess;
use App\Support\ClinicAppointmentTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class RegisteredDoctorController extends Controller
{
    public function index(Request $request, RegisteredDoctorAccess $access)
    {
        $doctor = $access->profile($request->user(),false,true);
        $clinics = $access->clinics($doctor);
        abort_if($clinics->isEmpty(), 403, 'Нет действующего прикрепления к клинике.');
        $data = $request->validate(['clinic_id'=>'nullable|integer|min:1', 'q'=>'nullable|string|max:100']);
        $clinicId = (int) ($data['clinic_id'] ?? $clinics->first()->id);
        $clinic = $clinics->first(fn ($item) => (int) $item->id === $clinicId);
        abort_unless($clinic, 403);
        $timezone = ClinicAppointmentTime::timezone($clinicId);
        // Do not grant clinic-wide access: only explicit active patient links to this doctor.
        $patients = DB::table('patient_clinics as pc')->join('patients as p','p.id','=','pc.patient_id')
            ->where('pc.clinic_id',$clinicId)->where('pc.doctor_id',$doctor->id)->where('pc.is_active',true)->whereNull('pc.detached_at');
        $q = trim($data['q'] ?? '');
        if ($q !== '') {
            foreach (preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                $patients->where(fn ($x) => $x->where('p.surname','ilike','%'.$part.'%')->orWhere('p.name','ilike','%'.$part.'%')->orWhere('p.patronym','ilike','%'.$part.'%'));
            }
        }
        $patients = $patients->orderBy('p.surname')->orderBy('p.name')->orderBy('p.id')
            ->paginate(20,['p.id','p.surname','p.name','p.patronym','p.birth_at'],'patients_page')->withQueryString();
        // Upcoming appointments explicitly assigned to this doctor in the selected clinic.
        // A current patient-to-clinic relationship is additionally required.
        $appointments = RegistryRecord::query()->where('registry_records.clinic_id',$clinicId)
            ->where('registry_records.doctor_id',$doctor->id)->join('patients as p','p.id','=','registry_records.patient_id')
            ->whereExists(function ($query) use ($clinicId,$doctor) {
                $query->selectRaw('1')->from('patient_clinics as pc')->whereColumn('pc.patient_id','registry_records.patient_id')
                    ->where('pc.clinic_id',$clinicId)->where('pc.doctor_id',$doctor->id)->where('pc.is_active',true)->whereNull('pc.detached_at');
            });
        ClinicAppointmentTime::whereComparedToNow($appointments, '>');
        ClinicAppointmentTime::orderByStart($appointments);
        $appointments = $appointments->paginate(20,['registry_records.id','registry_records.clinic_id',
            'registry_records.for_datetime','registry_records.appointment_starts_at_utc','registry_records.appointment_timezone',
            'p.surname','p.name','p.patronym'],'appointments_page')->withQueryString();
        return response()->view('registration.doctor.index',compact('doctor','clinics','clinic','patients','appointments','q','timezone'))
            ->header('Cache-Control','private, no-store');
    }
}
