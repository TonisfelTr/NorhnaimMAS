<?php

namespace App\Http\Controllers\Main;

use App\Http\Controllers\Controller;
use App\Models\Banned;
use App\Models\DoctorFeedback;
use App\Services\DirectoryReviewRating;
use App\Services\DoctorWorkplaceMap;
use App\Services\PublicDoctorDirectoryProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class DoctorController extends Controller
{
    public function index(Request $request, int $doctor_id, PublicDoctorDirectoryProfile $profiles)
    {
        $doctor = $profiles->find($doctor_id);
        $primaryClinic = null;
        $details = $profiles->data($doctor, $primaryClinic);
        $displayName = trim(implode(' ', array_filter([$doctor->surname, $doctor->name, $doctor->patronym]))) ?: 'Врач';
        $experience = $doctor->experience_years === null && $doctor->experience_months === null
            ? null : $doctor->experience;
        $about = $this->publicText($doctor->about);
        $map = app(DoctorWorkplaceMap::class)->forProfile($doctor, $primaryClinic, $details['address']);
        $mapAddress = $map['address'];
        $mapEmbedUrl = $map['url'];

        $ratingSummary = DirectoryReviewRating::fromFeedbacks($doctor->feedbacks());
        $reviews = $doctor->feedbacks()->orderByDesc('id')->paginate(6, [
            'id', 'mark', 'description', 'positive_feedback', 'negative_feedback', 'created_at',
        ], 'reviews_page')->fragment('reviews')->through(function (DoctorFeedback $review): array {
            $timestamp = $review->getRawOriginal('created_at');
            return [
                'mark' => in_array((string) $review->mark, ['1', '2', '3', '4', '5'], true) ? (int) $review->mark : null,
                'date' => $timestamp ? \Illuminate\Support\Carbon::parse($timestamp)->format('d.m.Y') : null,
                'positive' => $this->publicText($review->positive_feedback),
                'negative' => $this->publicText($review->negative_feedback),
                'text' => $this->publicText($review->description),
            ];
        });
        $user = $request->user();
        $alreadyReviewed = $user && $doctor->feedbacks()->where('user_id', $user->getKey())->exists();
        $canReview = $user && !$alreadyReviewed && !Banned::isActiveFor($user->getKey());

        return view('main.forms.doctor-profile', $details + compact(
            'doctor', 'displayName', 'experience', 'about', 'mapAddress', 'mapEmbedUrl',
            'ratingSummary', 'reviews', 'alreadyReviewed', 'canReview'
        ));
    }

    public function storeDirectoryReview(Request $request, int $doctor_id, PublicDoctorDirectoryProfile $profiles)
    {
        $user = $request->user();
        abort_unless($user && !Banned::isActiveFor($user->getKey()), 403);
        $returnUrl = route('main.doctors.form', $doctor_id) . '#reviews';
        $validator = Validator::make($request->only(['mark', 'positive_feedback', 'negative_feedback', 'description']), [
            'mark' => ['required', 'integer', 'between:1,5'],
            'positive_feedback' => ['nullable', 'string', 'max:255'],
            'negative_feedback' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
        ], [
            'mark.required' => 'Выберите оценку врачу.',
            'mark.integer' => 'Выберите целую оценку от 1 до 5.',
            'mark.between' => 'Выберите оценку от 1 до 5.',
            '*.string' => 'Введите текст.',
            '*.max' => 'Допустимо не более :max символов.',
        ]);
        if ($validator->fails()) {
            return redirect($returnUrl)->withErrors($validator, 'doctorReview')
                ->withInput(array_filter($request->only(['mark', 'positive_feedback', 'negative_feedback', 'description']), 'is_scalar'));
        }
        $data = $validator->validated();
        $saved = DB::transaction(function () use ($profiles, $doctor_id, $user, $data): bool {
            $doctor = $profiles->find($doctor_id, true);
            if ($doctor->feedbacks()->where('user_id', $user->getKey())->exists()) {
                return false;
            }
            $review = new DoctorFeedback();
            $review->user_id = $user->getKey();
            $review->mark = (int) $data['mark'];
            $review->positive_feedback = $data['positive_feedback'] ?? null;
            $review->negative_feedback = $data['negative_feedback'] ?? null;
            $review->description = $data['description'] ?? null;
            $doctor->feedbacks()->save($review);
            return true;
        });

        if (!$saved) {
            return redirect($returnUrl)->withErrors(['review' => 'Вы уже оставили отзыв об этом враче.'], 'doctorReview');
        }
        return redirect($returnUrl)->with('doctorReviewSuccess', 'Спасибо! Ваша оценка учтена.');
    }

    public function feedback(Request $request, int $doctor_id, PublicDoctorDirectoryProfile $profiles)
    {
        return $this->storeDirectoryReview($request, $doctor_id, $profiles);
    }

    private function publicText(?string $value): string
    {
        $text = preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is', '', $value ?? '');
        $text = preg_replace('~<br\b[^>]*>|</(?:p|div|li|blockquote)\s*>~i', "\n", $text);
        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
