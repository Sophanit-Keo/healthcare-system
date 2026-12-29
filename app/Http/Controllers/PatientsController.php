<?php

namespace App\Http\Controllers;

use App\Models\Patient;
use App\Models\User;
use App\Services\StaffScopeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

class PatientsController extends Controller
{
    public function __construct(private readonly StaffScopeService $staffScopeService)
    {
    }

    public function index(Request $request)
    {
        $query = $this->staffScopeService->limitToReadablePatients(Patient::with('user'), $request->user());

        if ($request->search) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('phone', 'like', "%{$search}%")
                  ->orWhereHas('user', function ($uq) use ($search) {
                      $uq->where('name', 'like', "%{$search}%")
                         ->orWhere('email', 'like', "%{$search}%");
                  });
            });
        }

        if ($request->filled('status') && in_array($request->status, ['active', 'inactive'], true)) {
            $status = $request->status;
            $query->whereHas('user', function ($uq) use ($status) {
                $uq->where('status', $status);
            });
        }

        $patients = $query->latest()->paginate(10)->withQueryString();

        return view('admin.patients.index', compact('patients'));
    }

    public function create()
    {
        return view('admin.patients.create');
    }

    public function show(Request $request, Patient $patient)
    {
        $user = $request->user();
        abort_unless($this->staffScopeService->canReadPatient($user, $patient), 403);

        $readable = fn ($query) => $this->staffScopeService->limitToReadableRecords($query->getQuery(), $user);

        $patient->load([
            'user',
            'appointments' => fn ($query) => $readable($query)->latest('appointment_date')->limit(10),
            'encounters' => fn ($query) => $readable($query)->latest()->limit(10),
            'facilityConsents' => fn ($query) => $query
                ->unless($user->isAdmin(), fn ($q) => $q->where('facility_id', $this->staffScopeService->facilityIdOf($user)))
                ->with('facility'),
            'labOrders' => fn ($query) => $readable($query)->with('items'),
        ]);

        return view('admin.patients.show', compact('patient'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'first_name'              => ['required', 'string', 'max:255'],
            'last_name'               => ['required', 'string', 'max:255'],
            'email'                   => ['required', 'email', 'max:255', 'unique:users,email'],
            'status'                  => ['nullable', 'string', Rule::in(['active', 'inactive'])],

            'phone'                   => ['required', 'string', 'max:20'],
            'date_of_birth'           => ['nullable', 'date'],
            'gender'                  => ['nullable', 'string', Rule::in(['male', 'female', 'other'])],
            'address'                 => ['nullable', 'string', 'max:255'],
            'blood_type'              => ['nullable', 'string', 'max:10'],
            'emergency_contact_name'  => ['nullable', 'string', 'max:255'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:20'],
        ]);

        DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => trim($data['first_name'] . ' ' . $data['last_name']),
                'email' => $data['email'],
                'phone' => $data['phone'],
                'password' => Hash::make('password'),
                'role' => 'patient',
                'status' => $data['status'] ?? 'active',
            ]);

            Role::firstOrCreate(['name' => 'patient']);
            $user->assignRole('patient');

            Patient::create([
                'user_id' => $user->id,
                'phone' => $data['phone'],
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'gender' => $data['gender'] ?? null,
                'address' => $data['address'] ?? null,
                'blood_type' => $data['blood_type'] ?? null,
                'emergency_contact_name' => $data['emergency_contact_name'] ?? null,
                'emergency_contact_phone' => $data['emergency_contact_phone'] ?? null,
            ]);
        });

        return redirect()->route('admin.patients.index')->with('success', 'Patient created successfully.');
    }

    public function edit(Request $request, Patient $patient)
    {
        abort_unless($this->staffScopeService->canChangePatient($request->user(), $patient), 403);

        return view('admin.patients.edit', compact('patient'));
    }

    public function update(Request $request, Patient $patient)
    {
        abort_unless($this->staffScopeService->canChangePatient($request->user(), $patient), 403);

        $data = $request->validate([
            'first_name'              => ['required', 'string', 'max:255'],
            'last_name'               => ['required', 'string', 'max:255'],
            'email'                   => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($patient->user_id)],
            'status'                  => ['nullable', 'string', Rule::in(['active', 'inactive'])],

            'phone'                   => ['required', 'string', 'max:20'],
            'date_of_birth'           => ['nullable', 'date'],
            'gender'                  => ['nullable', 'string', Rule::in(['male', 'female', 'other'])],
            'address'                 => ['nullable', 'string', 'max:255'],
            'blood_type'              => ['nullable', 'string', 'max:10'],
            'emergency_contact_name'  => ['nullable', 'string', 'max:255'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:20'],
        ]);

        DB::transaction(function () use ($patient, $data) {
            $patient->loadMissing('user');

            if ($patient->user) {
                $patient->user->update([
                    'name' => trim($data['first_name'] . ' ' . $data['last_name']),
                    'email' => $data['email'],
                    'phone' => $data['phone'],
                    'status' => $data['status'] ?? ($patient->user->status ?? 'active'),
                ]);
            }

            $patient->update([
                'phone' => $data['phone'],
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'gender' => $data['gender'] ?? null,
                'address' => $data['address'] ?? null,
                'blood_type' => $data['blood_type'] ?? null,
                'emergency_contact_name' => $data['emergency_contact_name'] ?? null,
                'emergency_contact_phone' => $data['emergency_contact_phone'] ?? null,
            ]);
        });

        return redirect()
            ->route('admin.patients.index')
            ->with('success', 'Patient updated successfully.');
    }

    public function destroy(Request $request, Patient $patient)
    {
        // This deletes the patient's account and records at every facility, so only an admin may do it.
        abort_unless($request->user()->isAdmin(), 403);

        $patient->loadMissing('user');

        if ($patient->user) {
            $patient->user->delete();
        } else {
            $patient->delete();
        }
        return redirect()->route('admin.patients.index')->with('success', 'Patient deleted.');
    }
}
