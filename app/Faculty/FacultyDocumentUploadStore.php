<?php

namespace App\Faculty;

use App\Models\Faculty;
use App\Models\FacultyDocumentType;
use App\Models\FacultyDocumentUpload;
use App\Models\FacultySetAssignment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class FacultyDocumentUploadStore
{
    /**
     * @param  array<int, UploadedFile>  $files
     * @return array<int, FacultyDocumentUpload>
     */
    public function store(
        Faculty $faculty,
        FacultyDocumentType $type,
        array $files,
        ?string $replaceGroupId = null,
        ?int $reviewedBy = null,
        ?int $caseId = null,
        ?array $credential = null,
    ): array {
        $storedPaths = [];

        try {
            return DB::transaction(function () use ($faculty, $type, $files, $replaceGroupId, $reviewedBy, $caseId, $credential, &$storedPaths) {
                $uploads = [];
                foreach ($files as $file) {
                    $mimeType = $file->getMimeType() ?: 'application/octet-stream';
                    $extension = $mimeType === 'image/jpeg' ? 'jpg' : $file->guessExtension();
                    if (! in_array($extension, ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx'], true)) {
                        throw ValidationException::withMessages([
                            'document' => 'The uploaded file type is not supported.',
                        ]);
                    }

                    $originalName = basename(str_replace('\\', '/', $file->getClientOriginalName()));
                    $originalName = preg_replace('/[\x00-\x1F\x7F]/', '', $originalName) ?: 'document.'.$extension;
                    $originalName = mb_substr($originalName, 0, 255);
                    $filename = Str::uuid().'.'.$extension;
                    $path = $file->storeAs(
                        "faculty-documents/{$faculty->id}/{$type->id}",
                        $filename,
                        'local',
                    );
                    if ($path === false) {
                        throw new RuntimeException('The faculty document could not be stored. Check private storage permissions.');
                    }
                    $storedPaths[] = $path;

                    $uploads[] = $faculty->uploads()->create([
                        'document_type_id' => $type->id,
                        'case_id' => $caseId,
                        'file_group_id' => $replaceGroupId === 'legacy'
                            ? null
                            : ($replaceGroupId ?? (string) Str::uuid()),
                        'original_name' => $originalName,
                        'path' => $path,
                        'mime_type' => $mimeType,
                        'size' => $file->getSize(),
                        'uploaded_at' => now(),
                        'reviewed_at' => $reviewedBy === null ? null : now(),
                        'reviewed_by' => $reviewedBy,
                        ...($credential ?? []),
                    ]);
                }

                if ($reviewedBy === null) {
                    FacultySetAssignment::query()
                        ->where('faculty_id', $faculty->id)
                        ->when($caseId !== null, fn ($query) => $query->where('case_id', $caseId))
                        ->whereHas('requirements', fn ($query) => $query->where('document_type_id', $type->id))
                        ->update(['completed_notified_at' => null]);
                }

                return $uploads;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);
            throw $exception;
        }
    }
}
