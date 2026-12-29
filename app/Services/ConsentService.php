<?php

namespace App\Services;

use App\Models\Patient;
use App\Models\PatientFacilityConsent;

class ConsentService
{
    public function hasActiveFacilityConsent(Patient $patient, int $facilityId): bool
    {
        return PatientFacilityConsent::query()
            ->where('patient_id', $patient->id)
            ->where('facility_id', $facilityId)
            ->active()
            ->exists();
    }
}

