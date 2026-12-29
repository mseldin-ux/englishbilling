<?php

namespace Tests\Feature;

use App\Faculty\DirectoryDates;
use App\Faculty\DirectoryIntake;
use App\Faculty\DirectorySnapshot;
use App\Faculty\DirectoryWorkbookImport;
use App\Models\FacultyDirectory;
use App\Models\FacultyDirectorySource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class FacultyDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_abbreviated_chart_ranges_preserve_start_and_end_years(): void
    {
        $this->assertSame('1997', DirectoryDates::parse('1984-97')['end_date']);
        $this->assertSame('2007', DirectoryDates::parse("2000-\n 07")['end_date']);
        $this->assertSame('2024-06', DirectoryDates::parse('2024-06')['start_date']);
        $this->assertTrue(DirectoryDates::parse('2012 - P')['ongoing']);
    }

    public function test_all_staff_levels_can_use_the_directory_and_guests_cannot(): void
    {
        $this->get(route('faculty-directory.index'))->assertRedirect(route('login'));
        $users = collect(array_keys(User::LEVELS))->map(fn ($level) => User::factory()->create(['access_level' => $level]));
        $users->push(User::factory()->create(['is_admin' => true]));
        $names = ['Ana Apple', 'Boris Baker', 'Cora Crane', 'Devon Davis', 'Eden Evans', 'Finn Foster'];
        foreach ($users as $index => $user) {
            $this->actingAs($user)->get(route('faculty-directory.index'))->assertOk()->assertSee('Faculty Directory');
            $this->actingAs($user)->get(route('faculty-directory.create'))->assertOk()->assertSee('Programs currently working in');
            $this->post(route('faculty-directory.store'), ['name' => $names[$index], 'status' => 'active'])
                ->assertSessionHasNoErrors();
            $person = FacultyDirectory::where('name', $names[$index])->firstOrFail();
            $this->put(route('faculty-directory.update', $person), ['name' => 'Updated '.$user->id, 'version' => 1])
                ->assertSessionHasNoErrors();
            $this->delete(route('faculty-directory.destroy', $person), ['version' => 2])->assertRedirect();
            $this->post(route('faculty-directory.restore', $person->id))->assertRedirect();
            $this->assertSame('Updated '.$user->id, $person->fresh()->name);
        }
    }

    public function test_directory_crud_search_conflicts_and_reversible_deletion(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'forms']));
        $data = ['name' => 'Taylor Example', 'status' => 'active', 'personal_email' => 'taylor@example.test',
            'programs' => ['ec', 'sec'], 'roles' => ['oi'], 'phone' => '555-1234'];
        $this->post(route('faculty-directory.store'), $data)->assertSessionHasNoErrors();
        $person = FacultyDirectory::firstOrFail();
        $this->assertTrue($person->program_ec);
        $this->assertTrue($person->program_sec);
        $this->assertTrue($person->role_oi);
        $this->get(route('faculty-directory.index', ['search' => 'taylor@example', 'program' => 'sec', 'role' => 'oi']))
            ->assertOk()->assertSee('Taylor Example');
        $this->get(route('faculty-directory.edit', $person))->assertOk()->assertSee('School Leadership');
        $this->post(route('faculty-directory.store'), $data)->assertSessionHasErrors('name');

        $this->put(route('faculty-directory.update', $person), $data + ['version' => 1])->assertSessionHasNoErrors();
        $this->put(route('faculty-directory.update', $person), $data + ['version' => 1])->assertSessionHasErrors('version');
        $this->delete(route('faculty-directory.destroy', $person), ['version' => 2])->assertRedirect();
        $this->assertSoftDeleted('faculty_directory', ['id' => $person->id]);
        $this->get(route('faculty-directory.index', ['status' => 'deleted']))->assertSee('Taylor Example');
        $this->post(route('faculty-directory.restore', $person->id))->assertRedirect();
        $this->assertNull($person->fresh()->deleted_at);
    }

    public function test_directory_details_support_partial_dates_and_reversible_deletion(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'education']));
        $person = FacultyDirectory::create(['name' => 'Example Candidate', 'status' => 'active']);
        $data = ['version' => 1, 'kind' => 'credential', 'name' => 'EC', 'institution' => 'Example Institute',
            'start_date' => '1994', 'end_date' => '1997-06'];
        $this->post(route('faculty-directory.details.store', $person), $data)->assertSessionHasNoErrors();
        $detail = $person->details()->firstOrFail();
        $this->assertSame('1994', $detail->start_date);
        $this->assertSame('1997-06', $detail->end_date);
        $this->post(route('faculty-directory.details.store', $person), [...$data, 'version' => 2, 'start_date' => '2024-02-31'])
            ->assertSessionHasErrors('start_date');
        $this->post(route('faculty-directory.details.store', $person), [...$data, 'version' => 2, 'start_date' => '2024', 'end_date' => '2023'])
            ->assertSessionHasErrors('end_date');
        $this->delete(route('faculty-directory.details.destroy', [$person, $detail]), ['version' => 2])->assertRedirect();
        $this->assertSoftDeleted('faculty_directory_details', ['id' => $detail->id]);
        $this->post(route('faculty-directory.details.restore', [$person, $detail->id]), ['version' => 3])->assertRedirect();
        $this->assertNull($detail->fresh()->deleted_at);
    }

    public function test_matching_sources_are_reviewed_without_overwriting_existing_data(): void
    {
        $user = User::factory()->create(['access_level' => 'billing_no_reports']);
        $person = FacultyDirectory::create(['name' => 'Example, Taylor', 'status' => 'inactive', 'personal_email' => 'original@example.test']);
        $payload = ['person' => ['name' => 'Taylor Example', 'status' => 'active', 'personal_email' => 'new@example.test'],
            'details' => [['kind' => 'degree', 'name' => 'B.A.', 'institution' => 'Example College']]];
        $source = app(DirectoryIntake::class)->receive('test:match', 'Test source', $payload);
        $this->assertSame('pending', $source->state);
        $this->actingAs($user)->get(route('faculty-directory.review', $source))->assertOk()->assertSee('Example College');
        $this->post(route('faculty-directory.resolve', $source), ['action' => 'merge', 'directory_id' => $person->id])
            ->assertSessionHasNoErrors();
        $this->assertSame('inactive', $person->fresh()->status);
        $this->assertSame('original@example.test', $person->fresh()->personal_email);
        $this->assertSame('Example College', $person->details()->firstOrFail()->institution);
        $this->assertSame('new@example.test', $source->fresh()->payload['person']['personal_email']);
        $this->post(route('faculty-directory.resolve', $source), ['action' => 'create'])->assertSessionHasErrors('review');
    }

    public function test_exact_matches_merge_without_losing_other_review_issues(): void
    {
        $person = FacultyDirectory::create(['name' => 'Example, Taylor', 'status' => 'inactive', 'cgms_email' => 'taylor@example.test']);
        $intake = app(DirectoryIntake::class);
        $byName = $intake->receive('test:exact-name', 'Name source', [
            'person' => ['name' => 'taylor example', 'status' => 'active'],
            'details' => [['kind' => 'degree', 'name' => 'B.A.']],
        ]);
        $byEmail = $intake->receive('test:exact-email', 'Email source', [
            'person' => ['name' => 'Different Name', 'personal_email' => ' TAYLOR@example.test '],
            'details' => [['kind' => 'credential', 'name' => 'EC', 'source_date' => 'unclear']],
        ], 'Check an unrecognized date in the chart.');

        $this->assertSame(['merged' => 2, 'needs_review' => 1, 'ambiguous' => 0], $intake->mergeExactPending());
        $this->assertSame('completed', $byName->fresh()->state);
        $this->assertSame('pending', $byEmail->fresh()->state);
        $this->assertSame($person->id, $byEmail->fresh()->directory_id);
        $this->assertSame('inactive', $person->fresh()->status);
        $this->assertCount(2, $person->details);
        $this->assertSame('Different Name', $byEmail->fresh()->payload['person']['name']);
        $this->assertSame(['merged' => 0, 'needs_review' => 0, 'ambiguous' => 0], $intake->mergeExactPending());

        $user = User::factory()->create(['access_level' => 'records']);
        $this->actingAs($user)->get(route('faculty-directory.review', $byEmail))
            ->assertOk()->assertSee('Already added to the directory')->assertSee('unclear');
        $this->post(route('faculty-directory.resolve', $byEmail), ['action' => 'create'])->assertSessionHasErrors('review');
        $this->post(route('faculty-directory.resolve', $byEmail), ['action' => 'reviewed'])->assertSessionHasNoErrors();
        $this->assertSame('completed', $byEmail->fresh()->state);
        $this->assertSame($user->id, $byEmail->fresh()->resolved_by);
    }

    public function test_exact_merge_skips_multiple_deleted_and_fuzzy_matches(): void
    {
        FacultyDirectory::create(['name' => 'Jordan Example', 'personal_email' => 'jordan@example.test']);
        FacultyDirectory::create(['name' => 'Another Person', 'cgms_email' => 'jordan@example.test']);
        $deleted = FacultyDirectory::create(['name' => 'Deleted Example']);
        $deleted->delete();
        $intake = app(DirectoryIntake::class);
        $multiple = $intake->receive('test:multiple', 'Multiple', [
            'person' => ['name' => 'Jordan Example', 'personal_email' => 'jordan@example.test'], 'details' => [],
        ]);
        $trashed = $intake->receive('test:trashed', 'Deleted', [
            'person' => ['name' => 'Deleted Example'], 'details' => [],
        ]);
        $fuzzy = $intake->receive('test:fuzzy', 'Fuzzy', [
            'person' => ['name' => 'Jordan Examples'], 'details' => [],
        ], 'Possible existing faculty record.');

        $this->assertSame(['merged' => 0, 'needs_review' => 0, 'ambiguous' => 2], $intake->mergeExactPending());
        foreach ([$multiple, $trashed, $fuzzy] as $source) {
            $this->assertSame('pending', $source->fresh()->state);
            $this->assertNull($source->fresh()->directory_id);
        }
    }

    public function test_unmatched_sources_are_added_and_other_issues_remain_in_review(): void
    {
        $intake = app(DirectoryIntake::class);
        $source = $intake->receive('test:new-unmatched', 'New source', [
            'person' => ['name' => 'Morgan Person', 'status' => 'active'],
            'details' => [['kind' => 'credential', 'name' => 'EC', 'source_date' => 'unclear']],
        ], 'Check an unrecognized date in the chart.');
        $duplicate = $intake->receive('test:new-duplicate', 'Duplicate source', [
            'person' => ['name' => 'Person, Morgan'], 'details' => [],
        ], 'Check the name and role copied from the chart.');
        $missing = $intake->receive('test:missing-name', 'Missing name', [
            'person' => ['name' => null], 'details' => [],
        ], 'The directory row has no name.');

        $this->assertSame(['added' => 1, 'needs_review' => 1, 'possible_matches' => 1, 'missing_name' => 1], $intake->addUnmatchedPending());
        $person = FacultyDirectory::findOrFail($source->fresh()->directory_id);
        $this->assertSame('Morgan Person', $person->name);
        $this->assertSame('unclear', $person->details()->firstOrFail()->source_date);
        $this->assertSame('pending', $source->fresh()->state);
        $this->assertNull($duplicate->fresh()->directory_id);
        $this->assertNull($missing->fresh()->directory_id);
        $this->assertSame(['added' => 0, 'needs_review' => 0, 'possible_matches' => 1, 'missing_name' => 1], $intake->addUnmatchedPending());
        $this->actingAs(User::factory()->create(['access_level' => 'records']))
            ->get(route('faculty-directory.review', $source))->assertOk()->assertSee('Already added to the directory')->assertSee('unclear');
    }

    public function test_unmatched_import_skips_similar_names_deleted_entries_and_matching_emails(): void
    {
        FacultyDirectory::create(['name' => 'Jordan Example', 'cgms_email' => ' jordan@example.test ']);
        $deleted = FacultyDirectory::create(['name' => 'Deleted Example']);
        $deleted->delete();
        $intake = app(DirectoryIntake::class);
        $sources = [
            $intake->receive('test:similar', 'Similar', ['person' => ['name' => 'Jordan Examples'], 'details' => []], 'Check name.'),
            $intake->receive('test:deleted-person', 'Deleted', ['person' => ['name' => 'Deleted Example'], 'details' => []], 'Check name.'),
            $intake->receive('test:email-person', 'Email', ['person' => ['name' => 'Unrelated Person', 'cgms_email' => ' JORDAN@example.test '], 'details' => []], 'Check name.'),
        ];
        $this->assertSame(['added' => 0, 'needs_review' => 0, 'possible_matches' => 3, 'missing_name' => 0], $intake->addUnmatchedPending());
        foreach ($sources as $source) {
            $this->assertNull($source->fresh()->directory_id);
        }
    }

    public function test_trailing_separators_are_cleaned_and_exact_matches_merged(): void
    {
        $person = FacultyDirectory::create(['name' => 'Lewis, Traci', 'status' => 'active']);
        $cleanup = FacultyDirectory::create(['name' => 'Morgan Person -']);
        $hyphenated = FacultyDirectory::create(['name' => 'Mary-Anne Smith']);
        $intake = app(DirectoryIntake::class);
        $source = $intake->receive('test:separator', 'Chart source', [
            'person' => ['name' => 'Traci Lewis -', 'source_name_and_role' => 'Traci Lewis -'],
            'details' => [['kind' => 'degree', 'name' => 'B.A.']],
        ]);
        $otherIssue = $intake->receive('test:separator-review', 'Other issue', [
            'person' => ['name' => 'Traci Lewis -'], 'details' => [['kind' => 'credential', 'source_date' => 'unclear']],
        ], 'Check an unrecognized date in the chart.');

        $this->assertSame(['merged' => 2, 'needs_review' => 1, 'uncertain' => 0, 'cleaned_names' => 1], $intake->mergeTrailingSeparatorMatches());
        $this->assertSame('completed', $source->fresh()->state);
        $this->assertSame($person->id, $source->fresh()->directory_id);
        $this->assertSame('pending', $otherIssue->fresh()->state);
        $this->assertSame($person->id, $otherIssue->fresh()->directory_id);
        $this->assertCount(2, $person->details);
        $this->assertSame('Traci Lewis -', $source->fresh()->payload['person']['source_name_and_role']);
        $this->assertSame('Morgan Person', $cleanup->fresh()->name);
        $this->assertSame(2, $cleanup->fresh()->version);
        $this->assertSame('Mary-Anne Smith', $hyphenated->fresh()->name);
        $this->assertSame(['merged' => 0, 'needs_review' => 0, 'uncertain' => 0, 'cleaned_names' => 0], $intake->mergeTrailingSeparatorMatches());
    }

    public function test_trailing_separator_merge_leaves_ambiguous_names_and_email_conflicts_for_review(): void
    {
        FacultyDirectory::create(['name' => 'Lewis, Traci', 'personal_email' => 'traci@example.test']);
        FacultyDirectory::create(['name' => 'Another Person', 'cgms_email' => 'other@example.test']);
        $deleted = FacultyDirectory::create(['name' => 'Deleted Person']);
        $deleted->delete();
        $intake = app(DirectoryIntake::class);
        $sources = [
            $intake->receive('test:separator-fuzzy', 'Fuzzy', ['person' => ['name' => 'Tracy Lewis -'], 'details' => []], 'Check name.'),
            $intake->receive('test:separator-email', 'Email conflict', ['person' => ['name' => 'Traci Lewis -', 'personal_email' => 'other@example.test'], 'details' => []], 'Check name.'),
            $intake->receive('test:separator-deleted', 'Deleted', ['person' => ['name' => 'Deleted Person -'], 'details' => []], 'Check name.'),
        ];
        $this->assertSame(['merged' => 0, 'needs_review' => 0, 'uncertain' => 3, 'cleaned_names' => 0], $intake->mergeTrailingSeparatorMatches());
        foreach ($sources as $source) {
            $this->assertNull($source->fresh()->directory_id);
        }
    }

    public function test_directory_snapshot_preserves_data_and_maps_reviewers_by_email(): void
    {
        $reviewer = User::factory()->create(['email' => 'reviewer@example.test']);
        $person = FacultyDirectory::create(['name' => 'Example Person', 'status' => 'active', 'version' => 3]);
        $detail = $person->details()->create(['kind' => 'credential', 'name' => 'EC', 'source_date' => 'unclear']);
        $detail->delete();
        $person->delete();
        $source = FacultyDirectorySource::create([
            'source_key' => 'workbook:test:row:1', 'source_label' => 'Test source', 'state' => 'pending',
            'directory_id' => $person->id, 'reason' => 'Check a date.', 'resolved_by' => $reviewer->id,
            'payload' => ['person' => ['name' => 'Example Person'], 'details' => []],
        ]);
        $path = sys_get_temp_dir().'/faculty-directory-test-'.bin2hex(random_bytes(12)).'.json';
        try {
            $snapshot = app(DirectorySnapshot::class);
            $exported = $snapshot->export($path);
            $this->assertSame(0600, fileperms($path) & 0777);
            $this->assertSame(1, $exported['pending']);
            DB::table('faculty_directory_sources')->delete();
            DB::table('faculty_directory_details')->delete();
            DB::table('faculty_directory')->delete();
            $reviewer->delete();
            $destinationReviewer = User::factory()->create(['email' => 'REVIEWER@example.test']);
            $this->assertNotSame($reviewer->id, $destinationReviewer->id);

            $this->assertSame($exported, $snapshot->import($path));
            $restored = FacultyDirectory::withTrashed()->findOrFail($person->id);
            $this->assertNotNull($restored->deleted_at);
            $this->assertSame(3, $restored->version);
            $this->assertNotNull($restored->details()->withTrashed()->firstOrFail()->deleted_at);
            $this->assertSame($destinationReviewer->id, $source->fresh()->resolved_by);
            $this->assertSame('Example Person', $source->fresh()->payload['person']['name']);
            try {
                $snapshot->import($path);
                $this->fail('A nonempty destination must not be overwritten.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('not empty', $exception->getMessage());
            }
            $this->assertSame(1, FacultyDirectory::withTrashed()->count());
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_directory_snapshot_import_fails_atomically_when_reviewer_cannot_be_mapped(): void
    {
        $reviewer = User::factory()->create(['email' => 'missing@example.test']);
        $person = FacultyDirectory::create(['name' => 'Example Person']);
        FacultyDirectorySource::create([
            'source_key' => 'workbook:test:row:2', 'source_label' => 'Test source', 'state' => 'completed',
            'directory_id' => $person->id, 'resolved_by' => $reviewer->id,
        ]);
        $path = sys_get_temp_dir().'/faculty-directory-test-'.bin2hex(random_bytes(12)).'.json';
        try {
            $snapshot = app(DirectorySnapshot::class);
            $snapshot->export($path);
            DB::table('faculty_directory_sources')->delete();
            DB::table('faculty_directory')->delete();
            $reviewer->delete();
            try {
                $snapshot->import($path);
                $this->fail('An unmapped reviewer must stop the import.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('reviewer email', $exception->getMessage());
            }
            $this->assertDatabaseCount('faculty_directory', 0);
            $this->assertDatabaseCount('faculty_directory_sources', 0);
            $destination = User::factory()->create(['email' => 'different@example.test']);
            $this->artisan('faculty:inspect-directory-reviewers', ['path' => $path, '--list-users' => true])
                ->expectsOutputToContain('missing@example.test')->expectsOutputToContain('different@example.test')->assertExitCode(1);
            try {
                $snapshot->import($path, [$reviewer->id => 99999]);
                $this->fail('A nonexistent destination reviewer must stop the import.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('unknown source or destination', $exception->getMessage());
            }
            $this->assertDatabaseCount('faculty_directory', 0);
            $this->artisan('faculty:import-directory-snapshot', [
                'path' => $path, '--reviewer' => [$reviewer->id.':'.$destination->id],
            ])->assertSuccessful();
            $this->assertSame($destination->id, FacultyDirectorySource::firstOrFail()->resolved_by);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_directory_snapshot_requires_an_explicit_mapping_for_ambiguous_reviewer_emails(): void
    {
        $reviewer = User::factory()->create(['email' => 'same@example.test']);
        $person = FacultyDirectory::create(['name' => 'Example Person']);
        FacultyDirectorySource::create([
            'source_key' => 'workbook:test:row:3', 'source_label' => 'Test source', 'state' => 'completed',
            'directory_id' => $person->id, 'resolved_by' => $reviewer->id,
        ]);
        $path = sys_get_temp_dir().'/faculty-directory-test-'.bin2hex(random_bytes(12)).'.json';
        try {
            $snapshot = app(DirectorySnapshot::class);
            $snapshot->export($path);
            DB::table('faculty_directory_sources')->delete();
            DB::table('faculty_directory')->delete();
            $second = User::factory()->create(['email' => 'SAME@example.test']);
            $this->artisan('faculty:inspect-directory-reviewers', ['path' => $path])
                ->expectsOutputToContain('Ambiguous')->assertExitCode(1);
            try {
                $snapshot->import($path);
                $this->fail('Ambiguous reviewer emails must stop the import.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('ambiguous', $exception->getMessage());
            }
            $snapshot->import($path, [$reviewer->id => $second->id]);
            $this->assertSame($second->id, FacultyDirectorySource::firstOrFail()->resolved_by);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_directory_snapshot_can_explicitly_import_without_reviewer_accounts(): void
    {
        $reviewer = User::factory()->create(['email' => 'reviewer@example.test']);
        $person = FacultyDirectory::create(['name' => 'Example Person']);
        $source = FacultyDirectorySource::create([
            'source_key' => 'workbook:test:row:4', 'source_label' => 'Test source', 'state' => 'completed',
            'directory_id' => $person->id, 'resolved_by' => $reviewer->id, 'resolved_at' => '2026-01-02 12:00:00',
        ]);
        $path = sys_get_temp_dir().'/faculty-directory-test-'.bin2hex(random_bytes(12)).'.json';
        try {
            app(DirectorySnapshot::class)->export($path);
            DB::table('faculty_directory_sources')->delete();
            DB::table('faculty_directory')->delete();
            $reviewer->delete();
            $this->artisan('faculty:import-directory-snapshot', [
                'path' => $path, '--reviewer' => ['1:1'], '--without-reviewers' => true,
            ])->assertExitCode(1);
            $this->assertDatabaseCount('faculty_directory', 0);
            $this->artisan('faculty:import-directory-snapshot', [
                'path' => $path, '--without-reviewers' => true,
            ])->expectsOutputToContain('Historical review user links were omitted')->assertSuccessful();
            $restored = $source->fresh();
            $this->assertNull($restored->resolved_by);
            $this->assertSame('completed', $restored->state);
            $this->assertSame('2026-01-02 12:00:00', $restored->resolved_at->format('Y-m-d H:i:s'));
            $snapshot = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($reviewer->id, $snapshot['tables']['faculty_directory_sources'][0]['resolved_by']);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_import_preserves_both_workbooks_and_queues_matches_without_duplicates(): void
    {
        $headers = ['A' => 'Faculty Status', 'B' => 'Faculty Name LN, FN', 'J' => 'Education', 'K' => 'Phone',
            'L' => 'Personal Email', 'M' => 'CGMS Email', 'N' => 'Address', 'O' => 'City', 'P' => 'State',
            'Q' => 'Zip Code', 'R' => 'Country', 'C' => 'EC', 'D' => 'EL I', 'E' => 'EL II', 'F' => 'EL I-II',
            'G' => 'IT', 'H' => 'SEC', 'I' => 'LDR', 'S' => 'FC', 'T' => 'PA', 'U' => 'OI', 'V' => 'RI',
            'W' => 'PDI', 'X' => 'WBI', 'Y' => 'Prct. Crd', 'Z' => 'Asc. Dir', 'AA' => 'Lev. Dir', 'AB' => 'Adm'];
        $flags = array_fill_keys(['C', 'D', 'E', 'F', 'G', 'H', 'I', 'S', 'T', 'U', 'V', 'W', 'X', 'Y', 'Z', 'AA', 'AB'], false);
        $directory = $this->workbook(['Faculty Data' => [1 => $headers, 2 => [...$flags, 'A' => 'Active', 'B' => 'Example, Taylor',
            'C' => true, 'J' => 'B.A.', 'L' => 'taylor@example.test']]]);
        $chart = $this->workbook([
            'ACTIVE - EC Faculty' => [2 => ['B' => 'College Degree', 'E' => 'Montessori Credential', 'H' => 'Experience teaching children', 'K' => 'Teaching Experience With Adults'],
                3 => ['A' => "Taylor Example\nOnline instructor", 'B' => 'B.A.', 'C' => 'Example College', 'D' => '2000',
                    'E' => 'EC', 'F' => '1998 / 1985 / 2002', 'G' => 'Montessori Institute'],
                4 => ['A' => 'Jordan Example', 'H' => 'EC', 'I' => '2001-02']],
            'INACTIVE EC Faculty' => [1 => ['C' => 'College Degree', 'F' => 'Montessori Credential', 'H' => 'Experience teaching children', 'K' => 'Teaching Experience With Adults'],
                2 => ['A' => 'Morgan Other -', 'H' => 'EC', 'I' => '2010-2015', 'J' => 'Example School']],
        ]);
        try {
            $import = app(DirectoryWorkbookImport::class);
            $result = $import->import($directory, $chart);
            $this->assertSame(['completed' => 2, 'pending' => 2], $result);
            $this->assertSame(2, FacultyDirectory::count());
            $source = FacultyDirectorySource::where('state', 'pending')->firstOrFail();
            $credential = collect($source->payload['details'])->firstWhere('kind', 'credential');
            $this->assertSame('1985', $credential['start_date']);
            $this->assertSame('2002', $credential['end_date']);
            $this->assertSame('Montessori Institute', $credential['institution']);
            $ambiguous = FacultyDirectorySource::where('reason', 'Check whether an abbreviated date is a month or an end year.')->firstOrFail();
            $this->assertNull($ambiguous->payload['details'][0]['start_date']);
            $this->assertSame('2001-02', $ambiguous->payload['details'][0]['source_date']);
            $this->assertSame('inactive', FacultyDirectory::where('name', 'Morgan Other')->firstOrFail()->status);
            $this->assertSame('Morgan Other -', FacultyDirectory::where('name', 'Morgan Other')->firstOrFail()->source_name_and_role);
            $import->import($directory, $chart);
            $this->assertSame(2, FacultyDirectory::count());
            $this->assertSame(4, FacultyDirectorySource::count());
        } finally {
            unlink($directory);
            unlink($chart);
        }
    }

    private function workbook(array $sheets): string
    {
        $path = tempnam(sys_get_temp_dir(), 'directory-test-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $workbook = '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        $relations = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $id = 0;
        foreach ($sheets as $name => $rows) {
            $id++;
            $workbook .= '<sheet name="'.htmlspecialchars($name, ENT_XML1).'" sheetId="'.$id.'" r:id="rId'.$id.'"/>';
            $relations .= '<Relationship Id="rId'.$id.'" Target="worksheets/sheet'.$id.'.xml"/>';
            $xml = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
            foreach ($rows as $number => $row) {
                $xml .= '<row r="'.$number.'">';
                foreach ($row as $col => $value) {
                    if (is_bool($value)) {
                        $xml .= '<c r="'.$col.$number.'" t="b"><v>'.($value ? '1' : '0').'</v></c>';
                    } else {
                        $xml .= '<c r="'.$col.$number.'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_XML1).'</t></is></c>';
                    }
                }
                $xml .= '</row>';
            }
            $zip->addFromString('xl/worksheets/sheet'.$id.'.xml', $xml.'</sheetData></worksheet>');
        }
        $zip->addFromString('xl/workbook.xml', $workbook.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', $relations.'</Relationships>');
        $zip->close();

        return $path;
    }
}
