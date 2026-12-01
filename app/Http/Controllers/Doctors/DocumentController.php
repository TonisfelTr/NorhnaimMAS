<?php

namespace App\Http\Controllers\Doctors;

use App\Http\Controllers\Controller;
use App\Http\Requests\DeleteDocumentRequest;
use App\Http\Requests\DocumentUploadRequest;
use App\Models\MedicineDocument;
use App\Models\Patient;
use App\Support\PrivateMedicalDocumentPath;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DocumentController extends Controller
{
    public function upload(DocumentUploadRequest $request, Patient $patient)
    {
        /** @var UploadedFile $file */
        $file = $request->file('document_upload');

        if (!$file || !$file->isValid()) {
            return redirect()
                ->back()
                ->withErrors(['document_upload' => 'Файл не был загружен или повреждён.'])
                ->withInput();
        }

        $doctor = $request->user()->doctor()->firstOrFail();
        $extension = $file->guessExtension();
        abort_unless(in_array($extension, ['doc', 'docx', 'pdf', 'txt'], true), 422, 'Недопустимый формат документа.');

        $fileName = 'P' . $patient->id . '-' . now()->format('YmdHis') . '-' . Str::random(6) . '.' . $extension;

        // Existing medical-document readers use the local/default disk.
        // Do not write a clinical document to a newly configured public/default disk.
        abort_unless(Storage::getDefaultDriver() === 'local', 503, 'Хранилище медицинских документов требует настройки.');
        $relativePath = $file->storeAs(
            'private/documents/' . $patient->id,
            $fileName,
            'local'
        );

        abort_unless(is_string($relativePath) && $relativePath !== '', 500, 'Не удалось сохранить файл.');

        try {
            $document = new MedicineDocument();
            $document->name = $request->name;
            $document->patient_id = $patient->id;
            $document->doctor_id = $doctor->id;
            $document->uploaded_by_user_id = $request->user()->id;
            $document->source = 'clinic';
            $document->storage_path = $relativePath;
            $document->description = $request->description;
            $document->medical_file = $request->boolean('medical_file');
            $document->save();
        } catch (\Throwable $error) {
            Storage::disk('local')->delete($relativePath);
            throw $error;
        }

        return redirect()
            ->back()
            ->with('success', 'Документ успешно загружен.');
    }

    public function download(Patient $patient, MedicineDocument $document)
    {
        if ($patient->id !== $document->patient_id) {
            abort(403);
            return;
        }

        $path = PrivateMedicalDocumentPath::existing((string) $document->storage_path);

        return Storage::disk('local')->download($path, null, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    public function delete(Patient $patient, MedicineDocument $document)
    {
        if ($document->patient_id == $patient->id) {
            if (auth()->user()->doctor->id == $document->doctor_id) {
                $document->delete();

                return redirect()->back()->with(['message' => 'Файл успешно удалён.']);
            }
        }

        abort(403);
    }
}
