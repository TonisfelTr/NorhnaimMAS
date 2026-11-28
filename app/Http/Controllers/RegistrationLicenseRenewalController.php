<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\RegistrationLicenseRenewal;
use Illuminate\Http\Request;

final class RegistrationLicenseRenewalController extends Controller
{
    public function show(Request $request,int $organization,RegistrationLicenseRenewal $renewal)
    {
        return response()->view('registration.license-renewal',$renewal->inspect($request->user(),$organization))
            ->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
    }

    public function store(Request $request,int $organization,RegistrationLicenseRenewal $renewal)
    {
        $renewal->renew($request->user(),$organization,$request->only(['version','registry_number','issuer','issued_at','valid_until','no_end','reference','checked','fns_reference','fns_checked']));
        return redirect()->route('registration.review.registry.license.show',$organization)
            ->with('success','Проверка лицензии сохранена. Состав площадок и разрешения не изменены.');
    }
}
