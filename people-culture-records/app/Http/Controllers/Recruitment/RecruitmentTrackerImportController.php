<?php

namespace App\Http\Controllers\Recruitment;

use App\Http\Controllers\Controller;
use App\Models\JobOpening;
use App\Services\ActivityLogger;
use App\Services\Imports\RecruitmentTrackerImporter;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;

class RecruitmentTrackerImportController extends Controller
{
    public function create(): View
    {
        Gate::authorize('create', JobOpening::class);

        return view('recruitment.tracker.import');
    }

    public function preview(Request $request, RecruitmentTrackerImporter $importer): View
    {
        Gate::authorize('create', JobOpening::class);
        $request->validate(['workbook' => ['required', 'file', 'extensions:xlsx,xlsm', 'max:10240']]);
        $file = $request->file('workbook');
        try {
            $filename = $file->getClientOriginalName();
            $rows = $importer->preview($file->getPathname(), $filename);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['workbook' => $exception->getMessage()]);
        } catch (SpreadsheetException) {
            throw ValidationException::withMessages(['workbook' => 'The file could not be read as an Excel recruitment workbook.']);
        }

        $token = (string) Str::uuid();
        Cache::put($this->cacheKey($request, $token), compact('filename', 'rows'), now()->addMinutes(30));

        return view('recruitment.tracker.import', compact('filename', 'rows', 'token'));
    }

    public function store(Request $request, RecruitmentTrackerImporter $importer, ActivityLogger $activity): RedirectResponse
    {
        Gate::authorize('create', JobOpening::class);
        $data = $request->validate(['token' => ['required', 'uuid']]);
        $key = $this->cacheKey($request, $data['token']);
        $preview = Cache::get($key);
        if (! $preview) {
            return redirect()->route('recruitment.tracker.import')->withErrors(['workbook' => 'The preview expired. Upload the workbook again.']);
        }

        $imported = DB::transaction(function () use ($preview, $request, $importer, $activity) {
            $count = $importer->commit($preview['rows'], $request->user()->id);
            $activity->log('recruitment_tracker_imported', "Imported {$count} recruitment tracker rows.", properties: [
                'file' => $preview['filename'],
                'imported' => $count,
                'total_rows' => count($preview['rows']),
            ], user: $request->user());

            return $count;
        });
        Cache::forget($key);

        return redirect()->route('recruitment.tracker.index')->with('success', "Imported {$imported} requests. Existing records and rows flagged for review were skipped.");
    }

    private function cacheKey(Request $request, string $token): string
    {
        return 'recruitment-tracker-preview:'.$request->user()->id.':'.$token;
    }
}
