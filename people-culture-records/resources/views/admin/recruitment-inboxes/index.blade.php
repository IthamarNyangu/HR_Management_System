@extends('layouts.app')

@section('title', 'Recruitment Inboxes')
@section('page-title', 'Recruitment Inboxes')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Dashboard</a></li>
    <li class="breadcrumb-item"><a href="{{ route('admin.index') }}">Admin Panel</a></li>
    <li class="breadcrumb-item active" aria-current="page">Recruitment Inboxes</li>
@endsection

@section('page-actions')
    <a href="{{ route('admin.recruitment-inboxes.create') }}" class="btn btn-primary">New Inbox</a>
@endsection

@section('content')
    <div class="bg-white border rounded-2 p-3">
        <form method="GET" class="row g-2 mb-3">
            <div class="col-md-6 col-lg-4">
                <input type="search" name="search" value="{{ request('search') }}" class="form-control" placeholder="Search name or email">
            </div>
            <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Search</button></div>
        </form>

        <div class="table-responsive">
            <table class="table align-middle">
                <thead><tr><th>Name</th><th>Email</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                    @forelse ($inboxes as $inbox)
                        <tr>
                            <td>
                                <div class="fw-semibold">{{ $inbox->name }}</div>
                                @if ($inbox->description)<div class="small text-muted">{{ $inbox->description }}</div>@endif
                            </td>
                            <td>{{ $inbox->email }}</td>
                            <td><span class="badge text-bg-{{ $inbox->is_active ? 'success' : 'secondary' }}">{{ $inbox->is_active ? 'Active' : 'Inactive' }}</span></td>
                            <td>
                                <div class="d-inline-flex gap-2">
                                    <a href="{{ route('admin.recruitment-inboxes.edit', $inbox) }}" class="btn btn-sm btn-outline-primary">Edit</a>
                                    <form method="POST" action="{{ route('admin.recruitment-inboxes.toggle-status', $inbox) }}" data-confirm="true" data-confirm-title="{{ $inbox->is_active ? 'Deactivate inbox?' : 'Activate inbox?' }}" data-confirm-message="{{ $inbox->is_active ? 'This inbox will no longer be available for new vacancies.' : 'This inbox will become available for vacancy assignment.' }}" data-confirm-button="{{ $inbox->is_active ? 'Deactivate inbox' : 'Activate inbox' }}">
                                        @csrf
                                        @method('PATCH')
                                        <button type="submit" class="btn btn-sm btn-outline-secondary">{{ $inbox->is_active ? 'Deactivate' : 'Activate' }}</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-center text-muted py-4">No recruitment inboxes found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $inboxes->links() }}
    </div>
@endsection
