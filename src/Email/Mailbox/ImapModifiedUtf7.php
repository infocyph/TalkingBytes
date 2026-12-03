<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Email\Mailbox;

final class ImapModifiedUtf7
{
    public static function decode(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (function_exists('mb_convert_encoding')) {
            return self::converted(mb_convert_encoding($value, 'UTF-8', 'UTF7-IMAP'), $value);
        }

        if (function_exists('imap_utf7_decode')) {
            return self::converted(imap_utf7_decode($value), $value);
        }

        return $value;
    }

    public static function encode(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (function_exists('mb_convert_encoding')) {
            return self::converted(mb_convert_encoding($value, 'UTF7-IMAP', 'UTF-8'), $value);
        }

        if (function_exists('imap_utf7_encode')) {
            return self::converted(imap_utf7_encode($value), $value);
        }

        return $value;
    }

    private static function converted(string|false $converted, string $original): string
    {
        return $converted === false ? $original : $converted;
    }
}
