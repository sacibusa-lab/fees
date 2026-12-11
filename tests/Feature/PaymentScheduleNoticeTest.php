<?php

namespace Tests\Feature;

use App\Models\Fee;
use App\Models\Institution;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\Session;
use App\Models\Student;
use App\Models\SubClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentScheduleNoticeTest extends TestCase
{
    use RefreshDatabase;

    public function test_schedule_preview_exposes_the_student_section(): void
    {
        [$user, $student, $session] = $this->createScheduleContext();

        $this->actingAs($user)
            ->getJson('/payments/schedule/preview?session_id='.$session->id.'&term=1st Term')
            ->assertOk()
            ->assertJsonPath('notices.0.student.school_class.name', 'JSS 1')
            ->assertJsonPath('notices.0.student.sub_class.name', 'D');
    }

    public function test_payment_notice_card_shows_class_with_the_section(): void
    {
        [$user, $student, $session] = $this->createScheduleContext();

        $html = view('partials.notice-card', [
            'notice' => [
                'student' => $student,
                'fees' => [['title' => 'Tuition', 'amount' => 1000]],
                'total_due' => 1000,
            ],
            'institution' => $student->institution,
            'session_name' => $session->name,
            'term' => '1st Term',
            'fee_title' => 'all',
        ])->render();

        $this->assertStringContainsString('Class:</span> JSS 1D', $html);
    }

    private function createScheduleContext(): array
    {
        $institution = Institution::create([
            'name' => 'Test School',
            'portal_id' => 'test-school',
        ]);
        $role = Role::create([
            'name' => 'Administrator',
            'slug' => 'administrator',
            'is_super_admin' => true,
        ]);
        $user = User::create([
            'name' => 'Test Admin',
            'email' => 'admin@example.test',
            'phone' => '08000000001',
            'password' => 'password',
            'institution_id' => $institution->id,
            'role_id' => $role->id,
        ]);
        $session = Session::create([
            'institution_id' => $institution->id,
            'name' => '2025/2026',
            'is_current' => true,
        ]);
        $schoolClass = SchoolClass::create(['institution_id' => $institution->id, 'name' => 'JSS 1']);
        $subClass = SubClass::create(['institution_id' => $institution->id, 'name' => 'D']);
        $student = Student::create([
            'institution_id' => $institution->id,
            'class_id' => $schoolClass->id,
            'sub_class_id' => $subClass->id,
            'admission_number' => 'ADM-001',
            'name' => 'Student One',
            'gender' => 'Male',
            'payment_status' => 'pending',
            'status' => 'active',
        ]);
        Fee::create([
            'institution_id' => $institution->id,
            'session_id' => $session->id,
            'title' => 'Tuition',
            'cycle' => 'termly',
            'amount' => 1000,
            'status' => 'active',
            'first_term_active' => true,
            'second_term_active' => true,
            'third_term_active' => true,
        ]);

        return [$user, $student, $session];
    }
}
