<?php

namespace App\Services\Outreach\Import;

/**
 * Cleans one imported row: the email is normalized (trimmed, "mailto:" and <> removed,
 * lower-cased) and validated; optional fields are trimmed and length-limited. Also maps a
 * file's header row to the contact fields, whatever the column order or language.
 */
class ContactNormalizer
{
    /** Header aliases per field (compared after lower-casing and removing spaces, dashes, underscores, dots). */
    private const ALIASES = [
        'email' => ['email', 'emailaddress', 'e-mail', 'mail', 'emails', 'contactemail', 'businessemail', 'workemail', 'البريدالإلكتروني', 'البريدالالكتروني', 'البريد', 'الايميل', 'الإيميل', 'ايميل', 'إيميل'],
        'name' => ['name', 'fullname', 'contactname', 'contact', 'businessname', 'companyname', 'company', 'firstname', 'الاسم', 'اسم', 'الاسمالكامل', 'اسمالشركة', 'الشركة', 'جهةالاتصال'],
        'website' => ['website', 'web', 'site', 'url', 'websiteurl', 'domain', 'homepage', 'الموقعالإلكتروني', 'الموقعالالكتروني', 'موقعالويب', 'الرابط'],
        'phone' => ['phone', 'phonenumber', 'mobile', 'mobilenumber', 'tel', 'telephone', 'whatsapp', 'contactnumber', 'الهاتف', 'رقمالهاتف', 'الجوال', 'رقمالجوال', 'الموبايل', 'جوال', 'هاتف'],
        'location' => ['location', 'city', 'country', 'address', 'region', 'area', 'citycountry', 'الموقع', 'المدينة', 'الدولة', 'البلد', 'العنوان', 'المنطقة'],
    ];

    /** @return array<string, int> field => column index (only the fields found) */
    public function mapHeaders(array $headers): array
    {
        $mapping = [];
        foreach ($headers as $index => $header) {
            $key = $this->headerKey((string) $header);
            foreach (self::ALIASES as $field => $aliases) {
                if (! isset($mapping[$field]) && in_array($key, array_map(fn ($a) => $this->headerKey($a), $aliases), true)) {
                    $mapping[$field] = $index;
                    break;
                }
            }
        }

        return $mapping;
    }

    private function headerKey(string $header): string
    {
        $header = preg_replace('/^\xEF\xBB\xBF/', '', $header);

        return mb_strtolower(preg_replace('/[\s\-_.:*()]+/u', '', trim($header)));
    }

    public function email(?string $raw): ?string
    {
        $email = trim((string) $raw);
        $email = preg_replace('/^mailto:/i', '', $email);
        $email = trim($email, " \t\n\r\0\x0B<>\"'");
        $email = preg_replace('/\x{200B}|\x{200E}|\x{200F}|\x{FEFF}|\x{00A0}/u', '', $email); // zero-width / direction marks / nbsp

        return $email === '' ? null : mb_strtolower($email);
    }

    /** @return string|null error key ('missing_email' | 'invalid_email' | 'email_too_long'), null when valid */
    public function emailError(?string $email): ?string
    {
        if ($email === null || $email === '') {
            return 'missing_email';
        }
        if (mb_strlen($email) > 191) {
            return 'email_too_long';
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ! preg_match('/@[^@]+\.[a-z]{2,}$/i', $email)) {
            return 'invalid_email';
        }

        return null;
    }

    public function website(?string $raw): ?string
    {
        $url = trim((string) $raw);
        if ($url === '') {
            return null;
        }
        if (! preg_match('#^https?://#i', $url)) {
            $url = 'https://'.$url;
        }

        return filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_HOST) ? mb_substr($url, 0, 255) : mb_substr(trim((string) $raw), 0, 255);
    }

    public function phone(?string $raw): ?string
    {
        // Spreadsheets store long numbers as 9.665E+11 (Excel) or 9.66E11 (Google Sheets): expand them back.
        $phone = trim((string) $raw);
        if (preg_match('/^\d+(\.\d+)?E\+?\d+$/i', $phone)) {
            $phone = number_format((float) $phone, 0, '', '');
        }
        $phone = preg_replace('/[^\d+\-\s()]/u', '', $this->westernDigits($phone));

        return trim($phone) === '' ? null : mb_substr(trim($phone), 0, 50);
    }

    public function text(?string $raw, int $max = 191): ?string
    {
        $value = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $raw)));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private function westernDigits(string $value): string
    {
        return strtr($value, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
    }

    /** One row → cleaned fields + status/error (without duplicate/existing checks). */
    public function row(array $cells, array $mapping): array
    {
        $cell = fn (string $field) => isset($mapping[$field]) ? ($cells[$mapping[$field]] ?? null) : null;
        $raw = $cell('email');
        $email = $this->email($raw);
        $error = $this->emailError($email);

        return [
            'email' => $error ? null : $email,
            'raw_email' => $raw === null ? null : mb_substr((string) $raw, 0, 255),
            'name' => $this->text($cell('name')),
            'website' => $this->website($cell('website')),
            'phone' => $this->phone($cell('phone')),
            'location' => $this->text($cell('location')),
            'status' => $error ? 'invalid' : 'valid',
            'error' => $error,
        ];
    }
}
