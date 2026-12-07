<?php
namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use App\Models\Restaurant;
use Illuminate\Validation\Rule;
use Carbon\Carbon;

class PostRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {   
        $platforms = ['facebook', 'instagram', 'x', 'google', 'tiktok', 'youtube', 'linkedin', 'whatsapp', 'threads', 'pinterest'];
        
        $rules = [
            'title'      => ['nullable', 'string', 'max:' . \App\Support\PlatformTextLimits::MAX_TITLE],
            // The longest any platform accepts (Facebook); each selected
            // platform's own limit is checked in withValidator().
            'content'    => ['required', 'string', 'min:1', 'max:' . \App\Support\PlatformTextLimits::MAX_CONTENT],
            'platforms'  => ['required', 'array', 'min:1'],
            'platforms.*' => ['required', 'string', 'in:' . implode(',', $platforms)],
            //'ai_image_url' => ['nullable', 'required_without:media'],
            'media'        => ['nullable', 'array'],
            'media.*'        => ['nullable', 'file'],
            // Media Gallery items (MediaAsset ids) - ownership is enforced by
            // PostController::galleryMedia(), not by a bare 'exists' rule.
            'media_asset_ids'   => ['nullable', 'array', 'max:20'],
            'media_asset_ids.*' => ['integer'],
            
            'url' => ['nullable', 'url'],
            
            // Only the seller's own categories.
            'category_id' => ['required', 'integer', Rule::exists('post_categories', 'id')->where('user_id', $this->user()?->id)],
            
            // Saved as a draft: nothing is published until it's queued from the listing.
            'save_as_draft' => ['nullable', 'boolean'],
            'schedule_mode' => ['nullable', 'boolean'],
            'schedule_at' => [
                'nullable',
                Rule::requiredIf(fn () => $this->input('schedule_mode') == 1),
                Rule::when(
                    $this->input('schedule_mode') == 1,
                    [
                        'date',
                        'after:' . Carbon::now()->addMinutes(10)->toDateTimeString(),
                    ]
                ),
            ],
            
            'expiry_mode' => ['nullable', 'boolean'],
            'expiry_at' => [
                'nullable',
                Rule::requiredIf(fn () => $this->input('expiry_mode') == 1),
                Rule::when(
                    $this->input('expiry_mode') == 1,
                    [
                        'date',
                        'after:now',
                        'after:schedule_at',
                    ]
                ),
            ],

            // WhatsApp has no public feed to post to - a WhatsApp "post"
            // here is a broadcast: an already-approved Message Template
            // (WhatsApp requires templates for messages outside an active
            // 24h customer conversation) sent to a list of numbers. See
            // WhatsAppPostService.
            'whatsapp_recipients' => [
                Rule::requiredIf(fn () => in_array('whatsapp', $this->input('platforms', []))),
                'nullable',
                'string',
            ],
            'whatsapp_template_name' => [
                Rule::requiredIf(fn () => in_array('whatsapp', $this->input('platforms', []))),
                'nullable',
                'string',
                'max:255',
            ],
            'whatsapp_template_language' => ['nullable', 'string', 'max:10'],

            // Pinterest: the board each selected account pins to (keyed by
            // social account id), the Pin's destination link and alt text.
            // Boards are checked against the account in PinterestPostService.
            'pinterest_boards'   => ['nullable', 'array', 'max:50'],
            'pinterest_boards.*' => ['nullable', 'string', 'regex:/^\d{1,30}$/'],
            'pinterest_link'     => ['nullable', 'url:http,https', 'max:2048'],
            'pinterest_alt_text' => ['nullable', 'string', 'max:500'],
        ];

        // Add validation rules for each platform's pages
        foreach ($platforms as $platform) {
            $rules[$platform . '.pages'] = [
                'nullable',
                'array',
                // Only validate if the platform is selected in platforms array
                Rule::requiredIf(fn () => in_array($platform, $this->input('platforms', []))),
            ];
            
            $rules[$platform . '.pages.*'] = [
                'integer',
                // post_accounts was dropped in favor of social_accounts
                // back in 2026_08_26_100005_drop_legacy_account_columns_
                // and_tables.php - this rule was never updated to match,
                // so it had silently referenced a nonexistent table ever
                // since (found while testing the composer form's real
                // submit path). PostController::store() already resolves
                // these same ids against SocialAccount (with a
                // has_posting_permission check on top) - this just makes
                // the validation layer agree with what store() actually
                // does.
                'exists:social_accounts,id',
            ];
        }

        return $rules;
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array
     */
    public function messages(): array
    {
        $messages = [
            'content.required' => 'Please enter post content.',
            'content.min' => 'Post content must be at least 1 character.',
            'content.max' => 'Post content cannot exceed ' . number_format(\App\Support\PlatformTextLimits::MAX_CONTENT) . ' characters.',
            'title.max' => 'The title can be up to ' . \App\Support\PlatformTextLimits::MAX_TITLE . ' characters.',
            
            'platforms.required' => 'Please select at least one platform.',
            'platforms.min' => 'Please select at least one platform.',
            'platforms.*.in' => 'Invalid platform selected.',
            
            'category_id.required' => 'Please select a category.',
            'category_id.exists' => 'Selected category does not exist.',
            
            'media.max' => 'Media file cannot exceed 10MB.',
            
            'schedule_at.required_if' => 'Schedule date is required when scheduling is enabled.',
            'schedule_at.after' => 'Schedule date must be at least 10 minutes from now.',
            
            'expiry_at.required_if' => 'Expiry date is required when expiry is enabled.',
            'expiry_at.after' => 'Expiry date must be in the future.',

            'whatsapp_recipients.required' => 'Please enter at least one recipient phone number.',
            'whatsapp_template_name.required' => 'Please enter the name of an approved WhatsApp template.',
        ];

        // Add messages for each platform's pages
        $platforms = ['facebook', 'instagram', 'x', 'google', 'tiktok', 'youtube', 'linkedin', 'whatsapp', 'threads', 'pinterest'];
        foreach ($platforms as $platform) {
            $label = \App\Support\PlatformTextLimits::LIMITS[$platform]['label'] ?? ucfirst($platform);
            $messages[$platform . '.pages.required'] = "Select at least one {$label} account to post to.";
            $messages[$platform . '.pages.required_if'] = "Select at least one {$label} account to post to.";
            $messages[$platform . '.pages.*.exists'] = "One of the selected {$label} accounts is no longer connected - reconnect it in Connections.";
        }

        return $messages;
    }

    /**
     * Each selected platform's own text limits (PlatformTextLimits) - eg.
     * Instagram 2,200, X 280 without X Premium, LinkedIn 3,000.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($validator->errors()->has('content') || ! is_array($this->input('platforms'))) {
                return;
            }

            $accountIds = collect($this->input('platforms'))
                ->mapWithKeys(fn ($platform) => [$platform => array_map('intval', (array) $this->input("{$platform}.pages", []))])
                ->all();

            $problems = \App\Support\PlatformTextLimits::check(
                $this->input('platforms'), $accountIds, (string) $this->input('content'), $this->input('title'), (int) $this->user()?->id
            );

            foreach ($problems as $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add('content', $message);
                }
            }
        });
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation()
    {
        // Convert comma-separated string to array if needed
        if ($this->has('platforms') && is_string($this->platforms)) {
            $this->merge([
                'platforms' => explode(',', $this->platforms)
            ]);
        }

        // The composer sends schedule/expiry times as typed (no offset) plus
        // the browser's time zone; schedules are stored and run in app time.
        $timezone = $this->input('timezone');
        foreach (['schedule_at', 'expiry_at'] as $field) {
            $value = $this->input($field);
            if ($timezone && is_string($value) && $value !== '' && strtotime($value) !== false) {
                $this->merge([$field => \App\Http\Controllers\Admin\PostController::toAppTime($value, $timezone)->toDateTimeString()]);
            }
        }
    }

    /**
     * Get the validated data with additional processing.
     */
    public function validated($key = null, $default = null)
    {
        $data = parent::validated();
        
        // Process page selections
        $selectedPages = [];
        $platforms = ['facebook', 'instagram', 'x', 'google', 'tiktok', 'youtube', 'linkedin', 'whatsapp', 'threads', 'pinterest'];
        
        foreach ($platforms as $platform) {
            if (isset($data[$platform]['pages']) && !empty($data[$platform]['pages'])) {
                $selectedPages[$platform] = $data[$platform]['pages'];
            }
        }
        
        // Add processed pages to data
        $data['selected_pages'] = $selectedPages;
        
        return $data;
    }
}