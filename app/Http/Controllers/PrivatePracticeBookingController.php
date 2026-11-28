<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Doctor;
use App\Models\RegistryRecord;
use App\Services\PrivatePracticeBooking;
use App\Support\ClinicAppointmentTime;
use App\Support\DoctorAppointmentTimezone;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class PrivatePracticeBookingController extends Controller
{
    public function index(Request $request, PrivatePracticeBooking $booking)
    {
        $patient=$booking->patient($request->user());
        $data=$request->validate(['q'=>'nullable|string|max:100']);
        $q=trim($data['q'] ?? '');
        $query=Doctor::query()->where('private_booking_enabled',true)->where('registration_status','approved');
        foreach (preg_split('/\s+/u',$q,-1,PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $query->where(fn ($s)=>$s->where('surname','ilike','%'.$part.'%')->orWhere('name','ilike','%'.$part.'%')
                ->orWhere('patronym','ilike','%'.$part.'%')->orWhere('profession','ilike','%'.$part.'%'));
        }
        $providers=$query->orderBy('surname')->orderBy('name')->orderBy('id')->paginate(20)->withQueryString();
        $visible=collect();
        foreach ($providers as $doctor) {
            try { $visible->push($booking->newBookingProvider((int)$doctor->id)); }
            catch (HttpExceptionInterface $e) { if ($e->getStatusCode() !== 404) throw $e; }
        }
        $appointments=RegistryRecord::query()->with('doctor')->where('patient_id',$patient->id)
            ->where('clinic_id',0)->where('private_online_booking',true);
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
        $appointments=$appointments->paginate(20,['*'],'appointments_page')->withQueryString();
        return response()->view('patients.private-booking.index',compact('providers','visible','appointments','q'))
            ->header('Cache-Control','private, no-store');
    }

    public function show(Request $request, int $doctor, PrivatePracticeBooking $booking)
    {
        $patient=$booking->patient($request->user());
        $booking->assertOutpatient($patient);
        $context=$booking->newBookingProvider($doctor);
        $timezone=DoctorAppointmentTimezone::resolve($context['doctor']);
        $data=$request->validate(['date'=>'nullable|date_format:Y-m-d','appointment_format'=>'sometimes|required|in:in_person,telemedicine']);
        $today=now($timezone)->toDateString();
        $until=now($timezone)->addDays(30)->toDateString();
        $date=$data['date'] ?? $today;
        $format=$data['appointment_format'] ?? 'in_person';
        $telemedicineAvailable=$booking->allowsTelemedicine($context,$patient);
        abort_if($format==='telemedicine' && !$telemedicineAvailable,404,'Дистанционная запись недоступна.');
        $slots=$format==='telemedicine' && !$booking->allowsTelemedicine($context,$patient,$date)
            ? [] : $booking->slots($context,$patient,$date);
        $duration=$booking->duration();
        return response()->view('patients.private-booking.show',$context+compact('timezone','today','until','date','slots','duration','format','telemedicineAvailable'))
            ->header('Cache-Control','private, no-store');
    }

    public function store(Request $request, int $doctor, PrivatePracticeBooking $booking)
    {
        $data=$request->validate([
            'appointment_datetime'=>'required|date_format:Y-m-d\TH:i',
            'accept_attachment'=>'accepted',
            'appointment_format'=>'sometimes|required|in:in_person,telemedicine',
            'accept_telemedicine'=>'exclude_unless:appointment_format,telemedicine|required|accepted',
        ]);
        $format=$data['appointment_format'] ?? 'in_person';
        $booking->book($request->user(),$doctor,$data['appointment_datetime'],$format);
        return redirect()->route('patients.private-booking.index')->with('success',$format==='telemedicine'
            ? ((config('private_telemedicine.video_enabled') && config('private_telemedicine.webrtc_gate_verified'))
                ? 'Дистанционная запись сохранена. Видеосвязь работает в техническом пилоте, без дистанционного протокола.'
                : 'Дистанционная запись сохранена в тестовом режиме. Видеосвязь пока не подключена.')
            : 'Вы записаны на очный приём к частному врачу.');
    }

    public function cancel(Request $request, int $record, PrivatePracticeBooking $booking)
    {
        $booking->cancel($request->user(),$record);
        return redirect()->route('patients.private-booking.index')->with('success','Запись отменена.');
    }
}
