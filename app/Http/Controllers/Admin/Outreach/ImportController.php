<?php

namespace App\Http\Controllers\Admin\Outreach;

use App\Http\Controllers\Controller;
use App\Jobs\Outreach\ProcessContactImport;
use App\Models\Outreach\ExternalContactImport;
use App\Models\Outreach\ExternalContactList;
use App\Services\Outreach\Import\ContactImporter;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ImportController extends Controller
{
    public function __construct(private ContactImporter $importer) {}

    public function index()
    {
        return view('admin.outreach.imports.index', [
            'imports' => ExternalContactImport::with('creator:id,name', 'list:id,name')->latest('id')->paginate(20),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'max:'.(int) config('outreach.import.max_file_kb'),
            // Extension decides the parser; content is checked again when it is read.
            function ($attribute, $file, $fail) {
                if (! in_array(strtolower($file->getClientOriginalExtension()), ['xlsx', 'csv', 'txt'], true)) {
                    $fail(__('outreach.imports.errors.file_type'));
                }
            }]]);
        $import = $this->importer->upload($request->file('file'), $request->user());

        return redirect()->route('admin.outreach.imports.show', $import);
    }

    public function show(Request $request, ExternalContactImport $import)
    {
        $tab = in_array($request->query('rows'), ['valid', 'invalid', 'duplicate', 'existing', 'suppressed', 'registered'], true) ? $request->query('rows') : null;

        return view('admin.outreach.imports.show', [
            'import' => $import->load('creator:id,name', 'list:id,name'),
            'rows' => in_array($import->status, ['analyzing', 'cancelled'], true) ? collect() : $this->importer->sample($import, $tab ?? ($import->status === 'previewed' ? null : 'invalid')),
            'tab' => $tab,
            'lists' => ExternalContactList::orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Progress for the page's poller. */
    public function status(ExternalContactImport $import)
    {
        return response()->json(['status' => $import->status, 'progress' => $import->progress(), 'running' => $import->isRunning()]);
    }

    public function remap(Request $request, ExternalContactImport $import)
    {
        $this->importer->remap($import, (array) $request->input('mapping', []), $request->user());

        return redirect()->route('admin.outreach.imports.show', $import);
    }

    public function confirm(Request $request, ExternalContactImport $import)
    {
        $data = $request->validate([
            'list_id' => ['nullable', 'integer', 'exists:external_contact_lists,id'],
            'new_list' => ['nullable', 'string', 'max:150'],
            'legal_basis' => ['required', Rule::in(config('outreach.legal_bases'))],
            'consent_source' => ['required', 'string', 'max:255'],
            'consent_at' => ['nullable', 'required_if:legal_basis,consent', 'date', 'before_or_equal:now'],
            'existing' => ['required', Rule::in(['skip', 'fill_empty'])],
            'attest' => ['accepted'],
        ], ['attest.accepted' => __('outreach.imports.errors.attest')]);
        $this->importer->confirm($import, $data, $request->user());

        return redirect()->route('admin.outreach.imports.show', $import)->with('success', __('outreach.imports.confirmed'));
    }

    public function cancel(Request $request, ExternalContactImport $import)
    {
        $this->importer->cancel($import, $request->user());

        return redirect()->route('admin.outreach.imports.index')->with('success', __('outreach.imports.cancelled'));
    }

    /** Continue an import whose worker stopped (it resumes from where it left off). */
    public function resume(ExternalContactImport $import)
    {
        abort_unless(in_array($import->status, ['queued', 'processing'], true), 422);
        $import->forceFill(['heartbeat_at' => now()->subHour(), 'status' => 'queued'])->save();
        if (ContactImporter::queued()) {
            ProcessContactImport::dispatch($import->id)->onQueue(config('outreach.queue'));
        }

        return back()->with('success', __('outreach.imports.resumed'));
    }

    public function report(ExternalContactImport $import)
    {
        abort_if(in_array($import->status, ['analyzing', 'cancelled'], true), 404);

        return $this->importer->errorReport($import);
    }
}
