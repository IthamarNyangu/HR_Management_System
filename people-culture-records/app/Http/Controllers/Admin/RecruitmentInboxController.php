<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\RecruitmentInboxRequest;
use App\Models\RecruitmentInbox;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RecruitmentInboxController extends Controller
{
    public function index(Request $request): View
    {
        $inboxes = RecruitmentInbox::query()
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->string('search')->trim();

                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->orderBy('name')
            ->paginate(10)
            ->withQueryString();

        return view('admin.recruitment-inboxes.index', compact('inboxes'));
    }

    public function create(): View
    {
        return view('admin.recruitment-inboxes.create');
    }

    public function store(RecruitmentInboxRequest $request): RedirectResponse
    {
        RecruitmentInbox::create($request->validated() + [
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);

        return redirect()->route('admin.recruitment-inboxes.index')->with('success', 'Recruitment inbox created.');
    }

    public function edit(RecruitmentInbox $recruitmentInbox): View
    {
        return view('admin.recruitment-inboxes.edit', compact('recruitmentInbox'));
    }

    public function update(RecruitmentInboxRequest $request, RecruitmentInbox $recruitmentInbox): RedirectResponse
    {
        $recruitmentInbox->update($request->validated() + [
            'updated_by' => $request->user()->id,
        ]);

        return redirect()->route('admin.recruitment-inboxes.index')->with('success', 'Recruitment inbox updated.');
    }

    public function toggleStatus(Request $request, RecruitmentInbox $recruitmentInbox): RedirectResponse
    {
        $recruitmentInbox->update([
            'is_active' => ! $recruitmentInbox->is_active,
            'updated_by' => $request->user()->id,
        ]);

        return back()->with('success', $recruitmentInbox->is_active ? 'Recruitment inbox activated.' : 'Recruitment inbox deactivated.');
    }
}
