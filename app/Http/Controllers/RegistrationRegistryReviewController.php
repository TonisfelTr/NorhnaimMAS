<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\MedicalOrganization;
use App\Models\RegistrationRequest;
use App\Services\RegistrationRegistryReview;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class RegistrationRegistryReviewController extends Controller
{
    public function index(Request $request, RegistrationRegistryReview $service)
    {
        $service->authorize($request->user());
        $applications = RegistrationRequest::query()->whereIn('request_type',['doctor','private_doctor'])
            ->where(function ($q) {
                $q->whereIn('status',['manual_review','professional_confirmed'])
                    ->orWhere(fn($x)=>$x->where('request_type','doctor')->whereIn('status',['awaiting_clinic','clinic_confirmed']));
            })->where('user_id','<>',$request->user()->id)
            ->orderBy('id')->paginate(20,['id','request_type','status'],'applications_page');
        $organizations = MedicalOrganization::query()->where('status','pending_review')
            ->where('created_by_user_id','<>',$request->user()->id)->orderBy('id')
            ->paginate(20,['id','name','organization_type'],'organizations_page');
        return response()->view('registration.registry-review',compact('applications','organizations'))
            ->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
    }

    public function show(Request $request,string $type,int $target,RegistrationRegistryReview $service)
    {
        $subject = $service->subject($request->user(),$type,$target);
        $history = $service->history($subject);
        $approvalChecklist = $subject['editable'] ? $service->approvalChecklist($subject) : [];
        return response()->view('registration.registry-review',compact('subject','history','approvalChecklist'))
            ->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
    }

    public function manual(Request $request,string $type,int $target,RegistrationRegistryReview $service)
    {
        $service->authorize($request->user());
        $data = $request->validate([
            'fingerprint'=>'required|string|size:64|regex:/^[a-f0-9]{64}$/D',
            'source'=>['required',Rule::in(array_keys(RegistrationRegistryReview::SOURCES))],
            'result'=>['required',Rule::in(RegistrationRegistryReview::MANUAL_RESULTS)],
            'reference'=>'required|string|max:200', 'checked'=>'nullable|accepted',
        ]);
        $data['checked'] = $request->boolean('checked');
        $service->saveManual($request->user(),$type,$target,$data);
        return redirect()->route('registration.review.registry.show',[$type,$target])->with('success','Результат ручной проверки сохранён.');
    }

    public function archive(Request $request,string $type,int $target,RegistrationRegistryReview $service)
    {
        $service->authorize($request->user());
        $data = $request->validate([
            'fingerprint'=>'required|string|size:64|regex:/^[a-f0-9]{64}$/D',
        ]);
        $service->saveArchive($request->user(),$type,$target,$data['fingerprint']);
        return redirect()->route('registration.review.registry.show',[$type,$target])
            ->with('success','Сверка серверного архива записана. Подлинность, полнота и актуальность всего реестра не проверены.');
    }

    public function xml(Request $request,string $type,int $target,RegistrationRegistryReview $service)
    {
        $service->authorize($request->user());
        $data = $request->validate([
            'fingerprint'=>'required|string|size:64|regex:/^[a-f0-9]{64}$/D',
            'xml'=>'required|file|max:2048',
        ]);
        $service->saveXml($request->user(),$type,$target,$data['fingerprint'],$request->file('xml')->get());
        return redirect()->route('registration.review.registry.show',[$type,$target])->with('success','Сопоставление XML записано. Это не подтверждение подлинности файла.');
    }
}
