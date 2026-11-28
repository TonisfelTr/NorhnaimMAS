<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\DoctorClinicMembershipService;
use App\Services\DoctorClinicMembershipEnd;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DoctorClinicMembershipController extends Controller
{
    public function index(Request $request, DoctorClinicMembershipService $service)
    {
        $doctor = $service->doctor($request->user());
        $q = trim((string)($request->validate(['q'=>'nullable|string|max:100'])['q'] ?? ''));
        $clinics = DB::table('clinics as c')->join('medical_organizations as o','o.id','=','c.medical_organization_id')
            ->where('c.id','>',0)->where('c.clinic_type','outpatient')->where('c.registration_status','active')->whereNull('c.deleted_at')
            ->where('o.status','active')->whereNull('o.deleted_at')->whereNotExists(function ($query) use ($doctor) {
                $query->selectRaw('1')->from('clinic_doctors as m')->whereColumn('m.clinic_id','c.id')->where('m.doctor_id',$doctor->id);
            });
        if ($q !== '') $clinics->where('c.name','ilike','%'.$q.'%');
        $clinics = $clinics->orderBy('c.name')->orderBy('c.id')->limit(100)->get(['c.id','c.name','c.address','c.timezone'])
            ->filter(fn ($clinic)=>app(\App\Services\ClinicRegistrationEligibility::class)->allows((int)$clinic->id))->values();
        $applications = DB::table(DoctorClinicMembershipService::TABLE.' as r')->join('clinics as c','c.id','=','r.clinic_id')
            ->leftJoin('clinic_doctors as m','m.id','=','r.membership_id')
            ->where('r.user_id',$request->user()->id)->where('r.doctor_id',$doctor->id)->orderByDesc('r.id')->simplePaginate(20,['r.id','r.clinic_id','r.status','r.user_id','r.doctor_id','r.membership_id','m.status as membership_status','c.name'])->withQueryString();
        $applications->through(function ($r) {
            $r->end_version=DoctorClinicMembershipEnd::enabled() && $r->status==='approved' && $r->membership_status==='active'
                ? app(DoctorClinicMembershipEnd::class)->version($r) : null;
            unset($r->user_id,$r->doctor_id);return $r;
        });
        $private = DoctorClinicMembershipService::privateProfile($doctor);
        return response()->view('registration.doctor.memberships',compact('applications','clinics','q','private'))
            ->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
    }

    public function submit(Request $request,DoctorClinicMembershipService $service)
    {
        $data = $request->validate(['clinic_id'=>'required|integer|min:1','checked'=>'required|accepted']);
        $service->submit($request->user(),(int)$data['clinic_id']);
        return redirect()->route('registration.memberships.index')->with('success','Заявка направлена в клинику.');
    }

    public function withdraw(Request $request,int $application,DoctorClinicMembershipService $service)
    {
        $service->withdraw($request->user(),$application);
        return redirect()->route('registration.memberships.index')->with('success','Заявка отозвана.');
    }

    public function review(Request $request,DoctorClinicMembershipService $service)
    {
        $scope = $service->clinicIds($request->user());
        abort_if($scope === [],403);
        $applications = DB::table(DoctorClinicMembershipService::TABLE.' as r')->join('clinics as c','c.id','=','r.clinic_id')
            ->join('doctors as d','d.id','=','r.doctor_id')->whereColumn('d.user_id','r.user_id')
            ->whereIn('r.clinic_id',$scope)->where('r.status','pending')->where('r.user_id','<>',$request->user()->id)
            ->orderBy('r.id')->simplePaginate(20,['r.id','r.user_id','r.doctor_id','r.clinic_id','r.status','r.evidence_digest','c.name as clinic_name','d.surname','d.name','d.patronym','d.profession','d.accreditation_valid_until']);
        // Never pass applicant documents or the stored evidence digest to the view.
        $applications->through(function ($row) use ($service) {
            $row->version = $service->version($row);
            unset($row->evidence_digest,$row->user_id,$row->doctor_id);
            return $row;
        });
        $activeMemberships=null;
        if (DoctorClinicMembershipEnd::enabled()) {
            $activeMemberships=DB::table(DoctorClinicMembershipService::TABLE.' as r')->join('clinic_doctors as m','m.id','=','r.membership_id')
                ->join('clinics as c','c.id','=','r.clinic_id')->join('doctors as d','d.id','=','r.doctor_id')
                ->whereColumn('m.clinic_id','r.clinic_id')->whereColumn('m.doctor_id','r.doctor_id')->whereColumn('d.user_id','r.user_id')
                ->whereIn('r.clinic_id',$scope)->where('r.status','approved')->where('m.status','active')->where('m.is_primary',false)
                ->where('m.source','self_request')->where('r.user_id','<>',$request->user()->id)->orderBy('r.id')
                ->simplePaginate(20,['r.id','r.user_id','r.doctor_id','r.clinic_id','r.membership_id','r.status','c.name as clinic_name','d.surname','d.name','d.patronym'],'memberships_page')->withQueryString();
            $activeMemberships->through(function ($r) {
                $r->end_version=app(DoctorClinicMembershipEnd::class)->version($r);unset($r->user_id,$r->doctor_id);return $r;
            });
        }
        return response()->view('registration.doctor.membership-review',compact('applications','activeMemberships'))->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
    }

    public function decide(Request $request,int $application,DoctorClinicMembershipService $service)
    {
        $data=$request->validate(['decision'=>'required|in:approve,reject','version'=>'required|string|size:64','checked'=>'required|accepted']);
        $service->decide($request->user(),$application,$data['decision'],$data['version'],true);
        return redirect()->route('registration.memberships.review')->with('success','Решение сохранено.');
    }
}
