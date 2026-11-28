<?php

declare(strict_types=1);

namespace App\Http\Controllers\Doctors;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Services\ClinicAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

final class HospitalImpersonationController extends Controller
{
    public const SESSION_KEY = 'norhnaim.hospital_impersonation';
    public const MAX_MINUTES = 60;

    public function enter(
        Request $request,
        int $hospital,
        ClinicAccessService $clinicAccess
    ): RedirectResponse {
        $actor = $request->user();
        abort_unless($actor, 403);
        abort_unless(!$request->session()->has(self::SESSION_KEY), 409,
            'Режим стационара уже включён. Сначала вернитесь в исходную клинику.');

        $target = Clinic::query()
            ->whereKey($hospital)
            ->where('clinic_type', Clinic::TYPE_INPATIENT)
            ->whereNotNull('parent_clinic_id')
            ->whereNull('deleted_at')
            ->firstOrFail();

        $anchorId = $clinicAccess->resolveAccessAnchorClinicId($actor, $target->id);
        abort_unless($anchorId !== null, 403);
        abort_unless($clinicAccess->canManageClinicFrom($actor, $target->id, $anchorId), 403);

        $origin = Clinic::query()
            ->whereKey($anchorId)
            ->whereNull('deleted_at')
            ->firstOrFail();

        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, [
            'actor_user_id' => (int) $actor->id,
            'origin_clinic_id' => (int) $origin->id,
            'membership_clinic_id' => (int) $anchorId,
            'hospital_id' => (int) $target->id,
            'origin_name' => (string) $origin->name,
            'hospital_name' => (string) $target->name,
            'started_at' => time(),
            'token' => bin2hex(random_bytes(16)),
        ]);

        Log::info('Hospital administration context entered', [
            'actor_user_id' => $actor->id,
            'origin_clinic_id' => $origin->id,
            'hospital_id' => $target->id,
        ]);

        return redirect()->route('doctors.hospital-impersonation.bridge');
    }

    public function bridge(Request $request): View
    {
        $ctx = $request->session()->get(self::SESSION_KEY);

        abort_unless(
            is_array($ctx)
                && (int) ($ctx['actor_user_id'] ?? 0) === (int) $request->user()?->id,
            403
        );

        return view('doctors.hospital-login-bridge', [
            'token' => (string) $ctx['token'],
            'destination' => route('doctors.hospital-impersonation.workspace', [
                'hospital' => (int) $ctx['hospital_id'],
            ]),
        ]);
    }

    public function leave(Request $request): RedirectResponse
    {
        self::finish($request, 'manual_exit');

        $destination = $request->user()?->doctor
            ? route('doctors.settings.clinic-affiliations.index')
            : route('organizations.index');

        return redirect($destination)
            ->with('success', 'Вы вернулись в исходную клинику. Режим стационара выключен.');
    }

    public static function finish(Request $request, string $reason): void
    {
        $ctx = $request->session()->get(self::SESSION_KEY);

        if (!is_array($ctx)) {
            return;
        }

        $request->session()->forget(self::SESSION_KEY);

        Log::info('Hospital administration context left', [
            'reason' => $reason,
            'actor_user_id' => $ctx['actor_user_id'] ?? null,
            'origin_clinic_id' => $ctx['origin_clinic_id'] ?? null,
            'hospital_id' => $ctx['hospital_id'] ?? null,
        ]);

        $request->session()->regenerate();
    }
}
