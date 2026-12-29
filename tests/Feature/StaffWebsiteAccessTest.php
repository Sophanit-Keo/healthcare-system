<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Department;
use App\Models\Encounter;
use App\Models\Facility;
use App\Models\HealthStaff;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\Message;
use App\Models\Patient;
use App\Models\PatientFacilityConsent;
use App\Models\Prescription;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StaffWebsiteAccessTest extends TestCase
{
    use RefreshDatabase;

    private const PATIENT_NAME = 'Sokha Private';

    private Facility $hospitalA;

    private Facility $hospitalB;

    private User $doctorA;

    private User $doctorB;

    private Patient $patient;

    private Appointment $appointment;

    private Encounter $encounter;

    private LabOrder $labOrder;

    private LabOrderItem $labItem;

    /**
     * One patient whose whole record is at Hospital B.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->hospitalA = $this->facility('A');
        $this->hospitalB = $this->facility('B');
        $this->doctorA = $this->doctor($this->hospitalA);
        $this->doctorB = $this->doctor($this->hospitalB);
        $this->patient = Patient::create(['user_id' => $this->user('patient', self::PATIENT_NAME)->id, 'phone' => '012000111']);

        $this->appointment = Appointment::create([
            'patient_id' => $this->patient->id,
            'facility_id' => $this->hospitalB->id,
            'appointment_date' => now()->toDateString(),
            'appointment_time' => '09:00',
            'patient_name' => self::PATIENT_NAME,
            'department' => 'General',
            'date' => now()->toDateString(),
            'status' => 'scheduled',
        ]);
        $this->encounter = Encounter::create([
            'patient_id' => $this->patient->id,
            'facility_id' => $this->hospitalB->id,
            'encounter_type' => 'outpatient',
            'diagnosis' => 'Private diagnosis',
            'started_at' => now(),
        ]);
        $this->labOrder = LabOrder::create([
            'patient_id' => $this->patient->id,
            'facility_id' => $this->hospitalB->id,
            'encounter_id' => $this->encounter->id,
            'status' => 'ordered',
            'ordered_at' => now(),
        ]);
        $this->labItem = LabOrderItem::create([
            'lab_order_id' => $this->labOrder->id,
            'test_name' => 'Glucose',
            'result' => '95',
        ]);
    }

    public function test_doctor_cannot_open_another_hospitals_records(): void
    {
        $this->actingAs($this->doctorA);

        foreach ($this->pagesThatNamePatients() as $page) {
            $this->get($page)->assertOk()->assertDontSee(self::PATIENT_NAME);
        }
        foreach ($this->recordPages() as $page) {
            $this->get($page)->assertForbidden();
        }
    }

    public function test_doctor_can_open_records_of_own_hospital(): void
    {
        $this->actingAs($this->doctorB);

        foreach ($this->pagesThatNamePatients() as $page) {
            $this->get($page)->assertOk()->assertSee(self::PATIENT_NAME);
        }
        foreach ($this->recordPages() as $page) {
            $this->get($page)->assertOk();
        }
    }

    public function test_consent_opens_records_for_reading_only_and_revoking_closes_them(): void
    {
        $consent = $this->consentTo($this->hospitalA);
        $this->actingAs($this->doctorA);

        foreach ($this->recordPages() as $page) {
            $this->get($page)->assertOk();
        }

        $this->get(route('admin.appointments.edit', $this->appointment))->assertForbidden();
        $this->get(route('admin.encounters.edit', $this->encounter))->assertForbidden();
        $this->get(route('admin.lab-orders.edit', $this->labOrder))->assertForbidden();
        $this->put(route('admin.encounters.update', $this->encounter), ['diagnosis' => 'Changed'])->assertForbidden();
        $this->put(route('admin.lab-orders.update', $this->labOrder), ['status' => 'completed'])->assertForbidden();
        $this->put(route('admin.appointments.update', $this->appointment), ['status' => 'cancelled'])->assertForbidden();
        $this->delete(route('admin.appointments.destroy', $this->appointment))->assertForbidden();
        $this->assertModelExists($this->appointment);

        $consent->update(['status' => 'revoked', 'revoked_at' => now()]);

        foreach ($this->recordPages() as $page) {
            $this->get($page)->assertForbidden();
        }
    }

    public function test_patient_page_shows_only_the_records_the_doctor_may_read(): void
    {
        // The patient also visited Hospital A, but did not share the record of Hospital B.
        Appointment::create([
            'patient_id' => $this->patient->id,
            'facility_id' => $this->hospitalA->id,
            'appointment_date' => now()->toDateString(),
            'appointment_time' => '10:00',
            'patient_name' => self::PATIENT_NAME,
            'department' => 'General',
            'date' => now()->toDateString(),
            'status' => 'scheduled',
        ]);
        $this->consentTo($this->hospitalB);

        $page = $this->actingAs($this->doctorA)->get(route('admin.patients.show', $this->patient))->assertOk();
        $patient = $page->viewData('patient');

        $this->assertCount(1, $patient->appointments);
        $this->assertSame($this->hospitalA->id, $patient->appointments->first()->facility_id);
        $this->assertCount(0, $patient->encounters);
        $this->assertCount(0, $patient->labOrders);
        $this->assertCount(0, $patient->facilityConsents);
    }

    public function test_doctor_cannot_book_without_consent_or_for_another_hospital(): void
    {
        $this->actingAs($this->doctorA);
        $booking = [
            'patient_id' => $this->patient->id,
            'facility_id' => $this->hospitalA->id,
            'appointment_date' => now()->addDay()->toDateString(),
            'appointment_time' => '09:00',
        ];

        $this->post(route('admin.appointments.store'), $booking)->assertSessionHasErrors('facility_id');

        $this->consentTo($this->hospitalA);
        $this->post(route('admin.appointments.store'), ['facility_id' => $this->hospitalB->id] + $booking)
            ->assertSessionHasErrors('facility_id');
        $this->assertSame(1, Appointment::count());

        $this->post(route('admin.appointments.store'), $booking)->assertSessionHasNoErrors();
        $this->assertSame(2, Appointment::count());
    }

    public function test_doctor_can_update_an_appointment_the_patient_booked_without_a_new_consent(): void
    {
        $this->actingAs($this->doctorB)
            ->put(route('admin.appointments.update', $this->appointment), [
                'patient_id' => $this->patient->id,
                'facility_id' => $this->hospitalB->id,
                'appointment_date' => now()->toDateString(),
                'appointment_time' => '11:00',
                'status' => 'completed',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('completed', $this->appointment->fresh()->status);
    }

    public function test_only_an_admin_can_delete_a_patient(): void
    {
        $this->consentTo($this->hospitalB);
        $this->actingAs($this->doctorB)->delete(route('admin.patients.destroy', $this->patient))->assertForbidden();
        $this->assertModelExists($this->patient);

        $this->actingAs($this->user('admin', 'Second Admin'))
            ->delete(route('admin.patients.destroy', $this->patient))
            ->assertRedirect();
        $this->assertModelMissing($this->patient);
    }

    public function test_doctor_prescribes_only_for_patients_the_doctor_may_read(): void
    {
        $prescription = [
            'user_id' => $this->patient->user_id,
            'medication' => 'Paracetamol',
            'start_date' => now()->toDateString(),
        ];

        $this->actingAs($this->doctorA)->post(route('doctor.prescriptions.store'), $prescription)->assertForbidden();
        $this->assertSame(0, Prescription::count());

        $this->actingAs($this->doctorB)->post(route('doctor.prescriptions.store'), $prescription)->assertRedirect();
        $this->assertSame(1, Prescription::count());
    }

    public function test_doctor_can_answer_a_patient_who_wrote_first(): void
    {
        $answer = ['receiver_id' => $this->patient->user_id, 'subject' => 'Hello', 'body' => 'Hello'];

        $this->actingAs($this->doctorA)->post(route('doctor.send-message'), $answer)->assertForbidden();

        Message::create([
            'sender_id' => $this->patient->user_id,
            'receiver_id' => $this->doctorA->id,
            'subject' => 'Question',
            'body' => 'Question',
            'is_read' => false,
        ]);
        $this->get(route('doctor.chat'))->assertOk()->assertSee(self::PATIENT_NAME);
        $this->post(route('doctor.send-message'), $answer)->assertRedirect();
    }

    public function test_admin_by_role_column_still_sees_every_hospital(): void
    {
        $admin = User::create([
            'name' => 'Column Admin',
            'email' => 'column-admin@example.com',
            'password' => Hash::make('Password123!'),
            'role' => 'admin',
        ]);

        $this->actingAs($admin)->get(route('admin.patients.index'))->assertOk()->assertSee(self::PATIENT_NAME);
        $this->actingAs($admin)->get(route('admin.appointments.show', $this->appointment))->assertOk();
    }

    public function test_patient_cannot_write_visits_or_lab_orders_through_the_api(): void
    {
        Sanctum::actingAs($this->patient->user);

        $this->getJson("/api/encounters/{$this->encounter->id}")->assertOk();
        $this->getJson("/api/lab-orders/{$this->labOrder->id}")->assertOk();

        $this->patchJson("/api/encounters/{$this->encounter->id}", ['diagnosis' => 'I am fine'])->assertForbidden();
        $this->patchJson("/api/lab-orders/{$this->labOrder->id}", [
            'items' => [['id' => $this->labItem->id, 'result' => '5']],
        ])->assertForbidden();
        $this->deleteJson("/api/encounters/{$this->encounter->id}")->assertForbidden();
        $this->deleteJson("/api/lab-orders/{$this->labOrder->id}")->assertForbidden();
        $this->postJson('/api/encounters', ['patient_id' => $this->patient->id, 'diagnosis' => 'Healthy'])->assertForbidden();
        $this->postJson('/api/lab-orders', ['patient_id' => $this->patient->id])->assertForbidden();

        $this->assertSame('Private diagnosis', $this->encounter->fresh()->diagnosis);
        $this->assertSame('95', $this->labItem->fresh()->result);
        $this->assertSame(1, Encounter::count());
        $this->assertSame(1, LabOrder::count());
    }

    public function test_sample_data_gives_the_demo_doctor_some_patients_but_not_all(): void
    {
        $this->seed(DatabaseSeeder::class);

        $doctor = User::where('email', 'alex.clark0@doctor.com')->firstOrFail();
        $total = $this->actingAs($doctor)->get(route('admin.patients.index'))->assertOk()->viewData('patients')->total();

        $this->assertSame(5, $total);
    }

    /**
     * @return array<int, string>
     */
    private function pagesThatNamePatients(): array
    {
        return [
            route('admin.dashboard'),
            route('admin.patients.index'),
            route('admin.appointments.index'),
            route('admin.appointments.create'),
            route('admin.encounters.index'),
            route('admin.encounters.create'),
            route('admin.lab-orders.index'),
            route('admin.lab-orders.create'),
            route('doctor.prescriptions.create'),
            route('doctor.chat'),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function recordPages(): array
    {
        return [
            route('admin.patients.show', $this->patient),
            route('admin.appointments.show', $this->appointment),
            route('admin.encounters.show', $this->encounter),
            route('admin.lab-orders.show', $this->labOrder),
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

    private function doctor(Facility $facility): User
    {
        $user = $this->user('doctor', "Doctor {$facility->facility_code}");
        $department = Department::create([
            'facility_id' => $facility->id,
            'department_code' => 'GEN',
            'name' => 'General',
        ]);

        HealthStaff::create([
            'user_id' => $user->id,
            'staff_code' => "DOC-{$facility->facility_code}",
            'facility_id' => $facility->id,
            'department_id' => $department->id,
            'first_name' => 'Doctor',
            'last_name' => $facility->name,
            'role' => 'doctor',
            'status' => 'active',
        ]);

        return $user;
    }

    private function user(string $role, string $name): User
    {
        $user = User::create([
            'name' => $name,
            'email' => str($name)->slug().'@example.com',
            'password' => Hash::make('Password123!'),
            'role' => $role,
        ]);
        $user->assignRole($role);

        return $user;
    }
}
