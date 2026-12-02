<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

/** Turns DataHandler's error log into a short, readable reason for NOVA (at most 1024 characters). */
final class DataHandlerMessages
{
    public const MAX_REASON = 1000; // posting-service accepts 1024, minus the "typo3_refused: " prefix

    /** "[1.2]: Attempt to …" → "Attempt to …" */
    public static function clean(string $message): string
    {
        return trim((string)preg_replace('/^\[[\d.]+\]:\s*/', '', strip_tags($message)));
    }

    /** @param list<string> $messages */
    public static function refusal(array $messages): string
    {
        $text = $messages === []
            ? 'TYPO3 did not save the item and gave no reason. See NOVA → NOVA connection in TYPO3.'
            : 'TYPO3 did not save the item: ' . implode(' | ', array_unique($messages));
        return mb_strlen($text) <= self::MAX_REASON ? $text : mb_substr($text, 0, self::MAX_REASON - 1) . '…';
    }
}
