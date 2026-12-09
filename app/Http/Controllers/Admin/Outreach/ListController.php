<?php

namespace App\Http\Controllers\Admin\Outreach;

use App\Http\Controllers\Controller;
use App\Models\Outreach\ExternalContactList;
use App\Services\Outreach\OutreachAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ListController extends Controller
{
    public function __construct(private OutreachAudit $audit) {}

    public function index()
    {
        return view('admin.outreach.lists.index', ['lists' => ExternalContactList::withCount('contacts')->with('creator:id,name')->orderBy('name')->get()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:150'], 'description' => ['nullable', 'string', 'max:255']]);
        $list = ExternalContactList::create($data + ['created_by' => $request->user()->id]);
        $this->audit->log($request->user(), $list, 'list_created');

        return back()->with('success', __('outreach.lists.created'));
    }

    public function update(Request $request, ExternalContactList $list)
    {
        $list->update($request->validate(['name' => ['required', 'string', 'max:150'], 'description' => ['nullable', 'string', 'max:255']]));
        $this->audit->log($request->user(), $list, 'list_updated');

        return back()->with('success', __('outreach.lists.saved'));
    }

    /** Removes the list only; its contacts stay. */
    public function destroy(Request $request, ExternalContactList $list)
    {
        DB::transaction(function () use ($list) {
            DB::table('external_contact_list_members')->where('external_contact_list_id', $list->id)->delete();
            DB::table('external_contact_imports')->where('external_contact_list_id', $list->id)->update(['external_contact_list_id' => null]);
            $list->delete();
        });
        $this->audit->log($request->user(), null, 'list_deleted', ['id' => $list->id, 'name' => $list->name]);

        return back()->with('success', __('outreach.lists.deleted'));
    }
}
