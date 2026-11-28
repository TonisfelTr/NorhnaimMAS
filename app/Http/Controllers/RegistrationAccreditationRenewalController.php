<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\RegistrationAccreditationRenewal;
use Illuminate\Http\Request;

final class RegistrationAccreditationRenewalController extends Controller
{
    public function show(Request $request,int $doctor,RegistrationAccreditationRenewal $renewal)
    {
        $state=$renewal->inspect($request->user(),$doctor);
        return response()->view('registration.accreditation-renewal',$state)
            ->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
    }

    public function store(Request $request,int $doctor,RegistrationAccreditationRenewal $renewal)
    {
        $renewal->renew($request->user(),$doctor,$request->only(['version','number','valid_from','valid_until','reference','checked']));
        return redirect()->route('registration.review.registry.accreditation.show',$doctor)
            ->with('success','Проверка аккредитации сохранена. Другие полномочия не изменены.');
    }
}
