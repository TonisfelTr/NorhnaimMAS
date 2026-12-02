<?php

namespace App\Http\Controllers\Main;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\ClinicFeedback;
use App\Models\Doctor;
use App\Services\DirectoryReviewRating;
use App\Services\DirectoryWorkplaceMap;
use App\Services\PublicDoctorDirectoryProfile;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ClinicController extends Controller
{
    public function list(?string $city_name = null)
    {
        $profiles = app(PublicDoctorDirectoryProfile::class);
        $input = request()->query();
        $queryText = is_string($input['q'] ?? null) ? $input['q'] : '';
        $directoryQuery = mb_substr(trim(preg_replace('/[\s\p{Cc}]+/u', ' ', $queryText) ?? ''), 0, 120);
        $directoryCity = $city_name;

        $photos = static fn ($query) => $query->where('collection_name', 'photos');
        $clinicQuery = Clinic::query()->whereNot('id', 0)
            ->with(['media' => $photos])
            ->withAvg(['feedbacks as directory_rating' => static fn ($rating) => $rating->whereBetween('mark', [1, 5])], 'mark');
        $doctorQuery = $profiles->query()
            ->with(['media' => $photos, 'clinic:id,name'])
            ->withAvg(['feedbacks as directory_rating' => static fn ($rating) => $rating->whereBetween('mark', [1, 5])], 'mark');

        if ($directoryCity !== null) {
            $clinicQuery->where('city', $directoryCity);
            $doctorQuery->where('city', $directoryCity);
        }

        if ($directoryQuery !== '') {
            $contains = static function ($query, array $columns, string $text) {
                $pattern = '%' . strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                foreach ($columns as $column) {
                    $query->orWhereRaw("LOWER({$column}) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
                }
            };

            $clinicQuery->where(static function ($query) use ($contains, $directoryQuery) {
                $contains($query, ['name', 'city', 'address'], $directoryQuery);
            });

            $nameParts = array_unique(preg_split('/[\s,]+/u', $directoryQuery, -1, PREG_SPLIT_NO_EMPTY));
            $doctorQuery->where(static function ($query) use ($contains, $directoryQuery, $nameParts) {
                $contains($query, ['profession', 'status', 'city', 'address_job'], $directoryQuery);
                $query->orWhereHas('clinic', static function ($clinic) use ($contains, $directoryQuery) {
                    $clinic->where(static function ($name) use ($contains, $directoryQuery) {
                        $contains($name, ['name'], $directoryQuery);
                    });
                });
                if ($nameParts !== []) {
                    $query->orWhere(static function ($fullName) use ($contains, $nameParts) {
                        foreach ($nameParts as $part) {
                            $fullName->where(static function ($name) use ($contains, $part) {
                                $contains($name, ['surname', 'name', 'patronym'], $part);
                            });
                        }
                    });
                }
            });
        }

        $paginate = static function ($query, string $key) {
            $total = $query->toBase()->getCountForPagination();
            $lastPage = max(1, (int) ceil($total / 12));
            $page = min(\Illuminate\Pagination\Paginator::resolveCurrentPage($key), $lastPage);

            return $query->orderBy('id')->paginate(12, ['*'], $key, $page, $total);
        };
        $clinics = $paginate($clinicQuery, 'clinics_page');
        $doctors = $paginate($doctorQuery, 'doctors_page');

        foreach ($clinics as $clinic) {
            $clinic->directory_cover_url = $clinic->getFirstMedia('photos') ? $clinic->coverPhoto() : null;
        }
        $formatPrice = static function (float $price): string {
            return str_replace(',00', '', number_format($price, 2, ',', "\u{00A0}"));
        };
        $profiles->fillDirectoryPrices($doctors->getCollection());
        foreach ($doctors as $doctor) {
            $doctor->directory_name = trim(preg_replace('/\s+/u', ' ', implode(' ', [
                $doctor->surname, $doctor->name, $doctor->patronym,
            ])));
            $low = round((float) $doctor->directory_low_price, 2);
            $high = round((float) $doctor->directory_high_price, 2);
            $fee = $low > 0 ? $formatPrice($low) : null;
            if ($fee !== null && $high > $low) {
                $fee .= '–' . $formatPrice($high);
            }
            $doctor->directory_fee = $fee === null ? null : $fee . "\u{00A0}₽";
            $doctor->directory_photo_url = $profiles->photo($doctor);
        }

        $section = $input['section'] ?? null;
        $preferred = $input['prefer'] ?? null;
        if (!in_array($preferred, ['clinics', 'doctors'], true)) {
            $legacyDoctorPage = filter_var($input['doctors_page'] ?? null, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1],
            ]);
            $preferred = $legacyDoctorPage !== false && !isset($input['clinics_page']) ? 'doctors' : 'clinics';
        }
        $other = $preferred === 'clinics' ? 'doctors' : 'clinics';
        $totals = ['clinics' => $clinics->total(), 'doctors' => $doctors->total()];
        $directoryTab = in_array($section, ['clinics', 'doctors'], true)
            ? $section
            : ($totals[$preferred] === 0 && $totals[$other] > 0 ? $other : $preferred);

        $filters = $directoryQuery === '' ? [] : ['q' => $directoryQuery];
        $clinicPage = $clinics->currentPage() > 1 ? ['clinics_page' => $clinics->currentPage()] : [];
        $doctorPage = $doctors->currentPage() > 1 ? ['doctors_page' => $doctors->currentPage()] : [];
        $clinics->appends($filters + ['section' => 'clinics'] + $doctorPage)->fragment('directory-results');
        $doctors->appends($filters + ['section' => 'doctors'] + $clinicPage)->fragment('directory-results');

        $path = url()->current();
        $directoryLinks = [];
        foreach (['clinics', 'doctors'] as $tab) {
            $parameters = $filters + ['section' => $tab] + $clinicPage + $doctorPage;
            $directoryLinks[$tab] = $path . '?' . http_build_query($parameters) . '#directory-results';
        }
        $directoryLinks['reset'] = $path . '?section=' . $directoryTab . '#directory-results';

        return view('main.clinics', compact(
            'clinics', 'doctors', 'directoryQuery', 'directoryTab', 'directoryCity', 'directoryLinks'
        ));
    }

    public function index(int $clinic_id) {
        $clinic = Clinic::query()->whereNot('id', 0)->whereNull('deleted_at')
            ->with(['media' => static fn ($query) => $query->where('collection_name', 'photos')])
            ->findOrFail($clinic_id);
        $photos = $clinic->getMedia('photos')->map(static fn ($media) =>
            $media->hasGeneratedConversion('webp') ? $media->getUrl('webp') : $media->getUrl()
        )->values();
        $services = $this->publicServices($clinic);
        $clinicPricelist = $clinic->pricelist_mode === Clinic::PRICELIST_MODE_COMMON
            ? $clinic->pricelists()->orderBy('group')->orderBy('name')->orderBy('id')->get()
            : collect();
        $phones = $this->publicPhones($clinic);
        $address = DirectoryWorkplaceMap::qualifiedAddress((string) $clinic->address, (string) $clinic->city);
        $mapEmbedUrl = app(DirectoryWorkplaceMap::class)->url($address, $clinic->getRawOriginal('latitude'), $clinic->getRawOriginal('longitude'));
        $description = $this->plainText($clinic->description);

        $ratingSummary = DirectoryReviewRating::fromFeedbacks($clinic->feedbacks());
        $rating = $ratingSummary['average'];
        $reviews = $clinic->feedbacks()
            ->orderByDesc('id')
            ->paginate(6, ['id', 'mark', 'positive_feedback', 'negative_feedback', 'description', 'created_at'], 'reviews_page')
            ->fragment('reviews')
            ->through(function (ClinicFeedback $feedback): array {
                return [
                    'author' => 'Автор отзыва',
                    'mark' => in_array((string) $feedback->mark, ['1', '2', '3', '4', '5'], true) ? (int) $feedback->mark : null,
                    'positive' => $this->plainText($feedback->positive_feedback),
                    'negative' => $this->plainText($feedback->negative_feedback),
                    'description' => $this->plainText($feedback->description),
                    'date' => $feedback->created_at?->format('d.m.Y'),
                ];
            });
        $staffDoctors = $this->staffDoctors($clinic);
        if ($staffDoctors->currentPage() > 1) {
            $reviews->appends(['staff_page' => $staffDoctors->currentPage()]);
        }
        if ($reviews->currentPage() > 1) {
            $staffDoctors->appends(['reviews_page' => $reviews->currentPage()]);
        }

        $hasReviewed = auth()->check() && $clinic->hasFeedback();
        $canReview = auth()->check() && !$hasReviewed;

        return view('main.forms.clinic', compact(
            'clinic', 'photos', 'services', 'phones', 'address', 'mapEmbedUrl',
            'description', 'rating', 'ratingSummary', 'reviews', 'staffDoctors', 'canReview', 'hasReviewed', 'clinicPricelist'
        ));
    }

    private function staffDoctors(Clinic $clinic): LengthAwarePaginator
    {
        $profiles = app(PublicDoctorDirectoryProfile::class);
        $columns = ['id', 'surname', 'name', 'patronym', 'profession'];
        if (\Illuminate\Support\Facades\Schema::hasColumn('doctors', 'photo')) {
            $columns[] = 'photo';
        }

        return $profiles->atClinic($clinic)
            ->with(['media' => static fn ($media) => $media->where('collection_name', 'photos')])
            ->orderBy('surname')->orderBy('name')->orderBy('patronym')->orderBy('id')
            ->paginate(6, $columns, 'staff_page')
            ->fragment('staff')
            ->through(static function (Doctor $doctor) use ($profiles): array {
                $name = trim(implode(' ', array_filter([
                    trim((string) $doctor->surname), trim((string) $doctor->name), trim((string) $doctor->patronym),
                ], static fn ($part) => $part !== '')));

                return [
                    'id' => (int) $doctor->getKey(),
                    'name' => $name !== '' ? $name : 'Врач',
                    'profession' => trim((string) $doctor->profession),
                    'photo' => $profiles->photo($doctor),
                    'initials' => $doctor->initials,
                    'url' => route('main.doctors.form', ['doctor_id' => $doctor->getKey()]),
                ];
            });
    }

    private function publicServices(Clinic $clinic): Collection
    {
        $labels = ['in_person' => 'Очный приём', 'telemedicine' => 'Телемедицина'];
        $services = collect();
        if ($clinic->clinic_type !== Clinic::TYPE_INPATIENT) {
            foreach ($this->storedList($clinic->getAttribute('services')) as $code) {
                if (is_string($code) && isset($labels[$code])) {
                    $services->push($labels[$code]);
                }
            }
        }

        $services = $services->concat($clinic->services()->orderBy('name')->pluck('name'));

        return $services->map(fn ($name) => $this->plainText($name))->filter()->unique()->values();
    }

    private function publicPhones(Clinic $clinic): Collection
    {
        $numbers = $this->storedList($clinic->phones);
        $numbers[] = $clinic->getRawOriginal('phone');
        $phones = collect();

        foreach ($numbers as $item) {
            $number = is_array($item) ? ($item['phone'] ?? null) : $item;
            if (!is_string($number) || trim($number) === '') {
                continue;
            }

            $number = trim($number);
            $digits = preg_replace('/\D+/', '', $number);
            $href = preg_match('/^\+?[\d\s().-]+$/D', $number) && strlen($digits) >= 3 && strlen($digits) <= 15
                ? 'tel:' . (str_starts_with($number, '+') ? '+' : '') . $digits
                : null;
            $key = $href ?? $number;
            if (!$phones->has($key)) {
                $phones->put($key, [
                    'label' => $number,
                    'href' => $href,
                    'caption' => is_array($item) && is_string($item['label'] ?? null) ? trim($item['label']) : null,
                ]);
            }
        }

        return $phones->values();
    }

    private function storedList(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? $value : [];
    }

    private function plainText(?string $value): string
    {
        $text = preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is', '', $value ?? '');
        $text = preg_replace('~<br\b[^>]*>|</(?:p|div|li|h[1-6]|tr|section|blockquote)\s*>~i', "\n", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return trim(preg_replace('/\n{3,}/', "\n\n", $text));
    }

    public function feedback(Request $request, int $clinic_id)
    {
        $user = $request->user();
        abort_unless($user, 403);
        $returnUrl = route('main.clinics.form', $clinic_id) . '#reviews';
        $validator = Validator::make($request->all(), [
            'mark' => ['required', 'integer', 'between:1,5'],
            'positive_feedback' => ['nullable', 'string', 'max:255'],
            'negative_feedback' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
        ], [
            'mark.required' => 'Выберите оценку клиники.',
            'mark.integer' => 'Оценка должна быть целым числом от 1 до 5.',
            'mark.between' => 'Выберите оценку от 1 до 5.',
            '*.string' => 'Введите текст.',
            '*.max' => 'Допустимо не более :max символов.',
        ]);
        if ($validator->fails()) {
            return redirect($returnUrl)->withErrors($validator, 'clinicReview')
                ->withInput(array_filter($request->only(['mark', 'positive_feedback', 'negative_feedback', 'description']), 'is_scalar'));
        }

        $data = $validator->validated();
        $saved = DB::transaction(function () use ($clinic_id, $user, $data): bool {
            $clinic = Clinic::query()->whereNot('id', 0)->whereNull('deleted_at')->lockForUpdate()->findOrFail($clinic_id);
            if ($clinic->feedbacks()->where('user_id', $user->getKey())->exists()) {
                return false;
            }

            $clinic->feedbacks()->create([
                'user_id' => $user->getKey(),
                'mark' => (int) $data['mark'],
                'positive_feedback' => $data['positive_feedback'] ?? null,
                'negative_feedback' => $data['negative_feedback'] ?? null,
                'description' => $data['description'] ?? null,
            ]);

            return true;
        });

        if (!$saved) {
            return redirect($returnUrl)->withErrors(['review' => 'Вы уже оставили отзыв об этой клинике.'], 'clinicReview');
        }

        return redirect($returnUrl)->with('clinicReviewSuccess', 'Спасибо! Ваш отзыв опубликован.');
    }
}
