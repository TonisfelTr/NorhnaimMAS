<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\PatientIdentityReviewGrantManagement;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\RedirectResponse;

final class PatientIdentityReviewGrantController extends Controller
{
    public function index(Request $request, PatientIdentityReviewGrantManagement $service): Response
    {
        $service->authorize($request->user());
        $scope = null;
        if ($request->hasAny(['subject_id','clinic_id','target'])) {
            $data = $request->validate(['subject_id'=>'required|integer|min:1','clinic_id'=>'required|integer|min:1','target'=>'required|in:doctor,administration']);
            $scope = $service->inspect($request->user(),(int)$data['subject_id'],(int)$data['clinic_id'],$data['target']);
        }
        return response()->view('registration.identity-review.permissions', ['scope'=>$scope])
            ->header('Cache-Control','private, no-store, max-age=0')->header('Referrer-Policy','no-referrer')
            ->header('X-Frame-Options','DENY');
    }

    public function decide(Request $request, PatientIdentityReviewGrantManagement $service): RedirectResponse
    {
        $service->authorize($request->user());
        $data = $request->validate(['subject_id'=>'required|integer|min:1','clinic_id'=>'required|integer|min:1',
            'target'=>'required|in:doctor,administration','version'=>'required|integer|min:0','action'=>'required|in:grant,revoke',
            'reason'=>'required|in:appointment,withdrawal,staff_changed,security','checked'=>'accepted']);
        $service->decide($request->user(),(int)$data['subject_id'],(int)$data['clinic_id'],$data['target'],
            (int)$data['version'],$data['action'],$data['reason'],true);
        return redirect()->route('registration.identity-review-permissions.index', [
            'subject_id'=>$data['subject_id'],'clinic_id'=>$data['clinic_id'],'target'=>$data['target'],
        ])->with('success','Полномочие обновлено. Решение сохранено в журнале.');
    }
}
