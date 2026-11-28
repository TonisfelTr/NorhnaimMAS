<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Doctor;
use App\Models\RegistrationRequest;
use App\Services\PrivateTelemedicinePermissions;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class PrivateTelemedicinePermissionController extends Controller
{
    public function index(Request $request, PrivateTelemedicinePermissions $permissions)
    {
        $permissions->authorize($request->user());
        $doctors=Doctor::query()->whereIn('user_id',RegistrationRequest::query()->where('request_type','private_doctor')->select('user_id'))
            ->orderBy('id')->simplePaginate(20);
        $items=[];
        foreach ($doctors as $doctor) {
            try { $items[]=$permissions->inspect($doctor); }
            catch (HttpExceptionInterface $e) { if ($e->getStatusCode()!==404) throw $e; }
        }
        return response()->view('registration.private.telemedicine-permissions',compact('doctors','items'))->header('Cache-Control','private, no-store');
    }

    public function decide(Request $request, int $doctor, PrivateTelemedicinePermissions $permissions)
    {
        $permissions->authorize($request->user());
        $input=$request->validate([
            'decision'=>'required|in:grant,revoke',
            'version'=>'required|string|size:64',
            'checked'=>'required_if:decision,grant|accepted_if:decision,grant|prohibited_unless:decision,grant',
            'evidence_reference'=>'required_if:decision,grant|nullable|string|max:160|prohibited_unless:decision,grant',
            'reason_code'=>'required_if:decision,revoke|nullable|in:credentials,security,request,other|prohibited_unless:decision,revoke',
        ]);
        $permissions->decide($request->user(),$doctor,$input);
        return redirect()->route('registration.review.private-telemedicine.index')->with('success','Решение сохранено. Дистанционная запись выключена до явного включения врачом.');
    }
}
