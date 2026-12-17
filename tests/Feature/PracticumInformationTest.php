<?php

namespace Tests\Feature;

use App\Billing\RecordVersion;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PracticumInformationTest extends TestCase
{
    use RefreshDatabase;

    private function values(): array
    {
        return [
            'school' => 'Montessori School', 'practicum_address' => "123 Main Street\nSuite 2",
            'practicum_hos_name' => 'Alex Head', 'practicum_hos_phone' => '+1 (555) 0100',
            'practicum_hos_email' => 'head@example.test', 'practicum_teacher_name' => 'Sam Teacher',
            'practicum_teacher_contact' => "Phone: 555-0101\nEmail: teacher@example.test",
            'practicum_notes' => "First line\nSecond line",
        ];
    }

    public function test_billing_users_can_create_and_edit_practicum_information_without_losing_school(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'staff']));
        $this->post('/students', ['first_name' => 'Example', 'hasenrolled' => false, ...$this->values()])->assertSessionHasNoErrors();
        $student = Student::where('first_name', 'Example')->firstOrFail();
        $this->obtainEditingLock($student);
        $page = $this->get('/detail/'.$student->id)->assertOk()
            ->assertSeeInOrder(['Sponsor and notes', 'Practicum Internship Info', 'School', 'Practicum address', 'HOS name',
                'HOS phone number', 'HOS email', 'Supervising teacher name', 'Supervising teacher contact info', 'Practicum notes']);
        $html = $page->getContent();
        $this->assertSame(1, substr_count($html, 'name="school"'));
        $this->withHeader('X-Student-Lock', $page->viewData('editLock')['token']);
        $this->patchJson('/students/'.$student->id, ['version' => RecordVersion::of($student->fresh()),
            'practicum_notes' => 'Revised'])->assertOk();
        $this->assertSame('Montessori School', $student->fresh()->school);
        $this->assertSame("123 Main Street\nSuite 2", $student->fresh()->practicum_address);
        $this->assertSame('Revised', $student->fresh()->practicum_notes);
        $this->patchJson('/students/'.$student->id, ['version' => RecordVersion::of($student->fresh()),
            'practicum_hos_name' => str_repeat('x', 256)])->assertUnprocessable()
            ->assertJsonValidationErrors('practicum_hos_name');
        $this->assertSame('Alex Head', $student->fresh()->practicum_hos_name);
    }

    public function test_records_user_can_edit_all_fields_and_see_them_in_both_brief_views_and_export(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'records']));
        $this->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
        $student = new Student;
        $student->forceFill(['first_name' => 'Example', 'school' => 'Original school'])->save();
        $this->get('/records')->assertOk()->assertSee('Original school')->assertSee('Practicum address');
        $this->get('/records/create')->assertOk()->assertSee('Supervising teacher contact info');
        $this->post('/records', ['first_name' => 'Brief created', ...$this->values()])->assertRedirect();
        $this->assertSame("First line\nSecond line", Student::where('first_name', 'Brief created')->firstOrFail()->practicum_notes);
        $claim = $this->postJson('/records/'.$student->id.'/claim')->assertOk()->json();
        $this->withHeader('X-Student-Lock', $claim['lock']['token']);
        $this->patchJson('/records/'.$student->id, ['version' => $claim['version'], ...$this->values()])
            ->assertOk()->assertJsonPath('values.practicum_teacher_contact', $this->values()['practicum_teacher_contact']);
        foreach ($this->values() as $field => $value) {
            $this->assertSame($value, $student->fresh()->getAttribute($field));
        }
        $this->get('/records?field=practicum_notes&match=contains&value=Second')->assertOk()
            ->assertSee('Example')->assertSee('Brief created');
        $page = $this->get('/records/'.$student->id.'/edit')->assertOk()
            ->assertSee('Montessori School')->assertSee('head@example.test')->assertSee('Second line');
        $this->assertStringContainsString('head@example.test', $this->get('/records/export')->assertOk()->streamedContent());
        $this->withHeader('X-Student-Lock', $page->viewData('editLock')['token']);
        $this->patchJson('/records/'.$student->id, ['version' => RecordVersion::of($student->fresh()),
            'practicum_notes' => null])->assertOk();
        $this->assertNull($student->fresh()->practicum_notes);
    }

    public function test_both_creation_views_copy_sponsor_information_only_when_requested(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'staff']));
        $sponsor = ['sponsorschool' => 'Sponsor School', 'sponsor_full_address' => 'Sponsor Address',
            'sponsor_contact' => 'Sponsor Contact', 'sponsor_phone' => '555-0123', 'sponsor_email' => 'sponsor@example.test'];
        foreach (['/create' => '/students', '/records/create' => '/records'] as $form => $url) {
            $this->get($form)->assertOk()->assertSee('Sponsor information is the same as the practicum site')
                ->assertSee('Sponsor school')->assertSee('sponsor-practicum.js');
            $this->post($url, ['first_name' => $url, ...$sponsor, 'school' => 'Override',
                'sponsor_same_as_practicum' => 1])->assertSessionHasNoErrors();
            $student = Student::where('first_name', $url)->firstOrFail();
            $this->assertSame('Sponsor School', $student->school);
            $this->assertSame('Sponsor Address', $student->practicum_address);
            $this->assertSame('Sponsor Contact', $student->practicum_hos_name);
            $this->assertSame('555-0123', $student->practicum_hos_phone);
            $this->assertSame('sponsor@example.test', $student->practicum_hos_email);
            $this->post($url, ['first_name' => $url.' separate', ...$sponsor, ...$this->values()])->assertSessionHasNoErrors();
            $this->assertSame('Montessori School', Student::where('first_name', $url.' separate')->firstOrFail()->school);
        }
    }
}
