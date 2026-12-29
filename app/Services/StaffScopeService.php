<?php

namespace App\Services;

use App\Models\Patient;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class StaffScopeService
{
    public function enforceFacilityScope(User $user, ?int $facilityId): void
    {
        if ($user->isAdmin()) {
            return;
        }

        $staff = $user->healthStaff;
        if (! $staff) {
            throw ValidationException::withMessages([
                'staff' => ['Staff profile not found for this account.'],
            ]);
        }

        if (! $facilityId) {
            throw ValidationException::withMessages([
                'facility_id' => ['Facility is required for staff-scoped actions.'],
            ]);
        }

        if ((int) $staff->facility_id !== (int) $facilityId) {
            throw ValidationException::withMessages([
                'facility_id' => ['You are not scoped to this facility.'],
            ]);
        }
    }

    /**
     * Limit appointments, encounters or lab orders to the ones this staff member may read:
     * records of their own facility, and records of patients who gave that facility an active consent.
     */
    public function limitToReadableRecords(Builder $query, User $user): Builder
    {
        if ($user->isAdmin()) {
            return $query;
        }

        $facilityId = $this->facilityIdOf($user);
        if (! $facilityId) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $q) use ($facilityId) {
            $q->where('facility_id', $facilityId)
                ->orWhereHas('patient', fn (Builder $patient) => $this->whereConsentedTo($patient, $facilityId));
        });
    }

    /**
     * Limit patients to the ones this staff member may read:
     * patients with an active consent for their facility, or with a record there.
     */
    public function limitToReadablePatients(Builder $query, User $user): Builder
    {
        if ($user->isAdmin()) {
            return $query;
        }

        $facilityId = $this->facilityIdOf($user);
        if (! $facilityId) {
            return $query->whereRaw('1 = 0');
        }

        $atFacility = fn (Builder $record) => $record->where('facility_id', $facilityId);

        return $query->where(function (Builder $q) use ($facilityId, $atFacility) {
            $this->whereConsentedTo($q, $facilityId)
                ->orWhereHas('appointments', $atFacility)
                ->orWhereHas('encounters', $atFacility)
                ->orWhereHas('labOrders', $atFacility);
        });
    }

    /**
     * Limit user accounts to the ones of patients this staff member may read.
     */
    public function limitToReadablePatientAccounts(Builder $query, User $user): Builder
    {
        return $query->whereHas('patient', fn (Builder $patient) => $this->limitToReadablePatients($patient, $user));
    }

    public function canReadRecord(User $user, Model $record): bool
    {
        return $this->limitToReadableRecords($record->newQuery()->whereKey($record->getKey()), $user)->exists();
    }

    /**
     * True when the record belongs to the staff member's own facility (always true for admins).
     * A consent lets another facility read a record, but only its own facility may change it.
     */
    public function isAtOwnFacility(User $user, Model $record): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        $facilityId = $this->facilityIdOf($user);

        return $facilityId !== null && $facilityId === (int) $record->facility_id;
    }

    public function canReadPatient(User $user, Patient $patient): bool
    {
        return $this->limitToReadablePatients(Patient::query()->whereKey($patient->id), $user)->exists();
    }

    /**
     * A patient profile belongs to no facility, so changing it needs an active consent.
     */
    public function canChangePatient(User $user, Patient $patient): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        $facilityId = $this->facilityIdOf($user);

        return $facilityId !== null
            && $this->whereConsentedTo(Patient::query()->whereKey($patient->id), $facilityId)->exists();
    }

    public function facilityIdOf(User $user): ?int
    {
        $facilityId = $user->healthStaff?->facility_id;

        return $facilityId ? (int) $facilityId : null;
    }

    private function whereConsentedTo(Builder $patients, int $facilityId): Builder
    {
        return $patients->whereHas(
            'facilityConsents',
            fn (Builder $consent) => $consent->where('facility_id', $facilityId)->active()
        );
    }
}
