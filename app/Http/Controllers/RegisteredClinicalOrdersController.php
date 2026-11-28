<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\RegisteredClinicalAccess;
use App\Services\RegisteredClinicalOrders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RegisteredClinicalOrdersController extends Controller
{
    public function index(Request $request,int $clinic,int $patient,int $record,RegisteredClinicalAccess $access,RegisteredClinicalOrders $orders)
    {
        $orders->requireEnabled();
        return DB::transaction(function () use ($request,$clinic,$patient,$record,$access,$orders) {
            $context=$access->context($request->user(),$clinic,true);
            $profile=$access->patient($context,$patient,true);
            $visit=$access->record($context,$profile,$record,true);
            $orders->requireCompleted($context,$visit);
            return response()->view('registration.clinical.orders',$context+$orders->options($context)+$orders->patientOrders($patient,$context,$record)+['patient'=>$profile,'record'=>$visit])
                ->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
        });
    }

    public function store(Request $request,int $clinic,int $patient,int $record,string $kind,RegisteredClinicalAccess $access,RegisteredClinicalOrders $orders)
    {
        $orders->requireEnabled();
        try {
            DB::transaction(function () use ($request,$clinic,$patient,$record,$kind,$access,$orders) {
                $context=$access->context($request->user(),$clinic,true);
                $profile=$access->patient($context,$patient,true);
                $visit=$access->record($context,$profile,$record,true);
                $access->assertMedicalAction($context);
                $orders->create($request,$context,$profile,$visit,$kind);
            },3);
        } catch (ValidationException $e) {
            if ($request->expectsJson()) throw $e;
            // Do not store medical input in the session, or trust a Referer header.
            return redirect()->route('registration.clinical.orders.index',compact('clinic','patient','record'))->withErrors($e->errors(),'orders');
        }
        return redirect()->route('registration.clinical.orders.index',compact('clinic','patient','record'))->with('success','Назначение сохранено.');
    }

    public function status(Request $request,int $clinic,int $patient,int $record,int $assignment,RegisteredClinicalAccess $access,RegisteredClinicalOrders $orders)
    {
        $orders->requireEnabled();
        try {
            DB::transaction(function () use ($request,$clinic,$patient,$record,$assignment,$access,$orders) {
                $context=$access->context($request->user(),$clinic,true);
                $profile=$access->patient($context,$patient,true);
                $visit=$access->record($context,$profile,$record,true);
                $access->assertMedicalAction($context);
                $orders->changeMedicationStatus($request,$context,$profile,$visit,$assignment);
            },3);
        } catch (ValidationException $e) {
            if ($request->expectsJson()) throw $e;
            return redirect()->route('registration.clinical.orders.index',compact('clinic','patient','record'))->withErrors($e->errors(),'orders');
        }
        return redirect()->route('registration.clinical.orders.index',compact('clinic','patient','record'))->with('success','Статус назначения изменён.');
    }
}
