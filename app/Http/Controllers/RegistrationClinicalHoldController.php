<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\RegistrationClinicalHolds;
use Illuminate\Http\Request;

final class RegistrationClinicalHoldController extends Controller
{
    public function show(Request $request,string $type,int $target,RegistrationClinicalHolds $holds)
    {
        return response()->view('registration.clinical-holds',$holds->inspect($request->user(),$type,$target))
            ->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
    }

    public function decide(Request $request,string $type,int $target,RegistrationClinicalHolds $holds)
    {
        $holds->decide($request->user(),$type,$target,$request->only(['version','decision','reference','checked']));
        return redirect()->route('registration.review.registry.clinical-holds.show',[$type,$target])
            ->with('success','Решение о медицинских действиях сохранено. Существующие документы и записи не изменены.');
    }
}
