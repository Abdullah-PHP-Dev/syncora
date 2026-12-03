<?php

namespace App\Services\Payments\Gateways;

use InvalidArgumentException;

class CardGatewayManager
{
    public const GATEWAYS = ['tap', 'clickpay', 'noon', 'paymob'];

    public function selectedGateway(): string
    {
        $gateway = adminSetting('current_payment_gateway', 'tap');

        if (! is_string($gateway) || ! in_array($gateway, self::GATEWAYS, true)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'payment_method' => __('Unsupported card payment gateway configuration.'),
            ]);
        }

        return $gateway;
    }

    public function driver(string $gateway)
    {
        return match ($gateway) {

            'tap'      => app(TapGateway::class),
            'clickpay' => app(ClickPayGateway::class),
            'paymob'   => app(PaymobGateway::class),
            'noon'     => app(NoonGateway::class),

            default => throw new InvalidArgumentException(
                "Unsupported card gateway: {$gateway}"
            ),
        };
    }
}
