<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Department;
use App\Models\Encounter;
use App\Models\Facility;
use App\Models\HealthStaff;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\PatientFacilityConsent;
use App\Models\User;
use App\Models\VitalSign;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApiFacilityReadAccessTest extends TestCase
{
    use RefreshDatabase;

    private Facility $hospitalA;

    private Facility $hospitalB;

    private User $doctorA;

    private User $doctorB;

    private Patient $patient;

    private Appointment $appointment;

    private Encounter $encounter;

    private VitalSign $vitalSign;

    private LabOrder $labOrder;

    /**
     * One patient whose whole record is at Hospital B.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->hospitalA = $this->facility('A');
        $this->hospitalB = $this->facility('B');
        $this->doctorA = $this->staff('doctor', $this->hospitalA);
        $this->doctorB = $this->staff('doctor', $this->hospitalB);
        $this->patient = Patient::create(['user_id' => $this->user('patient', 'patient-b')->id]);

        $this->appointment = Appointment::create([
            'patient_id' => $this->patient->id,
            'facility_id' => $this->hospitalB->id,
            'appointment_date' => '2026-04-19',
            'appointment_time' => '09:00',
            'patient_name' => 'Patient B',
            'department' => 'General',
            'date' => '2026-04-19',
            'status' => 'scheduled',
        ]);
        $this->encounter = Encounter::create([
            'patient_id' => $this->patient->id,
            'facility_id' => $this->hospitalB->id,
            'encounter_type' => 'outpatient',
            'diagnosis' => 'Private diagnosis',
        ]);
        $this->vitalSign = VitalSign::create([
            'encounter_id' => $this->encounter->id,
            'heart_rate' => 72,
        ]);
        $this->labOrder = LabOrder::create([
            'patient_id' => $this->patient->id,
            'facility_id' => $this->hospitalB->id,
            'encounter_id' => $this->encounter->id,
            'status' => 'ordered',
            'ordered_at' => now(),
        ]);
    }

    public function test_staff_cannot_read_another_hospitals_records_without_consent(): void
    {
        $this->assertHiddenFrom($this->doctorA);
    }

    public function test_staff_can_read_their_own_hospitals_records(): void
    {
        $this->assertReadableBy($this->doctorB);
    }

    public function test_active_consent_opens_the_records_for_reading_only(): void
    {
        $this->consentTo($this->hospitalA);

        $this->assertReadableBy($this->doctorA);

        $this->patchJson("/api/encounters/{$this->encounter->id}", ['diagnosis' => 'Changed'])->assertForbidden();
        $this->patchJson("/api/appointments/{$this->appointment->id}", ['status' => 'cancelled'])->assertForbidden();
        $this->patchJson("/api/lab-orders/{$this->labOrder->id}", ['status' => 'completed'])->assertForbidden();
        $this->patchJson("/api/vital-signs/{$this->vitalSign->id}", ['heart_rate' => 100])->assertForbidden();
        $this->deleteJson("/api/vital-signs/{$this->vitalSign->id}")->assertForbidden();
        $this->postJson('/api/vital-signs', ['encounter_id' => $this->encounter->id, 'heart_rate' => 100])->assertForbidden();

        $this->assertSame('Private diagnosis', $this->encounter->fresh()->diagnosis);
        $this->assertSame(1, VitalSign::count());
    }

    public function test_revoked_or_expired_consent_closes_the_records_again(): void
    {
        $consent = $this->consentTo($this->hospitalA);

        $consent->update(['status' => 'revoked', 'revoked_at' => now()]);
        $this->assertHiddenFrom($this->doctorA);

        $consent->update(['status' => 'granted', 'revoked_at' => null, 'expires_at' => now()->subMinute()]);
        $this->assertHiddenFrom($this->doctorA);
    }

    public function test_consent_for_one_hospital_does_not_open_records_to_another(): void
    {
        $this->consentTo($this->facility('C'));

        $this->assertHiddenFrom($this->doctorA);
    }

    public function test_staff_can_change_their_own_hospitals_records_but_not_move_them(): void
    {
        Sanctum::actingAs($this->doctorB);

        $this->patchJson("/api/encounters/{$this->encounter->id}", ['diagnosis' => 'Updated'])
            ->assertOk()
            ->assertJsonPath('data.diagnosis', 'Updated');
        $this->patchJson("/api/vital-signs/{$this->vitalSign->id}", ['heart_rate' => 80])->assertOk();

        $this->patchJson("/api/encounters/{$this->encounter->id}", ['facility_id' => $this->hospitalA->id])
            ->assertUnprocessable();
        $this->patchJson("/api/appointments/{$this->appointment->id}", ['facility_id' => $this->hospitalA->id])
            ->assertUnprocessable();
    }

    public function test_changing_a_patient_profile_needs_active_consent(): void
    {
        Sanctum::actingAs($this->doctorB);
        $this->patchJson("/api/patients/{$this->patient->id}", ['blood_type' => 'O+'])->assertForbidden();

        $this->consentTo($this->hospitalB);
        $this->patchJson("/api/patients/{$this->patient->id}", ['blood_type' => 'O+'])->assertOk();
    }

    public function test_staff_without_a_staff_profile_see_nothing(): void
    {
        $this->consentTo($this->hospitalA);

        $this->assertHiddenFrom($this->user('doctor', 'no-profile'));
    }

    public function test_admin_can_read_every_hospital(): void
    {
        $this->assertReadableBy($this->user('admin', 'second-admin'));
    }

    public function test_patient_reads_own_records_and_not_those_of_others(): void
    {
        Sanctum::actingAs($this->patient->user);
        $this->getJson("/api/encounters/{$this->encounter->id}")->assertOk();
        $this->getJson("/api/lab-orders/{$this->labOrder->id}")->assertOk();

        $other = Patient::create(['user_id' => $this->user('patient', 'other-patient')->id]);
        Sanctum::actingAs($other->user);
        $this->getJson("/api/encounters/{$this->encounter->id}")->assertForbidden();
        $this->getJson('/api/encounters')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_staff_see_only_the_consents_given_to_their_own_hospital(): void
    {
        $consent = $this->consentTo($this->hospitalB);

        Sanctum::actingAs($this->staff('receptionist', $this->hospitalA));
        $this->getJson('/api/consents')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/consents/{$consent->id}")->assertForbidden();

        Sanctum::actingAs($this->staff('receptionist', $this->hospitalB));
        $this->getJson('/api/consents')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/consents/{$consent->id}")->assertOk();

        // The doctor role does not have the consents.view permission.
        Sanctum::actingAs($this->doctorB);
        $this->getJson("/api/consents/{$consent->id}")->assertForbidden();
    }

    private function assertHiddenFrom(User $user): void
    {
        Sanctum::actingAs($user);

        foreach ($this->endpoints() as $list => $id) {
            $this->getJson("/api/{$list}")->assertOk()->assertJsonMissing(['id' => $id]);
            $this->getJson("/api/{$list}/{$id}")->assertForbidden();
        }
        $this->getJson("/api/lab-orders?patient_id={$this->patient->id}")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/vital-signs?encounter_id={$this->encounter->id}")->assertOk()->assertJsonCount(0, 'data');
    }

    private function assertReadableBy(User $user): void
    {
        Sanctum::actingAs($user);

        foreach ($this->endpoints() as $list => $id) {
            $this->getJson("/api/{$list}")->assertOk()->assertJsonFragment(['id' => $id]);
            $this->getJson("/api/{$list}/{$id}")->assertOk()->assertJsonPath('data.id', $id);
        }
    }

    /**
     * @return array<string, int>
     */
    private function endpoints(): array
    {
        return [
            'patients' => $this->patient->id,
            'appointments' => $this->appointment->id,
            'encounters' => $this->encounter->id,
            'vital-signs' => $this->vitalSign->id,
            'lab-orders' => $this->labOrder->id,
        ];
    }

    private function consentTo(Facility $facility): PatientFacilityConsent
    {
        return PatientFacilityConsent::create([
            'patient_id' => $this->patient->id,
            'facility_id' => $facility->id,
            'status' => 'granted',
            'granted_at' => now(),
        ]);
    }

    private function facility(string $letter): Facility
    {
        return Facility::create([
            'facility_code' => "F-{$letter}",
            'name' => "Hospital {$letter}",
            'facility_type' => 'hospital',
        ]);
    }

    private function staff(string $role, Facility $facility): User
    {
        $name = "{$role}-{$facility->facility_code}";
        $user = $this->user($role, $name);
        $department = Department::firstOrCreate(
            ['facility_id' => $facility->id, 'department_code' => 'GEN'],
            ['name' => 'General']
        );

        HealthStaff::create([
            'user_id' => $user->id,
            'staff_code' => $name,
            'facility_id' => $facility->id,
            'department_id' => $department->id,
            'first_name' => $role,
            'last_name' => $facility->name,
            'role' => $role,
            'status' => 'active',
        ]);

        return $user;
    }

    private function user(string $role, string $name): User
    {
        $user = User::create([
            'name' => $name,
            'email' => strtolower($name).'@example.com',
            'password' => Hash::make('Password123!'),
            'role' => $role,
        ]);
        $user->assignRole($role);

        return $user;
    }
}
