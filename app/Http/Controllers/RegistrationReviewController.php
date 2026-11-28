<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\RegistrationRequest;
use App\Services\PublicRegistrationService;
use App\Services\RegistrationReviewService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class RegistrationReviewController extends Controller
{
    public function index(Request $request, RegistrationReviewService $service)
    {
        $user=$request->user();
        $platform=\App\Services\RegistrationRegistryReview::canAdmin($user);
        $clinicIds=$service->clinicIds($user);
        abort_unless($platform || $clinicIds !== [],403);
        $applications=RegistrationRequest::query()->with(['user','clinic'])->where(function($q) use($platform,$clinicIds) {
            $q->whereRaw('1=0');
            if ($platform) {
                $q->orWhere(fn($x)=>$x->where('status','manual_review')->whereIn('request_type',['doctor','private_doctor']));
                $q->orWhere(fn($x)=>$x->where('status','professional_confirmed')->where('request_type','private_doctor'));
                $q->orWhere(fn($x)=>$x->whereIn('status',['awaiting_clinic','clinic_confirmed'])->where('request_type','doctor'));
            }
            if ($clinicIds !== []) $q->orWhere(fn($x)=>$x->whereIn('clinic_id',$clinicIds)->where(fn($y)=>$y->where('status','awaiting_clinic')->orWhere(fn($z)=>$z->where('status','clinic_confirmed')->whereIn('request_type',['laborant','doctor','registrar']))));
        })->where('user_id','<>',$user->id)->orderBy('submitted_at')->paginate(20);
        $fields=[]; $platformRechecks=[]; $clinicDecisions=[];
        foreach($applications as $a) {
            $fields[$a->id]=PublicRegistrationService::privateFields($a);
            $platformRechecks[$a->id]=$platform && $a->request_type === 'doctor' && in_array($a->status,['awaiting_clinic','clinic_confirmed'],true);
            $clinicDecisions[$a->id]=in_array((int)$a->clinic_id,$clinicIds,true)
                && (int)($a->payload['platform_review']['reviewer_id'] ?? 0) !== (int)$user->id;
        }
        // Platform sees a count of applications per clinic even if no local administrator is assigned.
        // This is informational, not a grant of permission to approve them.
        $awaitingClinics = $platform ? DB::table('registration_requests as r')
            ->join('clinics as c','c.id','=','r.clinic_id')->where('r.status','awaiting_clinic')
            ->groupBy('c.id','c.name')->orderBy('c.name')
            ->selectRaw('c.id, c.name, COUNT(*) as total')->get() : collect();
        $laboratories = DB::table('laboratories')->whereIn('clinic_id',$clinicIds)->where('status','active')->whereNull('deleted_at')->orderBy('name')->get()->groupBy('clinic_id');
        $managedClinics = DB::table('clinics')->whereIn('id',$clinicIds)->orderBy('name')->get(['id','name']);
        return response()->view('registration.review',compact('applications','fields','platform','awaitingClinics','laboratories','managedClinics','platformRechecks','clinicDecisions'))->header('Cache-Control','private, no-store');
    }

    public function createLaboratory(Request $request, RegistrationReviewService $service)
    {
        $data = $request->validate(['clinic_id'=>'required|integer|min:1','name'=>'required|string|max:255']);
        abort_unless(in_array((int)$data['clinic_id'],$service->clinicIds($request->user()),true),403);
        DB::transaction(function () use ($request,$data) {
            $actor = \App\Models\User::query()->lockForUpdate()->findOrFail($request->user()->id);
            \App\Services\StaffRegistrationEligibility::assertClinicManager($actor,(int)$data['clinic_id']);
            $clinic = DB::table('clinics')->where('id',$data['clinic_id'])->whereNull('deleted_at')->where('registration_status','active')->lockForUpdate()->first();
            abort_unless($clinic,409);
            $name = trim($data['name']);
            if ($name === '' || DB::table('laboratories')->where('clinic_id',$clinic->id)->whereNull('deleted_at')->whereRaw('LOWER(name) = LOWER(?)',[$name])->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['name'=>'Укажите уникальное название лаборатории в клинике.']);
            }
            DB::table('laboratories')->insert(['clinic_id'=>$clinic->id,'name'=>$name,'status'=>'active','created_by_user_id'=>$request->user()->id,'created_at'=>now(),'updated_at'=>now()]);
        });
        return redirect()->route('registration.review.index')->with('success','Лаборатория создана.');
    }

    public function decide(Request $request, int $application, RegistrationReviewService $service)
    {
        $data=$request->validate(['decision'=>'required|in:confirm,reject,reconfirm_platform','comment'=>'nullable|string|max:1000','checked'=>'nullable|accepted','laboratory_id'=>'nullable|integer|min:1','review_version'=>'nullable|string|size:64','registry_decision_version'=>'nullable|string|size:64']);
        $result=$service->decide($request->user(),$application,$data['decision'],$data['comment'] ?? null,$request->boolean('checked'),isset($data['laboratory_id']) ? (int)$data['laboratory_id'] : null,$data['review_version'] ?? null,$data['registry_decision_version'] ?? null);
        $service->notifyClinic($result);
        return redirect()->route('registration.review.index')->with('success','Решение сохранено.');
    }
}
