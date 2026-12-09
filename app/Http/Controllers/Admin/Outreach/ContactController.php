<?php

namespace App\Http\Controllers\Admin\Outreach;

use App\Http\Controllers\Controller;
use App\Models\Outreach\ExternalContact;
use App\Models\Outreach\ExternalContactImport;
use App\Models\Outreach\ExternalContactList;
use App\Models\Outreach\OutreachDelivery;
use App\Models\Outreach\OutreachSuppression;
use App\Services\Outreach\Import\ContactImporter;
use App\Services\Outreach\Import\ContactNormalizer;
use App\Services\Outreach\OutreachAudit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ContactController extends Controller
{
    public function __construct(private OutreachAudit $audit, private ContactNormalizer $normalizer) {}

    private function filters(Request $request): array
    {
        return array_filter($request->only(['q', 'status', 'basis', 'list', 'import', 'eligibility', 'location']), fn ($v) => $v !== null && $v !== '');
    }

    private function filtered(array $f): Builder
    {
        return ExternalContact::query()
            ->when($f['q'] ?? null, function ($q, $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn ($w) => $w->where('email', 'like', $like)->orWhere('name', 'like', $like)->orWhere('website', 'like', $like));
            })
            ->when($f['status'] ?? null, fn ($q, $v) => in_array($v, ExternalContact::STATUSES, true) ? $q->where('status', $v) : $q)
            ->when($f['basis'] ?? null, fn ($q, $v) => $q->where('legal_basis', $v))
            ->when($f['location'] ?? null, fn ($q, $v) => $q->where('location', 'like', '%'.addcslashes($v, '%_\\').'%'))
            ->when($f['import'] ?? null, fn ($q, $v) => $q->where('external_contact_import_id', (int) $v))
            ->when($f['list'] ?? null, fn ($q, $v) => $q->whereExists(fn ($s) => $s->select(DB::raw(1))->from('external_contact_list_members')
                ->whereColumn('external_contact_list_members.external_contact_id', 'external_contacts.id')->where('external_contact_list_id', (int) $v)))
            ->when(($f['eligibility'] ?? null) === 'eligible', fn ($q) => $q->eligible())
            ->when(($f['eligibility'] ?? null) === 'excluded', fn ($q) => $q->whereNotNull('excluded_at'));
    }

    public function index(Request $request)
    {
        $filters = $this->filters($request);
        $contacts = $this->filtered($filters)->with('lists:id,name')->orderByDesc('id')->paginate(25)->withQueryString();
        $suppressed = OutreachSuppression::whereIn('email', $contacts->pluck('email'))->pluck('reason', 'email');

        return view('admin.outreach.contacts.index', [
            'contacts' => $contacts, 'filters' => $filters, 'suppressed' => $suppressed,
            'lists' => ExternalContactList::orderBy('name')->get(['id', 'name']),
            'imports' => ExternalContactImport::where('status', 'completed')->latest('id')->limit(50)->get(['id', 'file_name']),
            'eligibleIds' => ExternalContact::eligible()->whereIn('external_contacts.id', $contacts->pluck('id'))->pluck('external_contacts.id')->flip(),
        ]);
    }

    /** Add one contact by hand (the same consent record as an import). */
    public function store(Request $request)
    {
        $data = $this->validated($request, null);
        $email = $this->normalizer->email($data['email']);
        abort_if($this->normalizer->emailError($email), 422);
        if (OutreachSuppression::whereKey($email)->exists()) {
            return back()->withErrors(['email' => __('outreach.contacts.suppressed_address')])->withInput();
        }
        if (DB::table('users')->where('email', $email)->exists()) {
            return back()->withErrors(['email' => __('outreach.contacts.registered_address')])->withInput();
        }
        $contact = ExternalContact::create($this->clean($data) + ['email' => $email, 'source' => 'manual', 'status' => 'active', 'created_by' => $request->user()->id]);
        if (! empty($data['list_id'])) {
            $contact->lists()->syncWithoutDetaching([(int) $data['list_id']]);
        }
        $this->audit->log($request->user(), $contact, 'contact_created');

        return redirect()->route('admin.outreach.contacts.show', $contact)->with('success', __('outreach.contacts.created'));
    }

    public function show(ExternalContact $contact)
    {
        return view('admin.outreach.contacts.show', [
            'contact' => $contact->load('lists', 'import', 'creator'),
            'lists' => ExternalContactList::orderBy('name')->get(['id', 'name']),
            'deliveries' => OutreachDelivery::with('campaign:id,name')->where('external_contact_id', $contact->id)->latest('id')->limit(20)->get(),
            'suppression' => OutreachSuppression::find($contact->email),
            'reason' => $contact->ineligibleReason(),
        ]);
    }

    public function update(Request $request, ExternalContact $contact)
    {
        $data = $this->validated($request, $contact);
        $email = $this->normalizer->email($data['email']);
        abort_if($this->normalizer->emailError($email), 422);
        $before = $contact->only(['email', 'legal_basis', 'consent_source', 'consent_at']);
        $contact->fill($this->clean($data) + ['email' => $email])->save();
        $contact->lists()->sync(array_map('intval', (array) $request->input('lists', [])));
        $this->audit->log($request->user(), $contact, 'contact_updated', ['before' => $before, 'after' => $contact->only(array_keys($before))]);

        return back()->with('success', __('outreach.contacts.saved'));
    }

    private function validated(Request $request, ?ExternalContact $contact): array
    {
        return $request->validate([
            'email' => ['required', 'string', 'max:191', 'email', Rule::unique('external_contacts', 'email')->ignore($contact?->id)],
            'name' => ['nullable', 'string', 'max:191'], 'website' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'], 'location' => ['nullable', 'string', 'max:191'],
            'legal_basis' => ['required', Rule::in(config('outreach.legal_bases'))],
            'consent_source' => ['nullable', 'required_if:legal_basis,consent', 'string', 'max:255'],
            'consent_at' => ['nullable', 'required_if:legal_basis,consent', 'date', 'before_or_equal:now'],
            'list_id' => ['nullable', 'integer', 'exists:external_contact_lists,id'],
            'lists' => ['nullable', 'array'], 'lists.*' => ['integer', 'exists:external_contact_lists,id'],
        ], ['email.unique' => __('outreach.contacts.duplicate_email')]);
    }

    private function clean(array $data): array
    {
        return [
            'name' => $this->normalizer->text($data['name'] ?? null), 'website' => $this->normalizer->website($data['website'] ?? null),
            'phone' => $this->normalizer->phone($data['phone'] ?? null), 'location' => $this->normalizer->text($data['location'] ?? null),
            'legal_basis' => $data['legal_basis'], 'consent_source' => $this->normalizer->text($data['consent_source'] ?? null, 255),
            'consent_at' => $data['consent_at'] ?? null,
        ];
    }

    /** Delete the contact's data. An unsubscribe/bounce stays on the suppression list, so the address is never emailed again. */
    public function destroy(Request $request, ExternalContact $contact)
    {
        $this->audit->log($request->user(), null, 'contact_deleted', ['id' => $contact->id]);
        $this->deleteContacts([$contact->id]);

        return redirect()->route('admin.outreach.contacts.index')->with('success', __('outreach.contacts.deleted'));
    }

    private function deleteContacts(array $ids): void
    {
        DB::transaction(function () use ($ids) {
            DB::table('external_contact_list_members')->whereIn('external_contact_id', $ids)->delete();
            // Delivery history is kept for the campaign's figures, without the link to the deleted contact.
            OutreachDelivery::whereIn('external_contact_id', $ids)->where('status', OutreachDelivery::QUEUED)
                ->update(['status' => OutreachDelivery::SKIPPED, 'reason' => 'contact_deleted']);
            OutreachDelivery::whereIn('external_contact_id', $ids)->update(['external_contact_id' => null]);
            ExternalContact::whereIn('id', $ids)->delete();
        });
    }

    /** Suppress (unsubscribe on the contact's behalf) or lift a manual suppression. */
    public function suppression(Request $request, ExternalContact $contact)
    {
        $action = $request->validate(['action' => ['required', Rule::in(['suppress', 'unsuppress'])]])['action'];
        if ($action === 'suppress') {
            OutreachSuppression::add($contact->email, 'manual', 'admin', null, $request->user()->id);
            $contact->forceFill(['status' => 'unsubscribed', 'unsubscribed_at' => now()])->save();
        } else {
            // Only a manual suppression can be lifted: an unsubscribe, complaint or bounce is the recipient's (or the network's) decision.
            $row = OutreachSuppression::find($contact->email);
            abort_if($row && $row->reason !== 'manual', 422, __('outreach.contacts.cannot_unsuppress'));
            $row?->delete();
            if ($contact->status === 'unsubscribed' && $row) {
                $contact->forceFill(['status' => 'active', 'unsubscribed_at' => null])->save();
            }
        }
        $this->audit->log($request->user(), $contact, 'contact_'.$action);

        return back()->with('success', __('outreach.contacts.'.$action.'ed'));
    }

    public function bulk(Request $request)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['add_to_list', 'remove_from_list', 'exclude', 'include', 'suppress', 'delete', 'export'])],
            'ids' => ['required', 'array', 'max:1000'], 'ids.*' => ['integer'],
            'list_id' => ['nullable', 'required_if:action,add_to_list,remove_from_list', 'integer', 'exists:external_contact_lists,id'],
        ]);
        $ids = ExternalContact::whereIn('id', $data['ids'])->pluck('id')->all();
        $by = $request->user();
        switch ($data['action']) {
            case 'export':
                abort_unless($by->can('outreach.export'), 403);

                return $this->csv(ExternalContact::whereIn('id', $ids), $by, 'selected');
            case 'add_to_list':
                DB::table('external_contact_list_members')->insertOrIgnore(array_map(fn ($id) => ['external_contact_list_id' => $data['list_id'], 'external_contact_id' => $id, 'created_at' => now()], $ids));
                break;
            case 'remove_from_list':
                DB::table('external_contact_list_members')->where('external_contact_list_id', $data['list_id'])->whereIn('external_contact_id', $ids)->delete();
                break;
            case 'exclude':
                ExternalContact::whereIn('id', $ids)->whereNull('excluded_at')->update(['excluded_at' => now()]);
                break;
            case 'include':
                ExternalContact::whereIn('id', $ids)->update(['excluded_at' => null]);
                break;
            case 'suppress':
                foreach (ExternalContact::whereIn('id', $ids)->pluck('email') as $email) {
                    OutreachSuppression::add($email, 'manual', 'admin', null, $by->id);
                }
                ExternalContact::whereIn('id', $ids)->where('status', 'active')->update(['status' => 'unsubscribed', 'unsubscribed_at' => now()]);
                break;
            case 'delete':
                $this->deleteContacts($ids);
                break;
        }
        $this->audit->log($by, null, 'contacts_bulk_'.$data['action'], ['count' => count($ids), 'list' => $data['list_id'] ?? null]);

        return back()->with('success', trans_choice('outreach.contacts.bulk_done', count($ids), ['n' => count($ids)]));
    }

    /** Export every contact matching the current filters (streamed, logged). */
    public function export(Request $request)
    {
        return $this->csv($this->filtered($this->filters($request)), $request->user(), 'filtered');
    }

    private function csv(Builder $query, $by, string $scope)
    {
        $this->audit->log($by, null, 'contacts_exported', ['scope' => $scope, 'count' => (clone $query)->count()]);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['email', 'name', 'website', 'phone', 'location', 'status', 'legal_basis', 'consent_source', 'consent_at', 'source', 'created_at'], ',', '"', '');
            $query->select('external_contacts.*')->chunkById(2000, function ($rows) use ($out) {
                foreach ($rows as $c) {
                    fputcsv($out, array_map([ContactImporter::class, 'csvSafe'], [$c->email, $c->name, $c->website, $c->phone, $c->location, $c->status, $c->legal_basis,
                        $c->consent_source, $c->consent_at?->toDateTimeString(), $c->source, $c->created_at?->toDateTimeString()]), ',', '"', '');
                }
            }, 'external_contacts.id', 'id');
            fclose($out);
        }, 'external-contacts-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
