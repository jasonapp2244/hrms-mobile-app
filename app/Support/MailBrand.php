<?php

namespace App\Support;

use App\Models\Company;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Storage;

/**
 * Who an email says it is from, and the logo at its top (SaaS branding).
 *
 * One server now writes for many employers. A leave decision read on a phone
 * should say it came from the employer — "Northwind Cleaning", with their logo
 * — not from the software, so company mail carries the company's name in the
 * From line and its logo in the header. The sending *address* stays the
 * platform's (MAIL_FROM_ADDRESS): only that domain is set up to send, and a
 * forged-looking From address is what spam filters exist to catch.
 *
 * Mail from KEMP itself — sign-up codes, billing — passes no company and keeps
 * KEMP's own name.
 */
class MailBrand
{
    /** @return array{name: string, logo: ?string} */
    public static function for(?Company $company): array
    {
        $name = trim((string) $company?->name);

        return [
            'name' => $name !== '' ? $name : (string) config('app.name'),
            'logo' => $company?->logo ? Storage::disk('public')->url($company->logo) : null,
        ];
    }

    /**
     * A new mail message branded for whoever it is going to: their company's
     * name and logo when the recipient belongs to one, KEMP's otherwise.
     */
    public static function message(object $notifiable): MailMessage
    {
        $company = $notifiable instanceof \App\Models\User ? $notifiable->company : null;

        return self::apply(new MailMessage, $company);
    }

    /**
     * KEMP writing to a customer about its own subscription: the customer's
     * logo and name in the header, but KEMP as the sender and in the footer —
     * a receipt "from Acme Corporation, © Acme Corporation" sent to Acme would
     * read as if they had billed themselves.
     */
    public static function subscription(MailMessage $message, Company $company): MailMessage
    {
        $message->viewData['brand'] = self::for($company) + ['footer' => (string) config('app.name')];

        return $message;
    }

    /** Brand a notification mail: From name, header name and logo. */
    public static function apply(MailMessage $message, ?Company $company): MailMessage
    {
        $brand = self::for($company);

        if ($company) {
            $message->from((string) config('mail.from.address'), $brand['name']);
        }

        $message->viewData['brand'] = $brand;

        return $message;
    }

    /**
     * The logo as a data: URI, for PDFs. dompdf will not fetch a remote URL
     * with remote access off (as it is here), and a path would tie the PDF to
     * this server's file layout. Null when there is no logo or it is not readable.
     */
    public static function logoDataUri(?Company $company): ?string
    {
        if (! $company?->logo || ! Storage::disk('public')->exists($company->logo)) {
            return null;
        }

        $bytes = Storage::disk('public')->get($company->logo);
        $mime = Storage::disk('public')->mimeType($company->logo) ?: 'image/png';

        return 'data:' . $mime . ';base64,' . base64_encode($bytes);
    }
}
