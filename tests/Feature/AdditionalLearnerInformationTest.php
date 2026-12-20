<?php

namespace Tests\Feature;

use App\Billing\RecordVersion;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdditionalLearnerInformationTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_defaults_pronouns_without_changing_existing_unknown_values(): void
    {
        $this->actingAs(User::factory()->create());
        $existing = new Student;
        $existing->forceFill(['first_name' => 'Existing'])->save();
        $this->get('/create')->assertOk()->assertSee('<option value="she/her" selected>', false);
        $this->post('/students', ['first_name' => 'Billing', 'hasenrolled' => false])->assertSessionHasNoErrors();
        $this->assertSame('she/her', Student::where('first_name', 'Billing')->firstOrFail()->pronouns);
        $this->post('/students', ['first_name' => 'Unspecified', 'hasenrolled' => false, 'pronouns' => null])->assertSessionHasNoErrors();
        $this->assertNull(Student::where('first_name', 'Unspecified')->firstOrFail()->pronouns);
        $this->actingAs(User::factory()->create(['access_level' => 'records']));
        $this->get('/records/create')->assertOk()->assertSee('<option value="she/her" selected>', false);
        $this->post('/records', ['first_name' => 'Records'])->assertRedirect();
        $this->assertSame('she/her', Student::where('first_name', 'Records')->firstOrFail()->pronouns);
        $this->assertNull($existing->fresh()->pronouns);
    }

    public function test_optional_learner_fields_are_available_on_both_forms_and_validated(): void
    {
        $fields = [
            'preferred_name' => 'Rae',
            'preferred_lang' => 'English',
            'timezone' => 'America/New_York',
            'previous_mont_exp' => 'Attended a Montessori school as a child.',
        ];
        $this->actingAs(User::factory()->create());
        $this->post('/students', ['first_name' => 'Detailed', 'hasenrolled' => false, ...$fields])->assertSessionHasNoErrors();
        $student = Student::where('first_name', 'Detailed')->firstOrFail();
        foreach ($fields as $field => $value) {
            $this->assertSame($value, $student->getAttribute($field));
        }
        $this->obtainEditingLock($student);
        $page = $this->get('/detail/'.$student->id)->assertOk()
            ->assertSeeInOrder(['Additional student records information (Access)', 'Preferred Name',
                'Preferred Language', 'Time Zone', 'Previous Montessori Experience'])
            ->assertSee('<option value="America/New_York" selected>', false);
        $this->withHeader('X-Student-Lock', $page->viewData('editLock')['token']);
        $this->patchJson('/students/'.$student->id, ['version' => RecordVersion::of($student->fresh()),
            'preferred_name' => 'Rae A.', 'timezone' => 'America/Los_Angeles'])->assertOk();
        $student->refresh();
        $this->assertSame('Rae A.', $student->preferred_name);
        $this->assertSame('America/Los_Angeles', $student->timezone);
        $this->patchJson('/students/'.$student->id, ['version' => RecordVersion::of($student),
            'timezone' => 'Not/A_Timezone'])->assertUnprocessable()->assertJsonValidationErrors('timezone');
        $this->assertSame('America/Los_Angeles', $student->fresh()->timezone);

        $this->actingAs(User::factory()->create(['access_level' => 'records']))
            ->withCookie(config('session.cookie'), str_repeat('c', 40));
        $this->get('/records/create')->assertOk()->assertSeeInOrder([
            'Preferred Name', 'Preferred Language', 'Time Zone', 'Previous Montessori Experience',
        ])->assertSee('value="America/New_York"', false);
        $this->post('/records', ['first_name' => 'Brief', ...$fields])->assertSessionHasNoErrors();
        $brief = Student::where('first_name', 'Brief')->firstOrFail();
        foreach ($fields as $field => $value) {
            $this->assertSame($value, $brief->getAttribute($field));
        }
        $this->get('/records/'.$brief->id.'/edit')->assertOk()
            ->assertSee('Rae')->assertSee('America/New_York');
    }

    public function test_educational_leader_fields_have_separate_student_and_repeating_age_tables(): void
    {
        $student = new Student;
        $student->forceFill(['first_name' => 'Educational'])->save();
        DB::table('student_education_fields')->insert([
            'student_id' => $student->id,
            'cgms_coach' => 'Coach',
            'practicum_packet_received' => true,
            'practicum_start_date' => '2026-09-01',
            'practicum_type' => 'Self-Directed',
        ]);
        DB::table('student_practicum_age_counts')->insert([
            'student_id' => $student->id, 'age' => '3-6', 'children_count' => 12, 'sort_order' => 0,
        ]);

        $student->load('educationFields', 'practicumAgeCounts');
        $this->assertSame('Coach', $student->educationFields->cgms_coach);
        $this->assertTrue($student->educationFields->practicum_packet_received);
        $this->assertSame('2026-09-01', $student->educationFields->practicum_start_date->format('Y-m-d'));
        $this->assertSame('3-6', $student->practicumAgeCounts->sole()->age);
        $this->assertSame(12, $student->practicumAgeCounts->sole()->children_count);
    }

    public function test_details_and_brief_fields_edit_existing_and_new_values_with_validation(): void
    {
        $this->actingAs(User::factory()->create());
        $student = new Student;
        $student->forceFill(['first_name' => 'Example', 'hasenrolled' => false, 'birth_date' => '1990-01-02',
            'comp_college' => true, 'self_directed' => true])->save();
        $this->obtainEditingLock($student);
        $page = $this->get('/detail/'.$student->id)->assertOk()
            ->assertSeeInOrder(['Gender', 'Pronouns', 'Group name', 'IG name', 'PA name',
                'Sponsor and notes', 'Type of school', 'Practicum Internship Info', 'Self Directed',
                'Alternative practicum', 'Coaching', 'Additional student records information (Access)',
                'Birthday', 'College degree', 'EC Overview']);
        $html = $page->getContent();
        $this->assertSame(1, substr_count($html, 'id="student-field-self_directed"'));
        $this->assertStringContainsString('type="checkbox" name="comp_college"', $html);
        $this->withHeader('X-Student-Lock', $page->viewData('editLock')['token']);
        $values = ['birth_date' => '1990-01-02', 'comp_college' => false, 'self_directed' => true,
            'ec_overview' => true, 'pronouns' => 'they/them', 'ig_name' => 'Guide',
            'pa_name' => 'Advisor', 'school_type' => 'charter', 'alternative_practicum' => true, 'coaching' => false];
        $this->patchJson('/students/'.$student->id, ['version' => RecordVersion::of($student->fresh()), ...$values])->assertOk();
        $fresh = $student->fresh();
        $this->assertSame('1990-01-02', $fresh->birth_date->format('Y-m-d'));
        $this->assertFalse($fresh->comp_college);
        $this->assertTrue($fresh->self_directed);
        $this->assertTrue($fresh->ec_overview);
        $this->assertTrue($fresh->alternative_practicum);
        $this->assertFalse($fresh->coaching);
        $this->assertSame('they/them', $fresh->pronouns);
        $this->patchJson('/students/'.$student->id, ['version' => RecordVersion::of($fresh),
            'school_type' => 'other', 'pronouns' => 'invalid'])->assertUnprocessable()
            ->assertJsonValidationErrors(['school_type', 'pronouns']);
        $this->assertSame('charter', $student->fresh()->school_type);

        $this->actingAs(User::factory()->create(['access_level' => 'records']))
            ->withCookie(config('session.cookie'), str_repeat('b', 40))->withHeader('X-Student-Lock', '');
        $this->get('/records')->assertOk()->assertSeeInOrder(['Gender', 'Pronouns', 'Group name', 'IG name', 'PA name', 'Type of school']);
        $this->postJson('/records/'.$student->id.'/claim')->assertOk()->assertJsonPath('lock.owned', false);
    }

    public function test_searches_in_both_workspaces_distinguish_no_from_unspecified(): void
    {
        $this->actingAs(User::factory()->create());
        foreach ([
            ['id' => 101, 'first_name' => 'Alpha', 'hasenrolled' => true, 'comp_college' => true,
                'self_directed' => false, 'sponsored' => true, 'ig_name' => 'Morgan Guide', 'pa_name' => 'Lee Advisor', 'school_type' => 'private'],
            ['id' => 102, 'first_name' => 'Beta', 'hasenrolled' => true, 'comp_college' => false,
                'self_directed' => true, 'sponsored' => false, 'ig_name' => 'Another', 'pa_name' => 'Another', 'school_type' => 'public'],
            ['id' => 103, 'first_name' => 'Gamma', 'hasenrolled' => true, 'comp_college' => null,
                'self_directed' => null, 'sponsored' => null, 'ig_name' => null, 'pa_name' => null, 'school_type' => null],
        ] as $values) {
            DB::table('students')->insert($values);
        }
        foreach ([
            ['comp_college', '1', 'Alpha'], ['comp_college', '0', 'Beta'], ['comp_college', 'unknown', 'Gamma'],
            ['self_directed', '1', 'Beta'], ['self_directed', '0', 'Alpha'], ['self_directed', 'unknown', 'Gamma'],
            ['sponsored', '1', 'Alpha'], ['sponsored', 'unknown', 'Gamma'],
            ['ig_name', 'morgan', 'Alpha'], ['pa_name', 'advisor', 'Alpha'],
            ['school_type', 'private', 'Alpha'], ['school_type', 'unknown', 'Gamma'],
        ] as [$field, $value, $expected]) {
            $browse = $this->get('/browse?'.http_build_query([$field => $value]))->assertOk()->viewData('students');
            $this->assertSame([$expected], $browse->pluck('first_name')->all(), "Browse $field=$value");
            $match = in_array($field, ['ig_name', 'pa_name'], true) ? 'contains' : ($value === 'unknown' ? 'blank' : 'exact');
            $query = http_build_query(['filters' => [['field' => $field, 'match' => $match, 'value' => $value === 'unknown' ? null : $value]]]);
            $records = $this->get('/records?'.$query)->assertOk()->viewData('students');
            $this->assertSame([$expected], $records->pluck('first_name')->all(), "Records $field=$value");
        }
        $browse = $this->get('/browse?sponsored=0')->assertOk()->viewData('students');
        $this->assertSame(['Beta', 'Gamma'], $browse->pluck('first_name')->all());
        $this->get('/records?field=sponsored&match=exact&value=0')->assertOk()->assertSee('Beta')->assertDontSee('Gamma');
        $this->getJson('/browse?school_type=invalid')->assertUnprocessable();
        $this->getJson('/records?field=school_type&match=exact&value=invalid')->assertUnprocessable();
    }

    public function test_browse_sponsorship_selector_includes_unspecified_in_no_and_preserves_legacy_searches(): void
    {
        $this->actingAs(User::factory()->create());
        foreach ([
            ['first_name' => 'Sponsored', 'hasenrolled' => true, 'sponsored' => true],
            ['first_name' => 'Not Sponsored', 'hasenrolled' => true, 'sponsored' => false],
            ['first_name' => 'Unknown', 'hasenrolled' => true, 'sponsored' => null],
            ['first_name' => 'Not Enrolled', 'hasenrolled' => false, 'sponsored' => null],
            ['first_name' => 'Archived', 'hasenrolled' => true, 'sponsored' => null, 'archived' => true],
        ] as $values) {
            DB::table('students')->insert($values);
        }
        $response = $this->get('/browse?sponsored=0')->assertOk()
            ->assertSee('<option value="0" selected>No</option>', false)->assertDontSee('value="spon"', false);
        $this->assertSame(['Not Sponsored', 'Unknown'], $response->viewData('students')->pluck('first_name')->all());
        $this->assertSame(['Not Sponsored', 'Unknown'], $this->get('/browse?page=1')->assertOk()
            ->viewData('students')->pluck('first_name')->all());
        $response = $this->get('/browse?statuses[]=spon')->assertOk()
            ->assertSee('<option value="1" selected>Yes</option>', false)
            ->assertDontSee('A previous Sponsored checkbox filter is also active');
        $this->assertSame(['Sponsored'], $response->viewData('students')->pluck('first_name')->all());
        $response = $this->get('/browse?statuses[]=spon&sponsored=0')->assertOk()
            ->assertSee('A previous Sponsored checkbox filter is also active');
        $this->assertSame(0, $response->viewData('students')->total());
        $response = $this->get('/browse?sponsored=')->assertOk()
            ->assertSee('<option value="" selected>Any</option>', false);
        $this->assertSame(['Sponsored', 'Not Sponsored', 'Unknown'], $response->viewData('students')->pluck('first_name')->all());
        $response = $this->get('/browse?sponsored=unknown')->assertOk()
            ->assertSee('Not specified (previous search)');
        $this->assertSame(['Unknown'], $response->viewData('students')->pluck('first_name')->all());
    }
}
