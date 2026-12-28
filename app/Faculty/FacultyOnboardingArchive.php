<?php

namespace App\Faculty;

use App\Models\FacultyReferral;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

class FacultyOnboardingArchive
{
    /** @return array<string, string> */
    public function files(FacultyReferral $referral): array
    {
        return $this->snapshot($referral)[0];
    }

    private function snapshot(FacultyReferral $referral): array
    {
        $referral->load('documentCase.faculty', 'attachments');
        $progress = DocumentProgress::for($referral->documentCase->faculty->fresh(), $referral->case_id);
        if (! $progress['all_reviewed']) {
            throw new RuntimeException('All required materials must be received and reviewed.');
        }
        $files = [];
        $paths = [];
        $credentialDetails = [];
        $add = function (?string $path, string $name) use (&$files, &$paths) {
            if ($path === null || ! Storage::disk('local')->exists($path)) {
                throw new RuntimeException('A required onboarding file is missing from private storage.');
            }
            if (! isset($paths[$path])) {
                $files[$name] = Storage::disk('local')->path($path);
                $paths[$path] = $name;
            }

            return $paths[$path];
        };
        $add($referral->contract_path, 'referral/personalized-contract.'.pathinfo($referral->contract_path ?? '', PATHINFO_EXTENSION));
        foreach ($referral->attachments as $attachment) {
            $add($attachment->path, 'referral/'.$attachment->id.'-'.$this->safeName($attachment->original_name));
        }
        foreach ($progress['assignments'] as $assignment) {
            foreach ($assignment['documents'] as $document) {
                $directory = 'documents/'.$document['type']->id.'-'.(Str::slug($document['type']->name) ?: 'document');
                foreach ($document['uploads'] as $upload) {
                    $name = $add($upload->path, $directory.'/'.$upload->id.'-'.$this->safeName($upload->original_name));
                    if ($document['type']->onboarding_key === 'montessori-credential') {
                        $credentialDetails[$upload->id] = [
                            'file' => $name,
                            'level' => $upload->credential_level,
                            'affiliation' => $upload->credential_affiliation,
                            'program' => $upload->credential_program,
                        ];
                    }
                }
            }
        }

        return [$files, $credentialDetails];
    }

    public function create(FacultyReferral $referral): string
    {
        [$files, $credentialDetails] = $this->snapshot($referral);
        $path = tempnam(sys_get_temp_dir(), 'faculty-onboarding-');
        if ($path === false) {
            throw new RuntimeException('Unable to allocate the onboarding archive.');
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            unlink($path);
            throw new RuntimeException('Unable to create the onboarding archive.');
        }
        $open = true;
        try {
            foreach ($files as $name => $source) {
                if (! $zip->addFile($source, $name)) {
                    throw new RuntimeException('An onboarding document could not be added to the archive.');
                }
                if ($credentialDetails !== [] && ! $zip->addFromString(
                    'credential-details.json',
                    json_encode(array_values($credentialDetails), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                )) {
                    throw new RuntimeException('Credential details could not be added to the archive.');
                }
            }
            $closed = $zip->close();
            $open = false;
            if (! $closed) {
                throw new RuntimeException('The onboarding archive could not be saved.');
            }
        } catch (\Throwable $exception) {
            if ($open) {
                $zip->close();
            }
            if (is_file($path)) {
                unlink($path);
            }
            throw $exception;
        }

        return $path;
    }

    private function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name);

        return trim($name, '.-') ?: 'document';
    }
}
