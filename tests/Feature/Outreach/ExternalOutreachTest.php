<?php

namespace Tests\Feature\Outreach;

use App\Jobs\Outreach\ProcessContactImport;
use App\Mail\EngagementMail;
use App\Models\Notifications\EmailSuppression;
use App\Models\Outreach\ExternalContact;
use App\Models\Outreach\ExternalContactImport;
use App\Models\Outreach\ExternalContactList;
use App\Models\Outreach\OutreachCampaign;
use App\Models\Outreach\OutreachDelivery;
use App\Models\Outreach\OutreachSuppression;
use App\Models\PlatformEngagement\EngagementTemplate;
use App\Models\User;
use App\Services\Outreach\Import\ContactImporter;
use App\Services\Outreach\OutreachAudience;
use App\Services\Outreach\OutreachAudit;
use App\Services\Outreach\OutreachRenderer;
use App\Services\Outreach\OutreachRunner;
use App\Services\Outreach\OutreachStats;
use App\Services\PlatformEngagement\EngagementTemplates;
use App\Services\PlatformEngagement\VariableRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\PlatformEngagement\Concerns\CreatesEngagementTables;
use Tests\TestCase;

/**
 * External Contacts & Campaigns: Excel/CSV import, consent-gated campaigns to imported
 * business contacts, suppression, provider events and analytics. Every email is faked
 * (Mail::fake); nothing is ever sent to a real address.
 */
class ExternalOutreachTest extends TestCase
{
    use CreatesEngagementTables;

    private $privateKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createEngagementTables();
        (require database_path('migrations/2026_12_09_100000_create_external_outreach_tables.php'))->up();
        Storage::fake('local');
        config([
            'outreach.mailer' => 'array', 'outreach.from.address' => 'hello@outreach.socialeaz.test', 'outreach.allowed_senders' => ['sales@outreach.socialeaz.test'],
            'outreach.sending_enabled' => false, 'outreach.limits.send_rate_per_minute' => 100, 'outreach.limits.daily_limit' => 1000,
        ]);
        $this->privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $public = openssl_pkey_get_details($this->privateKey)['key'];
        config(['outreach.provider' => 'sendgrid', 'outreach.webhooks.sendgrid_public_key' => trim(preg_replace('/-----[A-Z ]+-----|\s+/', '', $public))]);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function csv(string $content, string $name = 'contacts.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    /** A real .xlsx (zip of XML parts) with shared strings, an inline string and a number cell. */
    private function xlsx(array $rows, string $name = 'contacts.xlsx'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::OVERWRITE);
        $strings = [];
        $sheetRows = '';
        foreach ($rows as $r => $cells) {
            $xmlCells = '';
            foreach (array_values($cells) as $c => $value) {
                $ref = chr(65 + $c).($r + 1);
                if (is_int($value) || is_float($value)) {
                    $xmlCells .= '<c r="'.$ref.'"><v>'.$value.'</v></c>';
                } elseif ($c === 0 && $r > 0) { // inline string for the first column
                    $xmlCells .= '<c r="'.$ref.'" t="inlineStr"><is><t>'.htmlspecialchars($value).'</t></is></c>';
                } elseif ($value !== null) {
                    $strings[] = $value;
                    $xmlCells .= '<c r="'.$ref.'" t="s"><v>'.(count($strings) - 1).'</v></c>';
                }
            }
            $sheetRows .= '<row r="'.($r + 1).'">'.$xmlCells.'</row>';
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Leads" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/leads.xml"/></Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .implode('', array_map(fn ($s) => '<si><t>'.htmlspecialchars($s).'</t></si>', $strings)).'</sst>');
        $zip->addFromString('xl/worksheets/leads.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$sheetRows.'</sheetData></worksheet>');
        $zip->close();

        return new UploadedFile($path, $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function upload(UploadedFile $file): ExternalContactImport
    {
        $this->actingAs($this->superAdmin)->post(route('admin.outreach.imports.store'), ['file' => $file])->assertRedirect();
        $this->artisan('outreach:run')->assertSuccessful(); // the scheduler's next minute (cron mode)

        return ExternalContactImport::latest('id')->firstOrFail();
    }

    private function confirm(ExternalContactImport $import, array $overrides = []): void
    {
        $this->actingAs($this->superAdmin)->post(route('admin.outreach.imports.confirm', $import), $overrides + [
            'legal_basis' => 'consent', 'consent_source' => 'Riyadh Expo 2026 demo requests', 'consent_at' => '2026-11-20',
            'existing' => 'skip', 'new_list' => 'Expo leads', 'attest' => '1',
        ])->assertRedirect();
        $this->artisan('outreach:run')->assertSuccessful();
    }

    private function template(string $subject = 'Hello {{ name }}', string $text = 'We loved meeting {{ name }} from {{ website }} in {{ location }}.'): EngagementTemplate
    {
        $template = EngagementTemplate::create(['name' => 'Outreach intro', 'created_by' => $this->superAdmin->id]);
        app(EngagementTemplates::class)->publish($template, 'en', [
            'subject' => $subject, 'preheader' => 'A quick note for {{ name }}', 'heading' => 'Grow with {{ application_name }}',
            'blocks' => [['type' => 'text', 'text' => $text]], 'cta_text' => 'Book a demo', 'cta_url' => 'https://socialeaz.com/demo',
        ], $this->superAdmin);

        return $template->fresh('contents');
    }

    private function contact(string $email, array $attrs = []): ExternalContact
    {
        return ExternalContact::create($attrs + ['email' => $email, 'name' => ucfirst(strtok($email, '@')), 'legal_basis' => 'consent',
            'consent_source' => 'test', 'consent_at' => now(), 'status' => 'active', 'source' => 'manual']);
    }

    private function campaign(array $attrs = []): OutreachCampaign
    {
        return OutreachCampaign::create($attrs + ['name' => 'Q4 outreach', 'status' => 'draft', 'engagement_template_id' => $this->template()->id,
            'locale' => 'en', 'audience' => ['lists' => [], 'filters' => []], 'sender_name' => 'Socialeaz Sales', 'sender_email' => 'sales@outreach.socialeaz.test',
            'reply_to' => 'sales@socialeaz.test', 'timezone' => 'Asia/Riyadh', 'created_by' => $this->superAdmin->id]);
    }

    /** Launch now, resolve the audience and (if enabled) send everything that is due. */
    private function launchAndRun(OutreachCampaign $campaign): OutreachCampaign
    {
        app(OutreachRunner::class)->launch($campaign, $this->superAdmin);
        $this->artisan('outreach:run')->assertSuccessful();

        return $campaign->fresh();
    }

    private function webhook(array $events)
    {
        $body = json_encode($events);
        $timestamp = (string) now()->timestamp;
        openssl_sign($timestamp.$body, $signature, $this->privateKey, OPENSSL_ALGO_SHA256);

        return $this->call('POST', route('outreach.webhooks.sendgrid'), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_TIMESTAMP' => $timestamp,
            'HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_SIGNATURE' => base64_encode($signature),
        ], $body);
    }

    private function event(OutreachDelivery $d, string $type, array $extra = []): array
    {
        return $extra + ['event' => $type, 'email' => $d->email, 'out_delivery' => (string) $d->id, 'timestamp' => now()->timestamp,
            'sg_event_id' => 'evt-'.$d->id.'-'.$type.'-'.md5(json_encode($extra))];
    }

    // ── Import ───────────────────────────────────────────────────────────────

    public function test_a_csv_import_is_analyzed_previewed_confirmed_and_imported_with_its_consent_record(): void
    {
        $usersBefore = User::count();
        $import = $this->upload($this->csv("Email,Name,Website,Phone,Location\nAli@Example.com ,Ali Co,ali.example.com,+966 50 111 2222,Riyadh\nmona@example.org,,,,\n"));

        $this->assertSame('previewed', $import->status);
        $this->assertSame(['email' => 0, 'name' => 1, 'website' => 2, 'phone' => 3, 'location' => 4], $import->mapping);
        $this->assertSame([2, 2, 0], [$import->total_rows, $import->valid_rows, $import->invalid_rows]);
        $this->assertSame(0, ExternalContact::count(), 'nothing is imported before confirmation');
        $this->get(route('admin.outreach.imports.show', $import))->assertOk()->assertSee('ali@example.com')->assertSee(__('outreach.imports.confirm', ['n' => 2]));

        $this->confirm($import);
        $import->refresh();
        $this->assertSame('completed', $import->status);
        $this->assertSame(2, $import->imported_rows);
        $this->assertNull($import->file_path, 'the uploaded file is deleted once imported');

        $ali = ExternalContact::where('email', 'ali@example.com')->firstOrFail();
        $this->assertSame(['Ali Co', 'https://ali.example.com', '+966 50 111 2222', 'Riyadh', 'consent', 'Riyadh Expo 2026 demo requests', '2026-11-20'],
            [$ali->name, $ali->website, $ali->phone, $ali->location, $ali->legal_basis, $ali->consent_source, $ali->consent_at->toDateString()]);
        $this->assertNull(ExternalContact::where('email', 'mona@example.org')->value('name'), 'optional fields may be missing');
        $this->assertSame(2, ExternalContactList::where('name', 'Expo leads')->firstOrFail()->contacts()->count());
        $this->assertSame($usersBefore, User::count(), 'external contacts never become user accounts');
    }

    public function test_an_xlsx_import_maps_reordered_arabic_headings_and_reads_shared_inline_and_number_cells(): void
    {
        $import = $this->upload($this->xlsx([
            ['الجوال', 'الاسم', 'المدينة', 'البريد الإلكتروني'],
            ['966500000001', 'شركة الندى', 'جدة', 'nada@example.sa'],
            [9.665E+11, 'Omar', null, 'omar@example.sa'],
            ['9.66E11', 'Google Sheets', null, 'sheets@example.sa'], // Google Sheets writes the exponent without "+"
        ]));

        $this->assertSame('previewed', $import->status, (string) $import->error);
        $this->assertSame(['phone' => 0, 'name' => 1, 'location' => 2, 'email' => 3], $import->mapping);
        $this->assertSame(3, $import->valid_rows);
        $this->confirm($import);
        $nada = ExternalContact::where('email', 'nada@example.sa')->firstOrFail();
        $this->assertSame(['شركة الندى', 'جدة', '966500000001'], [$nada->name, $nada->location, $nada->phone]);
        $this->assertSame('966500000000', ExternalContact::where('email', 'omar@example.sa')->value('phone'), 'Excel scientific notation is expanded');
        $this->assertSame('966000000000', ExternalContact::where('email', 'sheets@example.sa')->value('phone'));
    }

    public function test_a_file_without_an_email_column_fails_clearly_and_can_be_mapped_by_hand(): void
    {
        $import = $this->upload($this->csv("Contact,Mail address\nAli,ali@example.com\n"));
        $this->assertSame(['failed', 'missing_email_column'], [$import->status, $import->error]);
        $this->get(route('admin.outreach.imports.show', $import))->assertOk()->assertSee(__('outreach.imports.errors.missing_email_column'));

        $this->post(route('admin.outreach.imports.remap', $import), ['mapping' => ['email' => '1', 'name' => '0']])->assertRedirect();
        $this->artisan('outreach:run')->assertSuccessful();
        $import->refresh();
        $this->assertSame(['previewed', 1], [$import->status, $import->valid_rows]);
        $this->post(route('admin.outreach.imports.remap', $import), ['mapping' => ['email' => '1', 'name' => '1']])->assertSessionHasErrors('mapping');
    }

    public function test_invalid_duplicate_existing_suppressed_and_registered_rows_are_flagged_and_reported(): void
    {
        $this->contact('known@example.com', ['name' => 'Known']);
        OutreachSuppression::add('gone@example.com', 'unsubscribed', 'test');
        $import = $this->upload($this->csv(implode("\n", [
            'email;name;phone', // semicolon-delimited (European Excel)
            'new@example.com;New;', 'not-an-email;Bad;', ';Empty;', 'NEW@example.com;Again;',
            'known@example.com;Known Updated;+966500', 'gone@example.com;Gone;', $this->owner->email.';Registered;', '=HYPERLINK("http://evil");Formula;',
        ])."\n"));

        $this->assertSame([8, 1, 3, 1, 1, 1, 1], [$import->total_rows, $import->valid_rows, $import->invalid_rows, $import->duplicate_rows,
            $import->existing_rows, $import->suppressed_rows, $import->registered_rows]);

        $this->confirm($import, ['existing' => 'fill_empty']);
        $import->refresh();
        $this->assertSame([1, 1], [$import->imported_rows, $import->updated_rows]);
        $this->assertSame('+966500', ExternalContact::where('email', 'known@example.com')->value('phone'), 'empty fields are filled');
        $this->assertSame('Known', ExternalContact::where('email', 'known@example.com')->value('name'), 'existing values are never overwritten');
        $this->assertFalse(ExternalContact::where('email', 'gone@example.com')->exists(), 'an unsubscribed address is never re-imported');
        $this->assertFalse(ExternalContact::where('email', $this->owner->email)->exists(), 'registered users stay out of external contacts');

        $report = $this->get(route('admin.outreach.imports.report', $import))->assertOk()->streamedContent();
        $this->assertStringContainsString(__('outreach.imports.reasons.invalid_email'), $report);
        $this->assertStringContainsString(__('outreach.imports.reasons.duplicate_in_file'), $report);
        $this->assertStringContainsString(__('outreach.imports.reasons.registered_user'), $report);
        $this->assertStringContainsString("'=HYPERLINK", $report, 'formula injection is neutralized in the CSV report');
        $this->assertStringNotContainsString("\n2,new@example.com", $report, 'the imported row is not in the error report');
        $this->assertStringContainsString("\n5,new@example.com", $report, 'its duplicate is');
    }

    public function test_without_a_queue_worker_the_cron_command_analyzes_and_imports_in_resumable_chunks(): void
    {
        Queue::fake(); // proves nothing is handed to a queue in cron mode
        config(['outreach.import.chunk' => 25]);
        $rows = "email,name\n";
        for ($i = 1; $i <= 120; $i++) {
            $rows .= "cron{$i}@bulk.example.com,Lead {$i}\n";
        }
        $this->actingAs($this->superAdmin)->post(route('admin.outreach.imports.store'), ['file' => $this->csv($rows)]);
        $import = ExternalContactImport::latest('id')->firstOrFail();
        $this->assertSame('analyzing', $import->status, 'nothing happens until the scheduler runs');
        $this->get(route('admin.outreach.imports.show', $import))->assertOk();

        $this->artisan('outreach:run')->expectsOutputToContain('[cron] imports: 1 analyzed')->assertSuccessful();
        $this->assertSame(['previewed', 120], [$import->fresh()->status, $import->fresh()->valid_rows]);

        $this->post(route('admin.outreach.imports.confirm', $import), ['legal_basis' => 'consent', 'consent_source' => 'cron test', 'consent_at' => '2026-11-01',
            'existing' => 'skip', 'attest' => '1'])->assertRedirect();
        // A run whose time is up after one chunk stops there; the next run continues from the cursor.
        $this->assertTrue(app(ContactImporter::class)->process($import->id, microtime(true)));
        $this->assertSame([25, 'queued'], [ExternalContact::count(), $import->fresh()->status]);
        $this->artisan('outreach:run')->assertSuccessful();
        $this->assertSame(['completed', 120, 120], [$import->fresh()->status, $import->fresh()->imported_rows, ExternalContact::count()]);
        Queue::assertNothingPushed();
    }

    public function test_with_auto_run_an_upload_and_confirm_complete_on_their_own_without_the_scheduler_or_a_worker(): void
    {
        Queue::fake();
        config(['outreach.auto_run' => true]);
        $this->actingAs($this->superAdmin)->post(route('admin.outreach.imports.store'), ['file' => $this->csv("email,name\nauto1@example.com,Auto One\nauto2@example.com,Auto Two\n")])->assertRedirect();
        $import = ExternalContactImport::latest('id')->firstOrFail();
        $this->assertSame(['previewed', 2], [$import->status, $import->valid_rows], 'analyzed right after the upload response');

        Cache::forget('outreach:auto-run:kick'); // the kick is throttled to one per 10 seconds
        $this->post(route('admin.outreach.imports.confirm', $import), ['legal_basis' => 'consent', 'consent_source' => 'auto test', 'consent_at' => '2026-11-01',
            'existing' => 'skip', 'attest' => '1'])->assertRedirect();
        $this->assertSame(['completed', 2], [$import->fresh()->status, ExternalContact::count()], 'imported right after the confirm response');

        // Only one run at a time: while a run holds the lock, another one skips.
        $lock = Cache::lock('outreach:run', 60);
        $this->assertTrue($lock->get());
        $this->artisan('outreach:run')->expectsOutputToContain('[skip]')->assertSuccessful();
        $lock->release();
        Queue::assertNothingPushed();
    }

    public function test_with_auto_run_a_launched_campaign_sends_and_completes_on_its_own_and_the_page_follows_it(): void
    {
        Queue::fake();
        config(['outreach.auto_run' => true, 'outreach.sending_enabled' => true]);
        $this->contact('auto-send@example.com');
        $campaign = $this->campaign();

        // A campaign scheduled for later: the page polls (slowly) and shows it is not due yet.
        $this->actingAs($this->superAdmin);
        $later = $this->campaign(['name' => 'Later', 'status' => 'scheduled', 'scheduled_at' => now()->addDay()]);
        $this->get(route('admin.outreach.campaigns.show', $later))->assertOk()->assertSee('data-out-live', false)->assertSee('data-due="0"', false);

        Cache::forget('outreach:auto-run:kick');
        $this->post(route('admin.outreach.campaigns.launch', $campaign), ['when' => 'now'])->assertRedirect();
        $campaign->refresh();
        $this->assertSame('completed', $campaign->status, 'started, sent and closed right after the launch response');
        $this->assertSame('sent', OutreachDelivery::where('outreach_campaign_id', $campaign->id)->value('status'));

        $this->getJson(route('admin.outreach.campaigns.status', $campaign))->assertOk()
            ->assertJson(['status' => 'completed', 'live' => false, 'fingerprint' => 'completed|sent:1']);
        $this->get(route('admin.outreach.campaigns.show', $campaign))->assertOk()->assertDontSee('data-out-live', false);
        Queue::assertNothingPushed();
    }

    public function test_large_files_are_imported_in_resumable_chunks_and_an_interrupted_import_continues_without_duplicates(): void
    {
        config(['outreach.processing' => 'queue', 'outreach.import.chunk' => 25, 'outreach.import.job_budget_seconds' => 0]);
        $rows = "email,name\n";
        for ($i = 1; $i <= 120; $i++) {
            $rows .= "lead{$i}@bulk.example.com,Lead {$i}\n";
        }
        Queue::fake();
        $this->actingAs($this->superAdmin)->post(route('admin.outreach.imports.store'), ['file' => $this->csv($rows)]);
        $import = ExternalContactImport::latest('id')->firstOrFail();
        $importer = app(ContactImporter::class);
        $importer->analyze($import->id);
        $this->confirm($import->fresh());
        Queue::assertPushed(ProcessContactImport::class);

        // First job: one chunk, then hands over (budget exhausted).
        $this->assertTrue($importer->process($import->id));
        $this->assertSame([25, 'queued'], [$import->fresh()->imported_rows, $import->fresh()->status]);
        $this->assertSame(25, ExternalContact::count());

        // The next worker dies mid-way: the import stays "processing" with an old heartbeat…
        $import->forceFill(['status' => 'processing', 'heartbeat_at' => now()->subMinutes(30)])->save();
        $this->assertTrue($importer->process($import->id), 'a new worker takes over the stale claim and continues from the cursor');
        $this->assertSame(50, ExternalContact::count());
        ExternalContactImport::whereKey($import->id)->update(['status' => 'processing', 'heartbeat_at' => now()->subMinutes(30)]);
        // …and the scheduler resumes it.
        $this->assertSame(1, $importer->resumeStale());
        while ($importer->process($import->id)) {
        }
        $import->refresh();
        $this->assertSame(['completed', 120, 120], [$import->status, $import->imported_rows, ExternalContact::count()]);
        $this->assertSame(120, DB::table('external_contact_list_members')->count(), 'every contact joined the list exactly once');
    }

    public function test_confirming_twice_imports_once_and_requires_the_consent_attestation(): void
    {
        $import = $this->upload($this->csv("email\na@example.com\n"));
        $this->post(route('admin.outreach.imports.confirm', $import), ['legal_basis' => 'consent', 'consent_source' => 'x', 'consent_at' => '2026-11-01', 'existing' => 'skip'])
            ->assertSessionHasErrors('attest');
        $this->post(route('admin.outreach.imports.confirm', $import), ['legal_basis' => 'consent', 'consent_source' => '', 'existing' => 'skip', 'attest' => '1'])
            ->assertSessionHasErrors(['consent_source', 'consent_at']);
        $this->confirm($import);
        $this->post(route('admin.outreach.imports.confirm', $import), ['legal_basis' => 'consent', 'consent_source' => 'x', 'consent_at' => '2026-11-01', 'existing' => 'skip', 'attest' => '1'])
            ->assertStatus(422);
        $this->assertSame(1, ExternalContact::count());
    }

    // ── Campaigns ────────────────────────────────────────────────────────────

    public function test_a_draft_is_created_from_the_form_and_readiness_lists_what_blocks_the_launch(): void
    {
        $this->contact('a@example.com');
        $template = $this->template();
        $this->actingAs($this->superAdmin)->post(route('admin.outreach.campaigns.store'), [
            'name' => 'Expo follow-up', 'engagement_template_id' => $template->id, 'locale' => 'en', 'timezone' => 'Asia/Riyadh',
            'sender_email' => 'sales@outreach.socialeaz.test', 'reply_to' => 'sales@socialeaz.test', 'subject' => 'Hi {{ name }}',
            'audience' => ['lists' => [], 'filters' => ['location' => 'Riyadh']],
        ])->assertRedirect();
        $campaign = OutreachCampaign::firstOrFail();
        $this->assertSame(['draft', ['location' => 'Riyadh']], [$campaign->status, $campaign->audience['filters']]);
        $this->assertContains(__('outreach.readiness.no_eligible'), app(OutreachRunner::class)->readiness($campaign), 'nobody in Riyadh yet');

        // A sender outside the approved list and registered-user variables are refused.
        $this->put(route('admin.outreach.campaigns.update', $campaign), ['name' => 'x', 'locale' => 'en', 'timezone' => 'UTC', 'sender_email' => 'ceo@gmail.com'])
            ->assertSessionHasErrors('sender_email');
        $this->put(route('admin.outreach.campaigns.update', $campaign), ['name' => 'x', 'locale' => 'en', 'timezone' => 'UTC', 'subject' => 'Your plan {{ subscription_plan }}'])
            ->assertSessionHasErrors('subject');

        $bad = $this->campaign(['engagement_template_id' => $this->template('Your {{ subscription_plan }} plan')->id]);
        $this->assertStringContainsString('subscription_plan', implode(' ', app(OutreachRunner::class)->readiness($bad)));
        config(['outreach.mailer' => null, 'outreach.require_dedicated_mailer' => true]);
        $this->assertContains(__('outreach.readiness.no_dedicated_mailer'), app(OutreachRunner::class)->readiness($bad));
        config(['outreach.mailer' => 'nope']);
        $this->assertContains(__('outreach.readiness.unknown_mailer', ['mailer' => 'nope']), app(OutreachRunner::class)->readiness($bad));
    }

    public function test_a_test_email_goes_to_one_address_with_sample_data_and_is_not_counted(): void
    {
        $campaign = $this->campaign();
        $this->actingAs($this->superAdmin)->post(route('admin.outreach.campaigns.test', $campaign), ['to' => 'qa@socialeaz.test'])->assertRedirect();
        Mail::assertSent(EngagementMail::class, fn ($m) => $m->hasTo('qa@socialeaz.test') && str_starts_with($m->layout['subject'], '[Test] Hello Sara Ahmed'));
        Mail::assertSentCount(1);
        $this->assertSame(0, OutreachDelivery::count());
    }

    public function test_only_eligible_contacts_receive_a_campaign(): void
    {
        $ok = $this->contact('ok@example.com', ['website' => 'https://ok.example.com', 'location' => 'Riyadh']);
        $this->contact('li@example.com', ['legal_basis' => 'legitimate_interest']);
        $this->contact('unknown@example.com', ['legal_basis' => 'unknown']);
        $this->contact('excluded@example.com', ['excluded_at' => now()]);
        $this->contact('unsub@example.com', ['status' => 'unsubscribed']);
        $this->contact('suppressed@example.com');
        OutreachSuppression::add('suppressed@example.com', 'manual');
        $this->contact('bounced@example.com');
        EmailSuppression::add('bounced@example.com', 'bounce', 'sendgrid');
        $this->contact($this->owner->email); // a registered user who also sits in an imported file

        $campaign = $this->launchAndRun($this->campaign());
        $this->assertSame(['sending', 8, 7], [$campaign->status, $campaign->audience_total, $campaign->audience_excluded]);
        $this->assertSame([$ok->id], OutreachDelivery::pluck('external_contact_id')->all());

        // Legitimate interest becomes eligible only when the legal team enables it.
        config(['outreach.eligible_bases' => ['consent', 'legitimate_interest']]);
        $this->assertSame(2, ExternalContact::eligible()->count());
    }

    public function test_nothing_is_sent_while_sending_is_disabled_then_emails_go_out_once_at_the_configured_rate(): void
    {
        foreach (range(1, 3) as $i) {
            $this->contact("lead{$i}@example.com", ['website' => 'https://lead'.$i.'.example.com', 'location' => 'Dammam']);
        }
        $campaign = $this->launchAndRun($this->campaign());
        $this->assertSame(3, OutreachDelivery::where('status', 'queued')->count());
        Mail::assertNothingSent();

        config(['outreach.sending_enabled' => true, 'outreach.limits.send_rate_per_minute' => 2]);
        $this->artisan('outreach:run')->assertSuccessful();
        $this->assertSame(2, OutreachDelivery::where('status', 'sent')->count(), 'at most the per-minute rate');
        $this->artisan('outreach:run')->assertSuccessful(); // e.g. an admin page kicked another run in the same minute
        $this->assertSame(2, OutreachDelivery::where('status', 'sent')->count(), 'the rate holds across runs within a minute');
        Mail::assertSent(EngagementMail::class, function ($m) {
            $headers = $m->headers()->text;

            return $m->hasTo('lead1@example.com') && $m->layout['subject'] === 'Hello Lead1' && str_contains($m->layout['blocks_html'], 'https://lead1.example.com')
                && str_contains($m->layout['blocks_html'], 'Dammam') && ! empty($headers['List-Unsubscribe']) && $headers['List-Unsubscribe-Post'] === 'List-Unsubscribe=One-Click'
                && $m->sender['email'] === 'sales@outreach.socialeaz.test' && $m->sender['reply_to'] === 'sales@socialeaz.test'
                && str_contains($headers['X-SMTPAPI'], 'out_delivery');
        });

        // Duplicate-send prevention: a retried job for an already-sent delivery mails nothing.
        $sent = OutreachDelivery::where('status', 'sent')->first();
        $this->assertSame('sent', app(OutreachRunner::class)->send($sent->id));
        Mail::assertSentCount(2);

        $this->travel(1)->minutes();
        $this->artisan('outreach:run')->assertSuccessful();
        $this->artisan('outreach:run')->assertSuccessful();
        $this->assertSame(['completed', 3], [$campaign->fresh()->status, OutreachDelivery::where('status', 'sent')->count()]);
        Mail::assertSentCount(3);

        // The daily limit stops further sends.
        config(['outreach.limits.daily_limit' => 3]);
        $this->assertSame(0, app(OutreachRunner::class)->dispatchDue());
    }

    public function test_a_scheduled_campaign_starts_at_its_time_and_can_be_paused_resumed_and_cancelled(): void
    {
        config(['outreach.sending_enabled' => true]);
        $this->contact('a@example.com');
        $this->contact('b@example.com');
        $campaign = $this->campaign(['scheduled_at' => CarbonImmutable::parse('2026-12-03 15:00', 'Asia/Riyadh')->utc()]);
        $this->actingAs($this->superAdmin)->post(route('admin.outreach.campaigns.launch', $campaign))->assertRedirect();
        $this->assertSame('scheduled', $campaign->fresh()->status);
        $this->artisan('outreach:run');
        $this->assertSame([0, 'scheduled'], [OutreachDelivery::count(), $campaign->fresh()->status], 'not before its time');

        $this->post(route('admin.outreach.campaigns.pause', $campaign))->assertRedirect();
        $this->travelTo(CarbonImmutable::parse('2026-12-03 15:01', 'Asia/Riyadh'));
        $this->artisan('outreach:run');
        $this->assertSame([0, 'paused'], [OutreachDelivery::count(), $campaign->fresh()->status], 'a paused campaign does not start');

        $this->post(route('admin.outreach.campaigns.resume', $campaign))->assertRedirect();
        config(['outreach.limits.send_rate_per_minute' => 1]);
        $this->artisan('outreach:run');
        $this->assertSame(['sending', 1, 1], [$campaign->fresh()->status, OutreachDelivery::where('status', 'sent')->count(), OutreachDelivery::where('status', 'queued')->count()]);

        $this->post(route('admin.outreach.campaigns.cancel', $campaign))->assertRedirect();
        $this->artisan('outreach:run');
        $this->assertSame('cancelled', $campaign->fresh()->status);
        $this->assertSame('campaign_cancelled', OutreachDelivery::where('status', 'skipped')->value('reason'));
        Mail::assertSentCount(1);
    }

    public function test_temporary_failures_are_retried_and_then_recorded_as_failed(): void
    {
        $this->contact('flaky@example.com');
        $this->launchAndRun($this->campaign()); // queued while sending is off
        config(['outreach.sending_enabled' => true]);
        // The mail server answers with a temporary error every time.
        $mailer = \Mockery::mock();
        $mailer->shouldReceive('to->send')->andThrow(new \RuntimeException('421 Service not available'));
        $runner = \Mockery::mock(OutreachRunner::class, [app(OutreachAudience::class), app(OutreachRenderer::class),
            app(OutreachAudit::class)])->makePartial();
        $runner->shouldReceive('mailer')->andReturn($mailer);

        $delivery = OutreachDelivery::firstOrFail();
        $this->assertSame('queued', $runner->send($delivery->id));
        $this->assertSame([1, '421 Service not available'], [$delivery->fresh()->attempts, $delivery->fresh()->error]);
        $this->assertTrue($delivery->fresh()->scheduled_for->isFuture(), 'retried later, not immediately');
        $runner->send($delivery->id);
        $this->assertSame('failed', $runner->send($delivery->id));
        $this->assertSame(['failed', 'send_error', 3], [$delivery->fresh()->status, $delivery->fresh()->reason, $delivery->fresh()->attempts]);
    }

    public function test_a_contact_who_unsubscribes_after_launch_is_skipped_and_the_link_unsubscribes_for_good(): void
    {
        config(['outreach.sending_enabled' => true, 'outreach.limits.send_rate_per_minute' => 1]);
        $a = $this->contact('a@example.com');
        $b = $this->contact('b@example.com');
        $campaign = $this->launchAndRun($this->campaign());
        $first = OutreachDelivery::where('status', 'sent')->firstOrFail();
        $url = OutreachRunner::unsubscribeUrl($first);

        $this->get($url)->assertOk()->assertSee(__('outreach.public.unsubscribe_confirm'));
        $this->assertSame('active', ExternalContact::find($first->external_contact_id)->status, 'opening the link (or a link scanner) does not unsubscribe');
        $this->get($url.'x')->assertForbidden();
        $this->post($url, ['confirm' => 1])->assertOk()->assertSee(__('outreach.public.unsubscribed_title'));
        $this->post($url)->assertOk(); // one-click (RFC 8058) again: harmless

        $contact = ExternalContact::find($first->external_contact_id);
        $this->assertSame('unsubscribed', $contact->status);
        $this->assertSame('unsubscribed', OutreachSuppression::find($contact->email)->reason);
        $this->assertNotNull($first->fresh()->unsubscribed_at);

        // The other contact unsubscribes (e.g. by reply, handled by an admin) before their email goes out.
        $other = $first->external_contact_id === $a->id ? $b : $a;
        $this->actingAs($this->superAdmin)->post(route('admin.outreach.contacts.suppression', $other), ['action' => 'suppress'])->assertRedirect();
        $this->travel(1)->minutes();
        $this->artisan('outreach:run');
        $skipped = OutreachDelivery::where('external_contact_id', $other->id)->firstOrFail();
        $this->assertSame(['skipped', 'unsubscribed'], [$skipped->status, $skipped->reason]);
        Mail::assertSentCount(1);
        $this->assertSame(1, app(OutreachStats::class)->for($campaign->id)['unsubscribed']);

        // Deleting the contact keeps the suppression: the address can't come back through an import.
        $this->delete(route('admin.outreach.contacts.destroy', $contact))->assertRedirect();
        $this->assertTrue(OutreachSuppression::whereKey('a@example.com')->exists() || OutreachSuppression::whereKey('b@example.com')->exists());
        $import = $this->upload($this->csv("email\n{$contact->email}\n"));
        $this->assertSame(1, $import->suppressed_rows);
    }

    public function test_provider_events_feed_analytics_and_bounces_and_complaints_suppress_the_address(): void
    {
        config(['outreach.sending_enabled' => true]);
        foreach (['open', 'bounce', 'spam', 'quiet'] as $name) {
            $this->contact("{$name}@example.com");
        }
        $campaign = $this->launchAndRun($this->campaign());
        $stats = app(OutreachStats::class)->for($campaign->id);
        $this->assertSame([4, null, null], [$stats['sent'], $stats['delivered'], $stats['opened']], 'no provider events yet: "not reported", never 0');

        $d = fn ($email) => OutreachDelivery::where('email', $email)->firstOrFail();
        $events = [
            $this->event($d('open@example.com'), 'delivered'), $this->event($d('open@example.com'), 'open', ['sg_machine_open' => true]),
            $this->event($d('open@example.com'), 'open'), $this->event($d('open@example.com'), 'click', ['url' => 'https://socialeaz.com/demo']),
            $this->event($d('bounce@example.com'), 'bounce', ['reason' => '550 5.1.1 user unknown']),
            $this->event($d('spam@example.com'), 'delivered'), $this->event($d('spam@example.com'), 'spamreport'),
            $this->event($d('quiet@example.com'), 'delivered'),
            ['event' => 'delivered', 'email' => 'x@example.com', 'eng_delivery' => '1', 'sg_event_id' => 'engagement-stream'], // not ours
        ];
        $this->webhook($events)->assertStatus(202)->assertJson(['accepted' => 8]);
        $this->webhook($events)->assertStatus(202); // provider retry: no double counting

        $stats = app(OutreachStats::class)->for($campaign->id);
        $this->assertSame([3, 1, 1, 1, 1], [$stats['delivered'], $stats['bounced'], $stats['complained'], $stats['opened'], $stats['clicked']]);
        $this->assertSame([75.0, 25.0, 33.3, 33.3], [$stats['rates']['delivered'], $stats['rates']['bounce'], $stats['rates']['open'], $stats['rates']['click']]);
        $this->assertSame('bounced', ExternalContact::where('email', 'bounce@example.com')->value('status'));
        $this->assertTrue(EmailSuppression::blocks('bounce@example.com'), 'a dead address is suppressed for all platform mail');
        $this->assertSame('complained', ExternalContact::where('email', 'spam@example.com')->value('status'));
        $this->assertSame('complaint', OutreachSuppression::find('spam@example.com')->reason);
        $this->assertFalse(EmailSuppression::blocks('spam@example.com'), 'a complaint stops outreach, not transactional mail');

        $this->call('POST', route('outreach.webhooks.sendgrid'), [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_TIMESTAMP' => '1', 'HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_SIGNATURE' => base64_encode('forged')], json_encode($events))->assertForbidden();
    }

    // ── Admin screens, permissions, isolation ────────────────────────────────

    public function test_every_screen_renders_in_english_and_arabic_for_the_platform_administrator(): void
    {
        $contact = $this->contact('a@example.com', ['location' => 'الرياض']);
        $list = ExternalContactList::create(['name' => 'Expo']);
        $contact->lists()->attach($list);
        $import = $this->upload($this->csv("email\nb@example.com\n"));
        $campaign = $this->campaign();
        $urls = [route('admin.outreach.overview'), route('admin.outreach.contacts.index'), route('admin.outreach.contacts.index', ['eligibility' => 'eligible', 'list' => $list->id]),
            route('admin.outreach.contacts.show', $contact), route('admin.outreach.imports.index'), route('admin.outreach.imports.show', $import),
            route('admin.outreach.lists.index'), route('admin.outreach.campaigns.index'), route('admin.outreach.campaigns.create'),
            route('admin.outreach.campaigns.show', $campaign), route('admin.outreach.campaigns.edit', $campaign), route('admin.outreach.campaigns.preview', $campaign)];
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            foreach ($urls as $url) {
                $this->actingAs($this->superAdmin)->get($url)->assertOk();
            }
        }
        $this->get(route('admin.outreach.contacts.show', $contact))->assertSee('dir="ltr"', false);
        app()->setLocale('ar');
        $this->get(route('admin.outreach.overview'))->assertSee(__('outreach.title'));
        $this->get(route('admin.outreach.campaigns.preview', $campaign))->assertSee('Sara Ahmed')->assertSee('https://example.com');
        $csv = $this->get(route('admin.outreach.contacts.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('a@example.com', $csv);
    }

    public function test_only_platform_administrators_reach_outreach_and_contacts_are_kept_out_of_workspaces(): void
    {
        $support = User::factory()->create();
        $support->assignRole('customer_support');
        $contact = $this->contact('a@example.com');
        $campaign = $this->campaign();
        foreach ([[$this->owner, 403], [$support, 403]] as [$user, $status]) {
            $this->actingAs($user);
            $this->get(route('admin.outreach.overview'))->assertStatus($status);
            $this->get(route('admin.outreach.contacts.index'))->assertStatus($status);
            $this->get(route('admin.outreach.contacts.export'))->assertStatus($status);
            $this->post(route('admin.outreach.imports.store'), ['file' => $this->csv("email\nx@example.com\n")])->assertStatus($status);
            $this->post(route('admin.outreach.campaigns.launch', $campaign))->assertStatus($status);
            $this->delete(route('admin.outreach.contacts.destroy', $contact))->assertStatus($status);
        }
        $this->assertSame([0, 'draft', 1], [ExternalContactImport::count(), $campaign->fresh()->status, ExternalContact::count()]);
        $this->assertFalse(User::where('email', 'a@example.com')->exists());
        $this->assertFalse(Schema::hasColumn('external_contacts', 'workspace_id'), 'platform-level data, never tied to a tenant');
    }

    public function test_registered_user_engagement_templates_still_validate_and_render_the_new_contact_variables(): void
    {
        $registry = app(VariableRegistry::class);
        $this->assertContains('website', $registry->names());
        $row = collect($registry->registry('en'))->firstWhere('name', 'website');
        $this->assertSame(['external', 'external_contacts'], [$row['group'], $row['availability']]);
        $this->assertSame('general', collect($registry->describe('en'))->firstWhere('name', 'name')['group']);
        $this->assertSame('Sara Ahmed', $registry->sample('en')['name']);
    }
}
