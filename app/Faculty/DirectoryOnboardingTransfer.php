<?php

namespace App\Faculty;

use App\Models\Faculty;
use App\Models\FacultyOnboardingForm;
use App\Models\FacultyReferral;

class DirectoryOnboardingTransfer
{
    public function __construct(private DirectoryIntake $intake) {}

    public function transfer(FacultyReferral $referral, Faculty $faculty): void
    {
        $person = [
            'name' => $faculty->displayName(), 'status' => 'active', 'personal_email' => $faculty->email,
            'phone' => $referral->phone, 'other_contact' => $referral->other_contact,
            'position' => $referral->position, 'has_degree' => $referral->has_degree,
            'onboarding_level' => $referral->level, 'onboarding_pathway' => $referral->pathway,
            'onboarding_approved_at' => $referral->approved_at?->toDateTimeString(),
        ];
        $details = [];
        $progress = DocumentProgress::for($faculty->fresh(), $referral->case_id);
        foreach ($progress['assignments'] as $assignment) {
            foreach ($assignment['documents'] as $document) {
                if ($document['type']->onboarding_key !== 'montessori-credential') {
                    continue;
                }
                foreach ($document['uploads'] as $upload) {
                    if ($upload->credential_level !== null || $upload->credential_affiliation !== null || $upload->credential_program !== null) {
                        $details[] = ['kind' => 'credential', 'name' => $upload->credential_level,
                            'affiliation' => $upload->credential_affiliation, 'program' => $upload->credential_program];
                    }
                }
            }
        }
        $forms = FacultyOnboardingForm::where('case_id', $referral->case_id)->get()->keyBy('document_type_id');
        foreach ($progress['assignments'] as $assignment) {
            foreach ($assignment['documents'] as $document) {
                $key = $document['type']->onboarding_key;
                $data = $forms->get($document['type']->id)?->data ?? [];
                if (in_array($key, ['essay-philosophy', 'essay-experience', 'essay-summary'], true) && isset($data['essay'])) {
                    $person[str_replace('-', '_', $key)] = $data['essay'];
                } elseif ($key === 'pd-chart') {
                    foreach ($data['entries'] ?? [] as $entry) {
                        $details[] = ['kind' => 'professional_development', 'name' => $entry['description'] ?? null,
                            'activity' => $entry['activity'] ?? null, 'hours' => $entry['hours'] ?? null,
                            ...DirectoryDates::parse($entry['date'] ?? null)];
                    }
                }
            }
        }
        $this->intake->receive('onboarding:'.$referral->case_id, 'Approved onboarding '.$referral->id,
            ['person' => $person, 'details' => $details]);
    }
}
