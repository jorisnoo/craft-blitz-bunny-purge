<?php

namespace Noo\CraftBlitzBunnyPurge;

use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\helpers\CachePurgerHelper;
use putyourlightson\blitz\jobs\PurgeSiteJob;
use putyourlightson\blitz\models\SiteUriModel;

/**
 * Runs a queued site purge, and continues any Bunny purge: the URLs to send,
 * the retry attempt of the first batch and the unattempted tail. Queued page
 * purges start in Blitz's driver job, which decides when they may run.
 *
 * Since Blitz 5.16, `DriverJob` carries no payload, and Blitz cancels pending
 * purges by releasing jobs that are a `PurgeSiteJob`, which carry their own
 * work. Extending it keeps these continuations cancellable.
 */
class BunnyPurgeJob extends PurgeSiteJob
{
    /** @var array{urls: string[], attempt: int, tail: string[]} */
    public array $work = ['urls' => [], 'attempt' => 0, 'tail' => []];

    /** @var array{message: string, code: int}|null Terminal failure from another job. */
    public ?array $failure = null;

    /** @var array[] Pages to submit to Blitz once the rate limit expires. */
    public array $pendingSiteUris = [];

    public function execute($queue): void
    {
        if ($this->failure !== null) {
            throw new PurgeException($this->failure['message'], $this->failure['code']);
        }

        $purger = Blitz::$plugin->cachePurger;

        // Nothing is left to send to Bunny once another purger is selected.
        if (!$purger instanceof BunnyPurger) {
            return;
        }

        if ($this->pendingSiteUris) {
            $pages = array_map(static fn(array $page) => new SiteUriModel($page), $this->pendingSiteUris);
            CachePurgerHelper::addPurgerJob($pages, 'purgeUrisWithProgress');
            return;
        }

        $purger->resumeBunnyPurge($this->work, function(int $count, int $total, ?string $label = null) use ($queue): void {
            $this->setProgress($queue, $total > 0 ? $count / $total : 0, $label);
        });
    }
}
