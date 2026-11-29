<?php

namespace App\Support;

/**
 * LinkedIn's "little" text format, used by the Posts API `commentary` field.
 * learn.microsoft.com/linkedin/marketing/community-management/shares/little-text-format
 *
 * "All reserved characters need to be escaped with a backslash, even if those
 * characters are not used in one of the supported elements or templates":
 *   | { } @ [ ] ( ) < > # \ * _ ~
 * Sent raw, LinkedIn reads them as markup and the post shows only the text
 * before the first one (a caption cut to its first few words).
 *
 * A hashtag ("#word") is itself little syntax (HashtagElement ::= '#' SINGLE_WORD),
 * so it stays unescaped and LinkedIn keeps it a clickable hashtag.
 */
class LinkedInText
{
    private const RESERVED = ['\\', '|', '{', '}', '@', '[', ']', '(', ')', '<', '>', '#', '*', '_', '~'];

    /** Plain text from the composer -> little text for `commentary`. */
    public static function toLittle(string $text): string
    {
        // Hashtags first, swapped out so the escaping below leaves them alone.
        $tags = [];
        $text = preg_replace_callback('/(?<![\p{L}\p{N}_&\/])[#＃]([\p{L}\p{N}_]+)/u', function ($m) use (&$tags) {
            $tags[] = $m[0];

            return "\u{E000}" . (count($tags) - 1) . "\u{E001}";
        }, $text);

        $escaped = '';
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) as $char) {
            $escaped .= in_array($char, self::RESERVED, true) ? '\\' . $char : $char;
        }

        // An underscore inside a hashtag would read as italics - escape just that.
        return preg_replace_callback('/\x{E000}(\d+)\x{E001}/u', fn ($m) => str_replace('_', '\\_', $tags[(int) $m[1]]), $escaped);
    }

    /**
     * little text from LinkedIn (imported posts) -> plain text: hashtag
     * templates back to "#word", mentions to their name, escapes removed.
     */
    public static function fromLittle(string $little): string
    {
        $text = preg_replace('/\{hashtag\|\\\\?([#＃])\|([^}]*)\}/u', '#$2', $little);
        $text = preg_replace('/@\[((?:\\\\.|[^\]\\\\])*)\]\(urn:li:[^)]+\)/u', '$1', $text);

        return preg_replace('/\\\\([|{}@\[\]()<>#\\\\*_~])/u', '$1', $text);
    }
}
