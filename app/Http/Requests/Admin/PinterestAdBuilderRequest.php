<?php

namespace App\Http\Requests\Admin;

use App\Services\AdServices\PinterestCampaignBuilder as B;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The Pinterest campaign builder's submit payload. Every nested key has a
 * rule, so validated() keeps exactly these keys and nothing else.
 * Ownership of the campaign, board, Pin, audiences and gallery image is
 * checked by PinterestCampaignBuilder against the ad account.
 */
class PinterestAdBuilderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user();
    }

    public function rules(): array
    {
        $existing = fn () => $this->input('campaign.mode') === 'existing';

        return [
            'idempotency_key' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'objective' => ['required', Rule::in(array_keys(B::OBJECTIVES))],
            'status' => ['required', 'in:ACTIVE,PAUSED'],

            'campaign' => ['required', 'array'],
            'campaign.mode' => ['required', 'in:new,existing'],
            'campaign.id' => ['nullable', 'required_if:campaign.mode,existing', 'regex:/^\d+$/'],
            'campaign.name' => ['nullable', 'string', 'max:255'],
            'campaign.budget_mode' => ['nullable', 'in:campaign,adgroup'],
            'campaign.budget_type' => ['nullable', 'in:daily,lifetime'],
            'campaign.budget' => [Rule::requiredIf(fn () => ! $existing() && $this->input('campaign.budget_mode', 'campaign') === 'campaign'), 'nullable', 'numeric', 'min:1', 'max:10000000'],
            'campaign.start_time' => ['nullable', 'date'],
            'campaign.end_time' => ['nullable', 'date', 'after:campaign.start_time', 'after:now'],

            'adgroup' => ['required', 'array'],
            'adgroup.name' => ['nullable', 'string', 'max:255'],
            'adgroup.budget_type' => ['nullable', 'in:daily,lifetime'],
            'adgroup.budget' => ['nullable', 'numeric', 'min:1', 'max:10000000'],
            'adgroup.bid_strategy' => ['required', 'in:AUTOMATIC_BID,MAX_BID'],
            'adgroup.bid_amount' => ['nullable', 'required_if:adgroup.bid_strategy,MAX_BID', 'numeric', 'min:0.01', 'max:100000'],
            'adgroup.placement' => ['nullable', Rule::in(B::PLACEMENTS)],
            'adgroup.pacing' => ['nullable', 'in:STANDARD,ACCELERATED'],
            'adgroup.auto_targeting' => ['nullable', 'boolean'],
            'adgroup.start_time' => ['nullable', 'date'],
            'adgroup.end_time' => ['nullable', 'date', 'after:adgroup.start_time', 'after:now'],
            'adgroup.targeting' => ['required', 'array'],
            'adgroup.targeting.countries' => ['required', 'array', 'min:1', 'max:50'],
            'adgroup.targeting.countries.*' => ['string', 'alpha', 'size:2'],
            'adgroup.targeting.genders' => ['nullable', 'array'],
            'adgroup.targeting.genders.*' => [Rule::in(B::GENDERS)],
            'adgroup.targeting.min_age' => ['nullable', 'integer', 'min:' . B::MIN_AGE, 'max:' . B::MAX_AGE],
            'adgroup.targeting.max_age' => ['nullable', 'integer', 'min:' . B::MIN_AGE, 'max:' . B::MAX_AGE],
            'adgroup.targeting.locales' => ['nullable', 'array', 'max:24'],
            'adgroup.targeting.locales.*' => ['string', 'max:10', 'regex:/^[A-Za-z_-]+$/'],
            'adgroup.targeting.interests' => ['nullable', 'array', 'max:100'],
            'adgroup.targeting.interests.*' => ['string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/'],
            'adgroup.targeting.apptypes' => ['nullable', 'array'],
            'adgroup.targeting.apptypes.*' => [Rule::in(B::APPTYPES)],
            'adgroup.targeting.audiences' => ['nullable', 'array', 'max:50'],
            'adgroup.targeting.audiences.*' => ['string', 'regex:/^\d+$/'],
            'adgroup.targeting.excluded_audiences' => ['nullable', 'array', 'max:50'],
            'adgroup.targeting.excluded_audiences.*' => ['string', 'regex:/^\d+$/'],

            'ad' => ['required', 'array'],
            'ad.source' => ['required', 'in:existing,new'],
            'ad.pin_id' => ['nullable', 'required_if:ad.source,existing', 'regex:/^\d+$/'],
            'ad.board_id' => ['nullable', 'required_if:ad.source,new', 'regex:/^\d+$/'],
            'ad.media_id' => ['nullable', 'required_if:ad.source,new', 'integer'],
            'ad.title' => ['nullable', 'string', 'max:100'],
            'ad.description' => ['nullable', 'string', 'max:800'],
            'ad.link' => ['nullable', 'required_if:ad.source,new', 'url:https,http', 'max:2048'],
            'ad.alt_text' => ['nullable', 'string', 'max:500'],
            'ad.name' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function builderInput(): array
    {
        return collect($this->validated())->except('idempotency_key')->all();
    }
}
