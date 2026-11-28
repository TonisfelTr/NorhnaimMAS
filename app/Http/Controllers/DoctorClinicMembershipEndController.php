<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\DoctorClinicMembershipEnd;
use Illuminate\Http\Request;

final class DoctorClinicMembershipEndController extends Controller
{
    public function owner(Request $request,int $application,DoctorClinicMembershipEnd $service)
    {
        $v=$request->validate(['version'=>'required|string|size:64','checked'=>'required|accepted']);
        $service->end($request->user(),$application,$v['version'],false);
        return redirect()->route('registration.memberships.index')->with('success','Сотрудничество завершено.');
    }

    public function staff(Request $request,int $application,DoctorClinicMembershipEnd $service)
    {
        $v=$request->validate(['version'=>'required|string|size:64','checked'=>'required|accepted']);
        $service->end($request->user(),$application,$v['version'],true);
        return redirect()->route('registration.memberships.review')->with('success','Сотрудничество завершено.');
    }
}
