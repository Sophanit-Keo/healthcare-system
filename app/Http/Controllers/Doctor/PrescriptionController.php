<?php

namespace App\Http\Controllers\Doctor;

use App\Http\Controllers\Controller;
use App\Models\Prescription;
use App\Models\User;
use App\Services\StaffScopeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PrescriptionController extends Controller
{
    public function __construct(private readonly StaffScopeService $staffScopeService)
    {
    }

    public function index(Request $request): View
    {
        $doctorName = 'Dr. ' . $request->user()->name;

        $prescriptions = Prescription::query()
            ->with('user')
            ->where('doctor_name', $doctorName)
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return view('Doctor.prescriptions.index', [
            'prescriptions' => $prescriptions,
        ]);
    }

    public function create(Request $request): View
    {
        $patients = $this->staffScopeService
            ->limitToReadablePatientAccounts(User::query(), $request->user())
            ->orderBy('name')
            ->limit(300)
            ->get();

        return view('Doctor.prescriptions.create', [
            'patients' => $patients,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $doctorName = 'Dr. ' . $request->user()->name;

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'medication' => ['required', 'string', 'max:255'],
            'dosage' => ['nullable', 'string', 'max:255'],
            'frequency' => ['nullable', 'string', 'max:255'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'status' => ['nullable', 'in:active,inactive,completed'],
            'notes' => ['nullable', 'string'],
        ]);

        abort_unless(
            $this->staffScopeService->limitToReadablePatientAccounts(User::query(), $request->user())->whereKey($data['user_id'])->exists(),
            403
        );

        Prescription::create([
            ...$data,
            'doctor_name' => $doctorName,
            'status' => $data['status'] ?? 'active',
        ]);

        return redirect()
            ->route('doctor.prescriptions.index')
            ->with('success', 'Prescription created successfully.');
    }
}

