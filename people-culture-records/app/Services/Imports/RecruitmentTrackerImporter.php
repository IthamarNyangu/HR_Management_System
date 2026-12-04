<?php

namespace App\Services\Imports;

use App\Models\JobTitle;
use App\Models\Project;
use App\Models\RecruitmentRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class RecruitmentTrackerImporter
{
    private const PROJECTS = [
        'action hiv' => 'AFGHS', 'scm' => 'AFGHS', 'supply chain management' => 'AFGHS',
        'afghs' => 'AFGHS', 'rtc zambia' => 'RTCZ', 'rtcz' => 'RTCZ',
    ];

    private const DATES = [
        'K' => 'approved_documents_received_on', 'L' => 'advertised_on', 'M' => 'advert_closed_on',
        'N' => 'shortlist_sent_on', 'O' => 'shortlist_received_on', 'P' => 'interviews_on',
        'Q' => 'selected_on', 'T' => 'offer_decided_on',
    ];

    public function preview(string $path, string $filename): array
    {
        $reader = new Xlsx;
        $reader->setReadDataOnly(true)->setLoadSheetsOnly('Tracker');
        $info = collect($reader->listWorksheetInfo($path))->firstWhere('worksheetName', 'Tracker');
        if (! $info || $info['totalRows'] > 2500 || $info['totalColumns'] > 150) {
            throw new InvalidArgumentException('Use the HR recruitment workbook with a Tracker tab of up to 2,500 rows and 150 columns.');
        }
        $previousCalendar = Date::getExcelCalendar();
        $workbook = $reader->load($path);
        try {
            $sheet = $workbook->getSheetByName('Tracker');
            foreach (['A1' => 'Request to Hire Reference Number', 'B1' => 'Grant', 'C1' => 'Position Description', 'H1' => 'Number of Positions to Fill', 'I1' => 'Status of Position', 'J1' => 'Current Recruitment Stage'] as $cell => $expected) {
                if (Str::squish((string) $sheet->getCell($cell)->getValue()) !== $expected) {
                    throw new InvalidArgumentException('The Tracker tab headers do not match the HR workbook at '.$cell.'.');
                }
            }

            $projects = Project::where('is_active', true)->get()->keyBy('name');
            $titles = JobTitle::where('is_active', true)->get()->groupBy(fn (JobTitle $title) => $this->keyText($title->name));
            $known = $this->existingKeys();
            $rows = [];
            foreach (range(2, max(2, $info['totalRows'])) as $row) {
                $cells = [];
                foreach (range('A', 'W') as $column) {
                    $cells[$column] = trim((string) $sheet->getCell($column.$row)->getValue());
                }
                if (! array_filter($cells, 'strlen')) {
                    continue;
                }
                $rows[] = $this->makeRow($cells, $row, $filename, $projects, $titles);
            }

            $fileKeys = array_count_values(array_filter(array_column($rows, 'key')));
            foreach ($rows as &$row) {
                if ($row['key'] && $fileKeys[$row['key']] > 1) {
                    $row['issues'][] = 'The same reference, role and project appear more than once in this workbook.';
                }
                if (! $row['issues'] && isset($known[$row['key']])) {
                    $row['issues'][] = 'Already in the tracker. Existing values will be kept.';
                }
            }
            unset($row);

            return $rows;
        } finally {
            $workbook->disconnectWorksheets();
            Date::setExcelCalendar($previousCalendar);
        }
    }

    public function commit(array $preview, ?int $userId): int
    {
        return DB::transaction(function () use ($preview, $userId) {
            $known = $this->existingKeys();
            $count = 0;
            foreach ($preview as $row) {
                if ($row['issues'] || isset($known[$row['key']])) {
                    continue;
                }
                $request = RecruitmentRequest::firstOrCreate(['source_key' => $row['key']], Arr::except($row['data'], ['project_name']) + [
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);
                $count += (int) $request->wasRecentlyCreated;
                $known[$row['key']] = true;
            }

            return $count;
        });
    }

    private function makeRow(array $cells, int $row, string $filename, $projects, $titles): array
    {
        $issues = [];
        $reference = $this->reference($cells['A']);
        if (! preg_match('/^RTCZ\d{2}-\d+$/', $reference)) {
            $issues[] = 'Enter one valid Request to Hire reference.';
        }
        $projectName = self::PROJECTS[$this->keyText($cells['B'])] ?? null;
        $project = $projects->get($projectName);
        if (! $project) {
            $issues[] = 'Choose an active AFGHS or RTCZ project.';
        }
        if ($cells['C'] === '') {
            $issues[] = 'Enter the position title.';
        }
        $positions = filter_var($cells['H'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($positions === false) {
            $issues[] = 'Enter a positive whole number of positions.';
        }
        $status = Str::headline($cells['I']);
        if (! in_array($status, ['Open', 'On Hold', 'Closed', 'Cancelled'], true)) {
            $issues[] = 'Confirm the request status.';
        }
        foreach (array_merge(range('A', 'G'), ['I', 'J', 'R', 'S', 'U', 'V']) as $column) {
            if (mb_strlen($cells[$column]) > 255 || str_starts_with($cells[$column], '=')) {
                $issues[] = "Enter plain text of up to 255 characters in column {$column}.";
            }
        }
        if (mb_strlen($cells['W']) > 5000 || str_starts_with($cells['W'], '=')) {
            $issues[] = 'Enter plain comments of up to 5,000 characters in column W.';
        }
        $dates = [];
        foreach (self::DATES as $column => $field) {
            $dates[$field] = $this->date($cells[$column]);
            if ($cells[$column] !== '' && ! $dates[$field]) {
                $issues[] = "Correct the date in {$column}{$row}.";
            }
        }
        $orderedDates = array_values(array_filter(array_values($dates)));
        $sorted = $orderedDates;
        sort($sorted);
        if ($orderedDates !== $sorted) {
            $issues[] = 'Verify the milestone dates. They are out of order.';
        }
        if ($status === 'Closed' && in_array($this->keyText($cells['J']), ['offer', 'offer stage'], true)) {
            $issues[] = 'Confirm whether this request is closed or still at offer stage.';
        }

        $key = $reference && $project && $cells['C'] !== '' ? $this->key($reference, $project->id, $cells['C']) : null;
        $titleMatches = $titles->get($this->keyText($cells['C']));
        $stage = match ($this->keyText($cells['J'])) {
            '' => null,
            'advertisement', 'advert stage', 'advertisement stage' => 'Advertising',
            'long listing stage', 'long list stage' => 'Longlisting',
            'shortlisting stage' => 'Shortlisting',
            'interview', 'interview stage' => 'Interviews',
            'offer', 'offer stage' => $this->keyText($cells['S']) === 'accepted' ? 'Awaiting start' : 'Offer',
            'filled', 'position filled' => 'Filled',
            default => $cells['J'],
        };

        return [
            'row' => $row,
            'key' => $key,
            'issues' => $issues,
            'data' => [
                'reference_no' => $reference,
                'title' => $cells['C'],
                'project_id' => $project?->id,
                'project_name' => $project?->name,
                'job_title_id' => $titleMatches?->count() === 1 ? $titleMatches->first()->id : null,
                'legacy_hr_name' => $cells['E'] ?: null,
                'line_manager' => $cells['F'] ?: null,
                'occupational_category' => $cells['D'] ?: null,
                'contract_type' => $cells['G'] ?: null,
                'positions_requested' => $positions === false ? null : $positions,
                'status' => $status,
                'stage' => $stage,
                'approved_documents_received_on' => $dates['approved_documents_received_on'],
                'advertised_on' => $dates['advertised_on'],
                'milestones' => array_filter(array_diff_key($dates, array_flip(['approved_documents_received_on', 'advertised_on'])) + [
                    'background_checks' => $cells['R'],
                    'offer_decision' => $cells['S'],
                    'assessments_used' => $cells['U'],
                    'recruitment_channels' => $cells['V'],
                ]),
                'notes' => $cells['W'] ?: null,
                'source_grant' => $cells['B'],
                'source_file' => mb_substr($filename, 0, 255),
                'source_row' => $row,
                'source_stage' => $cells['J'] ?: null,
            ],
        ];
    }

    private function existingKeys(): array
    {
        $keys = [];
        foreach (RecruitmentRequest::query()->select(['source_key', 'reference_no', 'project_id', 'title'])->cursor() as $request) {
            $keys[$this->key($request->reference_no, $request->project_id, $request->title)] = true;
            if ($request->source_key) {
                $keys[$request->source_key] = true;
            }
        }

        return $keys;
    }

    private function date(string $value): ?string
    {
        if (is_numeric($value) && (float) $value >= 35000 && (float) $value <= 65000) {
            $date = Date::excelToDateTimeObject((float) $value);

            return $date->format('Y-m-d');
        }
        foreach (['Y-m-d', 'd/m/Y', 'd-M-Y', 'd-M-y'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($date && strcasecmp($value, $date->format($format)) === 0) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    private function reference(string $value): string
    {
        return Str::upper((string) preg_replace('/\s+/', '', $value));
    }

    private function keyText(string $text): string
    {
        return Str::lower(Str::squish($text));
    }

    private function key(string $reference, int $project, string $title): string
    {
        return hash('sha256', json_encode([$this->reference($reference), $project, $this->keyText($title)], JSON_THROW_ON_ERROR));
    }
}
