<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

final class PublicRegistrationService
{
    public const TYPES = [
        'patient' => 'Пациент', 'doctor' => 'Врач клиники',
        'private_doctor' => 'Частный врач', 'clinic' => 'Клиника',
        'laborant' => 'Лаборант', 'registrar' => 'Регистратор',
    ];
    public const CLINIC_TYPES = ['doctor', 'laborant', 'registrar'];

    public function clinics()
    {
        return DB::table('clinics')->where('id', '>', 0)->whereNull('deleted_at')
            ->where('registration_status', 'active');
    }

    public function laboratories(int $clinicId)
    {
        return DB::table('laboratories')->where('clinic_id', $clinicId)
            ->whereNull('deleted_at')->where('status', 'active');
    }

    public function validateInput(array $input): array
    {
        $type = is_string($input['request_type'] ?? null) ? $input['request_type'] : '';
        foreach (['login', 'email', 'snils', 'inn', 'ogrn'] as $key) {
            if (isset($input[$key]) && is_string($input[$key])) {
                $input[$key] = trim($input[$key]);
            }
        }
        if (is_string($input['email'] ?? null)) $input['email'] = mb_strtolower($input['email']);
        if (is_string($input['snils'] ?? null)) $input['snils'] = preg_replace('/[\s-]/u', '', $input['snils']);
        $staff = in_array($type, ['doctor','private_doctor','laborant','registrar','clinic'], true);
        $doctor = in_array($type, ['doctor','private_doctor'], true);
        $rules = [
            'request_type' => ['required', Rule::in(array_keys(self::TYPES))],
            'login' => ['required','string','min:2','max:255','unique:users,login'],
            'email' => ['required','email','max:255','unique:users,email'],
            'password' => ['required','string','confirmed',Password::min(8),'max:255'],
            'accept_privacy' => ['accepted'],
            'g-recaptcha-response' => ['required','string','max:8192'],
            'surname' => [$staff ? 'required' : 'exclude','string','max:100'],
            'name' => [$staff ? 'required' : 'exclude','string','max:100'],
            'patronym' => [$staff ? 'nullable' : 'exclude','string','max:100'],
            'phone' => [$staff ? 'required' : 'exclude','string','max:50'],
            'clinic_id' => [in_array($type,self::CLINIC_TYPES,true) ? 'required' : 'exclude','integer','min:1'],
            'laboratory_id' => [$type === 'laborant' ? 'nullable' : 'exclude','integer','min:1'],
            'profession' => [$doctor || $type === 'laborant' ? 'required' : 'exclude','string','max:255'],
            'birth_at' => [$doctor ? 'required' : 'exclude','date_format:Y-m-d','before_or_equal:today'],
            'snils' => [$doctor ? 'required' : 'exclude','digits:11'],
            'accreditation_number' => [$doctor ? 'required' : 'exclude','string','max:255'],
            'accreditation_valid_until' => [$doctor ? 'required' : 'exclude','date_format:Y-m-d','after_or_equal:today'],
            'inn' => [$type === 'private_doctor' ? 'nullable' : 'exclude','digits:12'],
            'ogrn' => [$type === 'private_doctor' ? 'nullable' : 'exclude','digits:15'],
            'license_number' => [$type === 'private_doctor' ? 'nullable' : 'exclude','string','max:100'],
        ];
        $validator = Validator::make($input, $rules, [
            'g-recaptcha-response.required' => 'Не удалось получить подтверждение CAPTCHA. Повторите попытку.',
            'email.unique' => 'Такой email уже зарегистрирован. Войдите в аккаунт или восстановите пароль.',
            'login.unique' => 'Такой логин уже используется.',
            'accept_privacy.accepted' => 'Необходимо согласиться с политикой конфиденциальности.',
        ], [
            'request_type'=>'тип регистрации','surname'=>'фамилия','name'=>'имя','patronym'=>'отчество',
            'phone'=>'телефон','clinic_id'=>'клиника','laboratory_id'=>'лаборатория','birth_at'=>'дата рождения',
            'profession'=>'специальность','snils'=>'СНИЛС','accreditation_number'=>'номер аккредитации',
            'accreditation_valid_until'=>'срок действия аккредитации','inn'=>'ИНН','ogrn'=>'ОГРНИП',
            'license_number'=>'номер лицензии','password'=>'пароль','login'=>'логин','email'=>'электронная почта',
        ]);
        $data = $validator->validate();
        if ($doctor && !self::validSnils($data['snils'])) {
            throw ValidationException::withMessages(['snils'=>'Проверьте контрольное число СНИЛС.']);
        }
        if (!empty($data['inn']) && !self::validInn($data['inn'])) {
            throw ValidationException::withMessages(['inn'=>'Неверное контрольное число ИНН.']);
        }
        if (!empty($data['ogrn']) && !self::validOgrn($data['ogrn'])) {
            throw ValidationException::withMessages(['ogrn'=>'Неверное контрольное число ОГРНИП.']);
        }
        $this->checkTarget($data);
        return $data;
    }

    public function checkTarget(array $data): void
    {
        if (in_array($data['request_type'],self::CLINIC_TYPES,true)) {
            if (!$this->clinics()->where('id', $data['clinic_id'] ?? 0)->exists()) {
                throw ValidationException::withMessages(['clinic_id'=>'Выберите действующую клинику.']);
            }
        }
        if (in_array($data['request_type'],self::CLINIC_TYPES,true) && !app(ClinicRegistrationEligibility::class)->allows(
            (int)($data['clinic_id'] ?? 0), DB::transactionLevel() > 0
        )) {
            throw ValidationException::withMessages(['clinic_id'=>'У клиники нет действующей регистрации и лицензии на эту площадку.']);
        }
        if (!empty($data['laboratory_id']) && !$this->laboratories((int) $data['clinic_id'])
                ->where('id', $data['laboratory_id'])->exists()) {
            throw ValidationException::withMessages(['laboratory_id'=>'Лаборатория не относится к выбранной клинике или неактивна.']);
        }
    }

    public function verifyCaptcha(string $token, string $ip): void
    {
        $secret = (string) config('registration.recaptcha_secret');
        if ($secret === '') {
            throw ValidationException::withMessages(['g-recaptcha-response'=>'Регистрация временно недоступна: проверка CAPTCHA не настроена.']);
        }
        try {
            $response = Http::asForm()->timeout(8)->post('https://www.google.com/recaptcha/api/siteverify', [
                'secret'=>$secret,'response'=>$token,'remoteip'=>$ip,
            ]);
            $data = $response->json();
            $host = (string) config('registration.recaptcha_hostname');
            $action = (string) config('registration.recaptcha_action');
            $ok = $response->successful() && is_array($data) && ($data['success'] ?? false) === true
                && ($host === '' || ($data['hostname'] ?? null) === $host)
                && ($action === '' || ($data['action'] ?? null) === $action)
                && (!isset($data['score']) || (float) $data['score'] >= 0.5);
        } catch (Throwable) { $ok = false; }
        if (!$ok) throw ValidationException::withMessages(['g-recaptcha-response'=>'Проверка CAPTCHA не пройдена. Повторите попытку.']);
    }

    public function register(array $data): User
    {
        return DB::transaction(function () use ($data): User {
            $this->checkTarget($data);
            $user = User::query()->create([
                'login'=>$data['login'],'email'=>$data['email'],'password'=>$data['password'],
                'email_verified_at'=>null,
            ]);
            $fields = array_intersect_key($data, array_flip([
                'surname','name','patronym','phone','birth_at','profession','snils',
                'accreditation_number','accreditation_valid_until','inn','ogrn','license_number',
            ]));
            RegistrationRequest::query()->create([
                'user_id'=>$user->id,'clinic_id'=>$data['clinic_id'] ?? null,
                'request_type'=>$data['request_type'],'status'=>'pending',
                'payload'=>[
                    'private'=>Crypt::encryptString(json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
                    'laboratory_id'=>$data['laboratory_id'] ?? null,
                    'privacy_accepted_at'=>now()->toIso8601String(),
                ],
                'submitted_at'=>now(),
            ]);
            return $user;
        });
    }

    public static function privateFields(RegistrationRequest $application): array
    {
        return json_decode(Crypt::decryptString($application->payload['private']), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function validSnils(string $s): bool
    {
        if (!preg_match('/^[0-9]{11}$/D', $s) || preg_match('/^(\d)\1{8}/', $s)) return false;
        $sum = 0;
        for ($i=0;$i<9;$i++) $sum += (int) $s[$i]*(9-$i);
        $check = $sum % 101;
        if ($check === 100) $check = 0;
        return (int) substr($s,9,2) === $check;
    }

    public static function validInn(string $s): bool
    {
        $weights = match(strlen($s)) {
            10 => [[2,4,10,3,5,9,4,6,8]],
            12 => [[7,2,4,10,3,5,9,4,6,8],[3,7,2,4,10,3,5,9,4,6,8]],
            default => [],
        };
        if (!$weights || !ctype_digit($s) || (int) $s === 0) return false;
        foreach ($weights as $w) {
            $sum = 0; foreach($w as $i=>$v) $sum += $v*(int)$s[$i];
            if ($sum % 11 % 10 !== (int) $s[count($w)]) return false;
        }
        return true;
    }

    public static function validOgrn(string $s): bool
    {
        if (!ctype_digit($s) || !in_array(strlen($s),[13,15],true) || (int)$s === 0) return false;
        $mod = strlen($s) === 13 ? 11 : 13;
        $remainder = 0;
        foreach (str_split(substr($s,0,-1)) as $digit) $remainder = ($remainder*10+(int)$digit)%$mod;
        return $remainder%10 === (int)substr($s,-1);
    }
}
