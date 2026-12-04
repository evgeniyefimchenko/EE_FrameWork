<?php

namespace classes\system;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent compare the exact card representation before a write
final class ContentEntityTag {
    public static function forData(array $data): string {
        return '"' . hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"';
    }

    public static function matches(string $ifMatch, string $current): bool {
        $header = trim($ifMatch, " \t");
        if ($header === '*') {
            return true;
        }
        // An opaque tag can contain a comma. A weak tag never satisfies strong comparison.
        $tag = '(?:W/)?"[\x21\x23-\x7e\x80-\xff]*"';
        if (!preg_match("~^$tag(?:[ \t]*,[ \t]*$tag)*$~D", $header)) {
            return false;
        }
        preg_match_all("~$tag~", $header, $tags);
        return in_array($current, $tags[0], true);
    }

    public static function failed(): OperationResult {
        return OperationResult::failure('The entity has changed or no longer exists. Read it again before updating.', 'precondition_failed');
    }
}
