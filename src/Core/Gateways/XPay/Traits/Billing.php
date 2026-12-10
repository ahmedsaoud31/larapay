<?php

namespace Larapay\Core\Gateways\XPay\Traits;

use Larapay\Services\CustomerNormalizerService;

trait Billing
{
    protected array $billing = [
        'name'        => null,
        'email'       => null,
        'phone'       => null,
        'external_id' => null,
        'customer_id' => null,
    ];

    /**
     * Set customer / billing details.
     *
     * XPay accepts:
     *  - name        : customer name (normalized)
     *  - email       : valid email
     *  - phone       : international E.164 format (e.g. +201000000000)
     *  - external_id : optional merchant reference ID (externalId on XPay)
     *  - customer_id : optional existing XPay customer ID (cus_...)
     */
    public function billing(
        ?string $name        = null,
        ?string $email       = null,
        ?string $phone       = null,
        ?string $external_id = null,
        ?string $customer_id = null,
    ): static {
        $this->billing['name']        = $name        ?? $this->billing['name'];
        $this->billing['email']       = $email       ?? $this->billing['email'];
        $this->billing['phone']       = $phone       ?? $this->billing['phone'];
        $this->billing['external_id'] = $external_id ?? $this->billing['external_id'];
        $this->billing['customer_id'] = $customer_id ?? $this->billing['customer_id'];

        if ($customer_id !== null && property_exists($this, 'customer_id')) {
            $this->customer_id = $customer_id;
        }
        if ($external_id !== null && property_exists($this, 'external_customer_id')) {
            $this->external_customer_id = $external_id;
        }

        return $this;
    }

    /**
     * Build the normalized billing payload expected by XPay.
     */
    protected function billingPayload(): array
    {
        $externalId = $this->billing['external_id']
            ?? (property_exists($this, 'external_customer_id') ? $this->external_customer_id : null);

        $normalized = (new CustomerNormalizerService())->normalize(
            name: $this->billing['name'] ?? null,
            email: $this->billing['email'] ?? null,
            phone: $this->billing['phone'] ?? null,
            externalId: $externalId,
        );

        return [
            'name'         => $normalized['full_name_two_words'],
            'email'        => $normalized['email'] ?? '',
            'phone_number' => $normalized['phone'] ?? '',
            'external_id'  => $normalized['external_id'] ?? '',
        ];
    }
}
