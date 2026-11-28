<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\MedicalEncounter;
use App\Models\Patient;
use App\Models\PatientMedicationAssignment;
use App\Models\RegistryRecord;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;

/** Reviewed drafts and physician-prepared unsigned paper forms; never signs or issues a prescription. */
final class RegisteredPrescriptionDrafts
{
    public function __construct(private readonly RegisteredClinicalOrders $orders) {}

    public function requireEnabled(): void
    {
        $this->orders->requireEnabled();
        abort_unless(config('registered_clinical.prescription_drafts_enabled') === true,403);
    }

    public function requireCompleted(array $context, RegistryRecord $record): MedicalEncounter
    {
        $this->orders->requireCompleted($context,$record);
        return MedicalEncounter::query()->where('registry_record_id',$record->id)
            ->where('created_by_user_id',$context['doctor']->user_id)
            ->where('updated_by_user_id',$context['doctor']->user_id)->lockForUpdate()->firstOrFail();
    }

    private function eligible(array $context,Patient $patient,RegistryRecord $record): Builder
    {
        $doctor=$context['doctor'];
        return DB::table('patient_medication_assignments as a')
            ->join('clinical_record_origins as o',function ($join) {
                $join->on('o.record_id','=','a.id')->where('o.record_type',PatientMedicationAssignment::class);
            })->join('drugs as d','d.id','=','a.drug_id')
            ->where('a.patient_id',$patient->id)->where('o.patient_id',$patient->id)
            ->where('a.doctor_id',$doctor->id)->where('o.doctor_id',$doctor->id)
            ->where('a.clinic_id',$context['clinicId'])->where('o.clinic_id',$context['clinicId'])
            ->where('a.created_by_user_id',$doctor->user_id)->where('o.user_id',$doctor->user_id)
            ->where('o.registry_record_id',$record->id)->where('o.source','registered_context')->whereNotNull('o.captured_at')
            ->where('a.status','active')->whereNull('a.cancelled_at')->whereNull('a.completed_at')
            ->where(fn ($q)=>$q->whereNull('a.ends_on')->orWhereDate('a.ends_on','>=',now($context['timezone'])->toDateString()))
            ->where('d.strict',false)->whereNull('d.deleted_at')
            ->whereNotNull('a.drug_form')->where('a.drug_form','<>','');
    }

    private const REVIEW_COLUMNS = [
        'a.*','d.name as catalog_name','d.latin_name as catalog_generic_name',
        'd.updated_at as catalog_updated_at','o.id as origin_id','o.captured_at as origin_captured_at',
    ];

    public function page(array $context,Patient $patient,RegistryRecord $record,MedicalEncounter $encounter): array
    {
        $assignments=$this->eligible($context,$patient,$record)->orderByDesc('a.id')
            ->paginate(20,self::REVIEW_COLUMNS)->withQueryString();
        $drafts=DB::table('registered_prescription_drafts')->whereIn('assignment_id',$assignments->pluck('id'))
            ->where('created_by_user_id',$context['doctor']->user_id)->get()->keyBy('assignment_id');
        $confirmations=[];
        $reviewEnabled=config('registered_clinical.prescription_review_enabled') === true;
        if ($reviewEnabled) {
            foreach ($assignments as $item) {
                $draft=$drafts->get($item->id);
                if (!$draft || $draft->withdrawn_at !== null) continue;
                $token=$this->fingerprint($context,$patient,$record,$encounter,$item,$draft);
                $review=$this->matchingReview($draft,$token)->first();
                $confirmations[$item->id]=['token'=>$token,'confirmed_at'=>$review?->confirmed_at];
            }
        }
        $paperIssues=$this->paperIssues($context,$patient,$record)->pluck('i.id','d.assignment_id');
        $paperIssueEnabled=config('registered_clinical.paper_prescription_issue_enabled')===true;
        return compact('assignments','drafts','reviewEnabled','confirmations','paperIssues','paperIssueEnabled');
    }

    private function lockAssignment(array $context,Patient $patient,RegistryRecord $record,int $assignment): object
    {
        abort_unless(DB::transactionLevel()>0,500);
        $item=$this->eligible($context,$patient,$record)->where('a.id',$assignment)
            ->lockForUpdate()->first(self::REVIEW_COLUMNS);
        abort_unless($item,404);
        return $item;
    }

    /** Internal integrity token, not an electronic signature or clinical safety verdict. */
    private function fingerprint(array $context,Patient $patient,RegistryRecord $record,MedicalEncounter $encounter,object $item,object $draft): string
    {
        $key=config('app.key');
        abort_unless(is_string($key) && $key !== '',503,'Не настроен ключ приложения.');
        $doctor=$context['doctor'];
        $assignment=(array)$item;
        $visit=$record->getAttributes();
        $protocol=$encounter->getAttributes();
        $profile=$patient->getAttributes();
        ksort($assignment); ksort($visit); ksort($protocol); ksort($profile);
        $data=[
            'version'=>1,'clinic'=>(int)$context['clinicId'],'label'=>$context['label'],
            'doctor'=>(int)$doctor->id,'user'=>(int)$doctor->user_id,
            'doctor_name'=>trim($doctor->surname.' '.$doctor->name.' '.$doctor->patronym),
            'patient'=>$profile,'visit'=>$visit,'protocol'=>$protocol,'assignment'=>$assignment,
            'draft'=>[(int)$draft->id,(int)$draft->review_revision,(int)$draft->quantity,(string)$draft->quantity_unit],
        ];
        return hash_hmac('sha256',json_encode($data,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),$key);
    }

    private function matchingReview(object $draft,string $fingerprint): Builder
    {
        return DB::table('registered_prescription_reviews')->where('draft_id',$draft->id)
            ->where('review_revision',$draft->review_revision)->where('fingerprint',$fingerprint)
            ->where('confirmed_by_user_id',$draft->created_by_user_id);
    }

    public function confirm(Request $request,array $context,Patient $patient,RegistryRecord $record,MedicalEncounter $encounter,int $assignment): void
    {
        $this->requireEnabled();
        abort_unless(config('registered_clinical.prescription_review_enabled') === true,403);
        $item=$this->lockAssignment($context,$patient,$record,$assignment);
        $uid=$context['doctor']->user_id;
        $draft=DB::table('registered_prescription_drafts')->where('assignment_id',$assignment)
            ->where('created_by_user_id',$uid)->whereNull('withdrawn_at')->lockForUpdate()->first();
        abort_unless($draft,404);
        $this->assertNotIssued((int)$draft->id);
        $data=$request->validate([
            'snapshot_token'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'reviewed_content'=>['accepted'],
            'acknowledge_not_issued'=>['accepted'],
        ]);
        $fingerprint=$this->fingerprint($context,$patient,$record,$encounter,$item,$draft);
        abort_unless(hash_equals($fingerprint,$data['snapshot_token']),409,
            'Черновик, назначение или протокол изменились. Откройте актуальную версию и проверьте её снова.');
        // Locks acquired by scoped() and lockAssignment() serialize all writes for this draft.
        // Identical retries do not create another confirmation or issue a prescription.
        if ($this->matchingReview($draft,$fingerprint)->exists()) return;
        DB::table('registered_prescription_reviews')->insert([
            'draft_id'=>$draft->id,'review_revision'=>$draft->review_revision,
            'confirmed_by_user_id'=>$uid,'fingerprint'=>$fingerprint,'confirmed_at'=>now(),
        ]);
    }

    /** A dated internal control sheet, not a legal prescription or proof of dispensing. */
    private function currentSheet(Request $request,array $context,Patient $patient,RegistryRecord $record,MedicalEncounter $encounter,int $assignment): array
    {
        $this->requireEnabled();
        abort_unless(config('registered_clinical.prescription_review_enabled') === true
            && config('registered_clinical.prescription_print_preview_enabled') === true,403);
        $token=$request->input('snapshot_token');
        abort_unless(is_string($token) && preg_match('/\A[a-f0-9]{64}\z/',$token),409,'Откройте актуальный черновик.');
        $item=$this->lockAssignment($context,$patient,$record,$assignment);
        $uid=(int)$context['doctor']->user_id;
        $draft=DB::table('registered_prescription_drafts')->where('assignment_id',$assignment)
            ->where('created_by_user_id',$uid)->whereNull('withdrawn_at')->lockForUpdate()->first();
        abort_unless($draft,404);
        $fingerprint=$this->fingerprint($context,$patient,$record,$encounter,$item,$draft);
        abort_unless(hash_equals($fingerprint,$token),409,'Содержимое изменилось. Повторите проверку.');
        $review=$this->matchingReview($draft,$fingerprint)->lockForUpdate()->first();
        abort_unless($review,409,'Требуется подтверждение текущей редакции врачом.');
        abort_unless(isset($context['printIdentity']),500);
        $identity=$context['printIdentity'];
        $doctor=$context['doctor'];
        $sheet=[
            'version'=>1,'review_id'=>(int)$review->id,'draft_id'=>(int)$draft->id,
            'revision'=>(int)$draft->review_revision,'assignment_id'=>$assignment,'record_id'=>(int)$record->id,
            'clinic_id'=>(int)$context['clinicId'],'context_label'=>$context['label'],
            'doctor_name'=>trim($doctor->surname.' '.$doctor->name.' '.$doctor->patronym),
            'patient_name'=>trim($patient->surname.' '.$patient->name.' '.$patient->patronym),
            'birth_date'=>$patient->getRawOriginal('birth_at') ? (string)$patient->birth_at : null,
            'confirmed_at'=>\Illuminate\Support\Carbon::parse($review->confirmed_at)->setTimezone($context['timezone'])->format('d.m.Y H:i:s P'),
            'generated_at'=>now($context['timezone'])->format('d.m.Y H:i:s P'),
            'identity'=>$identity,
            'drug_name'=>$item->drug_name_snapshot,'generic_name'=>$item->generic_name_snapshot,
            'catalog_name'=>$item->catalog_name,'catalog_generic_name'=>$item->catalog_generic_name,
            'drug_form'=>$item->drug_form,'dosage'=>$item->dosage,'dosage_unit'=>$item->dosage_unit,
            'quantity'=>(int)$draft->quantity,'quantity_unit'=>$draft->quantity_unit,
            'schedule'=>$item->schedule,'doctor_instructions'=>$item->doctor_instructions,
            'starts_on'=>$item->starts_on,'ends_on'=>$item->ends_on,
        ];
        // Required identity fields are shown as gaps; we never fabricate dates, units or legal status.
        $missing=[];
        $required=[
            'organization_name'=>'Наименование организации / ИП',
            'activity_address'=>'Адрес места медицинской деятельности',
            'contact_phone'=>'Контактный телефон организации / ИП',
            'license_number'=>'Номер лицензии',
        ];
        if ($identity['organization_type']==='individual_entrepreneur') {
            $required+=['issuer'=>'Орган, выдавший лицензию','issued_at'=>'Дата выдачи лицензии'];
        }
        foreach ($required as $key=>$label) {
            if (trim((string)($identity[$key] ?? ''))==='') $missing[]=$label;
        }
        foreach (['patient_name'=>'ФИО пациента','birth_date'=>'Дата рождения','doctor_name'=>'ФИО врача',
            'generic_name'=>'МНН из назначения','drug_form'=>'Лекарственная форма','dosage'=>'Доза',
            'dosage_unit'=>'Единица дозы','quantity_unit'=>'Единица количества','schedule'=>'Схема приёма',
            'doctor_instructions'=>'Инструкция врача'] as $key=>$label) {
            if (trim((string)($sheet[$key] ?? ''))==='') $missing[]=$label;
        }
        // A draft's dose is not necessarily the strength of a dispensed dosage form.
        // Do not derive package counts, dispensing strength, route or validity automatically.
        $sheet['missing']=$missing;
        return ['sheet'=>$sheet,'fingerprint'=>$fingerprint,'draft'=>$draft,'review'=>$review];
    }

    public function printPreview(Request $request,array $context,Patient $patient,RegistryRecord $record,MedicalEncounter $encounter,int $assignment): array
    {
        ['sheet'=>$sheet,'fingerprint'=>$fingerprint,'draft'=>$draft,'review'=>$review]=$this->currentSheet($request,$context,$patient,$record,$encounter,$assignment);
        $uid=(int)$context['doctor']->user_id;
        $previewHash=hash_hmac('sha256',json_encode(['review'=>$fingerprint,'sheet'=>$sheet],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),(string)config('app.key'));
        $previewId=DB::table('registered_prescription_print_previews')->insertGetId([
            'review_id'=>$review->id,'user_id'=>$uid,'preview_fingerprint'=>$previewHash,'generated_at'=>now(),
        ]);
        $paper=null;
        if (config('registered_clinical.paper_prescription_issue_enabled')===true) {
            $paper=['existing'=>$this->paperIssues($context,$patient,$record)->where('d.assignment_id',$assignment)->value('i.id'),
                'missing'=>$this->paperMissing($sheet,$patient,$context),
                'token'=>$this->paperToken($sheet,$fingerprint,$context),
                'day'=>now($context['timezone'])->toDateString(),'review_token'=>$fingerprint,
                'prepare_enabled'=>config('registered_clinical.paper_prescription_form_enabled')===true];
        }
        return ['sheet'=>$sheet,'previewId'=>$previewId,'paper'=>$paper];
    }

    // This records a physician's attestation of an already signed and handed-over PAPER
    // prescription. It is not a prescription generator, electronic signature or proof of dispensing.
    private function paperIssues(array $context,Patient $patient,RegistryRecord $record): Builder
    {
        return DB::table('registered_paper_prescription_issues as i')
            ->join('registered_prescription_drafts as d','d.id','=','i.draft_id')
            ->where('i.registry_record_id',$record->id)->where('i.patient_id',$patient->id)
            ->where('i.clinic_id',$context['clinicId'])->where('i.doctor_id',$context['doctor']->id)
            ->where('i.recorded_by_user_id',$context['doctor']->user_id)
            ->whereColumn('d.created_by_user_id','i.recorded_by_user_id');
    }

    private function assertNotIssued(int $draftId): void
    {
        abort_if(DB::table('registered_paper_prescription_issues')->where('draft_id',$draftId)->exists(),409,
            'Бумажный рецепт уже учтён. Изменение или отзыв этого черновика запрещены.');
    }

    private function requirePaperEnabled(): void
    {
        $this->requireEnabled();
        abort_unless(config('registered_clinical.prescription_review_enabled')===true
            && config('registered_clinical.prescription_print_preview_enabled')===true
            && config('registered_clinical.paper_prescription_issue_enabled')===true,403);
    }

    private function paperMissing(array $sheet,Patient $patient,array $context): array
    {
        $missing=$sheet['missing'];
        $today=now($context['timezone'])->startOfDay();
        // Patient::getBirthAtAttribute() returns a localized string, not Carbon.
        // Use the raw PostgreSQL DATE value, and fail closed on invalid dates.
        $birth=$patient->getRawOriginal('birth_at');
        $birthDate=is_string($birth) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/',$birth)
            ? \DateTimeImmutable::createFromFormat('!Y-m-d',$birth,$today->getTimezone())
            : false;
        // Only adults; no attempt to automate children's or other special forms.
        if (!$birthDate || $birthDate->format('Y-m-d') !== $birth
            || $birthDate > $today->copy()->subYearsNoOverflow(18)) {
            $missing[]='Поддерживается только взрослый пациент с указанной датой рождения';
        }
        foreach (['surname','name'] as $field) {
            if (trim((string)$patient->$field)==='' || trim((string)$context['doctor']->$field)==='') {
                $missing[]='Фамилия и имя пациента и врача'; break;
            }
        }
        if (!in_array($sheet['identity']['organization_type'],['legal_entity','individual_entrepreneur'],true)) {
            $missing[]='Поддерживаемый тип организации';
        }
        return $missing;
    }

    private function paperToken(array $sheet,string $reviewToken,array $context): string
    {
        // Stable within the local day; changes in identity, protocol or draft invalidate it.
        unset($sheet['generated_at']);
        return hash_hmac('sha256',json_encode(['version'=>1,'review'=>$reviewToken,'sheet'=>$sheet,
            'day'=>now($context['timezone'])->toDateString()],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),(string)config('app.key'));
    }

    /** Physician-entered paper fields, never inferred from the prescribed dose. */
    private function paperInput(Request $request,bool $signed): array
    {
        $rules=[
            'paper_token'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'form'=>['required','in:107-1/у'],
            'issued_on'=>['required','date_format:Y-m-d'],
            'validity_days'=>['required','integer','in:60'],
            'dispensing_strength'=>['required','string','max:200'],
            'paper_use'=>['required','string','max:1500'],
            'official_reference'=>['required','string','max:300'],
            'confirmed_ordinary_form'=>['accepted'],
            'confirmed_identity_and_content'=>['accepted'],
        ];
        if ($signed) $rules['confirmed_signed_and_handed_over']=['accepted'];
        return $request->validate($rules);
    }

    private function paperFields(array $data): array
    {
        return ['form'=>'107-1/у','issued_on'=>$data['issued_on'],'validity_days'=>60,
            'dispensing_strength'=>$data['dispensing_strength'],'paper_use'=>$data['paper_use'],
            'official_reference'=>$data['official_reference'],'attestation_version'=>1];
    }

    private function verifiedPaper(Request $request,array $context,Patient $patient,RegistryRecord $record,MedicalEncounter $encounter,int $assignment,bool $signed): array
    {
        $this->requirePaperEnabled();
        $data=$this->paperInput($request,$signed);
        $current=$this->currentSheet($request,$context,$patient,$record,$encounter,$assignment);
        $token=$this->paperToken($current['sheet'],$current['fingerprint'],$context);
        abort_unless(hash_equals($token,$data['paper_token']),409,'Реквизиты или дата изменились. Сформируйте новый контрольный лист.');
        abort_unless($data['issued_on']===now($context['timezone'])->toDateString(),422,'Поддерживается только оформление за текущий день.');
        abort_unless($this->paperMissing($current['sheet'],$patient,$context)===[],422,'Заполнены не все обязательные сведения.');
        return $current+['token'=>$token,'paper'=>$this->paperFields($data),'issued_on'=>$data['issued_on']];
    }

    private function requirePaperFormEnabled(): void
    {
        $this->requirePaperEnabled();
        abort_unless(config('registered_clinical.paper_prescription_form_enabled')===true,403);
    }

    private function initials(object $person): string
    {
        $name=trim((string)$person->surname);
        foreach (['name','patronym'] as $field) {
            $value=trim((string)$person->$field);
            if ($value!=='') $name.=' '.mb_substr($value,0,1).'.';
        }
        return $name;
    }

    private function preparedLayout(Request $request,array $context,Patient $patient,array $paper): array
    {
        // The published form leaves these classification-code boxes unfilled.
        // No made-up codes: a physician may supply verified values, otherwise leave blank.
        $codes=$request->validate([
            'okud'=>['nullable','string','regex:/^[0-9]{7}$/D'],
            'okpo'=>['nullable','string','regex:/^(?:[0-9]{8}|[0-9]{10})$/D'],
        ]);
        return ['template'=>'1094n-107-1u-v1','okud'=>$codes['okud']??null,'okpo'=>$codes['okpo']??null,
            'patient_initials'=>$this->initials($patient),'doctor_initials'=>$this->initials($context['doctor']),
            'birth_date'=>(string)$patient->birth_at,'issued_on'=>$paper['issued_on']];
    }

    private function normalizePreparedPaper(Request $request,array $paper): array
    {
        // Hidden text inputs must be single-line. Textareas may submit CRLF instead of LF.
        $request->validate([
            'dispensing_strength'=>['not_regex:/[\r\n]/'],
            'official_reference'=>['not_regex:/[\r\n]/'],
        ]);
        $paper['paper_use']=str_replace(["\r\n","\r"],"\n",$paper['paper_use']);
        return $paper;
    }

    private function preparationToken(string $token,array $paper,array $layout): string
    {
        return hash_hmac('sha256',json_encode(['purpose'=>'paper-form-v1','sheet'=>$token,'paper'=>$paper,'layout'=>$layout],
            JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),(string)config('app.key'));
    }

    public function preparePaperForm(Request $request,array $context,Patient $patient,RegistryRecord $record,MedicalEncounter $encounter,int $assignment): array
    {
        $this->requirePaperFormEnabled();
        ['sheet'=>$sheet,'fingerprint'=>$fingerprint,'draft'=>$draft,'review'=>$review,'token'=>$token,'paper'=>$paper]
            =$this->verifiedPaper($request,$context,$patient,$record,$encounter,$assignment,false);
        $this->assertNotIssued((int)$draft->id);
        $paper=$this->normalizePreparedPaper($request,$paper);
        $layout=$this->preparedLayout($request,$context,$patient,$paper);
        $preparationToken=$this->preparationToken($token,$paper,$layout);
        // Reuse the print-preparation audit; this is not a physical print or issuance event.
        DB::table('registered_prescription_print_previews')->insert([
            'review_id'=>$review->id,'user_id'=>$context['doctor']->user_id,
            'preview_fingerprint'=>$preparationToken,'generated_at'=>now(),
        ]);
        return compact('sheet','paper','layout','preparationToken','token','fingerprint');
    }

    public function recordPaperIssue(Request $request,array $context,Patient $patient,RegistryRecord $record,MedicalEncounter $encounter,int $assignment,bool $prepared=false): void
    {
        if ($prepared) $this->requirePaperFormEnabled();
        ['sheet'=>$sheet,'draft'=>$draft,'review'=>$review,'token'=>$token,'paper'=>$paper,'issued_on'=>$issuedOn]
            =$this->verifiedPaper($request,$context,$patient,$record,$encounter,$assignment,true);
        if ($prepared) {
            $data=$request->validate(['preparation_token'=>['required','string','regex:/^[a-f0-9]{64}$/D']]);
            $paper=$this->normalizePreparedPaper($request,$paper);
            $layout=$this->preparedLayout($request,$context,$patient,$paper);
            $preparedToken=$this->preparationToken($token,$paper,$layout);
            abort_unless(hash_equals($preparedToken,$data['preparation_token'])
                && DB::table('registered_prescription_print_previews')->where('review_id',$review->id)
                    ->where('user_id',$context['doctor']->user_id)->where('preview_fingerprint',$preparedToken)->exists(),
                409,'Печатные сведения изменились. Сформируйте бланк заново.');
            $paper['preparation']=$layout+['fingerprint'=>$preparedToken];
        } else {
            // Do not accidentally accept a generated-form submission via the manual route.
            abort_if($request->filled('preparation_token'),422,'Для подготовленного бланка используйте отдельное действие учёта.');
        }
        $hash=hash_hmac('sha256',json_encode(['token'=>$token,'paper'=>$paper],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),(string)config('app.key'));
        $existing=DB::table('registered_paper_prescription_issues')->where('draft_id',$draft->id)->lockForUpdate()->first();
        if ($existing) {
            abort_unless((int)$existing->review_id===(int)$review->id
                && (int)$existing->recorded_by_user_id===(int)$context['doctor']->user_id
                && hash_equals($existing->content_fingerprint,$hash),409,'Рецепт уже учтён. Повторное оформление отключено.');
            return;
        }
        $snapshot=['sheet'=>$sheet,'paper'=>$paper,'scope'=>['doctor_id'=>(int)$context['doctor']->id,'patient_id'=>(int)$patient->id,'user_id'=>(int)$context['doctor']->user_id]];
        DB::table('registered_paper_prescription_issues')->insert([
            'draft_id'=>$draft->id,'review_id'=>$review->id,'recorded_by_user_id'=>$context['doctor']->user_id,
            'registry_record_id'=>$record->id,'patient_id'=>$patient->id,'doctor_id'=>$context['doctor']->id,
            'clinic_id'=>$context['clinicId'],'issued_on'=>$issuedOn,'recorded_at'=>now(),
            'content_fingerprint'=>$hash,'encrypted_snapshot'=>Crypt::encryptString(json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)),
        ]);
    }

    public function showPaperIssue(array $context,Patient $patient,RegistryRecord $record,int $assignment): array
    {
        $this->requirePaperEnabled();
        $issue=$this->paperIssues($context,$patient,$record)->where('d.assignment_id',$assignment)->first(['i.*']);
        abort_unless($issue,404);
        $snapshot=json_decode(Crypt::decryptString($issue->encrypted_snapshot),true,512,JSON_THROW_ON_ERROR);
        abort_unless(($snapshot['scope'] ?? null)===['doctor_id'=>(int)$context['doctor']->id,'patient_id'=>(int)$patient->id,'user_id'=>(int)$context['doctor']->user_id]
            && ($snapshot['sheet']['record_id'] ?? null)===(int)$record->id
            && ($snapshot['sheet']['clinic_id'] ?? null)===(int)$context['clinicId']
            && ($snapshot['sheet']['assignment_id'] ?? null)===$assignment
            && ($snapshot['sheet']['draft_id'] ?? null)===(int)$issue->draft_id
            && ($snapshot['sheet']['review_id'] ?? null)===(int)$issue->review_id,409,'Нарушена целостность исторической записи.');
        return ['issueId'=>(int)$issue->id,'snapshot'=>$snapshot,'recordedAt'=>$issue->recorded_at];
    }

    public function store(Request $request,array $context,Patient $patient,RegistryRecord $record,int $assignment): void
    {
        $this->lockAssignment($context,$patient,$record,$assignment);
        $data=$request->validate([
            'quantity'=>['required','integer','min:1','max:10000'],
            'quantity_unit'=>['required','string','max:80'],
            'reviewed_safety'=>['accepted'],
        ]);
        $uid=$context['doctor']->user_id;
        $existing=DB::table('registered_prescription_drafts')->where('assignment_id',$assignment)->lockForUpdate()->first();
        abort_if($existing && (int)$existing->created_by_user_id !== (int)$uid,404);
        if ($existing) $this->assertNotIssued((int)$existing->id);
        $values=['quantity'=>$data['quantity'],'quantity_unit'=>$data['quantity_unit'],'withdrawn_at'=>null,'updated_at'=>now()];
        if ($existing) {
            DB::table('registered_prescription_drafts')->where('id',$existing->id)->update($values+['review_revision'=>(int)$existing->review_revision+1]);
        } else {
            DB::table('registered_prescription_drafts')->insert($values+['assignment_id'=>$assignment,'created_by_user_id'=>$uid,'created_at'=>now()]);
        }
    }

    public function withdraw(array $context,Patient $patient,RegistryRecord $record,int $assignment): void
    {
        $this->lockAssignment($context,$patient,$record,$assignment);
        $query=DB::table('registered_prescription_drafts')->where('assignment_id',$assignment)->where('created_by_user_id',$context['doctor']->user_id)->whereNull('withdrawn_at');
        $draft=$query->lockForUpdate()->first();
        abort_unless($draft,404);
        $this->assertNotIssued((int)$draft->id);
        $query->update(['withdrawn_at'=>now(),'updated_at'=>now(),'review_revision'=>DB::raw('review_revision + 1')]);
    }
}
