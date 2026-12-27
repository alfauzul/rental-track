<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * Commercial figures (rates, charges, invoice and backcharge amounts) show only to people with Accounts
 * access, view or edit (zul 27 Dec, update-105). Every page that prints one asks can() first.
 *
 * Notes and remarks are typed freely, so an amount in them ("transport RM 550") is masked instead. Where the
 * person may edit such a text they get it masked too, and restore() puts the amounts back on saving.
 */
class Money
{
    public const MASK = 'RM •••';

    /** "RM 1,500.00", "RM200-300", "2500/month". Bare numbers can't be told from dates and quantities, so they stay. */
    private const AMOUNT = '~\b(?:RM|MYR)\s*\d[\d,]*(?:\.\d+)?(?:-\d[\d,]*(?:\.\d+)?)?|\b\d[\d,]*(?:\.\d+)?\s*(?:/|per)\s*(?:day|week|month|mth)\b~iu';

    /** True when the signed-in person may see figures. */
    public static function can(): bool
    {
        $me = auth()->user();
        if (! $me) {
            return false;
        }
        $attrs = request()->attributes;
        $key = 'rt-money-'.$me->id;
        if (! $attrs->has($key)) {
            $attrs->set($key, Access::allows($me, 'accounts'));
        }

        return $attrs->get($key);
    }

    /** The text as the signed-in person may read it. */
    public static function text(?string $text): ?string
    {
        return $text === null || self::can() ? $text : self::mask($text);
    }

    public static function mask(string $text): string
    {
        return preg_replace(self::AMOUNT, self::MASK, $text) ?? $text;
    }

    /** The text as typed by someone who saw $stored masked, with the hidden amounts of $stored back in their places. */
    public static function restore(?string $typed, ?string $stored, string $field): ?string
    {
        if ($typed === null || self::can()) {
            return $typed;
        }
        preg_match_all(self::AMOUNT, (string) $stored, $m);
        $amounts = $m[0];
        $places = substr_count($typed, self::MASK);
        if (! $places) {
            return $typed; // Nothing was hidden, or the person wrote a new text.
        }
        if ($places !== count($amounts)) {
            throw ValidationException::withMessages([$field => 'Keep every "'.self::MASK.'" in the text as it is: each one stands for an amount only people with Accounts access can see.']);
        }

        return preg_replace_callback('/'.preg_quote(self::MASK, '/').'/u', function () use (&$amounts) {
            return array_shift($amounts);
        }, $typed);
    }
}
