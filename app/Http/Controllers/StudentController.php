<?php

namespace App\Http\Controllers;

use App\Models\Student;
use App\Models\SchoolClass;
use App\Services\Payment\PaystackProvider;
use App\Services\Payment\StudentVirtualAccountService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use App\Models\Fee;
use App\Models\Transaction;
use App\Models\Session;
use App\Models\Alumnus;

class StudentController extends Controller
{
    protected $paystack;

    public function __construct(PaystackProvider $paystack)
    {
        $this->paystack = $paystack;
    }

    public function index()
    {
        $institutionId = auth()->user()->institution_id;
        
        $students = Student::where('institution_id', $institutionId)
            ->with(['schoolClass', 'subClass', 'institution', 'virtualAccount'])
            ->latest()
            ->get();
            
        $classes = SchoolClass::where('institution_id', $institutionId)->get();
        // Fetch global subclasses scoped to this institution
        $subClasses = \App\Models\SubClass::where('institution_id', $institutionId)
            ->whereNull('class_id')
            ->get();
        
        // Fetch main bank account for student profile
        $mainAccount = \App\Models\BankAccount::where('institution_id', $institutionId)
            ->where('is_active', true)
            ->first();

        // Fetch current session for context
        $currentSession = \App\Models\Session::where('institution_id', $institutionId)
            ->where('is_current', true)
            ->first();

        // Map to match the frontend expected format
        $formattedStudents = $students->map(function ($student) use ($currentSession, $mainAccount) {
            $accountNumbers = $student->virtualAccount ? [
                [
                    'number' => $student->virtualAccount->account_number,
                    'name' => $student->virtualAccount->account_name,
                    'bank' => $student->virtualAccount->bank_name,
                    'is_dva' => true
                ]
            ] : ($mainAccount ? [
                [
                    'number' => $mainAccount->account_number,
                    'name' => $mainAccount->account_name,
                    'bank' => $mainAccount->bank_name,
                    'is_dva' => false
                ]
            ] : []);

            return [
                'id' => $student->id,
                'name' => $student->name,
                'admission_number' => $student->admission_number,
                'class_name' => $student->schoolClass->name ?? 'N/A',
                'class_id' => $student->class_id,
                'sub_class_name' => $student->subClass->name ?? 'N/A',
                'sub_class_id' => $student->sub_class_id,
                'gender' => $student->gender,
                'phone' => $student->phone ?? 'N/A',
                'guardian_phone' => $student->guardian_phone ?? 'N/A',
                'email' => $student->email,
                'payment_status' => $student->payment_status,
                'avatar' => $student->avatar,
                // Extra fields for Details Modal
                'school_name' => $student->institution->name ?? 'N/A',
                'added_on' => $student->created_at->format('M d, Y, h:i A'),
                'session_added' => $currentSession ? $currentSession->name : 'N/A',
                'academic_history' => [
                    ['class' => $student->schoolClass->name ?? 'N/A', 'session' => $currentSession ? $currentSession->name : 'N/A']
                ],
                'account_numbers' => $accountNumbers,
                'has_vaccount' => (bool)$student->virtualAccount
            ];
        });

        return Inertia::render('StudentsHub', [
            'initialStudents' => $formattedStudents,
            'initialClasses' => $classes,
            'initialSubClasses' => $subClasses
        ]);
    }

    public function update(Request $request, Student $student)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'gender' => 'required|string|in:Male,Female',
            'class_id' => 'required|exists:classes,id',
            'sub_class_id' => 'required|exists:sub_classes,id',
            'phone' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
            'guardian_name' => 'nullable|string|max:255',
            'guardian_phone' => 'nullable|string|max:20',
            'address' => 'nullable|string',
            'avatar' => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
        ]);

        $updateData = [
            'name' => $validated['name'],
            'gender' => $validated['gender'],
            'class_id' => $validated['class_id'],
            'sub_class_id' => $validated['sub_class_id'],
            'phone' => array_key_exists('phone', $validated) ? $validated['phone'] : $student->phone,
            'email' => array_key_exists('email', $validated) ? $validated['email'] : $student->email,
            'guardian_name' => array_key_exists('guardian_name', $validated) ? $validated['guardian_name'] : $student->guardian_name,
            'guardian_phone' => array_key_exists('guardian_phone', $validated) ? $validated['guardian_phone'] : $student->guardian_phone,
            'address' => array_key_exists('address', $validated) ? $validated['address'] : $student->address,
        ];

        // Handle avatar upload
        if ($request->hasFile('avatar')) {
            $avatarPath = $request->file('avatar')->store('avatars', 'public');
            $updateData['avatar'] = $avatarPath;
        }

        $student->update($updateData);

        return redirect()->back()->with('success', 'Student updated successfully');
    }

    public function promote(Request $request)
    {
        $validated = $request->validate([
            'student_ids' => 'required|array',
            'student_ids.*' => 'exists:students,id',
            'target_class_id' => 'required|exists:classes,id',
            'target_sub_class_id' => 'nullable|exists:sub_classes,id',
        ]);

        $updateData = [
            'class_id' => $validated['target_class_id'],
        ];

        if (isset($validated['target_sub_class_id'])) {
            $updateData['sub_class_id'] = $validated['target_sub_class_id'];
        } else {
            $updateData['sub_class_id'] = null;
        }

        Student::whereIn('id', $validated['student_ids'])
            ->where('institution_id', Auth::user()->institution_id)
            ->update($updateData);

        return redirect()->back()->with('success', 'Students promoted successfully');
    }

    public function export(Request $request)
    {
        $institutionId = auth()->user()->institution_id;
        $query = Student::where('institution_id', $institutionId)->with(['schoolClass', 'subClass']);

        if ($request->has('class_id') && $request->class_id) {
            $query->where('class_id', $request->class_id);
        }

        if ($request->has('sub_class_id') && $request->sub_class_id) {
            $query->where('sub_class_id', $request->sub_class_id);
        }

        if ($request->has('status') && $request->status) {
            $query->where('status', $request->status);
        }

        $students = $query->get();
        $csvFileName = 'students_export_' . date('Y-m-d_H-i-s') . '.csv';

        $headers = [
            "Content-type" => "text/csv",
            "Content-Disposition" => "attachment; filename=$csvFileName",
            "Pragma" => "no-cache",
            "Cache-Control" => "must-revalidate, post-check=0, pre-check=0",
            "Expires" => "0"
        ];

        $callback = function() use ($students) {
            $file = fopen('php://output', 'w');
            fputcsv($file, ['ID', 'Name', 'Admission Number', 'Class', 'Sub Class', 'Gender', 'Phone', 'Email', 'Guardian Name', 'Guardian Phone', 'Address', 'Payment Status']);

            foreach ($students as $student) {
                fputcsv($file, [
                    $student->id,
                    $student->name,
                    $student->admission_number,
                    $student->schoolClass->name ?? '',
                    $student->subClass->name ?? '',
                    $student->gender,
                    $student->phone ?? '',
                    $student->email ?? '',
                    $student->guardian_name ?? '',
                    $student->guardian_phone ?? '',
                    $student->address ?? '',
                    $student->payment_status
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function downloadTemplate(Request $request)
    {
        $existingStudents = $request->query('type') === 'existing';
        $headers = [
            'Content-type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename='.($existingStudents ? 'existing_students_template.csv' : 'new_students_template.csv'),
        ];

        $callback = function () use ($existingStudents) {
            $file = fopen('php://output', 'w');
            if ($existingStudents) {
                fputcsv($file, ['Full Name', 'Admission Number']);
                fputcsv($file, ['John Doe', 'ADM/2026/001']);
            } else {
                fputcsv($file, ['Full Name', 'Admission Number', 'Gender (Male/Female)', 'Phone', 'Email', 'Guardian Name', 'Guardian Phone', 'Address']);
                fputcsv($file, ['John Doe', 'ADM/2026/001', 'Male', '08012345678', 'john@example.com', 'Jane Doe', '08098765432', '123 Main Street, City']);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function import(Request $request)
    {
        $validated = $request->validate([
            'file' => 'required|file|mimes:csv,txt,xls,xlsx|max:2048',
            'import_mode' => ['required', Rule::in(['new', 'existing'])],
            'class_id' => [
                'required',
                Rule::exists('classes', 'id')->where('institution_id', auth()->user()->institution_id),
            ],
            'sub_class_id' => [
                'required',
                Rule::exists('sub_classes', 'id')->where('institution_id', auth()->user()->institution_id),
            ],
        ]);

        $institutionId = auth()->user()->institution_id;
        $schoolClass = SchoolClass::where('institution_id', $institutionId)
            ->findOrFail($validated['class_id']);
        $subClass = \App\Models\SubClass::where('institution_id', $institutionId)
            ->findOrFail($validated['sub_class_id']);

        if ($subClass->class_id !== null && (int) $subClass->class_id !== (int) $schoolClass->id) {
            throw ValidationException::withMessages([
                'sub_class_id' => 'Select an arm that belongs to the selected class.',
            ]);
        }

        $rows = $this->readImportRows(
            $validated['file']->getPathname(),
            $validated['file']->getClientOriginalExtension()
        );

        if (count($rows) < 2) {
            throw ValidationException::withMessages([
                'file' => 'The uploaded file must include a header row and at least one student.',
            ]);
        }

        $normalize = static fn ($value) => preg_replace('/[^a-z0-9]/', '', strtolower(trim((string) $value)));
        $aliases = [
            'name' => ['fullname', 'name', 'studentname'],
            'admission_number' => ['admissionnumber', 'regnumber', 'registrationnumber'],
            'gender' => ['gendermalefemale', 'gender'],
            'phone' => ['phone', 'studentphone'],
            'email' => ['email'],
            'guardian_name' => ['guardianname'],
            'guardian_phone' => ['guardianphone'],
            'address' => ['address'],
        ];
        $columnMap = [];
        $headerRow = reset($rows);
        foreach ($headerRow as $index => $header) {
            $normalizedHeader = $normalize($header);
            foreach ($aliases as $field => $names) {
                if (in_array($normalizedHeader, $names, true)) {
                    $columnMap[$field] = $index;
                    break;
                }
            }
        }

        foreach (['name', 'admission_number'] as $requiredColumn) {
            if (! array_key_exists($requiredColumn, $columnMap)) {
                throw ValidationException::withMessages([
                    'file' => 'Required column missing: '.str_replace('_', ' ', ucfirst($requiredColumn)).'. Download the correct template and keep its headers.',
                ]);
            }
        }

        $preparedRows = [];
        $rowErrors = [];
        $seenAdmissions = [];

        foreach (array_slice($rows, 1, null, true) as $rowIndex => $row) {
            $values = [];
            foreach ($columnMap as $field => $columnIndex) {
                $values[$field] = trim((string) ($row[$columnIndex] ?? ''));
            }

            if (implode('', $values) === '') {
                continue;
            }
            $lineNumber = $rowIndex + 1;
            $admissionNumber = $values['admission_number'] ?? '';

            if (($values['name'] ?? '') === '' || $admissionNumber === '') {
                $rowErrors[] = "Row {$lineNumber}: name and admission number are required.";

                continue;
            }

            $admissionKey = strtolower($admissionNumber);
            if (isset($seenAdmissions[$admissionKey])) {
                $rowErrors[] = "Row {$lineNumber}: admission number {$admissionNumber} is duplicated in the file.";

                continue;
            }
            $seenAdmissions[$admissionKey] = true;

            $preparedRows[] = [
                'values' => $values,
                'admission_number' => $admissionNumber,
                'line' => $lineNumber,
            ];
        }

        if ($rowErrors) {
            throw ValidationException::withMessages(['file' => implode(' ', $rowErrors)]);
        }

        if (! $preparedRows) {
            throw ValidationException::withMessages(['file' => 'No student rows were found in the uploaded file.']);
        }

        $createdStudents = [];
        $arrangedCount = 0;
        DB::transaction(function () use ($preparedRows, $institutionId, $validated, $schoolClass, $subClass, $normalize, &$createdStudents, &$arrangedCount) {
            foreach ($preparedRows as $prepared) {
                $values = $prepared['values'];
                $student = Student::where('institution_id', $institutionId)
                    ->where('admission_number', $prepared['admission_number'])
                    ->first();

                if ($validated['import_mode'] === 'existing' && ! $student) {
                    if (Student::where('admission_number', $prepared['admission_number'])->exists()) {
                        $rowMessage = 'belongs to another institution';
                    } else {
                        $rowMessage = 'was not found in this school';
                    }
                    throw ValidationException::withMessages([
                        'file' => "Row {$prepared['line']}: admission number {$prepared['admission_number']} {$rowMessage}. No students were moved.",
                    ]);
                }

                if ($validated['import_mode'] === 'new' && ! $student && Student::where('admission_number', $prepared['admission_number'])->exists()) {
                    throw ValidationException::withMessages([
                        'file' => "Row {$prepared['line']}: admission number {$prepared['admission_number']} belongs to another institution. No students were added.",
                    ]);
                }

                if ($validated['import_mode'] === 'new' && $student) {
                    throw ValidationException::withMessages([
                        'file' => "Row {$prepared['line']}: admission number {$prepared['admission_number']} already exists. Use the existing-students upload. No students were added.",
                    ]);
                }

                if ($validated['import_mode'] === 'existing' && $normalize($student->name) !== $normalize($values['name'])) {
                    throw ValidationException::withMessages([
                        'file' => "Row {$prepared['line']}: the name does not match admission number {$prepared['admission_number']}. No students were moved.",
                    ]);
                }

                $studentData = [
                    'class_id' => $schoolClass->id,
                    'sub_class_id' => $subClass->id,
                ];

                if ($validated['import_mode'] === 'new') {
                    $studentData['name'] = $values['name'];
                    foreach (['gender', 'phone', 'email', 'guardian_name', 'guardian_phone', 'address'] as $optionalField) {
                        $studentData[$optionalField] = ($values[$optionalField] ?? '') !== ''
                            ? $values[$optionalField]
                            : null;
                    }
                    $studentData += [
                        'institution_id' => $institutionId,
                        'admission_number' => $prepared['admission_number'],
                        'payment_status' => 'pending',
                        'status' => 'active',
                    ];
                    $student = Student::create($studentData);
                    $createdStudents[] = $student;
                } else {
                    $student->update($studentData);
                    $arrangedCount++;
                }
            }
        });

        foreach ($createdStudents as $student) {
            try {
                $this->processDvaGeneration($student);
            } catch (\Exception $e) {
                Log::error("Failed to auto-generate DVA for student {$student->id} during import: ".$e->getMessage());
            }
        }

        if ($validated['import_mode'] === 'existing') {
            return redirect()->back()->with('success', "{$arrangedCount} existing students arranged in {$schoolClass->name} ({$subClass->name}).");
        }

        return redirect()->back()->with('success', count($createdStudents).' new students added successfully.');
    }

    /**
     * Read an uploaded roster file into a zero-based list of rows.
     */
    protected function readImportRows(string $path, ?string $extension): array
    {
        $extension = strtolower((string) $extension);

        if (in_array($extension, ['csv', 'txt'], true)) {
            return $this->readCsvRows($path);
        }

        if (! class_exists(IOFactory::class)) {
            throw ValidationException::withMessages([
                'file' => 'Excel file support is unavailable on this server. Save the file as CSV and upload it again.',
            ]);
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);

        return array_values($reader->load($path)->getActiveSheet()->toArray(null, true, true, false));
    }

    protected function readCsvRows(string $path): array
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            throw ValidationException::withMessages([
                'file' => 'The uploaded file could not be read.',
            ]);
        }

        $firstLine = preg_replace('/^\xEF\xBB\xBF/', '', (string) fgets($handle));
        rewind($handle);

        $delimiter = ',';
        $bestCount = 0;
        foreach ([',', ';', "\t", '|'] as $candidate) {
            $count = substr_count($firstLine, $candidate);
            if ($count > $bestCount) {
                $bestCount = $count;
                $delimiter = $candidate;
            }
        }

        $rows = [];
        while (($row = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
            $rows[] = array_map(
                static fn ($value) => is_string($value) ? preg_replace('/^\xEF\xBB\xBF/', '', $value) : $value,
                $row
            );
        }
        fclose($handle);

        return $rows;
    }

    public function store(Request $request) 
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'gender' => 'required|string|in:Male,Female',
            'class_id' => 'required|exists:classes,id',
            'sub_class_id' => 'required|exists:sub_classes,id',
            'auto_reg' => 'boolean',
            'admission_number' => 'nullable|string|unique:students,admission_number',
            'phone' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
            'guardian_name' => 'nullable|string|max:255',
            'guardian_phone' => 'nullable|string|max:20',
            'address' => 'nullable|string',
        ]);

        if ($request->boolean('auto_reg')) {
            // Generate simple unique ID: STU + Timestamp + Random
            $validated['admission_number'] = 'STU' . date('ymd') . rand(100, 999);
        } else {
             $request->validate(['admission_number' => 'required|string|unique:students,admission_number']);
        }

        $student = Student::create([
             'name' => $validated['name'],
             'gender' => $validated['gender'],
             'class_id' => $validated['class_id'],
             'sub_class_id' => $validated['sub_class_id'],
             'admission_number' => $validated['admission_number'],
             'phone' => $validated['phone'] ?? null,
             'email' => $validated['email'] ?? null,
             'guardian_name' => $validated['guardian_name'] ?? null,
             'guardian_phone' => $validated['guardian_phone'] ?? null,
             'address' => $validated['address'] ?? null,
             'institution_id' => auth()->user()->institution_id,
             'status' => 'active',
             'payment_status' => 'pending',
        ]);

        // Automate DVA Generation
        try {
            $this->processDvaGeneration($student);
        } catch (\Exception $e) {
            Log::error("Failed to auto-generate DVA for student {$student->id}: " . $e->getMessage());
            return redirect()->back()->with('warning', 'Student added, but virtual account generation failed: ' . $e->getMessage());
        }

        return redirect()->back()->with('success', 'Student added and virtual account generated successfully');
    }

    public function show(Student $student)
    {
        $student->load(['schoolClass', 'subClass', 'institution', 'virtualAccount']);
        
        $currentSession = \App\Models\Session::where('institution_id', $student->institution_id)
            ->where('is_current', true)
            ->first();

        $mainAccount = \App\Models\BankAccount::where('institution_id', $student->institution_id)
            ->where('is_active', true)
            ->first();

        // Account numbers priority: 1. Student DVA, 2. Institution Main Account
        $accountNumbers = $student->virtualAccount ? [
            [
                'number' => $student->virtualAccount->account_number,
                'name' => $student->virtualAccount->account_name,
                'bank' => $student->virtualAccount->bank_name,
                'is_dva' => true
            ]
        ] : ($mainAccount ? [
            [
                'number' => $mainAccount->account_number,
                'name' => $mainAccount->account_name,
                'bank' => $mainAccount->bank_name,
                'is_dva' => false
            ]
        ] : []);

        // Load ALL sessions (not just current) to show full academic history
        $allSessions = \App\Models\Session::where('institution_id', $student->institution_id)
            ->orderBy('start_date', 'desc')
            ->orderBy('name', 'desc')
            ->get();

        $currentSession = $allSessions->firstWhere('is_current', true) ?? $allSessions->first();

        // Build academic history from sessions where the student has transactions
        // session_id is stored in metadata JSON column, not as a direct column
        $txSessionIds = Transaction::where('institution_id', $student->institution_id)
            ->where('student_id', $student->id)
            ->where('status', 'success')
            ->get()
            ->map(function ($tx) {
                $meta = is_array($tx->metadata) ? $tx->metadata : json_decode($tx->metadata ?? '{}', true);
                return $meta['session_id'] ?? ($tx->fee ? $tx->fee->session_id : null);
            })
            ->filter()
            ->unique()
            ->values()
            ->toArray();

        $sessionIdsWithTx = $txSessionIds;

        $academicHistory = $allSessions->filter(function ($s) use ($sessionIdsWithTx) {
            return in_array($s->id, $sessionIdsWithTx);
        })->map(function ($s) {
            return ['session' => $s->name, 'is_current' => $s->is_current];
        })->values()->toArray();

        // If no transaction history, at least show the current session
        if (empty($academicHistory) && $currentSession) {
            $academicHistory[] = [
                'session' => $currentSession->name,
                'class' => $student->schoolClass->name ?? 'N/A',
                'is_current' => true
            ];
        }

        $formattedStudent = [
            'id' => $student->id,
            'name' => $student->name,
            'admission_number' => $student->admission_number,
            'email' => $student->email,
            'class_name' => $student->schoolClass->name ?? 'N/A',
            'class_id' => $student->class_id,
            'sub_class_name' => $student->subClass->name ?? 'N/A',
            'sub_class_id' => $student->sub_class_id,
            'gender' => $student->gender,
            'phone' => $student->phone ?? 'N/A',
            'guardian_phone' => $student->guardian_phone ?? 'N/A',
            'payment_status' => $student->payment_status,
            'avatar' => $student->avatar,
            'school_name' => $student->institution->name ?? 'N/A',
            'added_on' => $student->created_at->format('M d, Y, h:i A'),
            'status' => $student->status,
            'academic_history' => $academicHistory,
            'account_numbers' => $accountNumbers,
            'has_vaccount' => (bool)$student->virtualAccount
        ];

        // Calculate Payment Activity for ALL sessions
        $paymentActivity = [];
        foreach ($allSessions as $session) {
            foreach (['1st Term', '2nd Term', '3rd Term'] as $index => $term) {
                // 1. Get fees for this term (for expected calculation)
                $fees = Fee::where('institution_id', $student->institution_id)
                    ->where('session_id', $session->id)
                    ->where('status', 'active')
                    ->with('overrides')
                    ->where(function($q) use ($term) {
                         $termColumn = match($term) {
                             '1st Term' => 'first_term_active',
                             '2nd Term' => 'second_term_active',
                             '3rd Term' => 'third_term_active',
                             default => null
                         };
                         if ($termColumn) $q->where($termColumn, true);
                    })
                    ->get();

                // If no session-specific fees, fall back to global fees (null session_id)
                if ($fees->isEmpty()) {
                    $fees = Fee::where('institution_id', $student->institution_id)
                        ->whereNull('session_id')
                        ->where('status', 'active')
                        ->with('overrides')
                        ->get();
                }

                // If still no fees, fall back to the previous session's fees
                if ($fees->isEmpty()) {
                    $previousSession = \App\Models\Session::where('institution_id', $student->institution_id)
                        ->where('id', '<', $session->id)
                        ->orderBy('id', 'desc')
                        ->first();
                    if ($previousSession) {
                        $fees = Fee::where('institution_id', $student->institution_id)
                            ->where('session_id', $previousSession->id)
                            ->where('status', 'active')
                            ->with('overrides')
                            ->get();
                    }
                }

                $expected = 0;
                foreach ($fees as $fee) {
                    // NOTE: Don't filter by class_id here — the student's class may have
                    // changed since this session. The fees assigned to their old class
                    // should still count toward expected amount.
                    $override = $fee->overrides->where('class_id', $student->class_id)->first();
                    $expected += ($override && $override->status === 'active') ? $override->amount : $fee->getAmountForTerm($term);
                }

                // 2. Get payments for this session+term
                $transactions = Transaction::where('institution_id', $student->institution_id)
                    ->where('student_id', $student->id)
                    ->where('status', 'success')
                    ->where(function($q) use ($session) {
                        // Match by fee's session_id via fee relationship OR by metadata session_id
                        $q->whereHas('fee', function($sq) use ($session) {
                            $sq->where('session_id', $session->id);
                        })->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.session_id')) = ?", [(string)$session->id]);
                    })
                    ->where('metadata->term', $term)
                    ->get();

                $paid = $transactions->sum('amount');
                // Always show the current session's terms even if no data yet
                $isCurrentSession = $session->is_current ?? false;
                if ($paid <= 0 && $expected <= 0 && !$isCurrentSession) continue;

                $lastPayment = $transactions->sortByDesc('paid_at')->first();

                // 3. Determine status
                $status = 'Pending';
                if ($paid >= $expected && $expected > 0) {
                    $status = 'Paid';
                } elseif ($paid > 0) {
                    $status = 'Partial';
                }

                $paymentActivity[] = [
                    'sn' => $index + 1,
                    'session' => $session->name,
                    'term' => $term,
                    'status' => $status,
                    'date' => $lastPayment ? $lastPayment->paid_at->format('M d, Y') : '-',
                    'method' => $lastPayment ? ucfirst($lastPayment->channel ?? 'Manual') : '-',
                    'expected' => $expected,
                    'paid' => $paid,
                    'paid_formatted' => '₦' . number_format($paid, 2)
                ];
            }
        }

        // 4. Detailed Transaction History for ALL sessions
        $allTransactions = Transaction::where('institution_id', $student->institution_id)
            ->where('student_id', $student->id)
            ->where('status', 'success')
            ->orderBy('paid_at', 'desc')
            ->get()
            ->map(function($t) {
                $feeList = $t->metadata['fees'] ?? [];
                if (empty($feeList) && $t->fee) {
                    $feeList = [$t->fee->title];
                }
                // Resolve session name
                $sessionId = $t->metadata['session_id'] ?? null;
                $sessionName = null;
                if ($sessionId) {
                    $session = \App\Models\Session::find($sessionId);
                    $sessionName = $session?->name;
                }

                return [
                    'id' => $t->id,
                    'reference' => $t->reference,
                    'amount' => '₦' . number_format($t->amount, 2),
                    'date' => $t->paid_at ? $t->paid_at->format('M d, Y h:i A') : $t->created_at->format('M d, Y h:i A'),
                    'method' => ucfirst($t->channel ?? 'Manual'),
                    'fees' => implode(', ', $feeList),
                    'session' => $sessionName ?? 'N/A',
                    'term' => $t->metadata['term'] ?? 'N/A'
                ];
            });

        return Inertia::render('StudentProfile', [
            'student' => $formattedStudent,
            'classes' => SchoolClass::where('institution_id', $student->institution_id)->get(),
            'subClasses' => \App\Models\SubClass::where('institution_id', $student->institution_id)
                ->whereNull('class_id')
                ->get(),
            'paymentActivity' => $paymentActivity,
            'allTransactions' => $allTransactions,
            'allSessions' => $allSessions,
            'currentSessionName' => $currentSession ? $currentSession->name : 'N/A'
        ]);
    }

    public function generateVirtualAccount(Student $student)
    {
        $institutionId = auth()->user()->institution_id;
        
        if ($student->institution_id !== $institutionId) {
            abort(403);
        }

        if ($student->virtualAccount) {
            return back()->with('error', 'Student already has a virtual account');
        }

        $result = $this->processDvaGeneration($student);

        if (!$result['status']) {
            return back()->with('error', $result['message']);
        }

        return back()->with('success', 'Virtual Account generated successfully');
    }

    /**
     * Private helper to handle DVA generation logic
     */
    private function processDvaGeneration(Student $student)
    {
        return app(StudentVirtualAccountService::class)->generate($student);
    }

    public function bulkDelete(Request $request)
    {
        $validated = $request->validate([
            'student_ids' => 'required|array',
            'student_ids.*' => 'exists:students,id',
        ]);

        $institutionId = auth()->user()->institution_id;

        // Ensure students belong to this institution
        $deleted = Student::whereIn('id', $validated['student_ids'])
            ->where('institution_id', $institutionId)
            ->delete();

        return redirect()->back()->with('success', "{$deleted} students deleted successfully");
    }

    public function bulkGraduate(Request $request)
    {
        $validated = $request->validate([
            'student_ids' => 'required|array',
            'student_ids.*' => 'exists:students,id',
        ]);

        $institutionId = auth()->user()->institution_id;

        // Get students before updating so we have their data for alumni records
        $students = Student::whereIn('id', $validated['student_ids'])
            ->where('institution_id', $institutionId)
            ->get();

        if ($students->isEmpty()) {
            return redirect()->back()->with('error', 'No students found to graduate.');
        }

        $currentSession = Session::where('institution_id', $institutionId)
            ->where('is_current', true)->first();
        $currentTerm = $currentSession?->current_term;

        $graduated = 0;
        foreach ($students as $student) {
            Alumnus::create([
                'institution_id' => $institutionId,
                'original_student_id' => $student->id,
                'last_class_id' => $student->class_id,
                'admission_number' => $student->admission_number,
                'name' => $student->name,
                'gender' => $student->gender,
                'email' => $student->email,
                'phone' => $student->phone,
                'graduation_year' => now()->format('Y'),
                'graduation_term' => $currentTerm,
                'graduated_at' => now(),
            ]);
            $graduated++;
        }

        // Update student status and clear class assignments
        Student::whereIn('id', $validated['student_ids'])
            ->where('institution_id', $institutionId)
            ->update([
                'status' => 'graduated',
                'class_id' => null,
                'sub_class_id' => null
            ]);

        return redirect()->back()->with('success', "{$graduated} students graduated and archived to alumni successfully");
    }

    public function destroy(Student $student)
    {
        $institutionId = auth()->user()->institution_id;
        
        // Ensure the student belongs to the same institution
        if ($student->institution_id !== $institutionId) {
             abort(403);
        }

        $student->delete();

        return redirect()->route('students.index')->with('success', 'Student profile deleted successfully');
    }

    public function bulkGenerateDva(Request $request)
    {
        $validated = $request->validate([
            'student_ids' => 'required|array',
            'student_ids.*' => 'exists:students,id',
        ]);

        $institutionId = auth()->user()->institution_id;
        $students = Student::whereIn('id', $validated['student_ids'])
            ->where('institution_id', $institutionId)
            ->whereDoesntHave('virtualAccount')
            ->get();

        $successCount = 0;
        $failCount = 0;

        foreach ($students as $student) {
            try {
                $result = $this->processDvaGeneration($student);
                if ($result['status']) {
                    $successCount++;
                } else {
                    $failCount++;
                }
            } catch (\Exception $e) {
                Log::error("Bulk DVA generation failed for student {$student->id}: " . $e->getMessage());
                $failCount++;
            }
        }

        $message = "Virtual accounts generated for {$successCount} students.";
        if ($failCount > 0) {
            $message .= " Failed for {$failCount} students.";
        }

        return redirect()->back()->with($failCount > 0 ? 'warning' : 'success', $message);
    }

    /**
     * Bulk move graduated students to the alumni table
     */
    public function bulkMoveToAlumni(Request $request)
    {
        $validated = $request->validate([
            'student_ids' => 'required|array',
            'student_ids.*' => 'exists:students,id',
        ]);

        $institutionId = auth()->user()->institution_id;
        $currentTerm = null;
        $currentSession = \App\Models\Session::where('institution_id', $institutionId)
            ->where('is_current', true)->first();
        $currentTerm = $currentSession?->current_term;

        $students = Student::whereIn('id', $validated['student_ids'])
            ->where('institution_id', $institutionId)
            ->get();

        $moved = 0;

        foreach ($students as $student) {
            \App\Models\Alumnus::create([
                'institution_id' => $institutionId,
                'original_student_id' => $student->id,
                'last_class_id' => $student->class_id,
                'admission_number' => $student->admission_number,
                'name' => $student->name,
                'gender' => $student->gender,
                'email' => $student->email,
                'phone' => $student->phone,
                'graduation_year' => now()->format('Y'),
                'graduation_term' => $currentTerm,
                'graduated_at' => now(),
            ]);

            $student->delete();
            $moved++;
        }

        return redirect()->back()->with('success', "{$moved} students moved to alumni records.");
    }
}
