<?php

declare(strict_types=1);

namespace App\Http\Controllers\Patients;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\Patient;
use App\Services\PatientClinicAttachmentRequests;
use App\Support\ClinicAppointmentTime;
use Illuminate\Http\Request;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class PatientClinicAttachmentController extends Controller
{
    private const STATUSES = ['pending'=>'На рассмотрении','approved'=>'Подтверждена','rejected'=>'Отклонена','withdrawn'=>'Отозвана'];
    private const BLOCKERS = ['unfinished_clinical_record'=>'Незавершённый медицинский документ',
        'unresolved_video_session'=>'Не завершён видеосеанс', 'unconfirmed_appointment_time'=>'Не подтверждено время приёма',
        'appointment_in_progress'=>'Приём в процессе','future_visit_requires_review'=>'Будущий приём требует урегулирования'];

    public function index(Request $request, PatientClinicAttachmentRequests $service)
    {
        $data = $request->validate(['clinic_id'=>'nullable|integer|min:1','q'=>'nullable|string|max:100',
            'doctor_q'=>'nullable|string|max:100','clinics_page'=>'nullable|integer|min:1|max:1000',
            'doctors_page'=>'nullable|integer|min:1|max:1000','history_page'=>'nullable|integer|min:1|max:1000']);
        $search = trim($data['q'] ?? ''); $doctorSearch = trim($data['doctor_q'] ?? '');
        $clinicId = isset($data['clinic_id']) ? (int)$data['clinic_id'] : null;
        return view('registration.patient-attachments.index', $service->portal($request->user(),$clinicId,$search,$doctorSearch)
            + ['statuses'=>self::STATUSES,'search'=>$search,'doctorSearch'=>$doctorSearch,
                'detachmentEnabled'=>config('patient_attachments.detachment_enabled') === true]);
    }

    public function review(Request $request, PatientClinicAttachmentRequests $service)
    {
        $data=$request->validate(['clinic_id'=>'nullable|integer|min:1','page'=>'nullable|integer|min:1|max:1000']);
        return view('registration.patient-attachments.review', $service->reviewPortal($request->user(),isset($data['clinic_id'])?(int)$data['clinic_id']:null)
            + ['statuses'=>self::STATUSES]);
    }

    public function submit(Request $request, PatientClinicAttachmentRequests $service)
    {
        $data=$request->validate(['clinic_id'=>'required|integer|min:1','doctor_id'=>'required|integer|min:1',
            'accept_attachment'=>'required|accepted','patient_id'=>'prohibited','user_id'=>'prohibited']);
        return $this->perform($request, fn () => $service->submit($request->user(),(int)$data['clinic_id'],(int)$data['doctor_id']),
            'patients.attachments.index','Заявка направлена в клинику.');
    }

    public function withdraw(Request $request, int $requestId, PatientClinicAttachmentRequests $service)
    {
        return $this->perform($request, fn () => $service->withdraw($request->user(),$requestId),
            'patients.attachments.index','Заявка отозвана.');
    }

    public function approve(Request $request, int $requestId, PatientClinicAttachmentRequests $service)
    {
        $request->validate(['doctor_id'=>'prohibited','patient_id'=>'prohibited','clinic_id'=>'prohibited','user_id'=>'prohibited']);
        return $this->perform($request, fn () => $service->approve($request->user(),$requestId),
            'registration.attachments.index','Прикрепление подтверждено.');
    }

    public function reject(Request $request, int $requestId, PatientClinicAttachmentRequests $service)
    {
        return $this->perform($request, fn () => $service->reject($request->user(),$requestId),
            'registration.attachments.index','Заявка отклонена.');
    }

    public function preview(Request $request, int $clinicId, PatientClinicAttachmentRequests $service)
    {
        abort_unless(config('patient_attachments.detachment_enabled') === true,404);
        $plan=$service->previewDetachment($request->user(),$clinicId);
        $clinic=Clinic::query()->withoutGlobalScopes()->findOrFail($clinicId);
        $timezone=ClinicAppointmentTime::timezone($clinic);
        foreach ($plan['cancellable'] as &$item) {
            $item['label']=(new DateTimeImmutable('@'.$item['starts_at_epoch']))->setTimezone(new DateTimeZone($timezone))->format('d.m.Y H:i');
        }
        unset($item);
        return view('registration.patient-attachments.preview', ['clinic'=>$clinic,'plan'=>$plan,'timezone'=>$timezone,
            'blockerLabels'=>self::BLOCKERS,'patient'=>Patient::query()->without('doctor')->where('user_id',$request->user()->id)->first(['id','name'])]);
    }

    public function detach(Request $request, int $clinicId, PatientClinicAttachmentRequests $service)
    {
        abort_unless(config('patient_attachments.detachment_enabled') === true,404);
        $data=$request->validate(['confirm_detachment'=>'required|accepted','confirmation_token'=>'required|string|size:64|regex:/^[a-f0-9]{64}$/D',
            'patient_id'=>'prohibited','user_id'=>'prohibited','clinic_id'=>'prohibited']);
        return $this->perform($request, fn () => $service->detach($request->user(),$clinicId,$data['confirmation_token']),
            'patients.attachments.index','Прикрепление прекращено.');
    }

    private function perform(Request $request, callable $action, string $route, string $message)
    {
        try { $action(); }
        catch (HttpExceptionInterface $error) {
            if ($error->getStatusCode() !== 409 || $request->expectsJson()) throw $error;
            return redirect()->route($route)->withErrors(['attachment'=>$error->getMessage() ?: 'Данные изменились. Обновите страницу.']);
        }
        if ($request->expectsJson()) return response()->json(['message'=>$message]);
        return redirect()->route($route)->with('attachment_success',$message);
    }
}
