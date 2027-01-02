<?php

declare(strict_types=1);

namespace App\Support\Email;

use Symfony\Component\Mime\Address;

/**
 * One key for every spelling of an address that ends up in the same mailbox, to count what is sent there.
 * For counting only: never send to it and never compare accounts by it.
 */
final class MailboxKey
{
    public static function for(string $address): string
    {
        $address = trim($address);

        try {
            // What the mail server is given: "ｅxample.com" and "example。com" are both example.com.
            $address = (new Address($address))->getEncodedAddress();
        } catch (\Throwable) {
            // Not an address. The form refuses it; the limiter only needs a key.
        }

        $address = mb_strtolower((string) preg_replace('/\([^)]*\)|["\s\\\\]/u', '', $address));
        $at = strrpos($address, '@');

        if ($at === false) {
            return hash('sha256', $address);
        }

        // "name+anything" and, at Gmail, "n.a.m.e" are the same person.
        $mailbox = str_replace('.', '', explode('+', substr($address, 0, $at))[0]);

        return hash('sha256', $mailbox.substr($address, $at));
    }
}
