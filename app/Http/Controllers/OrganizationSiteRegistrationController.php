<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\OrganizationSiteRegistration as Sites;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class OrganizationSiteRegistrationController extends Controller
{
    public function index(Request $request,Sites $service)
    {
        $ids=$service->organizations($request->user());
        $licenses=DB::table('medical_organization_licenses as l')->join('medical_organizations as o','o.id','=','l.medical_organization_id')
            ->whereIn('o.id',$ids)->where('l.status','active')->whereNotNull('l.verified_at')->orderBy('o.name')->orderBy('l.id')
            ->get(['o.id as organization_id','o.name as organization_name','l.id as license_id','l.license_number']);
        $applications=DB::table(Sites::TABLE.' as r')->join('medical_organizations as o','o.id','=','r.organization_id')
            ->where('r.user_id',$request->user()->id)->whereIn('r.organization_id',$ids)->orderByDesc('r.id')->simplePaginate(20,['r.id','r.name','r.address','r.status','r.clinic_id','o.name as organization_name']);
        return view('registration.sites.index',compact('licenses','applications'));
    }

    public function submit(Request $request,Sites $service)
    {
        $data=$request->validate(['license'=>'required|string|regex:/^[1-9][0-9]{0,17}:[1-9][0-9]{0,17}$/D','checked'=>'required|accepted']);
        [$organizationId,$licenseId]=explode(':',$data['license']);
        $service->submit($request->user(),array_merge($request->only(['name','city','address','kpp','timezone','activity_types']),['organization_id'=>(int)$organizationId,'license_id'=>(int)$licenseId]));
        return redirect()->route('registration.sites.index')->with('success','Заявка на площадку направлена на проверку.');
    }

    public function withdraw(Request $request,int $application,Sites $service)
    {
        $service->withdraw($request->user(),$application);
        return redirect()->route('registration.sites.index')->with('success','Заявка отозвана.');
    }

    public function review(Request $request,Sites $service)
    {
        $service->assertReviewer($request->user());
        $applications=DB::table(Sites::TABLE.' as r')->join('medical_organizations as o','o.id','=','r.organization_id')
            ->join('medical_organization_licenses as l','l.id','=','r.license_id')->where('r.status','pending')->where('r.user_id','<>',$request->user()->id)
            ->orderBy('r.id')->simplePaginate(20,['r.*','o.name as organization_name','o.inn','l.license_number','l.registry_number']);
        $applications->through(function ($r) use ($service) {
            $r->version=$service->version($r);$r->activities=json_decode($r->activity_types,true,512,JSON_THROW_ON_ERROR);
            unset($r->evidence_digest,$r->address_key,$r->user_id);return $r;
        });
        return view('registration.sites.review',compact('applications'));
    }

    public function decide(Request $request,int $application,Sites $service)
    {
        $v=$request->validate(['decision'=>'required|in:approve,reject','version'=>'required|string|size:64','checked'=>'required|accepted','review_reference'=>'nullable|string|max:255']);
        $service->decide($request->user(),$application,$v['decision'],$v['version'],true,$v['review_reference'] ?? null);
        return redirect()->route('registration.sites.review')->with('success','Решение сохранено.');
    }
}
