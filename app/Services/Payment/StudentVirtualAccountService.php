<?php

namespace App\Services\Payment;

use App\Models\Student;
use App\Models\StudentVirtualAccount;

class StudentVirtualAccountService
{
    public function __construct(protected PaystackProvider $paystack)
    {
    }

    /**
     * Create a Paystack customer and dedicated virtual account for a student.
     *
     * @return array{status: bool, message?: string}
     */
    public function generate(Student $student): array
    {
        $student->loadMissing('institution');

        $email = $student->email;
        if (! $email) {
            $portalId = $student->institution->portal_id ?? 'portal';
            $email = strtolower(str_replace([' ', '/', '\\'], '-', $student->admission_number))."@{$portalId}.fees.ng";
        }

        $phone = $student->phone ?? $student->guardian_phone ?? $student->institution->phone ?? '08000000000';

        $nameParts = explode(' ', $student->name, 2);
        $firstName = $nameParts[0];
        $lastName = $nameParts[1] ?? 'Student';

        $customerResult = $this->paystack->createCustomer([
            'email' => $email,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'phone' => $phone,
        ]);

        if (! $customerResult['status']) {
            return ['status' => false, 'message' => $customerResult['message']];
        }

        $customerCode = $customerResult['customer_code'];

        // No split code: fee splitting is handled internally via manual settlement.
        $dvaResult = $this->paystack->createDedicatedAccount($customerCode);

        if (! $dvaResult['status']) {
            return ['status' => false, 'message' => $dvaResult['message']];
        }

        StudentVirtualAccount::create([
            'student_id' => $student->id,
            'institution_id' => $student->institution_id,
            'bank_name' => $dvaResult['bank_name'],
            'account_number' => $dvaResult['account_number'],
            'account_name' => $dvaResult['account_name'],
            'customer_code' => $customerCode,
            'account_slug' => $dvaResult['account_slug'],
        ]);

        return ['status' => true];
    }
}
