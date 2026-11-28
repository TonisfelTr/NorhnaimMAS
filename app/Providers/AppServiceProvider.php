<?php

namespace App\Providers;

use App\Models\RegistryRecord;
use App\Observers\RegistryRecordObserver;

use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use Illuminate\Pagination\Paginator;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(
            \Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager::class,
            \App\Reverb\GuardedChannelManager::class
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Only the long-running Reverb process needs a timer. Delivery itself
        // is checked synchronously, so the timer is not the security boundary.
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Console\Events\CommandStarting::class,
            static function ($event): void {
                if ($event->command !== 'reverb:start') return;
                \React\EventLoop\Loop::get()->addPeriodicTimer(5, static function (): void {
                    try {
                        app(\Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager::class)->sweep();
                    } catch (\Throwable $e) {
                        report($e);
                    }
                });
            }
        );

        // Dusk's dev-only provider may still register routes in local/staging,
        // or a route cache may have been built under a different environment.
        // Authorize the matched route before any controller or route middleware runs.
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Routing\Events\RouteMatched::class,
            static function (\Illuminate\Routing\Events\RouteMatched $event): void {
                $route = $event->route;
                if ($route->named('dusk.*') || str_starts_with(
                    $route->getActionName(), 'Laravel\\Dusk\\Http\\Controllers\\'
                )) {
                    abort_unless(\App\Support\DevelopmentAuthAccess::duskEnabled(), 404);
                }
            }
        );

        // Platform administrators bypass Laravel Gate policies and abilities.
        \Illuminate\Support\Facades\Gate::before(static function ($user, string $ability): ?bool {
            return $user instanceof \App\Models\User && $user->hasRole('admins')
                ? true
                : null;
        });

        // Private patient-only channel; a user may NEVER subscribe to another patient's counter.
        if (config('broadcasting.connections.reverb.key')) {
            \Illuminate\Support\Facades\Broadcast::connection('reverb')->channel(
                'patient.notifications.{userId}',
                static function ($user, $userId): bool {
                    return $user instanceof \App\Models\User
                        && \App\Support\RealtimeChannelAccess::patient($user, $userId);
                },
                ['guards' => ['web']]
            );
        }

        // Standard database notifications fire NotificationSent.
        // Direct SQL inserts are covered separately by PatientPortalEventNotifier.
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Notifications\Events\NotificationSent::class,
            static function (\Illuminate\Notifications\Events\NotificationSent $event): void {
                if ($event->channel !== 'database'
                    || !$event->notification instanceof \App\Notifications\PatientPortalNotification) {
                    return;
                }
                $user = $event->notifiable;
                if (!$user instanceof \App\Models\User || !$user->hasRole('patients')) {
                    return;
                }
                app(\App\Services\PatientNotificationRealtimePublisher::class)
                    ->publishAfterCommit((int) $user->getKey());
            }
        );

        \App\Models\RegistryRecord::observe(\App\Observers\PatientPortalRegistryRecordObserver::class);
        \App\Models\MedicalEncounter::observe(\App\Observers\PatientPortalMedicalEncounterObserver::class);

        \Illuminate\Support\Facades\View::composer('layouts.patient', static function ($view): void {
            $user = \Illuminate\Support\Facades\Auth::user();
            $count = $user && $user->hasRole('patients')
                && \Illuminate\Support\Facades\Schema::hasTable('notifications')
                    ? $user->unreadNotifications()->count()
                    : 0;
            $view->with('patientNotificationUnreadCount', $count);
        });
        foreach ([
            \App\Models\LabResearch::class,
            \App\Models\LabResearchResult::class,
            \App\Models\InstrumentalResearch::class,
            \App\Models\MedicineDocument::class,
            \App\Models\PatientMedicationAssignment::class,
            \App\Models\TestAssignment::class,
            \App\Models\TestSession::class,
        ] as $model) {
            $model::observe(\App\Observers\PatientPortalClinicalEventObserver::class);
        }

        // PATIENT_PORTAL_V1_END

        // DOCTOR_MEDICAL_CARD_PROVENANCE_V1
        foreach ([
            \App\Models\Anamnesis::class,
            \App\Models\Epicrisis::class,
            \App\Models\MedicineDocument::class,
            \App\Models\LabResearch::class,
            \App\Models\InstrumentalResearch::class,
            \App\Models\MedicalPrescription::class,
            \App\Models\PatientClinicalDocument::class,
            \App\Models\PatientCondition::class,
        ] as $clinicalModel) {
            $clinicalModel::observe(
                \App\Observers\ClinicalRecordOriginObserver::class
            );
        }

        \App\Models\Patient::observe(
            \App\Observers\PatientDiagnosisObserver::class
        );

        RegistryRecord::observe(RegistryRecordObserver::class);

        Blade::directive('recaptcha', function () {
            return '<input type="hidden" name="g-recaptcha-response">';
        });
        Paginator::useBootstrapFive();
    }
}
