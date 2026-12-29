<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Http\Requests\StorePatientRequest;
use App\Http\Requests\UpdatePatientRequest;
use App\Http\Resources\PatientResource;
use App\Services\StaffScopeService;

class PatientController extends Controller
{
    public function __construct(private readonly StaffScopeService $staffScopeService)
    {
    }

    public function index()
    {
        abort_unless(request()->user()->can('patients.view'), 403);

        $patients = $this->staffScopeService
            ->limitToReadablePatients(Patient::query()->with('user'), request()->user())
            ->latest()
            ->paginate(10);

        return PatientResource::collection($patients);
    }

    
    public function store(StorePatientRequest $request)
    {
        abort_unless($request->user()->can('patients.create'), 403);

        $patient = Patient::create($request->validated());

        return (new PatientResource($patient->load('user')))
            ->response()
            ->setStatusCode(201);

    }

    
    public function show(Patient $patient)
    {
        abort_unless(request()->user()->can('patients.view'), 403);
        abort_unless($this->staffScopeService->canReadPatient(request()->user(), $patient), 403);

        return new PatientResource($patient->load('user'));
    }

    
    public function update(UpdatePatientRequest $request, Patient $patient)
    {
        abort_unless($request->user()->can('patients.update'), 403);
        abort_unless($this->staffScopeService->canChangePatient($request->user(), $patient), 403);

        $patient->update($request->validated());

        return new PatientResource($patient->load('user'));
    }

    
    public function destroy(Patient $patient)
    {
        abort_unless(request()->user()->can('patients.delete'), 403);
        abort_unless($this->staffScopeService->canChangePatient(request()->user(), $patient), 403);

        $patient->delete();
        return response()->json(['message' => 'Patient deleted']);
    }
}
