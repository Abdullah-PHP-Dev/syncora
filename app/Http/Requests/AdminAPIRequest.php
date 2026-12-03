<?php

namespace App\Http\Requests;

use App\Services\Payments\Gateways\CardGatewayManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminAPIRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $key = $this->route('api') ?? $this->input('key');
        $valueRules = ['required', 'string'];
        if ($key === 'current_payment_gateway') {
            $valueRules[] = Rule::in(CardGatewayManager::GATEWAYS);
        }

        return [
            'key' => ['required', 'string', 'max:255'],
            'value' => $valueRules
        ];
    }
}
