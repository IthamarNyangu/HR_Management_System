@extends('layouts.app')

@section('title', 'Edit Recruitment Inbox')
@section('page-title', 'Edit Recruitment Inbox')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Dashboard</a></li>
    <li class="breadcrumb-item"><a href="{{ route('admin.index') }}">Admin Panel</a></li>
    <li class="breadcrumb-item"><a href="{{ route('admin.recruitment-inboxes.index') }}">Recruitment Inboxes</a></li>
    <li class="breadcrumb-item active" aria-current="page">Edit</li>
@endsection

@section('content')
    <div class="bg-white border rounded-2 p-4">
        <form method="POST" action="{{ route('admin.recruitment-inboxes.update', $recruitmentInbox) }}">
            @csrf
            @method('PUT')
            @include('admin.recruitment-inboxes._form')
        </form>
    </div>
@endsection
