<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\SubClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BulkVirtualAccountGenerationTest extends TestCase
{
    use RefreshDatabase;

    public function test_bulk_generate_creates_a_virtual_account_for_each_student(): void
    {
        Http::fake([
            'api.paystack.co/customer' => Http::response([
                'status' => true,
                'data' => ['customer_code' => 'CUS_123'],
            ]),
            'api.paystack.co/dedicated_account' => Http::response([
                'status' => true,
                'data' => [
                    'account_number' => '0123456789',
                    'account_name' => 'STUDENT ONE',
                    'bank' => ['name' => 'Wema Bank', 'slug' => 'wema-bank'],
                ],
            ]),
        ]);

        [$user, $student] = $this->createStudentContext();

        $this->actingAs($user)
            ->from('/bulk-operations')
            ->post('/bulk-operations/generate-dva', ['student_ids' => [$student->id]])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('student_virtual_accounts', [
            'student_id' => $student->id,
            'account_number' => '0123456789',
            'customer_code' => 'CUS_123',
        ]);
    }

    private function createStudentContext(): array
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
        $schoolClass = SchoolClass::create(['institution_id' => $institution->id, 'name' => 'JSS 1']);
        $subClass = SubClass::create(['institution_id' => $institution->id, 'name' => 'A']);
        $student = Student::create([
            'institution_id' => $institution->id,
            'class_id' => $schoolClass->id,
            'sub_class_id' => $subClass->id,
            'admission_number' => 'ADM-001',
            'name' => 'Student One',
            'gender' => 'Male',
            'payment_status' => 'paid',
            'status' => 'active',
        ]);

        return [$user, $student];
    }
}
