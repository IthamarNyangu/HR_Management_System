<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Employee;
use App\Models\EmploymentStatus;
use App\Models\JobOpening;
use App\Models\JobTitle;
use App\Models\Project;
use App\Models\Province;
use App\Models\RecruitmentRequest;
use App\Models\Role;
use App\Models\StaffEstablishmentPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class RecruitmentTrackerTest extends TestCase
{
    use RefreshDatabase;

    public function test_tracker_import_preserves_real_references_and_reviews_bad_rows(): void
    {
        $admin = $this->user('Admin');
        Project::create(['name' => 'RTCZ', 'code' => 'RTCZ', 'is_active' => true]);
        $afghs = Project::create(['name' => 'AFGHS', 'code' => 'AFGHS', 'is_active' => true]);
        JobOpening::create([
            'reference_no' => 'RTCZ26-001', 'title' => 'Test Accountant',
            'slug' => 'test-accountant', 'visibility' => 'internal', 'status' => 'draft',
            'closing_date' => today()->addWeek()->toDateString(),
        ]);
        Mail::fake();
        $upload = $this->workbook([
            ['RTCZ26 - 001', 'RTC Zambia', 'Head of Research', '', '', '', '', 1, 'Closed', 'Filled', '2026-09-20'],
            ['RTCZ26 - 034', 'SCM', 'Supply Chain Officer', '', '', '', '', 2, 'Open', 'Advertisement Stage', '2026-09-22'],
            ['RTCZ26 - 034', 'Action HIV', 'Supply Systems Specialist', '', '', '', '', 1, 'Open', 'Advertisement Stage', '2026-09-22'],
            ['RTCZ26 - 035', 'SCM', 'Logistics Analyst', '', '', '', '', 1, 'Open', 'Advertisement Stage', '26-Nov225'],
            ['', 'SCM', 'Incomplete Request', '', '', '', '', 1, 'Open'],
        ]);

        $first = $this->actingAs($admin)->post(route('recruitment.tracker.import.preview'), ['workbook' => $upload]);
        $first->assertOk()->assertSee('3 ready to import')->assertSee('Correct the date in K5');
        $this->assertDatabaseCount('recruitment_requests', 0);
        $this->post(route('recruitment.tracker.import.store'), ['token' => $first->viewData('token')])
            ->assertRedirect(route('recruitment.tracker.index'));
        $this->assertDatabaseHas('recruitment_requests', ['reference_no' => 'RTCZ26-001', 'title' => 'Head of Research']);
        $this->assertDatabaseHas('recruitment_requests', ['reference_no' => 'RTCZ26-034', 'project_id' => $afghs->id, 'source_grant' => 'SCM']);
        $this->assertDatabaseHas('recruitment_requests', ['reference_no' => 'RTCZ26-034', 'project_id' => $afghs->id, 'source_grant' => 'Action HIV']);
        $this->post(route('recruitment.tracker.import.preview'), ['workbook' => $upload])->assertOk()->assertSee('0 ready to import');
        $this->assertDatabaseCount('recruitment_requests', 3);
        $this->assertDatabaseHas('job_openings', ['reference_no' => 'RTCZ26-001', 'title' => 'Test Accountant']);
        Mail::assertNothingSent();
    }

    public function test_reporting_range_can_include_requests_that_carried_into_it(): void
    {
        $project = Project::create(['name' => 'AFGHS', 'code' => 'AFGHS', 'is_active' => true]);
        $base = ['project_id' => $project->id, 'reference_no' => 'RTCZ26-034', 'positions_requested' => 1];
        RecruitmentRequest::create($base + ['title' => 'Ongoing from September', 'status' => 'Open', 'approved_documents_received_on' => '2026-09-20']);
        RecruitmentRequest::create($base + ['title' => 'Opened in October', 'status' => 'Open', 'advertised_on' => '2026-10-04']);
        RecruitmentRequest::create($base + ['title' => 'Closed in September', 'status' => 'Closed', 'approved_documents_received_on' => '2026-09-20', 'completed_on' => '2026-09-30']);
        RecruitmentRequest::create($base + ['title' => 'Legacy Without Dates', 'status' => 'Open']);

        $period = ['from' => '2026-10-01', 'to' => '2026-10-31'];
        $this->actingAs($this->user('Admin'))
            ->get(route('recruitment.tracker.index', $period))
            ->assertOk()->assertSee('Opened in October')->assertDontSee('Ongoing from September');
        $this->get(route('recruitment.tracker.index', $period + ['carryover' => 1]))
            ->assertOk()->assertSee('Ongoing from September')->assertSee('Opened in October')
            ->assertDontSee('Closed in September')->assertDontSee('Legacy Without Dates');
    }

    public function test_confirmed_starts_fill_a_request_one_at_a_time(): void
    {
        $project = Project::create(['name' => 'AFGHS', 'code' => 'AFGHS', 'is_active' => true]);
        $province = Province::create(['name' => 'Northern', 'code' => 'NOR', 'is_active' => true]);
        $district = District::create(['name' => 'Kasama', 'code' => 'KAS', 'province_id' => $province->id, 'is_active' => true]);
        $active = EmploymentStatus::where('code', 'ACTIVE')->sole();
        foreach (['E197', 'E198'] as $number) {
            Employee::create([
                'employee_no' => $number, 'first_name' => 'Test', 'last_name' => $number,
                'project_id' => $project->id, 'province_id' => $province->id,
                'district_id' => $district->id, 'employment_status_id' => $active->id,
            ]);
        }
        $admin = $this->user('Admin');
        $this->actingAs($admin)->get(route('recruitment.tracker.create'))->assertOk();
        $this->post(route('recruitment.tracker.store'), [
            'reference_no' => 'RTCZ26-045', 'title' => 'Clinic Assistants',
            'project_id' => $project->id, 'province_id' => $province->id,
            'positions_requested' => 2, 'status' => 'Open', 'stage' => 'Awaiting start',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $item = RecruitmentRequest::sole();
        $this->get(route('recruitment.tracker.show', $item))->assertOk()->assertSee('0 of 2 positions');
        $start = ['employee_no' => 'E197', 'started_on' => today()->toDateString()];
        $this->post(route('recruitment.tracker.starts.store', $item), $start)->assertSessionHasNoErrors();
        $this->assertSame('Open', $item->fresh()->status);
        $this->post(route('recruitment.tracker.starts.store', $item), $start)->assertSessionHasErrors('employee_no');
        $this->post(route('recruitment.tracker.starts.store', $item), ['employee_no' => 'E198'] + $start)->assertSessionHasNoErrors();
        $this->assertSame('Closed', $item->fresh()->status);
        $this->assertSame('Filled', $item->fresh()->stage);
        $this->assertSame(2, $item->starts()->count());
    }

    public function test_request_can_be_linked_to_an_approved_establishment_line_later(): void
    {
        $afghs = Project::create(['name' => 'AFGHS', 'code' => 'AFGHS', 'is_active' => true]);
        $rtcz = Project::create(['name' => 'RTCZ', 'code' => 'RTCZ', 'is_active' => true]);
        $jobTitle = JobTitle::create(['name' => 'Pharmacy Technician', 'is_active' => true]);
        $plan = StaffEstablishmentPlan::create([
            'reference_no' => 'EST-2026-0123', 'title' => 'AFGHS budget',
            'project_id' => $afghs->id, 'status' => 'draft', 'effective_month' => '2026-12-01',
        ]);
        $line = $plan->lines()->create(['job_title_id' => $jobTitle->id, 'budgeted_positions' => 3]);
        $payload = [
            'reference_no' => 'RTCZ26-120', 'title' => $jobTitle->name,
            'project_id' => $afghs->id, 'job_title_id' => $jobTitle->id,
            'positions_requested' => 2, 'status' => 'Open',
        ];

        $this->actingAs($this->user('HR Manager'))->post(route('recruitment.tracker.store'), $payload)->assertRedirect();
        $item = RecruitmentRequest::sole();
        $this->assertNull($item->staff_establishment_line_id);
        $link = ['staff_establishment_line_id' => $line->id];
        $this->put(route('recruitment.tracker.update', $item), $link + $payload)
            ->assertSessionHasErrors('staff_establishment_line_id');

        $plan->update(['status' => 'approved']);
        $this->put(route('recruitment.tracker.update', $item), $link + ['project_id' => $rtcz->id] + $payload)
            ->assertSessionHasErrors('staff_establishment_line_id');
        $this->put(route('recruitment.tracker.update', $item), $link + $payload)
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($line->id, $item->fresh()->staff_establishment_line_id);
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => $role], ['code' => strtoupper($role), 'is_active' => true])->id,
            'is_active' => true,
            'must_change_password' => false,
        ]);
    }

    private function workbook(array $rows): UploadedFile
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Tracker')->fromArray([
            'Request to Hire Reference Number', 'Grant', 'Position Description', 'Occupational Category',
            'Recruiting HR Representative', 'Line Manager', 'Contract Type', 'Number of Positions to Fill',
            'Status of Position', 'Current Recruitment Stage',
        ])->fromArray($rows, null, 'A2');
        $file = UploadedFile::fake()->create('tracker.xlsx');
        (new Xlsx($book))->save($file->getPathname());
        $book->disconnectWorksheets();

        return $file;
    }
}
