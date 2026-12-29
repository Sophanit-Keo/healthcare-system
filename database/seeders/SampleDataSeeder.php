<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\Doctor;
use App\Models\Facility;
use App\Models\HealthStaff;
use App\Models\Patient;
use App\Models\PatientFacilityConsent;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class SampleDataSeeder extends Seeder
{
    public function run(): void
    {
        $firstNames = ['James', 'Emily', 'Michael', 'Sarah', 'David', 'Jessica', 'Daniel', 'Laura', 'Chris', 'Amanda'];
        $lastNames  = ['Smith', 'Johnson', 'Williams', 'Brown', 'Jones', 'Garcia', 'Miller', 'Davis', 'Wilson', 'Taylor'];
        $departments = ['General Health', 'Cardiology', 'Dental', 'Neurology', 'Orthopaedics'];
        $genders = ['male', 'female'];
        $facility = Facility::query()->orderBy('id')->first();
        $departmentId = Department::query()->where('facility_id', $facility?->id)->orderBy('id')->value('id');

        foreach ($firstNames as $i => $fn) {
            $ln   = $lastNames[$i];
            $user = User::firstOrCreate(
                ['email' => strtolower("{$fn}.{$ln}{$i}@patient.com")],
                [
                    'name'     => "$fn $ln",
                    'password' => Hash::make('password'),
                    'role'     => 'patient',
                ]
            );
            $patient = Patient::firstOrCreate(
                ['user_id' => $user->id],
                [
                    'phone'         => '+855 0' . rand(10, 99) . ' ' . rand(100, 999) . ' ' . rand(100, 999),
                    'date_of_birth' => now()->subYears(rand(20, 60))->format('Y-m-d'),
                    'gender'        => $genders[$i % 2],
                ]
            );

            // Every second patient shares with the hospital, so staff see some patients but not all.
            if ($facility && $i % 2 === 0) {
                PatientFacilityConsent::firstOrCreate(
                    ['patient_id' => $patient->id, 'facility_id' => $facility->id],
                    ['status' => 'granted', 'granted_at' => now()]
                );
            }
        }

        $docFirst = ['Alex', 'Maria', 'Robert', 'Linda', 'Kevin', 'Susan', 'Mark', 'Patricia', 'Steven', 'Karen'];
        $docLast  = ['Clark', 'Lewis', 'Lee', 'Walker', 'Hall', 'Allen', 'Young', 'Hernandez', 'King', 'Wright'];
        $statuses = ['available', 'available', 'onleave', 'unavailable', 'available'];

        foreach ($docFirst as $i => $fn) {
            $ln   = $docLast[$i];
            $user = User::firstOrCreate(
                ['email' => strtolower("{$fn}.{$ln}{$i}@doctor.com")],
                [
                    'name'     => "$fn $ln",
                    'password' => Hash::make('password'),
                    'role'     => 'doctor',
                ]
            );
            Doctor::firstOrCreate(
                ['email' => $user->email],
                [
                    'first_name'          => $fn,
                    'last_name'           => $ln,
                    'phone'               => '+855 0' . rand(10, 99) . ' ' . rand(100, 999) . ' ' . rand(100, 999),
                    'specialization'      => $departments[$i % count($departments)],
                    'status'              => $statuses[$i % count($statuses)],
                    'years_of_experience' => rand(2, 25),
                    'consultation_fee'    => rand(30, 200),
                    'schedule_load'       => rand(20, 90),
                    'biography_note'      => 'Experienced specialist with a strong background in patient care.',
                ]
            );

            if ($facility && $departmentId) {
                HealthStaff::firstOrCreate(
                    ['user_id' => $user->id],
                    [
                        'staff_code'    => 'DOC-' . str_pad((string) $user->id, 5, '0', STR_PAD_LEFT),
                        'facility_id'   => $facility->id,
                        'department_id' => $departmentId,
                        'first_name'    => $fn,
                        'last_name'     => $ln,
                        'email'         => $user->email,
                        'role'          => 'doctor',
                        'status'        => 'active',
                    ]
                );
            }
        }
    }
}
