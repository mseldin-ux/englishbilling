<?php

namespace Tests\Feature;

use App\Billing\RecordVersion;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StudentHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_seeds_known_values_without_inventing_a_cohort_date(): void
    {
        $migration = require database_path('migrations/2026_12_16_231211_add_student_history_and_program_flags.php');
        $migration->down();
        $id = DB::table('students')->insertGetId(['cohort' => 'Original', 'access_status_code' => 3,
            'access_change_date' => '2025-03-01']);
        $migration->up();
        $this->assertDatabaseHas('student_status_history', ['student_id' => $id, 'status_code' => 3, 'event_date' => '2025-03-01']);
        $this->assertDatabaseHas('student_cohort_history', ['student_id' => $id, 'cohort' => 'Original', 'changed_on' => null]);
    }

    public function test_migration_refuses_non_boolean_associate_data(): void
    {
        $migration = require database_path('migrations/2026_12_16_231211_add_student_history_and_program_flags.php');
        $migration->down();
        DB::table('students')->insert(['associate' => 'Unexpected text']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('existing non-boolean values');
        $migration->up();
    }

    public function test_undated_cohort_history_displays_start_date_in_both_views(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'staff']));
        $student = new Student;
        $student->forceFill(['hasenrolled' => false, 'start_date' => '2024-02-01'])->save();
        DB::table('student_cohort_history')->insert([
            ['student_id' => $student->id, 'cohort' => 'Initial', 'changed_on' => null, 'recorded_at' => now()],
            ['student_id' => $student->id, 'cohort' => 'Later', 'changed_on' => '2025-03-04', 'recorded_at' => now()],
        ]);
        foreach (["/detail/{$student->id}", "/records/{$student->id}/edit"] as $url) {
            $this->get($url)->assertOk()->assertSee('Initial — 2024-02-01 (start date)')
                ->assertSee('Later — 2025-03-04');
        }
        $student->forceFill(['start_date' => null])->save();
        $this->get("/records/{$student->id}/edit")->assertOk()
            ->assertSee('Initial — Date unknown (before history tracking)');
        $this->assertDatabaseHas('student_cohort_history', ['student_id' => $student->id, 'cohort' => 'Initial', 'changed_on' => null]);
    }

    public function test_records_create_and_edit_track_status_and_cohort_changes_once_per_save(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 16));
        $this->actingAs(User::factory()->create(['access_level' => 'records']));
        $this->post('/records', ['first_name' => 'History', 'cohort' => 'A', 'access_status_code' => 3,
            'access_change_date' => '2026-01-02', 'associate' => 1, 'auditing' => 1,
            'actualdategrad' => '2026-06-01'])->assertSessionHasNoErrors();
        $student = Student::where('first_name', 'History')->firstOrFail();
        $this->assertTrue($student->associate);
        $this->assertTrue($student->auditing);
        $this->assertSame('2026-06-01', $student->actualdategrad->format('Y-m-d'));
        $this->assertDatabaseHas('student_status_history', ['student_id' => $student->id, 'status_code' => 3, 'event_date' => '2026-01-02']);
        $this->assertDatabaseHas('student_cohort_history', ['student_id' => $student->id, 'cohort' => 'A', 'changed_on' => '2026-12-16']);
        $lock = $this->postJson("/records/{$student->id}/claim")->assertOk()->json();
        $this->withCredentials()->withCookie(config('session.cookie'), app('session')->getId())
            ->withHeader('X-Student-Lock', $lock['lock']['token']);
        $url = "/records/{$student->id}";
        $this->patchJson($url, ['version' => $lock['version'], 'cohort' => 'B',
            'access_status_code' => 7, 'access_change_date' => '2026-05-01'])->assertOk();
        $this->assertDatabaseHas('student_status_history', ['student_id' => $student->id, 'status_code' => 7, 'event_date' => '2026-05-01']);
        $this->assertDatabaseHas('student_cohort_history', ['student_id' => $student->id, 'cohort' => 'B', 'changed_on' => '2026-12-16']);
        $this->patchJson($url, ['version' => RecordVersion::of($student->fresh()), 'access_change_date' => '2026-05-02'])->assertOk();
        $this->assertDatabaseHas('student_status_history', ['student_id' => $student->id, 'status_code' => 7, 'event_date' => '2026-05-02']);
        $this->patchJson($url, ['version' => RecordVersion::of($student->fresh()), 'access_status_code' => '7',
            'access_change_date' => '2026-05-02', 'cohort' => 'B'])->assertOk();
        $this->patchJson($url, ['version' => $lock['version'], 'cohort' => 'Stale'])->assertUnprocessable();
        $this->assertSame(3, DB::table('student_status_history')->where('student_id', $student->id)->count());
        $this->assertSame(2, DB::table('student_cohort_history')->where('student_id', $student->id)->count());
        $page = $this->get("/records/{$student->id}/edit")->assertOk()->assertSee('Status history (3)')
            ->assertSee('Cohort history (2)')->assertSee('2026-05-02')->assertSee('Actual Grad Date');
        $this->assertStringNotContainsString('Save correction', $page->getContent());
    }

    public function test_detailed_save_tracks_changes_and_returns_refreshed_history(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'staff']));
        $student = new Student;
        $student->forceFill(['hasenrolled' => false, 'cohort' => 'Previous', 'access_status_code' => 3,
            'access_change_date' => '2025-01-01'])->save();
        $this->obtainEditingLock($student);
        $response = $this->patchJson("/students/{$student->id}", ['version' => RecordVersion::of($student),
            'cohort' => 'New', 'access_status_code' => 7, 'access_change_date' => '2026-01-01'])->assertOk();
        $this->assertStringContainsString('Status history (2)', $response->json('historyHtml'));
        $this->assertDatabaseHas('student_status_history', ['student_id' => $student->id, 'status_code' => 3, 'event_date' => '2025-01-01']);
        $this->assertDatabaseHas('student_cohort_history', ['student_id' => $student->id, 'cohort' => 'Previous', 'changed_on' => null]);
        $this->assertSame(2, DB::table('student_cohort_history')->where('student_id', $student->id)->count());
    }

    public function test_only_senior_staff_can_correct_history_and_current_status_is_unchanged(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'staff']));
        $student = new Student;
        $student->forceFill(['access_status_code' => 3, 'access_change_date' => '2025-01-01'])->save();
        $event = DB::table('student_status_history')->insertGetId(['student_id' => $student->id,
            'status_code' => 3, 'event_date' => '2025-01-01', 'recorded_at' => now()]);
        $this->obtainEditingLock($student);
        $url = "/records/{$student->id}/status-history/{$event}";
        $this->patch($url, ['status_code' => 7, 'event_date' => '2025-02-01', 'revision' => 0])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('student_status_history', ['id' => $event, 'status_code' => 7, 'revision' => 1]);
        $this->assertSame(3, $student->fresh()->access_status_code);
        $this->assertSame('2025-01-01', $student->fresh()->access_change_date->format('Y-m-d'));
        $this->delete($url, ['revision' => 0])->assertSessionHasErrors('history');
        foreach (['records', 'billing_no_reports', 'forms'] as $level) {
            $this->actingAs(User::factory()->create(['access_level' => $level]));
            $this->patch($url, ['revision' => 1])->assertForbidden();
            $this->delete($url, ['revision' => 1])->assertForbidden();
        }
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->withCookie(config('session.cookie'), str_repeat('z', 40))
            ->withHeader('X-Student-Lock', '')->patchJson($url, ['revision' => 1])->assertStatus(423);
    }

    public function test_boolean_fields_treat_null_as_no_for_brief_search(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'records']));
        DB::table('students')->insert([
            ['first_name' => 'Unknown', 'associate' => null, 'auditing' => null],
            ['first_name' => 'No', 'associate' => 0, 'auditing' => 0],
            ['first_name' => 'Yes', 'associate' => 1, 'auditing' => 1],
        ]);
        foreach (['associate', 'auditing'] as $field) {
            $url = '/records?'.http_build_query(['filters' => [['field' => $field, 'match' => 'exact', 'value' => '0']]]);
            $this->get($url)->assertOk()->assertSee('Unknown')->assertSee('No')->assertDontSee('Yes</span>', false);
        }
    }

    public function test_flags_are_nullable_checkboxes_in_both_forms(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'staff']));
        foreach (['/create', '/records/create'] as $url) {
            $page = $this->get($url)->assertOk();
            foreach (['associate', 'auditing'] as $field) {
                $this->assertStringContainsString('type="checkbox" name="'.$field.'"', $page->getContent());
            }
        }
        $this->post('/students', ['first_name' => 'Audit', 'hasenrolled' => false,
            'associate' => null, 'auditing' => true])->assertSessionHasNoErrors();
        $student = Student::where('first_name', 'Audit')->firstOrFail();
        $this->assertNull($student->associate);
        $this->assertTrue($student->auditing);
        $this->postJson('/records', ['associate' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('associate');
    }

    public function test_admin_can_delete_history_without_changing_current_status(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $student = new Student;
        $student->forceFill(['access_status_code' => 3, 'access_change_date' => '2025-01-01'])->save();
        $event = DB::table('student_status_history')->insertGetId(['student_id' => $student->id,
            'status_code' => 3, 'event_date' => '2025-01-01', 'recorded_at' => now()]);
        $this->obtainEditingLock($student);
        $this->delete("/records/{$student->id}/status-history/{$event}", ['revision' => 0])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('student_status_history', ['id' => $event]);
        $this->assertSame(3, $student->fresh()->access_status_code);
        $this->assertSame('2025-01-01', $student->fresh()->access_change_date->format('Y-m-d'));
    }
}
