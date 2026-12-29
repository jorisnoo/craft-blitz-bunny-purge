<?php

namespace Noo\CraftBlitzBunnyPurge;

use yii\base\Exception;

/**
 * A purge that retrying will not fix: a non-retryable response from Bunny, or
 * retries used up.
 */
class PurgeException extends Exception
{
    /** @var string[]|null URLs that the failed purge job should repeat, or null for all of them. */
    public ?array $urls = null;
    /** URLs already purged in the run that failed. */
    public int $sent = 0;
    public int $retryAfter = 0;

    /** Whether Bunny rejected the key, so no other URL can succeed either. */
    public function isKeyRejected(): bool
    {
        return $this->getCode() === 401;
    }

    public function getName(): string
    {
        return 'Bunny CDN Purge Exception';
    }
}
