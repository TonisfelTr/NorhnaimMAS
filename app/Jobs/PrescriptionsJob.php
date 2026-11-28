<?php

namespace App\Jobs;

use App\Models\MedicalPrescription;
use App\Models\User;
use App\Services\LegacyClinicalAction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class PrescriptionsJob implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const CONTEXT_VERSION = 1;
    public int $tries = 3;
    public int $timeout = 60;

    public function __construct(private array $data) {}

    public function handle(): void
    {
        // Reject pre-upgrade jobs. No trusted workplace or permission revision was captured.
        if (($this->data['context_version']??null)!==self::CONTEXT_VERSION) {
            Log::warning('Prescription job rejected: unversioned authorization context.');
            return;
        }
        try {
            DB::transaction(function (): void {
                foreach (['actor_user_id','doctor_id','patient_id','clinic_id','organization_id','clinical_hold_revision'] as $key) {
                    abort_unless(array_key_exists($key,$this->data),403);
                }
                $user=User::query()->findOrFail($this->data['actor_user_id']);
                $scope=LegacyClinicalAction::lock($user,(int)$this->data['patient_id']);
                abort_unless((int)$scope['doctor']->id===(int)$this->data['doctor_id']
                    && (int)$scope['clinic']->id===(int)$this->data['clinic_id']
                    && $scope['organizationId']===(int)$this->data['organization_id']
                    && is_string($this->data['clinical_hold_revision'])
                    && hash_equals($scope['revision'],$this->data['clinical_hold_revision']),403);
                $prescription=new MedicalPrescription();
                $prescription->fill(array_intersect_key($this->data,array_flip([
                    'doctor_name','patient_name','generic_name','drug_form','dosage','quantity','standards',
                    'usage_instructions','prescription_form','issued_at','validity_period','series','number','birth_at','is_strict',
                ])));
                $prescription->doctor_id=$scope['doctor']->id;
                $prescription->patient_id=$scope['patient']->id;
                $prescription->clinic_id=(int)$scope['clinic']->id;
                $prescription->save();
            });
        } catch (ModelNotFoundException) {
            Log::warning('Prescription job rejected: authorization target no longer exists.');
        } catch (HttpExceptionInterface $error) {
            if (!in_array($error->getStatusCode(),[403,404],true)) throw $error;
            // A permission denial is permanent for this job, including after a subsequent release.
            Log::warning('Prescription job rejected: authorization context changed or access denied.');
        }
    }
}
