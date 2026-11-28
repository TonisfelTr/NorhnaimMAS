<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\RegistrationBookingHolds;
use Illuminate\Http\Request;

final class RegistrationBookingHoldController extends Controller
{
    public function show(Request $request,string $type,int $target,RegistrationBookingHolds $holds)
    {
        return response()->view('registration.booking-holds',$holds->inspect($request->user(),$type,$target))
            ->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
    }

    public function decide(Request $request,string $type,int $target,RegistrationBookingHolds $holds)
    {
        $holds->decide($request->user(),$type,$target,$request->only(['version','decision','reference','checked']));
        return redirect()->route('registration.review.registry.booking-holds.show',[$type,$target])
            ->with('success','Решение о новой записи сохранено. Существующие записи не изменены.');
    }
}
