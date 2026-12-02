<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\RegistrationRequest;
use App\Services\ClinicSettingsEntry;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RegistrationAccessMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user) return $next($request);
        $application = RegistrationRequest::query()->where('user_id',$user->id)->oldest('id')->first();
        // Legacy accounts without a public registration request are unchanged.
        if (!$application) return $next($request);
        if ($application->status === 'approved' && $user->hasVerifiedEmail()) {
            // NH_BALANCE_YOOKASSA_V1: finance routes only; no clinical permissions are granted.
            if ($request->routeIs('balance.index', 'balance.topups.store', 'balance.topups.resume', 'balance.topups.refresh', 'balance.topups.status')
                && in_array($application->request_type, \App\Billing\BalanceAccess::REGISTRATION_TYPES, true)) {
                return $next($request);
            }
            // Public blog is safe for verified, approved users of any registration type.
            // Blog write and ownership permissions remain enforced by BlogController.
            if ($request->routeIs('main.blog', 'main.blog.*')) {
                return $next($request);
            }
            if (in_array($application->request_type, ['doctor', 'private_doctor'], true)
                && $request->routeIs(...ClinicSettingsEntry::ROUTES)
                && $user->hasRole('clinic_admin')) {
                // The route middleware verifies active direct membership for this request.
                $request->attributes->set('registration_settings_only', true);

                return $next($request);
            }
            if ($application->request_type === 'registrar') {
                // No legacy physician, laboratory, admin or patient endpoints.
                if ($request->routeIs('registration.status','actions.logout','registration.registrar.*')) return $next($request);
                if ($request->isMethod('GET') && $request->routeIs('main.index')) return redirect()->route('registration.registrar.index');
                abort(403);
            }
            if (in_array($application->request_type,['doctor','private_doctor'],true)
                && $request->routeIs('registration.memberships.index','registration.memberships.submit','registration.memberships.withdraw','registration.memberships.end')) {
                return $next($request); // Dedicated service checks live identity and the independent feature flag.
            }
            if ($application->request_type === 'private_doctor') {
                if ($request->routeIs('doctors.settings.pricelist', 'doctors.settings.pricelist.save', 'doctors.settings.pricelist.mode')) {
                    // The price-list controller revalidates the private registration,
                    // accreditation, license and exact price-list scope on every request.
                    return $next($request);
                }
                if ($request->routeIs('registration.doctor.index') && \App\Services\DoctorClinicMembershipService::enabled()) return $next($request);
                if ($request->routeIs('registration.status','actions.logout','registration.private.index','registration.private.schedule','registration.private.booking-settings','registration.private.video.show','registration.private.video.prepare','registration.private.video.join','registration.private.protocol.index','registration.private.protocol.show','registration.private.protocol.store','registration.clinical.patients.show','registration.clinical.card','registration.clinical.lab-result','registration.clinical.encounters.edit','registration.clinical.encounters.save','registration.clinical.orders.index','registration.clinical.orders.store','registration.clinical.orders.status','registration.clinical.prescription-drafts.index','registration.clinical.prescription-drafts.reference-ai','registration.clinical.prescription-drafts.store','registration.clinical.prescription-drafts.withdraw','registration.clinical.prescription-drafts.confirm','registration.clinical.prescription-drafts.print-preview','registration.clinical.prescription-drafts.paper-issue.store','registration.clinical.prescription-drafts.paper-form','registration.clinical.prescription-drafts.paper-issue.prepared','registration.clinical.prescription-drafts.paper-issue.show','registration.clinical.context-review.index','registration.clinical.context-review.ai','registration.clinical.context-review.medication','registration.clinical.context-review.medication-ai','registration.clinical.document-drafts.index','registration.clinical.document-drafts.ai')) return $next($request);
                if ($request->isMethod('GET') && $request->routeIs('main.index','doctors.main')) return redirect()->route('registration.private.index');
                abort(403);
            }
            if ($application->request_type === 'doctor') {
                if ($request->routeIs('doctors.settings.pricelist', 'doctors.settings.pricelist.save', 'doctors.settings.pricelist.mode')) {
                    // RegisteredDoctorAccess in the price-list scope rechecks the
                    // approved profile, current accreditation and active licensed clinic.
                    return $next($request);
                }
                // A public doctor's role does not unlock the old single-clinic workspace.
                // The new controller checks live accreditation and membership on every request.
                if ($request->routeIs('registration.status','actions.logout','registration.doctor.index','registration.identity-review.index','registration.identity-review.link-preview','registration.identity-review.link-decide','registration.identity-review.profile-preview','registration.identity-review.profile-decide','registration.clinical.patients.show','registration.clinical.card','registration.clinical.lab-result','registration.clinical.encounters.edit','registration.clinical.encounters.save','registration.clinical.orders.index','registration.clinical.orders.store','registration.clinical.orders.status','registration.clinical.prescription-drafts.index','registration.clinical.prescription-drafts.reference-ai','registration.clinical.prescription-drafts.store','registration.clinical.prescription-drafts.withdraw','registration.clinical.prescription-drafts.confirm','registration.clinical.prescription-drafts.print-preview','registration.clinical.prescription-drafts.paper-issue.store','registration.clinical.prescription-drafts.paper-form','registration.clinical.prescription-drafts.paper-issue.prepared','registration.clinical.prescription-drafts.paper-issue.show','registration.clinical.context-review.index','registration.clinical.context-review.ai','registration.clinical.context-review.medication','registration.clinical.context-review.medication-ai','registration.clinical.document-drafts.index','registration.clinical.document-drafts.ai')) return $next($request);
                if ($request->isMethod('GET') && $request->routeIs('main.index','doctors.main')) {
                    return redirect()->route('registration.doctor.index');
                }
                abort(403);
            }
            if ($application->request_type === 'laborant') {
                // New laboratory users must never enter the clinic-wide legacy workspace or channels.
                if ($request->routeIs('registration.status','actions.logout','registration.laboratory.*')) return $next($request);
                abort(403);
            }
            // A newly registered non-clinical account must not reach legacy physician
            // endpoints which only have the generic auth middleware.
            if (!$user->hasAnyRole(['admins','doctors']) && (
                $request->is('api/doctors/*')
                || $request->is('doctors/patients/*')
                || ($application->request_type === 'patient' && $request->is('doctors','doctors/*'))
            )) abort(403);
            return $next($request);
        }
        if ($request->routeIs('registration.status','verification.verify','registration.resend','actions.logout')) {
            return $next($request);
        }
        if ($user->hasVerifiedEmail() && $application->request_type === 'private_doctor'
            && in_array($application->status,['manual_review','professional_confirmed'],true)
            && $request->routeIs('registration.private.details')) return $next($request);
        if ($user->hasVerifiedEmail() && $application->request_type === 'clinic') {
            if ($application->status === 'draft' && $request->routeIs('organizations.create','organizations.store')) {
                return $next($request);
            }
            if ($request->routeIs('organizations.index','organizations.show','organizations.licenses.document')) {
                return $next($request);
            }
        }
        if ($request->expectsJson() || !$request->isMethod('GET')) abort(403,'Регистрация ещё не завершена.');
        return redirect()->route('registration.status');
    }
}
