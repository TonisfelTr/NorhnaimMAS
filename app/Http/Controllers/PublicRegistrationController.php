<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\RegistrationRequest;
use App\Models\User;
use App\Services\PublicRegistrationService;
use App\Services\RegistrationReviewService;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Throwable;

final class PublicRegistrationController extends Controller
{
    public function store(Request $request, PublicRegistrationService $service)
    {
        abort_if($request->user(),403);
        try {
            $data = $service->validateInput($request->all());
            $service->verifyCaptcha($data['g-recaptcha-response'],(string)$request->ip());
            $user = $service->register($data);
        } catch (ValidationException $e) {
            return $this->invalid($request,$e->errors());
        } catch (Throwable $e) {
            report($e);
            return $this->invalid($request,['email'=>'Не удалось создать учётную запись. Проверьте данные и повторите попытку.']);
        }
        $sent = $this->sendVerification($user);
        return redirect()->route('main.index')->with('open_modal','authorization-block')->with('auth_mode','login')
            ->with('auth_success',$sent
                ? 'Учётная запись создана. Войдите в неё и подтвердите email по ссылке из письма.'
                : 'Учётная запись создана. Письмо не удалось отправить. Войдите и запросите его повторно.');
    }

    public function options(PublicRegistrationService $service)
    {
        $clinics = $service->clinics()->orderBy('name')->get(['id','name','city']);
        $labs = DB::table('laboratories')->whereIn('clinic_id',$clinics->pluck('id'))
            ->whereNull('deleted_at')->where('status','active')->orderBy('name')->get(['id','clinic_id','name']);
        return response()->json(['clinics'=>$clinics,'laboratories'=>$labs])->header('Cache-Control','no-store');
    }

    public function verify(Request $request, int $id, string $hash, RegistrationReviewService $reviews)
    {
        if (!$request->user()) {
            $request->session()->put('url.intended',$request->fullUrl());
            return redirect()->route('main.index')->with('open_modal','authorization-block')->with('auth_mode','login')
                ->with('auth_success','Войдите в аккаунт, чтобы подтвердить электронную почту.');
        }
        $actor = $request->user();
        abort_unless((int)$actor->id === $id && hash_equals(sha1($actor->getEmailForVerification()),$hash),403);
        $changed = false;
        $application = DB::transaction(function () use ($actor,$hash,&$changed) {
            $user = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless(hash_equals(sha1($user->getEmailForVerification()),$hash),403);
            $application = RegistrationRequest::query()->where('user_id',$user->id)->oldest('id')->lockForUpdate()->firstOrFail();
            if ($application->status !== 'pending') return $application;
            if (!$user->hasVerifiedEmail()) { $user->markEmailAsVerified(); $changed = true; }
            $application->status = match($application->request_type) {
                'patient'=>'approved','clinic'=>'draft','doctor','private_doctor'=>'manual_review',
                'laborant','registrar'=>'awaiting_clinic',default=>throw new \LogicException('Unknown registration type'),
            };
            if ($application->request_type === 'patient') $user->assignRole(Role::findOrCreate('patients','web'));
            $application->save();
            return $application;
        });
        if ($changed) {
            event(new Verified($actor->fresh()));
            $reviews->notifyClinic($application);
        }
        return redirect()->route('registration.status')->with('success','Электронная почта подтверждена.');
    }

    public function resend(Request $request)
    {
        abort_unless(RegistrationRequest::query()->where('user_id',$request->user()->id)->exists(),404);
        if ($request->user()->hasVerifiedEmail()) return redirect()->route('registration.status');
        return redirect()->route('registration.status')->with('success',$this->sendVerification($request->user())
            ? 'Письмо отправлено повторно.' : 'Не удалось отправить письмо. Проверьте почтовые настройки или попробуйте позднее.');
    }

    public function status(Request $request)
    {
        $application = RegistrationRequest::query()->where('user_id',$request->user()->id)->oldest('id')->firstOrFail();
        $clinicSettingsId = app(\App\Services\ClinicSettingsEntry::class)->clinicId($request->user());
        return response()->view('registration.status',compact('application','clinicSettingsId'))->header('Cache-Control','private, no-store');
    }

    private function sendVerification(User $user): bool
    {
        try { $user->sendEmailVerificationNotification(); return true; }
        catch (Throwable $e) { report($e); return false; }
    }

    private function invalid(Request $request,array $errors)
    {
        return redirect()->route('main.index')->withInput($request->only('request_type','login','email','clinic_id','laboratory_id','accept_privacy'))
            ->withErrors($errors)->with('open_modal','authorization-block')->with('auth_mode','register');
    }
}
