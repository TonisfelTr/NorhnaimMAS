<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\RegistryRecord;
use App\Services\PatientPortalNotificationService;
use App\Services\RegisteredRegistrarAccess;
use App\Services\RegistrarScheduling;
use App\Support\ClinicAppointmentTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final class RegisteredRegistrarController extends Controller
{
    public function index(Request $request, RegisteredRegistrarAccess $access, RegistrarScheduling $scheduling)
    {
        return DB::transaction(fn() => $this->renderIndex($request,$access,$scheduling),3);
    }

    private function renderIndex(Request $request, RegisteredRegistrarAccess $access, RegistrarScheduling $scheduling)
    {
        $data=$request->validate(['clinic_id'=>'nullable|integer|min:1','q'=>'nullable|string|max:100',
            'date'=>'nullable|date_format:Y-m-d','patient_id'=>'nullable|integer|min:1','doctor_id'=>'nullable|integer|min:1']);
        $clinics=$access->clinics($request->user(),true);
        abort_if($clinics->isEmpty(),403,'Нет действующего доступа к клинике.');
        $clinicId=(int)($data['clinic_id']??$clinics->first()->id);
        $clinic=$access->clinic($request->user(),$clinicId,true);
        $zone=ClinicAppointmentTime::timezone($clinic);
        $date=$data['date']??now($zone)->toDateString();
        if ($date < now($zone)->subDays(30)->toDateString() || $date > now($zone)->addDays(90)->toDateString()) {
            throw ValidationException::withMessages(['date'=>'Выберите дату в пределах 30 прошедших и 90 будущих дней.']);
        }
        $q=trim((string)($data['q']??''));
        $patients=collect();
        if (mb_strlen($q)>=2) {
            $query=$scheduling->patients($clinicId);
            foreach (preg_split('/\s+/u',$q,-1,PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                // Literal search rather than allowing wildcard-only enumeration.
                $escaped=str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$part);
                $query->where(fn($x)=>$x->where('surname','ilike','%'.$escaped.'%')
                    ->orWhere('name','ilike','%'.$escaped.'%')->orWhere('patronym','ilike','%'.$escaped.'%'));
            }
            $patients=$query->orderBy('surname')->orderBy('name')->limit(20)->get(['id','surname','name','patronym','birth_at']);
        }
        $patient=null;
        if (!empty($data['patient_id'])) $patient=$scheduling->patients($clinicId)->whereKey($data['patient_id'])->firstOrFail(['id','surname','name','patronym','birth_at']);
        $doctors=$scheduling->doctors($clinicId,$date)->orderBy('surname')->orderBy('name')->limit(200)->get(['id','surname','name','patronym','profession']);
        $doctorId=(int)($data['doctor_id']??0);
        $day=null;
        if ($patient && $doctorId>0) {
            try { $day=$scheduling->slots($clinic,(int)$patient->id,$doctorId,$date); }
            catch (ValidationException $e) { $day=['slots'=>[],'message'=>collect($e->errors())->flatten()->first()]; }
        }
        $query=$scheduling->records($clinic,$date);
        ClinicAppointmentTime::orderByStart($query);
        $appointments=$query->paginate(25)->withQueryString();
        $duration=$scheduling->duration();
        return response()->view('registration.registrar.index',compact('clinics','clinic','clinicId','zone','date','q','patients','patient','doctors','doctorId','day','appointments','duration'))
            ->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
    }

    public function store(Request $request, RegistrarScheduling $scheduling)
    {
        $data=$request->validate(['clinic_id'=>'required|integer|min:1','patient_id'=>'required|integer|min:1',
            'doctor_id'=>'required|integer|min:1','appointment_datetime'=>'required|date_format:Y-m-d\\TH:i']);
        $record=$scheduling->book($request->user(),(int)$data['clinic_id'],(int)$data['patient_id'],(int)$data['doctor_id'],$data['appointment_datetime']);
        $this->notify($record,false);
        return redirect()->route('registration.registrar.index',['clinic_id'=>$record->clinic_id,'date'=>substr($data['appointment_datetime'],0,10)])
            ->with('success','Пациент записан на приём.');
    }

    public function cancel(Request $request, int $record, RegistrarScheduling $scheduling)
    {
        $data=$request->validate(['clinic_id'=>'required|integer|min:1']);
        $appointment=$scheduling->cancel($request->user(),(int)$data['clinic_id'],$record);
        $this->notify($appointment,true);
        return redirect()->route('registration.registrar.index',['clinic_id'=>$data['clinic_id']])->with('success','Запись перенесена в архив.');
    }

    private function notify(RegistryRecord $record, bool $cancelled): void
    {
        try {
            $service=app(PatientPortalNotificationService::class);
            $service->notifyForRecord($record,'appointment',$cancelled?'Приём отменён':'Вы записаны на приём',
                ($cancelled?'Регистратура отменила запись. ':'Регистратура записала вас на приём. ').$service->appointmentDateLabel($record),'calendar');
        } catch (Throwable $e) { report($e); }
    }
}
