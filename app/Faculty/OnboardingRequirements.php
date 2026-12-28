<?php

namespace App\Faculty;

use App\Models\FacultyDocumentSet;
use App\Models\FacultyDocumentType;

class OnboardingRequirements
{
    public const COMMON = [
        'signed-contract' => ['Signed contract', 'Download your personalized contract, sign it, and upload the signed copy.'],
        'w9' => ['Completed W-9', 'Download and complete the blank W-9, then upload it.'],
        'resume' => ['Résumé', 'Include current phone and email, Montessori credentials with dates and institutions, Montessori teaching, and adult learner teaching experience. Portfolio candidates should also include formal education or training, licenses, and professional affiliations or memberships.'],
        'montessori-credential' => ['Montessori credentials', 'Upload copies of all Montessori credentials.'],
        'pd-chart' => ['Professional development chart', 'Complete the professional development chart.'],
        'pd-verification' => ['Professional development verification', 'Upload certificates verifying the professional development on your chart.'],
    ];

    public const STANDARD = [
        'diploma' => ["Bachelor's degree diploma or transcript", "Upload a copy of your bachelor's degree or higher diploma or transcript."],
        'recommendation' => ['Faculty recommendations', 'Invite at least two recommenders.'],
    ];

    public const PORTFOLIO = [
        'essay-philosophy' => ['Educational philosophy', 'Present your personal philosophy of education.'],
        'essay-experience' => ['Professional experience and skills', 'Describe how your skills, teaching and life experiences will contribute to your work in our teacher education program and your own professional growth.'],
        'essay-summary' => ['Summary', 'Present a personal statement on how your professional experiences, career goals, and beliefs in Montessori education will inspire future Montessori teachers.'],
        'portfolio-education' => ['Other education and qualifications', 'Upload applicable certificates, licenses, and college course transcripts.'],
        'portfolio-awards' => ['Awards and honors', 'Upload evidence of awards or honors, if applicable.'],
        'letter-peer' => ['Montessori peer support letter', 'Invite a professional Montessori peer.'],
        'letter-learner' => ['Adult learner support letter', 'Invite an adult learner, such as a mentee or parent education participant.'],
        'letter-choice' => ['Support letter from an individual of your choice', 'Invite an individual of your choice.'],
    ];

    /** @return array{FacultyDocumentSet, array<int, FacultyDocumentType>} */
    public function prepare(string $pathway, int $reminderDays): array
    {
        $definitions = self::COMMON + ($pathway === 'portfolio' ? self::PORTFOLIO : self::STANDARD);
        $types = [];
        foreach ($definitions as $key => [$name, $instructions]) {
            $thirdParty = $key === 'recommendation' || str_starts_with($key, 'letter-');
            $types[] = FacultyDocumentType::firstOrCreate(['onboarding_key' => $key], [
                'name' => 'Faculty onboarding: '.$name, 'instructions' => $instructions,
                'third_party' => $thirdParty, 'staff_provided' => false,
                'third_party_count' => $key === 'recommendation' ? 2 : 1,
                'third_party_reminder_days' => $reminderDays,
                'third_party_method' => str_starts_with($key, 'letter-') ? 'letter' : ($thirdParty ? 'recommendation' : 'upload'),
            ]);
        }
        $set = FacultyDocumentSet::firstOrCreate(['name' => 'Faculty onboarding: '.ucfirst($pathway)], [
            'description' => 'Faculty onboarding requirements.', 'reminder_frequency' => 1,
        ]);
        $set->documentTypes()->syncWithoutDetaching(array_map(fn ($type) => $type->id, $types));

        return [$set, $types];
    }
}
