<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\PrescriptionAiSelectionService;
use App\Services\RegisteredClinicalAccess;
use App\Services\RegisteredPrescriptionDrafts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RegisteredPrescriptionDraftController extends Controller
{
    private function scoped(Request $request,int $clinic,int $patient,int $record,RegisteredClinicalAccess $access,RegisteredPrescriptionDrafts $drafts,bool $withPrintIdentity=false): array
    {
        $drafts->requireEnabled();
        $context=$access->context($request->user(),$clinic,true,$withPrintIdentity);
        $profile=$access->patient($context,$patient,true);
        $visit=$access->record($context,$profile,$record,true);
        if (!$request->isMethodSafe()) $access->assertMedicalAction($context);
        $encounter=$drafts->requireCompleted($context,$visit);
        return [$context,$profile,$visit,$encounter];
    }

    private function page(Request $request,int $clinic,int $patient,int $record,RegisteredClinicalAccess $access,RegisteredPrescriptionDrafts $drafts,PrescriptionAiSelectionService $ai): array
    {
        [$context,$profile,$visit,$encounter]=$this->scoped($request,$clinic,$patient,$record,$access,$drafts);
        return $context+$drafts->page($context,$profile,$visit,$encounter)+[
            'patient'=>$profile,'record'=>$visit,'reference'=>$ai->referenceCandidates($encounter->diagnosis_code),
        ];
    }

    private function render(array $data,?array $ids=null,bool $attempted=false)
    {
        return response()->view('registration.clinical.prescription-drafts',$data+['aiIds'=>$ids,'aiAttempted'=>$attempted])
            ->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
    }

    public function index(Request $request,int $clinic,int $patient,int $record,RegisteredClinicalAccess $access,RegisteredPrescriptionDrafts $drafts,PrescriptionAiSelectionService $ai)
    {
        return DB::transaction(fn ()=>$this->render($this->page($request,$clinic,$patient,$record,$access,$drafts,$ai)));
    }

    public function referenceAi(Request $request,int $clinic,int $patient,int $record,RegisteredClinicalAccess $access,RegisteredPrescriptionDrafts $drafts,PrescriptionAiSelectionService $ai)
    {
        abort_unless(config('registered_clinical.reference_ai_enabled')===true,403);
        $before=DB::transaction(function () use ($request,$clinic,$patient,$record,$access,$drafts,$ai) {
            [, , ,$encounter]=$this->scoped($request,$clinic,$patient,$record,$access,$drafts);
            return $ai->referenceCandidates($encounter->diagnosis_code);
        });
        // Never hold clinical DB locks during a network request.
        $ids=$ai->referenceAiIds($before);
        return DB::transaction(function () use ($request,$clinic,$patient,$record,$access,$drafts,$ai,$before,$ids) {
            $data=$this->page($request,$clinic,$patient,$record,$access,$drafts,$ai);
            abort_unless(config('registered_clinical.reference_ai_enabled')===true,403);
            if ($data['reference']!==$before) $ids=null; // diagnosis/catalog changed; do not display stale result
            return $this->render($data,$ids,true);
        });
    }

    public function store(Request $request,int $clinic,int $patient,int $record,int $assignment,RegisteredClinicalAccess $access,RegisteredPrescriptionDrafts $drafts)
    {
        try {
            DB::transaction(function () use ($request,$clinic,$patient,$record,$assignment,$access,$drafts) {
                [$context,$profile,$visit]=$this->scoped($request,$clinic,$patient,$record,$access,$drafts);
                $drafts->store($request,$context,$profile,$visit,$assignment);
            },3);
        } catch (ValidationException $e) {
            if ($request->expectsJson()) throw $e;
            return redirect()->route('registration.clinical.prescription-drafts.index',compact('clinic','patient','record'))->withErrors($e->errors(),'drafts');
        }
        return redirect()->route('registration.clinical.prescription-drafts.index',compact('clinic','patient','record'))->with('success','Черновик сохранён. Рецепт не выписан.');
    }

    public function confirm(Request $request,int $clinic,int $patient,int $record,int $assignment,RegisteredClinicalAccess $access,RegisteredPrescriptionDrafts $drafts)
    {
        abort_unless(config('registered_clinical.prescription_review_enabled') === true,403);
        try {
            DB::transaction(function () use ($request,$clinic,$patient,$record,$assignment,$access,$drafts) {
                [$context,$profile,$visit,$encounter]=$this->scoped($request,$clinic,$patient,$record,$access,$drafts);
                $drafts->confirm($request,$context,$profile,$visit,$encounter,$assignment);
            },3);
        } catch (ValidationException $e) {
            if ($request->expectsJson()) throw $e;
            return redirect()->route('registration.clinical.prescription-drafts.index',compact('clinic','patient','record'))->withErrors($e->errors(),'drafts');
        }
        return redirect()->route('registration.clinical.prescription-drafts.index',compact('clinic','patient','record'))
            ->with('success','Содержимое черновика подтверждено врачом. Рецепт не выписан.');
    }

    public function printPreview(Request $request,int $clinic,int $patient,int $record,int $assignment,RegisteredClinicalAccess $access,RegisteredPrescriptionDrafts $drafts)
    {
        abort_unless(config('registered_clinical.prescription_review_enabled') === true
            && config('registered_clinical.prescription_print_preview_enabled') === true,403);
        return DB::transaction(function () use ($request,$clinic,$patient,$record,$assignment,$access,$drafts) {
            [$context,$profile,$visit,$encounter]=$this->scoped($request,$clinic,$patient,$record,$access,$drafts,true);
            $data=$drafts->printPreview($request,$context,$profile,$visit,$encounter,$assignment);
            return response()->view('registration.clinical.prescription-print-preview',$data+[
                'args'=>compact('clinic','patient','record'),
            ])->header('Cache-Control','private, no-store, max-age=0')->header('Referrer-Policy','no-referrer');
        },3);
    }

    public function preparePaperForm(Request $request,int $clinic,int $patient,int $record,int $assignment,RegisteredClinicalAccess $access,RegisteredPrescriptionDrafts $drafts)
    {
        abort_unless(config('registered_clinical.paper_prescription_form_enabled')===true,403);
        try {
            return DB::transaction(function () use ($request,$clinic,$patient,$record,$assignment,$access,$drafts) {
                [$context,$profile,$visit,$encounter]=$this->scoped($request,$clinic,$patient,$record,$access,$drafts,true);
                $data=$drafts->preparePaperForm($request,$context,$profile,$visit,$encounter,$assignment);
                return response()->view('registration.clinical.paper-prescription-form',$data+[
                    'args'=>compact('clinic','patient','record','assignment'),
                ])->header('Cache-Control','private, no-store, max-age=0')->header('Referrer-Policy','no-referrer');
            },3);
        } catch (ValidationException $e) {
            if ($request->expectsJson()) throw $e;
            return redirect()->route('registration.clinical.prescription-drafts.index',compact('clinic','patient','record'))->withErrors($e->errors(),'drafts');
        }
    }

    public function recordPaperIssue(Request $request,int $clinic,int $patient,int $record,int $assignment,RegisteredClinicalAccess $access,RegisteredPrescriptionDrafts $drafts)
    {
        abort_unless(config('registered_clinical.paper_prescription_issue_enabled')===true,403);
        try {
            DB::transaction(function () use ($request,$clinic,$patient,$record,$assignment,$access,$drafts) {
                [$context,$profile,$visit,$encounter]=$this->scoped($request,$clinic,$patient,$record,$access,$drafts,true);
                $drafts->recordPaperIssue($request,$context,$profile,$visit,$encounter,$assignment,
                    $request->routeIs('registration.clinical.prescription-drafts.paper-issue.prepared'));
            },3);
        } catch (ValidationException $e) {
            if ($request->expectsJson()) throw $e;
            return redirect()->route('registration.clinical.prescription-drafts.index',compact('clinic','patient','record'))->withErrors($e->errors(),'drafts');
        }
        return redirect()->route('registration.clinical.prescription-drafts.paper-issue.show',compact('clinic','patient','record','assignment'));
    }

    public function showPaperIssue(Request $request,int $clinic,int $patient,int $record,int $assignment,RegisteredClinicalAccess $access,RegisteredPrescriptionDrafts $drafts)
    {
        abort_unless(config('registered_clinical.paper_prescription_issue_enabled')===true,403);
        return DB::transaction(function () use ($request,$clinic,$patient,$record,$assignment,$access,$drafts) {
            [$context,$profile,$visit]=$this->scoped($request,$clinic,$patient,$record,$access,$drafts);
            return response()->view('registration.clinical.paper-prescription-issue',$drafts->showPaperIssue($context,$profile,$visit,$assignment)+[
                'args'=>compact('clinic','patient','record'),
            ])->header('Cache-Control','private, no-store, max-age=0')->header('Referrer-Policy','no-referrer');
        },3);
    }

    public function withdraw(Request $request,int $clinic,int $patient,int $record,int $assignment,RegisteredClinicalAccess $access,RegisteredPrescriptionDrafts $drafts)
    {
        DB::transaction(function () use ($request,$clinic,$patient,$record,$assignment,$access,$drafts) {
            [$context,$profile,$visit]=$this->scoped($request,$clinic,$patient,$record,$access,$drafts);
            $drafts->withdraw($context,$profile,$visit,$assignment);
        },3);
        return redirect()->route('registration.clinical.prescription-drafts.index',compact('clinic','patient','record'))->with('success','Черновик отозван. Назначение не изменено.');
    }
}
