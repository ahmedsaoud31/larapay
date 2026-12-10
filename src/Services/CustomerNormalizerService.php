<?php

namespace Larapay\Services;

class CustomerNormalizerService
{
    /**
     * Normalize customer name, email, phone (E.164 & digits), and external ID
     * across all payment gateways.
     *
     * @return array{
     *   name: string,
     *   first_name: string,
     *   last_name: string,
     *   full_name_two_words: string,
     *   email: ?string,
     *   phone: ?string,
     *   phone_digits: ?string,
     *   external_id: ?string
     * }
     */
    public function normalize(
        ?string $name = null,
        ?string $email = null,
        ?string $phone = null,
        ?string $externalId = null,
        string $defaultName = 'Valued Customer'
    ): array {
        $cleanName = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) ($name ?? ''))));
        if ($cleanName === '') {
            $cleanName = $defaultName;
        }

        $nameParts = explode(' ', $cleanName, 2);
        $firstName = $nameParts[0] ?? $defaultName;
        $lastName  = isset($nameParts[1]) ? trim($nameParts[1]) : '';
        $twoWords  = $lastName !== '' ? "{$firstName} {$lastName}" : "{$firstName} Customer";

        $cleanEmail = trim((string) ($email ?? ''));
        $validEmail = ($cleanEmail !== '' && filter_var($cleanEmail, FILTER_VALIDATE_EMAIL))
            ? $cleanEmail
            : null;

        $normalizedPhone = $this->normalizePhoneE164($phone);
        $phoneDigits     = $this->extractPhoneDigits($normalizedPhone ?: $phone);

        $cleanExtId = trim((string) ($externalId ?? ''));
        if ($cleanExtId === '') {
            $cleanExtId = null;
        }

        return [
            'name'                => $cleanName,
            'first_name'          => $firstName,
            'last_name'           => $lastName,
            'full_name_two_words' => $twoWords,
            'email'               => $validEmail,
            'phone'               => $normalizedPhone,
            'phone_digits'        => $phoneDigits,
            'external_id'         => $cleanExtId,
        ];
    }

    /**
     * Normalize a phone number into E.164 format (+[country][number]).
     * Returns null if empty or too short (< 7 digits).
     */
    public function normalizePhoneE164(?string $phone): ?string
    {
        $raw = trim((string) ($phone ?? ''));
        if ($raw === '') {
            return null;
        }

        $cleaned = preg_replace('/[^\d+]/', '', $raw) ?? '';
        if ($cleaned === '') {
            return null;
        }

        if (str_starts_with($cleaned, '00')) {
            $cleaned = '+' . substr($cleaned, 2);
        } elseif (! str_starts_with($cleaned, '+')) {
            // Egyptian local mobile number 01xxxxxxxxx -> +201xxxxxxxxx
            if (preg_match('/^01\d{9}$/', $cleaned)) {
                $cleaned = '+2' . $cleaned;
            } else {
                $cleaned = '+' . ltrim($cleaned, '0');
            }
        } else {
            // Strip any secondary '+' signs inside the string
            $cleaned = '+' . preg_replace('/\D/', '', substr($cleaned, 1));
        }

        $digitsOnly = preg_replace('/\D/', '', $cleaned) ?? '';
        if (strlen($digitsOnly) < 7 || strlen($digitsOnly) > 15) {
            return null;
        }

        return '+' . $digitsOnly;
    }

    /**
     * Extract digits-only phone string (7..15 digits) suitable for PayPal `national_number`.
     */
    public function extractPhoneDigits(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) ($phone ?? '')) ?? '';
        if (strlen($digits) < 7) {
            return null;
        }

        return substr($digits, 0, 15);
    }

    /**
     * Build a PayPal Orders v2 compliant `payer` object from normalized customer info.
     *
     * @param  array<string, mixed>  $normalized
     * @return array<string, mixed>|null
     */
    public function buildPayPalPayer(array $normalized): ?array
    {
        $payer = [];

        $firstName = trim((string) ($normalized['first_name'] ?? ''));
        $lastName  = trim((string) ($normalized['last_name'] ?? ''));
        if ($firstName !== '') {
            $nameBlock = ['given_name' => mb_substr($firstName, 0, 140)];
            if ($lastName !== '') {
                $nameBlock['surname'] = mb_substr($lastName, 0, 140);
            }
            $payer['name'] = $nameBlock;
        }

        $email = $normalized['email'] ?? null;
        if (! empty($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $payer['email_address'] = $email;
        }

        $digits = $normalized['phone_digits'] ?? null;
        if (! empty($digits) && preg_match('/^\d{7,15}$/', (string) $digits)) {
            $payer['phone'] = [
                'phone_type'   => 'MOBILE',
                'phone_number' => [
                    'national_number' => (string) $digits,
                ],
            ];
        }

        // Only return payer if email, phone, or real non-generic name exists
        if (empty($payer['email_address']) && empty($payer['phone'])) {
            $fullName = trim((string) ($normalized['name'] ?? ''));
            if ($fullName === '' || $fullName === 'Valued Customer') {
                return null;
            }
        }

        return ! empty($payer) ? $payer : null;
    }
}
