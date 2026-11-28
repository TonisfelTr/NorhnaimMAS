<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\MedicalEncounter;
use App\Services\RegisteredClinicalAccess;
use App\Services\RegisteredMedicalCard;
use Illuminate\Support\Facades\DB;
use App\Support\ClinicAppointmentTime;
use Illuminate\Http\Request;

final class RegisteredClinicalController extends Controller
{
    public function show(Request $request, int $clinic, int $patient, RegisteredClinicalAccess $access)
    {
        $context = $access->context($request->user(),$clinic);
        $profile = $access->patient($context,$patient);
        $query = $access->records($context,$profile);
        ClinicAppointmentTime::orderByStart($query,'desc');
        $records = $query->paginate(20);
        return response()->view('registration.clinical.patient',$context+['patient'=>$profile,'records'=>$records,'access'=>$access])
            ->header('Cache-Control','private, no-store');
    }

    public function card(Request $request, int $clinic, int $patient, RegisteredClinicalAccess $access, RegisteredMedicalCard $card)
    {
        return DB::transaction(function () use ($request,$clinic,$patient,$access,$card) {
            $context = $access->context($request->user(),$clinic,true);
            $profile = $access->patient($context,$patient,true);
            $tab = $request->query('tab','encounters');
            abort_unless(is_string($tab) && array_key_exists($tab,RegisteredMedicalCard::TABS),404);
            $data = $card->page($context,$profile,$tab);
            $card->audit($context,$profile);
            return response()->view('registration.clinical.card',$context+$data+[
                'patient'=>$profile,'tab'=>$tab,'tabs'=>RegisteredMedicalCard::TABS,
            ])->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
        });
    }

    public function labResult(Request $request, int $clinic, int $patient, int $research, RegisteredClinicalAccess $access, RegisteredMedicalCard $card)
    {
        return DB::transaction(function () use ($request,$clinic,$patient,$research,$access,$card) {
            $context = $access->context($request->user(),$clinic,true);
            $profile = $access->patient($context,$patient,true);
            $data = $card->labResult($context,$profile,$research);
            $card->audit($context,$profile);
            return response()->view('registration.clinical.lab-result',$context+$data+['patient'=>$profile])
                ->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
        });
    }

    public function edit(Request $request, int $clinic, int $patient, int $record, RegisteredClinicalAccess $access)
    {
        $context = $access->context($request->user(),$clinic);
        $profile = $access->patient($context,$patient);
        $appointment = $access->record($context,$profile,$record);
        $encounter = MedicalEncounter::query()->where('registry_record_id',$appointment->id)->first();
        // Recheck authorship before rendering; fail closed if a legacy writer intervened.
        abort_if($encounter && ((int)$encounter->created_by_user_id !== (int)$request->user()->id
            || (int)$encounter->updated_by_user_id !== (int)$request->user()->id),404);
        $medicalActionsAllowed = $access->medicalActionsAllowed($context);
        return response()->view('registration.clinical.encounter',$context+[
            'patient'=>$profile,'record'=>$appointment,'encounter'=>$encounter,
            'medicalActionsAllowed'=>$medicalActionsAllowed,'editable'=>$medicalActionsAllowed && $access->canEdit($appointment),
        ])->header('Cache-Control','private, no-store');
    }
}
