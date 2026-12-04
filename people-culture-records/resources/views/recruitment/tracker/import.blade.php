@extends('layouts.app')

@section('title', 'Import Recruitment Tracker')
@section('page-title', 'Import Recruitment Tracker')

@section('page-actions')
    <a href="{{ route('recruitment.tracker.index') }}" class="btn btn-outline-secondary">Back to Tracker</a>
@endsection

@section('content')
    <form action="{{ route('recruitment.tracker.import.preview') }}" method="POST" enctype="multipart/form-data" class="bg-white border rounded-2 p-4 mb-3">
        @csrf
        <label for="workbook" class="form-label">HR Recruitment Workbook</label>
        <input id="workbook" name="workbook" type="file" accept=".xlsx,.xlsm" class="form-control mb-3" required>
        <button type="submit" class="btn btn-primary">Preview Workbook</button>
    </form>

    @isset($rows)
        @php($ready = collect($rows)->where('issues', [])->count())
        <section class="bg-white border rounded-2 p-4">
            <h2 class="h5">{{ $filename }}</h2>
            <p>{{ $ready }} ready to import · {{ count($rows) - $ready }} skipped or need review</p>
            <p class="small text-muted">Only ready rows are saved. An import never publishes a job opening.</p>
            <div class="table-responsive data-table-wrap mb-3">
                <table class="table align-middle">
                    <thead><tr><th>Excel Row</th><th>Reference</th><th>Role</th><th>Project</th><th>Import Check</th></tr></thead>
                    <tbody>
                        @forelse ($rows as $row)
                            <tr>
                                <td>{{ $row['row'] }}</td>
                                <td>{{ $row['data']['reference_no'] ?: '—' }}</td>
                                <td>{{ $row['data']['title'] ?: '—' }}</td>
                                <td>{{ $row['data']['project_name'] ?? 'Unmapped' }}</td>
                                <td>{{ $row['issues'] ? implode(' ', $row['issues']) : 'Ready' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5">No recruitment rows in the workbook.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($ready)
                <form action="{{ route('recruitment.tracker.import.store') }}" method="POST">
                    @csrf
                    <input type="hidden" name="token" value="{{ $token }}">
                    <button type="submit" class="btn btn-primary">Import {{ $ready }} Ready Rows</button>
                </form>
            @endif
        </section>
    @endisset
@endsection
