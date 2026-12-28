<?php

namespace Tests\Feature;

use App\Billing\RecordVersion;
use App\Models\Program;
use App\Models\Student;
use App\Models\StudentEducationField;
use App\Models\StudentPracticumVisit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EducationWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private Student $student;

    private Program $program;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['access_level' => 'education']));
        $this->withCredentials()->withCookie(config('session.cookie'), str_repeat('e', 40));
        $this->program = new Program;
        $this->program->forceFill(['program' => 'Early Childhood Certification'])->save();
        $this->student = new Student;
        $this->student->forceFill([
            'first_name' => 'Avery', 'last_name' => 'Learner', 'preferred_name' => 'Avery',
            'stid' => 'ST-204', 'emailaddr' => 'avery@example.test', 'cohort' => 'Fall 2026',
            'program_id' => $this->program->id, 'flag' => 10,
        ])->save();
    }

    public function test_browse_and_edit_are_available_without_student_creation_or_billing_navigation(): void
    {
        $this->get('/')->assertOk()->assertSee('Education Workspace');
        $this->get('/education')->assertOk()->assertSee('Avery')->assertSee('Account flagged')
            ->assertSee('Early Childhood Certification')
            ->assertSee('<td>'.$this->student->id.'</td>', false)
            ->assertSee('href="'.route('education.edit', $this->student).'"', false)
            ->assertDontSee('Create an AL')->assertDontSee('Email Templates')
            ->assertSee('id="records-search-fields"', false);
        $this->get('/education?'.http_build_query(['filters' => [
            ['field' => 'id', 'match' => 'exact', 'value' => (string) $this->student->id],
        ]]))->assertOk()->assertSee('Avery');
        $this->get('/education?'.http_build_query(['filters' => [
            ['field' => 'cohort', 'match' => 'contains', 'value' => '2026'],
            ['field' => 'program_id', 'match' => 'exact', 'value' => (string) $this->program->id],
        ]]))->assertOk()->assertSee('Avery');
        $this->get('/education?'.http_build_query(['filters' => [
            ['field' => 'first_name', 'match' => 'exact', 'value' => 'No match'],
        ]]))->assertOk()->assertSee('No matching student records.');
        $this->get('/education/'.$this->student->id.'/edit')->assertOk()
            ->assertSeeInOrder(['Adult Learner Profile', 'Enrollment Information', 'CGMS Support Team', 'Practicum Information'])
            ->assertSee('<span>'.$this->student->id.'</span>', false)
            ->assertSee('Enrollment Agreement Received')
            ->assertSee('Account Flag')
            ->assertSee('read only')
            ->assertSee('Supervising Teacher Contact Info')
            ->assertSee('Add age row');
    }

    public function test_education_browse_hides_archived_students_by_default(): void
    {
        $active = new Student;
        $active->forceFill(['first_name' => 'Not Archived', 'archived' => false])->save();
        $archived = new Student;
        $archived->forceFill(['first_name' => 'Archived Student', 'archived' => true])->save();

        $response = $this->get('/education')->assertOk()->assertSee('Avery')->assertSee('Not Archived')
            ->assertDontSee('Archived Student');
        $this->assertSame(
            [$this->student->id, $active->id],
            $response->viewData('students')->pluck('id')->sort()->values()->all(),
        );
        $this->get('/education?'.http_build_query(['filters' => [
            ['field' => 'first_name', 'match' => 'exact', 'value' => 'Archived Student'],
        ]]))->assertOk()->assertSee('No matching student records.');
    }

    public function test_education_form_updates_only_permitted_student_education_and_repeating_fields(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'staff']));
        $page = $this->get('/education/'.$this->student->id.'/edit')->assertOk();
        $token = $page->viewData('editLock')['token'];
        $this->withHeader('X-Student-Lock', $token);
        $values = [
            'version' => RecordVersion::of($this->student),
            'first_name' => 'Avery',
            'last_name' => 'Learner',
            'preferred_name' => 'Ari',
            'emailaddr' => 'ari@example.test',
            'phone' => '555-0101',
            'streetaddress' => '10 Main Street',
            'address_line_2' => 'Unit 4',
            'city' => 'Portland',
            'zipcode' => '97201',
            'state' => 'Oregon',
            'country' => 'United States',
            'timezone' => 'America/Los_Angeles',
            'preferred_lang' => 'English',
            'previous_mont_exp' => 'Attended as a child.',
            'pronouns' => 'they/them',
            'highest_level_education' => "Bachelor's degree",
            'program_id' => $this->program->id,
            'cohort' => 'Fall 2026',
            'start_date' => '2026-09-01',
            'graddate' => '2028-06-01',
            'actualdategrad' => null,
            'sponsorschool' => 'Montessori Sponsor',
            'sponsor_contact' => 'Taylor Head',
            'sponsor_email' => 'head@example.test',
            'enrollment_agreement_received' => '1',
            'ig_name' => 'Jordan Guide',
            'pa_name' => 'Casey Advisor',
            'field_consultant' => 'Riley Consultant',
            'extension_instructional_guide' => 'Morgan Extension Guide',
            'cgms_coach' => 'Quinn Coach',
            'history_of_support_team_changes' => 'Guide changed in October.',
            'practicum_packet_received' => '1',
            'practicum_start_date' => '2027-01-15',
            'anticipated_practicum_completion_date' => '2027-12-15',
            'actual_practicum_completion_date' => null,
            'practicum_type' => 'Other',
            'practicum_type_other' => 'Community placement',
            'school' => 'Practice School',
            'practicum_address' => '22 School Road',
            'practicum_hos_phone' => '555-0102',
            'practicum_hos_email' => 'hos@example.test',
            'practicum_teacher_name' => 'Sam Teacher',
            'practicum_teacher_contact' => 'teacher@example.test',
            'supervising_teacher_credentials' => 'Montessori credential',
            'classroom_age_range' => '3-6',
            'weekly_practicum_hours' => '12-15',
            'alternative_practicum' => '1',
            'practicum_site_change_history' => 'No changes.',
            'age_counts' => [
                ['age' => '3-4', 'children_count' => '7'],
                ['age' => '5-6', 'children_count' => '9'],
            ],
        ];
        $this->patch('/education/'.$this->student->id, $values)->assertRedirect('/education/'.$this->student->id.'/edit');
        $student = $this->student->fresh();
        $this->assertSame('Ari', $student->preferred_name);
        $this->assertSame("Bachelor's degree", $student->educationFields->highest_level_education);
        $this->assertTrue($student->educationFields->enrollment_agreement_received);
        $this->assertSame('Community placement', $student->educationFields->practicum_type_other);
        $this->assertSame(['7', '9'], DB::table('student_practicum_age_counts')->where('student_id', $student->id)
            ->orderBy('sort_order')->pluck('children_count')->map(fn ($count) => (string) $count)->all());
        $this->assertSame(10, (int) $student->flag);
        $this->patchJson('/education/'.$student->id, [
            'version' => RecordVersion::of($student), 'flag' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('fields');
        $this->patchJson('/education/'.$student->id, [
            'version' => RecordVersion::of($student), 'stid' => 'ST-999',
        ])->assertUnprocessable()->assertJsonValidationErrors('fields');
        $this->assertSame(10, (int) $student->fresh()->flag);
        $this->assertSame('ST-204', $student->fresh()->stid);
    }

    public function test_education_levels_and_practicum_choices_are_validated(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'staff']));
        $education = new StudentEducationField;
        $education->forceFill(['student_id' => $this->student->id])->save();
        $page = $this->get('/education/'.$this->student->id.'/edit')->assertOk();
        $this->withHeader('X-Student-Lock', $page->viewData('editLock')['token']);
        $this->patchJson('/education/'.$this->student->id, [
            'version' => RecordVersion::of($this->student),
            'highest_level_education' => 'Not a valid level',
            'practicum_type' => 'Other',
        ])->assertUnprocessable()->assertJsonValidationErrors(['highest_level_education', 'practicum_type_other']);
    }

    public function test_education_can_view_but_not_modify_non_practicum_fields(): void
    {
        $page = $this->get('/education/'.$this->student->id.'/edit')->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($page->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertCount(1, $xpath->query('//fieldset[@disabled]//input[@name="first_name"]'));
        $this->assertCount(1, $xpath->query('//fieldset[@disabled]//select[@name="program_id"]'));
        $this->assertCount(1, $xpath->query('//fieldset[@disabled]//input[@name="pa_name"]'));
        $this->assertCount(1, $xpath->query('//fieldset[not(@disabled)]//input[@name="school"]'));
        $this->withHeader('X-Student-Lock', $page->viewData('editLock')['token']);
        foreach ([
            ['first_name' => 'Changed'],
            ['program_id' => null],
            ['field_consultant' => 'Changed'],
            ['highest_level_education' => 'Other'],
            ['school' => 'Practice site', 'first_name' => 'Changed'],
        ] as $values) {
            $this->patchJson('/education/'.$this->student->id, [
                'version' => RecordVersion::of($this->student), ...$values,
            ])->assertForbidden();
        }
        $this->assertSame('Avery', $this->student->fresh()->first_name);
        $this->assertNull($this->student->fresh()->school);
        $this->assertDatabaseMissing('student_education_fields', ['student_id' => $this->student->id]);
    }

    public function test_education_can_edit_practicum_and_partial_updates_preserve_age_rows(): void
    {
        $page = $this->get('/education/'.$this->student->id.'/edit')->assertOk();
        $this->withHeader('X-Student-Lock', $page->viewData('editLock')['token']);
        $url = '/education/'.$this->student->id;
        $this->patch($url, [
            'version' => RecordVersion::of($this->student), 'school' => 'Practice site',
            'practicum_type' => 'Other', 'practicum_type_other' => 'Community placement',
            'age_counts' => [['age' => '3-4', 'children_count' => 7]],
        ])->assertRedirect();
        $student = $this->student->fresh();
        $this->assertSame('Practice site', $student->school);
        $this->assertSame('Community placement', $student->educationFields->practicum_type_other);
        $this->patch($url, ['version' => RecordVersion::of($student), 'practicum_address' => 'New address'])
            ->assertRedirect();
        $this->assertDatabaseHas('student_practicum_age_counts', ['student_id' => $student->id, 'age' => '3-4']);
        $this->patch($url, ['version' => RecordVersion::of($student->fresh()), 'age_counts_present' => '1'])
            ->assertRedirect();
        $this->assertDatabaseMissing('student_practicum_age_counts', ['student_id' => $student->id]);
    }

    public function test_visit_summary_counts_complete_and_in_progress_visits(): void
    {
        $complete = new StudentPracticumVisit;
        $complete->forceFill(['student_id' => $this->student->id, ...$this->completeVisitValues()])->save();
        $partial = new StudentPracticumVisit;
        $partial->forceFill([
            'student_id' => $this->student->id,
            'assigned_field_consultant' => 'Taylor Consultant',
            'anticipated_visit_date' => '2027-01-15',
        ])->save();

        $this->get('/education/'.$this->student->id.'/edit')->assertOk()
            ->assertSee('<strong>1</strong> (at least 3 expected)', false)
            ->assertSee('In progress: <strong>1</strong>', false)
            ->assertSee('data-existing-practicum-visit', false);
    }

    public function test_new_visit_requires_every_field_and_complete_visits_count_after_creation(): void
    {
        $page = $this->get('/education/'.$this->student->id.'/edit')->assertOk();
        $this->withHeader('X-Student-Lock', $page->viewData('editLock')['token']);
        $url = route('education.practicum-visits.store', $this->student);
        $this->postJson($url, ['visit' => ['new' => ['assigned_field_consultant' => 'Taylor Consultant']]])
            ->assertUnprocessable()->assertJsonValidationErrors([
                'visit.new.anticipated_visit_date', 'visit.new.confirmed_visit_date',
                'visit.new.actual_visit_date', 'visit.new.visit_format',
                'visit.new.evaluation_report_received', 'visit.new.fc_stipend_form_received',
            ]);
        $this->assertDatabaseCount('student_practicum_visits', 0);

        $this->post($url, ['visit' => ['new' => $this->completeVisitValues()]])
            ->assertRedirect('/education/'.$this->student->id.'/edit');
        $this->assertDatabaseCount('student_practicum_visits', 1);
        $this->get('/education/'.$this->student->id.'/edit')->assertOk()
            ->assertSee('<strong>1</strong> (at least 3 expected)', false)
            ->assertSee('In progress: <strong>0</strong>', false);
    }

    public function test_existing_visit_changes_require_confirmation_and_stale_version_protection(): void
    {
        $visit = new StudentPracticumVisit;
        $visit->forceFill(['student_id' => $this->student->id, ...$this->completeVisitValues()])->save();
        $page = $this->get('/education/'.$this->student->id.'/edit')->assertOk()
            ->assertSee('Saving changes to an existing visit requires confirmation.');
        $this->withHeader('X-Student-Lock', $page->viewData('editLock')['token']);
        $url = route('education.practicum-visits.update', [$this->student, $visit]);
        $data = ['version' => RecordVersion::of($visit), 'visit' => [(string) $visit->id => ['visit_format' => 'Virtual']]];
        $this->patchJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->patch($url, [...$data, 'confirmed' => '1'])->assertRedirect('/education/'.$this->student->id.'/edit');
        $this->assertSame('Virtual', $visit->fresh()->visit_format);
        $this->patchJson($url, [...$data, 'confirmed' => '1'])->assertUnprocessable()->assertJsonValidationErrors('version');
    }

    private function completeVisitValues(): array
    {
        return [
            'assigned_field_consultant' => 'Taylor Consultant',
            'anticipated_visit_date' => '2027-01-10',
            'confirmed_visit_date' => '2027-01-12',
            'actual_visit_date' => '2027-01-15',
            'visit_format' => 'In-Person',
            'evaluation_report_received' => '1',
            'report_shared_with_al' => '0',
            'report_shared_with_ig' => '1',
            'practicum_coordinator_review' => '0',
            'fc_stipend_form_received' => '1',
        ];
    }
}
