<?php

use craft\events\RegisterComponentTypesEvent;
use GuzzleHttp\Client;
use craft\elements\Entry;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Noo\CraftBlitzBunnyPurge\BunnyPurgeJob;
use Noo\CraftBlitzBunnyPurge\BunnyPurger;
use Noo\CraftBlitzBunnyPurge\HttpGenerator;
use Noo\CraftBlitzBunnyPurge\Plugin;
use Noo\CraftBlitzBunnyPurge\PurgeBatcher;
use Noo\CraftBlitzBunnyPurge\PurgeException;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\helpers\CacheGeneratorHelper;
use putyourlightson\blitz\helpers\CachePurgerHelper;
use putyourlightson\blitz\helpers\DriverQueueHelper;
use putyourlightson\blitz\jobs\DriverJob;
use putyourlightson\blitz\jobs\RefreshCacheJob;
use putyourlightson\blitz\models\RefreshDataModel;
use putyourlightson\blitz\models\SettingsModel;
use putyourlightson\blitz\models\SiteUriModel;
use putyourlightson\blitz\services\CacheTagsService;
use putyourlightson\blitz\services\ClearCacheService;
use putyourlightson\blitz\services\RefreshCacheService;
use yii\base\Event;
use yii\db\Connection;
use yii\queue\ExecEvent;
use yii\queue\JobInterface;
use yii\queue\sync\Queue;

/** Blitz's tables in the disposable test database, created empty. */
function blitzDb(array $tables): Connection
{
    $socket = getenv('BUNNY_TEST_MYSQL_SOCKET');
    if (!$socket) {
        throw new RuntimeException('Run the suite with: bash scripts/with-test-mysql.sh vendor/bin/pest');
    }
    $db = new Connection(['dsn' => "mysql:unix_socket={$socket};dbname=bunny_queue_test", 'username' => 'root']);
    foreach ($tables as $name => $columns) {
        $db->createCommand("DROP TABLE IF EXISTS {$name}")->execute();
        $db->createCommand("CREATE TABLE {$name} ({$columns})")->execute();
    }
    return $db;
}

function driverTables(): array
{
    return [
        'blitz_queuesiteuris' => 'id INT AUTO_INCREMENT PRIMARY KEY, siteId INT, uri TEXT, uriHash CHAR(32)',
        'blitz_driverqueue' => 'id INT AUTO_INCREMENT PRIMARY KEY, siteUriId INT, driverId VARCHAR(255), driverMethod VARCHAR(255), priority INT, revision CHAR(36)',
    ];
}

beforeEach(function() {
    $this->http = new MockHandler();
    $stack = HandlerStack::create($this->http);
    $this->requests = [];
    $stack->push(Middleware::history($this->requests));
    $this->purger = new class extends BunnyPurger {
        public ClientInterface $client;
        public array $waits = [];
        public float $time = 0;
        protected function createClient(): ClientInterface { return $this->client; }
        protected function waitForRefill(int $seconds): void { $this->waits[] = $seconds; }
        protected function now(): float { return $this->time; }
    };
    $this->purger->client = new Client(['handler' => $stack]);
    $this->purger->apiKey = 'test-only';
    $this->purger->apiUrl = 'https://gateway.example/purge';
    $this->purger->batchSize = 1;

    Blitz::$plugin = $this->getMockBuilder(Blitz::class)->disableOriginalConstructor()->onlyMethods(['log', 'getSettings'])->getMock();
    Blitz::$plugin->method('getSettings')->willReturn(new SettingsModel(['maxRetryAttempts' => 2]));
    Blitz::$plugin->queue = new Queue();
    $this->jobs = [];
    Blitz::$plugin->queue->on(Queue::EVENT_AFTER_PUSH, function($event) {
        $this->jobs[] = $event;
    });
    // The parts of a Craft application that Blitz's jobs reach for.
    $this->craftApp = function(Connection $db) {
        $i18n = $this->createMock(\craft\i18n\I18N::class);
        $i18n->method('translate')->willReturnArgument(1);
        $mutex = $this->createMock(\yii\mutex\Mutex::class);
        $mutex->method('acquire')->willReturn(true);
        $app = $this->getMockBuilder(\craft\console\Application::class)->disableOriginalConstructor()
            ->onlyMethods(['getDb', 'getMutex', 'getI18n', 'getElements', 'getConfig'])->getMock();
        $config = $this->createMock(\craft\services\Config::class);
        $config->method('getGeneral')->willReturn(new \craft\config\GeneralConfig());
        $app->method('getConfig')->willReturn($config);
        $app->method('getDb')->willReturn($db);
        $app->method('getMutex')->willReturn($mutex);
        $app->method('getI18n')->willReturn($i18n);
        $app->method('getElements')->willReturn($this->createMock(\craft\services\Elements::class));
        return $app;
    };
});

it('sends the documented native Core API request without changing the URL cache key', function() {
    $this->purger->apiUrl = 'https://api.bunny.net/purge?async=false&url=replace-me';
    $urls = ['https://example.test/x%2Fy%20z?x=a%26b&x=a+b', 'https://example.test/b/'];
    $this->http->append(new Response(200), new Response(200));
    $this->purger->purgeUrls($urls);
    foreach ($this->requests as $index => $transaction) {
        $request = $transaction['request'];
        parse_str($request->getUri()->getQuery(), $query);
        expect($request->getMethod())->toBe('POST')->and($query)->toBe(['async' => 'false', 'url' => $urls[$index]])
            ->and($request->getHeaderLine('AccessKey'))->toBe('test-only');
    }
    expect($this->requests)->toHaveCount(2);
});

it('checks credentials with a bounded read-only request and rejects failed checks', function(int $status, bool $valid) {
    $this->purger->apiUrl = 'https://api.bunny.net/purge';
    $this->http->append(new Response($status));
    expect($this->purger->test())->toBe($valid)->and($this->purger->hasErrors())->toBe(!$valid);
    $request = $this->requests[0]['request'];
    expect($request->getMethod())->toBe('GET')->and((string) $request->getUri())->toBe('https://api.bunny.net/pullzone?page=1&perPage=5')
        ->and($request->getHeaderLine('AccessKey'))->toBe('test-only')
        ->and($this->requests[0]['options']['timeout'])->toBe(5)->and($this->requests[0]['options']['allow_redirects'])->toBeFalse();
})->with([[200, true], [401, false], [403, false], [302, false], [503, false]]);

it('checks a custom gateway on its configured URL using the configured authentication', function() {
    $this->purger->authType = 'bearer';
    $this->http->append(new Response(204));
    expect($this->purger->test())->toBeTrue();
    $request = $this->requests[0]['request'];
    expect((string) $request->getUri())->toBe($this->purger->apiUrl)
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer test-only');
});

it('fails an unconfigured worker before dispatching or advancing progress', function(string $attribute, ?string $value) {
    $this->purger->$attribute = $value;
    $work = ['urls' => ['https://example.test/a'], 'attempt' => 0, 'tail' => []];
    $progress = fn() => $this->fail('Invalid configuration must not report progress');
    expect(fn() => $this->purger->resumeBunnyPurge($work, $progress))->toThrow(PurgeException::class)
        ->and($this->purger->test())->toBeFalse()->and($this->requests)->toBeEmpty()->and($this->jobs)->toBeEmpty();
})->with([['apiKey', null], ['apiUrl', '$UNSET_BUNNY_PURGE_TEST_URL'], ['apiUrl', 'relative'], ['authType', 'Bearer']]);

it('finishes explicit inline work, including deferred URLs and a retry on each batch', function() {
    $urls = array_map(fn($i) => "https://example.test/{$i}/?page=1", range(1, 16));
    $siteUris = array_map(fn($url) => new class(['uri' => $url]) extends SiteUriModel {
        public function getUrl(array $params = []): string { return $this->uri; }
    }, $urls);
    $this->purger->batchSize = 50;
    $this->http->append(new Response(429, ['Retry-After' => '45']), new Response(200), new Response(503), new Response(200));
    $progress = [];
    $this->purger->purgeUris($siteUris, function($count, $total) use (&$progress) { $progress[] = [$count, $total]; }, false);
    $bodies = array_map(fn($tx) => json_decode((string) $tx['request']->getBody(), true)['urls'], $this->requests);
    expect($bodies)->toBe([array_slice($urls, 0, 15), array_slice($urls, 0, 15), [$urls[15]], [$urls[15]]])
        ->and($progress)->toBe([[0, 16], [15, 16], [16, 16]])->and($this->purger->waits)->toBe([45, 30, 30])->and($this->jobs)->toBeEmpty();
});

function refreshTables(): array
{
    return [
        'elements_sites' => 'elementId INT, siteId INT, uri VARCHAR(255)',
        'blitz_caches' => 'id INT, siteId INT, uri VARCHAR(255)',
        'blitz_elementcaches' => 'cacheId INT, elementId INT, siteId INT',
        'blitz_elementfieldcaches' => 'cacheId INT, elementId INT, siteId INT, fieldInstanceUid CHAR(36)',
        'blitz_elementqueries' => 'id INT, type VARCHAR(255), params TEXT',
        'blitz_elementquerycaches' => 'cacheId INT, queryId INT',
        'blitz_elementquerysources' => 'queryId INT, sourceId INT',
    ];
}

it('lets Blitz finish its refresh when purging the changed pages fails or has to wait', function(array $responses, int $pages, int $sent, array $queued) {
    $urls = array_map(fn($i) => sprintf('https://example.test/%04d%s', $i, $pages === 1601 ? '' : '/'), range(1, $pages));
    $db = blitzDb(refreshTables());
    $db->createCommand()->batchInsert('elements_sites', ['elementId', 'siteId', 'uri'], array_map(fn($url) => [1, 1, $url], $urls))->execute();
    // The home page lists the changed entry, so it is found only after the inline purge.
    $db->createCommand()->insert('blitz_caches', ['id' => 7, 'siteId' => 1, 'uri' => 'https://example.test/home'])->execute();
    $db->createCommand()->insert('blitz_elementcaches', ['cacheId' => 7, 'elementId' => 1, 'siteId' => 1])->execute();
    $refreshed = null;
    $refreshCache = $this->getMockBuilder(RefreshCacheService::class)->disableOriginalConstructor()->onlyMethods(['refreshSiteUris'])->getMock();
    $refreshCache->refreshData = new RefreshDataModel();
    $refreshCache->method('refreshSiteUris')->willReturnCallback(function(array $siteUris) use (&$refreshed) { $refreshed = array_column($siteUris, 'uri'); });
    Blitz::$plugin->set('refreshCache', $refreshCache);
    Blitz::$plugin->set('clearCache', $this->createMock(ClearCacheService::class));
    Blitz::$plugin->set('cacheTags', $this->createMock(CacheTagsService::class));
    Blitz::$plugin->set('cachePurger', $this->purger);
    $this->purger->batchSize = 50;
    $this->http->append(...$responses, ...array_fill(0, 200, new Response(200)));
    $data = new RefreshDataModel();
    $data->addElementId(Entry::class, 1);
    Craft::$app = ($this->craftApp)($db);
    try {
        (new RefreshCacheJob(['data' => $data->data]))->execute(Blitz::$plugin->queue);
    } finally {
        Craft::$app = null;
    }
    $sentUrls = array_merge(...array_map(fn($tx) => json_decode((string) $tx['request']->getBody(), true)['urls'], $this->requests));
    expect($refreshed)->toBe([...$urls, 'https://example.test/home'])->and($this->purger->waits)->toBeEmpty()
        ->and($sentUrls)->toBe(array_slice($urls, 0, $sent))
        ->and(array_map(fn($e) => [get_class($e->job), $e->delay, $e->job->work['attempt'], count($e->job->work['urls']), count($e->job->work['tail'])], $this->jobs))->toBe($queued);
})->with([
    'rejected key' => [[new Response(401)], 1, 1, [[BunnyPurgeJob::class, 0, 0, 1, 0]]],
    'server error' => [[new Response(503)], 1, 1, [[BunnyPurgeJob::class, 30, 1, 1, 0]]],
    'rate limit without Retry-After' => [[new Response(429)], 1, 1, [[BunnyPurgeJob::class, 60, 1, 1, 0]]],
    'unreachable' => [[new ConnectException('offline', new Request('POST', 'https://gateway.example/purge'))], 1, 1, [[BunnyPurgeJob::class, 30, 1, 1, 0]]],
    'failure after the first batch' => [[new Response(200), new Response(503)], 30, 15, [[BunnyPurgeJob::class, 30, 0, 15, 0]]],
    '151 trailing-slash pages' => [[], 151, 15, [[BunnyPurgeJob::class, 30, 0, 136, 0]]],
    '1,601 plain pages' => [[], 1601, 100, [[BunnyPurgeJob::class, 20, 0, 1501, 0]]],
]);

it('respects an early failure when the same refresh queues changed and dependent pages', function(int $status, int $attempts, string $suffix) {
    $db = blitzDb(refreshTables() + driverTables());
    $changed = 'https://example.test/a' . $suffix;
    $related = 'https://example.test/b' . $suffix;
    $otherBucket = 'https://example.test/c' . ($suffix === '' ? '/' : '');
    $db->createCommand()->insert('elements_sites', ['elementId' => 1, 'siteId' => 1, 'uri' => $changed])->execute();
    foreach ([$related, $otherBucket] as $index => $url) {
        $db->createCommand()->insert('blitz_caches', ['id' => $index + 1, 'siteId' => 1, 'uri' => $url])->execute();
        $db->createCommand()->insert('blitz_elementcaches', ['cacheId' => $index + 1, 'elementId' => 1, 'siteId' => 1])->execute();
    }
    Blitz::$plugin->settings->refreshMode = SettingsModel::REFRESH_MODE_CLEAR;
    Blitz::$plugin->settings->cachingEnabled = true;
    Blitz::$plugin->settings->maxRetryAttempts = $attempts;
    Blitz::$plugin->set('refreshCache', new RefreshCacheService());
    Blitz::$plugin->set('clearCache', $this->createMock(ClearCacheService::class));
    Blitz::$plugin->set('cachePurger', $this->purger);
    $tags = $this->createMock(CacheTagsService::class);
    $tags->method('getCacheIds')->willReturnCallback(function() {
        $this->purger->time = 7;
        return [];
    });
    Blitz::$plugin->set('cacheTags', $tags);
    $data = new RefreshDataModel();
    $data->addElementId(Entry::class, 1);
    $this->http->append(new Response($status, ['Retry-After' => '120']));
    if ($status === 400) {
        $this->http->append(new Response(400));
    }
    $this->http->append(...array_fill(0, 4, new Response(200)));
    $sent = fn() => array_map(fn($tx) => json_decode((string) $tx['request']->getBody(), true)['urls'][0], $this->requests);
    $queue = Blitz::$plugin->queue;
    Craft::$app = ($this->craftApp)($db);
    try {
        (new RefreshCacheJob(['data' => $data->data]))->execute($queue);
        if ($status === 400) {
            expect($this->jobs)->toHaveCount(2)
                ->and(fn() => $this->jobs[0]->job->execute($queue))->toThrow(PurgeException::class, 'status 400');
            $this->jobs[1]->job->execute($queue);
            expect($sent())->toBe([$changed, $changed, $related, $otherBucket]);
            return;
        }
        expect(array_column($this->jobs, 'delay'))->toBe([120, 113, 0])
            ->and($this->purger->waits)->toBeEmpty();
        $this->jobs[2]->job->execute($queue);
        expect($sent())->toBe([$changed, $otherBucket]);
        $this->purger->time = 120;
        $this->jobs[0]->job->execute($queue);
        unserialize(serialize($this->jobs[1]->job))->execute($queue);
        expect($this->jobs[3]->job)->toBeInstanceOf(DriverJob::class);
        $this->jobs[3]->job->execute($queue);
        expect($sent())->toBe([$changed, $otherBucket, $changed, $related])
            ->and($this->jobs)->toHaveCount(4);
    } finally {
        Craft::$app = null;
    }
})->with([[429, 2, ''], [429, 2, '/'], [429, 1, ''], [400, 2, '']]);

it('passes a failure inside another queue job on to a purge job that reports it and purges the pages when retried', function(?string $apiKey, array $responses) {
    $this->purger->apiKey = $apiKey;
    $this->http->append(...$responses);
    $urls = ['https://example.test/a', 'https://example.test/b'];
    $job = new class implements JobInterface {
        public BunnyPurger $purger;
        public array $urls;
        public function execute($queue): void { $this->purger->purgeUrls($this->urls); }
    };
    $job->purger = $this->purger;
    $job->urls = $urls;
    $job->execute(Blitz::$plugin->queue);
    $failed = $apiKey === null ? $urls : [$urls[1]];
    expect(array_map(fn($e) => [$e->delay, $e->job->work], $this->jobs))->toBe([[0, ['urls' => $failed, 'attempt' => 0, 'tail' => []]]])
        ->and($this->purger->waits)->toBeEmpty();
    Blitz::$plugin->set('cachePurger', $this->purger);
    // Craft retries a failed job by running its stored payload again.
    $payload = serialize($this->jobs[0]->job);
    expect(fn() => unserialize($payload)->execute(Blitz::$plugin->queue))->toThrow(PurgeException::class)->and($this->jobs)->toHaveCount(1);
    $this->purger->apiKey = 'corrected';
    $before = count($this->requests);
    $this->http->append(...array_fill(0, count($failed), new Response(200)));
    unserialize($payload)->execute(Blitz::$plugin->queue);
    $retried = array_slice($this->requests, $before);
    expect(array_map(fn($tx) => json_decode((string) $tx['request']->getBody(), true)['urls'][0], $retried))->toBe($failed)
        ->and($retried[0]['request']->getHeaderLine('AccessKey'))->toBe('corrected')
        ->and($this->jobs)->toHaveCount(1);
})->with([
    'key rejected after the first URL' => ['test-only', [new Response(200), new Response(401), new Response(401)]],
    'missing key' => [null, []],
]);

it('reports a terminal driver failure without replaying completed requests', function(array $statuses, string $message) {
    Blitz::$plugin->settings->maxRetryAttempts = 1;
    Blitz::$plugin->set('cachePurger', $this->purger);
    $pages = [];
    foreach ($statuses as $index => $status) {
        $pages[] = new SiteUriModel(['siteId' => 1, 'uri' => "https://example.test/$index"]);
        $this->http->append(new Response($status));
    }
    // The purge job repeats the failed request and gets the same answer.
    $this->http->append(new Response(end($statuses)), new Response(200));
    Craft::$app = ($this->craftApp)(blitzDb(driverTables()));
    try {
        $this->purger->purgeUris($pages);
        $this->jobs[0]->job->execute(Blitz::$plugin->queue);
        $payload = serialize($this->jobs[1]->job);
        $failure = unserialize($payload);
        expect($payload)->not->toContain('test-only')
            ->and($failure->work['urls'])->toBe([end($pages)->uri])
            ->and(fn() => $failure->execute(Blitz::$plugin->queue))->toThrow(PurgeException::class, $message)
            ->and(array_map(fn($tx) => json_decode((string) $tx['request']->getBody(), true)['urls'][0], $this->requests))
            ->toBe([...array_column($pages, 'uri'), end($pages)->uri])->and($this->jobs)->toHaveCount(2);
    } finally {
        Craft::$app = null;
    }
})->with([
    'permanent rejection after success' => [[200, 400], 'failed with status 400'],
    'no attempts left' => [[429], 'gave up after 1 attempts'],
]);

it('still waits and throws when an inline purge runs outside a queue job', function(array $responses, array $waits) {
    $this->http->append(...$responses);
    expect(fn() => $this->purger->purgeUrls(['https://example.test/a']))->toThrow(PurgeException::class)
        ->and($this->purger->waits)->toBe($waits)->and($this->jobs)->toBeEmpty();
})->with([[[new Response(401)], []], [[new Response(503), new Response(503)], [10]]]);

it('leaves the rest to the next job when responses are slow', function() {
    $urls = ['https://example.test/a', 'https://example.test/b', 'https://example.test/c'];
    $slow = function() { $this->purger->time += 20; return new Response(200); };
    $this->http->append($slow, $slow);
    $this->purger->resumeBunnyPurge(['urls' => $urls, 'attempt' => 0, 'tail' => ['https://example.test/d']], static function() {});
    expect($this->requests)->toHaveCount(2)->and($this->jobs)->toHaveCount(1)->and($this->jobs[0]->delay)->toBe(0)
        ->and($this->jobs[0]->job->work)->toBe(['urls' => [$urls[2]], 'attempt' => 0, 'tail' => ['https://example.test/d']]);
});

it('leaves the order of queued page purges to Blitz, which purges expired pages only once they are regenerated', function(int $refreshMode, array $sentWhileGenerating, array $jobs) {
    Blitz::$plugin->settings->refreshMode = $refreshMode;
    Blitz::$plugin->set('cachePurger', $this->purger);
    $db = blitzDb(driverTables());
    $urls = ['https://example.test/a', 'https://example.test/b'];
    $pages = array_map(fn($url) => new SiteUriModel(['siteId' => 1, 'uri' => $url]), $urls);
    // The first request fails, so the retry and the rest move to the plugin's own purge jobs.
    $this->http->append(new Response(503), new Response(200), new Response(200));
    $sent = fn() => array_map(fn($tx) => json_decode((string) $tx['request']->getBody(), true)['urls'][0], $this->requests);
    Craft::$app = ($this->craftApp)($db);
    try {
        // Blitz queues the generation of the pages before their purge.
        DriverQueueHelper::add(CacheGeneratorHelper::DRIVER_ID, 'generateUrisWithProgress', $pages);
        $this->purger->purgeUris($pages);
        expect($this->jobs)->toHaveCount(1)->and($this->jobs[0]->job)->toBeInstanceOf(DriverJob::class)
            ->and($this->jobs[0]->job->driverId)->toBe(CachePurgerHelper::DRIVER_ID)->and($this->jobs[0]->job->driverMethod)->toBe('purgeUrisWithProgress');
        // A second worker takes the purge job while the first is still generating.
        $this->jobs[0]->job->execute(Blitz::$plugin->queue);
        expect($sent())->toBe($sentWhileGenerating);
        // Generation has finished.
        DriverQueueHelper::clear(CacheGeneratorHelper::DRIVER_ID);
        for ($i = 1; $i < count($this->jobs); $i++) {
            $this->jobs[$i]->job->execute(Blitz::$plugin->queue);
        }
    } finally {
        Craft::$app = null;
    }
    expect($sent())->toBe([$urls[0], $urls[0], $urls[1]])->and(array_map(fn($e) => get_class($e->job), $this->jobs))->toBe($jobs)
        ->and($this->purger->waits)->toBeEmpty();
})->with([
    'expire and regenerate' => [SettingsModel::REFRESH_MODE_EXPIRE_AND_GENERATE, [], [DriverJob::class, DriverJob::class, BunnyPurgeJob::class, BunnyPurgeJob::class]],
    'clear and regenerate' => [SettingsModel::REFRESH_MODE_CLEAR_AND_GENERATE, ['https://example.test/a'], [DriverJob::class, BunnyPurgeJob::class, BunnyPurgeJob::class]],
]);

it('keeps a separate page purge when Blitz groups it with a rejected URL', function() {
    Blitz::$plugin->set('cachePurger', $this->purger);
    $this->http->append(new Response(400), new Response(400), new Response(200));
    $urls = ['https://example.test/a', 'https://example.test/b'];
    Craft::$app = ($this->craftApp)(blitzDb(driverTables()));
    try {
        foreach ($urls as $url) {
            $this->purger->purgeUris([new SiteUriModel(['siteId' => 1, 'uri' => $url])]);
        }
        $queue = Blitz::$plugin->queue;
        $this->jobs[0]->job->execute($queue);
        $this->jobs[1]->job->execute($queue);
        expect(DriverQueueHelper::getPendingCount(CachePurgerHelper::DRIVER_ID, 'purgeUrisWithProgress'))->toBe(0)
            ->and($this->jobs)->toHaveCount(4)
            ->and($this->jobs[2]->delay)->toBe(30)
            ->and($this->jobs[2]->job->work)->toBe(['urls' => [$urls[1]], 'attempt' => 0, 'tail' => []])
            ->and($this->jobs[3]->job->work['urls'])->toBe([$urls[0]])
            ->and(fn() => $this->jobs[3]->job->execute($queue))->toThrow(PurgeException::class, 'status 400');
        $this->jobs[2]->job->execute($queue);
        expect(array_map(fn($tx) => json_decode((string) $tx['request']->getBody(), true)['urls'][0], $this->requests))->toBe([$urls[0], $urls[0], $urls[1]]);
    } finally {
        Craft::$app = null;
    }
});

it('keeps every unsent page in one failed job when Bunny rejects the key', function(int $sent) {
    $this->purger->apiUrl = 'https://api.bunny.net/purge';
    Blitz::$plugin->set('cachePurger', $this->purger);
    $urls = array_map(fn($i) => "https://example.test/$i", range(1, 40));
    $requested = function(): array {
        return array_map(function($tx) {
            parse_str($tx['request']->getUri()->getQuery(), $query);
            return $query['url'];
        }, $this->requests);
    };
    $queue = Blitz::$plugin->queue;
    Craft::$app = ($this->craftApp)(blitzDb(driverTables()));
    try {
        $this->purger->purgeUris(array_map(fn($url) => new SiteUriModel(['siteId' => 1, 'uri' => $url]), $urls));
        $this->http->append(...array_fill(0, $sent, new Response(200)));
        $this->http->append(new Response(401), new Response(401));
        $this->jobs[0]->job->execute($queue);
        expect($this->jobs)->toHaveCount(2);
        $payload = serialize($this->jobs[1]->job);
        expect(fn() => unserialize($payload)->execute($queue))->toThrow(PurgeException::class, 'status 401')
            ->and($this->jobs)->toHaveCount(2);

        // Craft retries the one failed job after the key is corrected.
        $this->purger->apiKey = 'corrected';
        $before = count($this->requests);
        $this->http->append(...array_fill(0, 40 - $sent, new Response(200)));
        unserialize($payload)->execute($queue);
        expect(array_slice($requested(), $before))->toBe(array_slice($urls, $sent))
            ->and($this->jobs)->toHaveCount(2);
    } finally {
        Craft::$app = null;
    }
})->with(['from the first page' => 0, 'partway through' => 3]);

it('hands over only the unsent pages when the key stops working during a purge job', function() {
    $urls = ['https://example.test/a', 'https://example.test/b', 'https://example.test/c'];
    $tail = ['https://example.test/d'];
    $this->http->append(new Response(200), new Response(401), new Response(401));
    $run = fn(array $work) => $this->purger->resumeBunnyPurge($work, static function() {});
    $run(['urls' => $urls, 'attempt' => 0, 'tail' => $tail]);
    expect($this->jobs)->toHaveCount(1)
        ->and($this->jobs[0]->job->work)->toBe(['urls' => [$urls[1], $urls[2], ...$tail], 'attempt' => 0, 'tail' => []])
        ->and(fn() => $run($this->jobs[0]->job->work))->toThrow(PurgeException::class, 'status 401')
        ->and($this->jobs)->toHaveCount(1);
});

it('paces unsent batches, deferred URLs and the tail after the last allowed attempt', function() {
    $urls = array_map(fn($i) => "https://example.test/$i/", range(1, 16));
    $tail = ['https://example.test/other'];
    $this->http->append(new Response(429, ['Retry-After' => '120']));
    expect(fn() => $this->purger->resumeBunnyPurge(['urls' => $urls, 'attempt' => 1, 'tail' => $tail], static function() {}))
        ->toThrow(PurgeException::class, 'gave up')
        ->and($this->jobs)->toHaveCount(1)->and($this->jobs[0]->delay)->toBe(120)
        ->and($this->jobs[0]->job->work)->toBe(['urls' => [...array_slice($urls, 1), ...$tail], 'attempt' => 0, 'tail' => []]);
});

it('does not transfer a queued retry attempt to an unattempted batch', function() {
    $urls = ['https://example.test/a', 'https://example.test/b'];
    $this->http->append(new Response(503), new Response(200), new Response(503), new Response(200));
    $run = fn($work) => $this->purger->resumeBunnyPurge($work, static function() {});
    $run(['urls' => $urls, 'attempt' => 0, 'tail' => []]);
    $run($this->jobs[0]->job->work);
    $run($this->jobs[1]->job->work);
    $run($this->jobs[2]->job->work);
    expect(array_map(fn($e) => $e->job->work, $this->jobs))->toBe([
        ['urls' => [$urls[0]], 'attempt' => 1, 'tail' => [$urls[1]]],
        ['urls' => [$urls[1]], 'attempt' => 0, 'tail' => []],
        ['urls' => [$urls[1]], 'attempt' => 1, 'tail' => []],
    ])->and($this->requests)->toHaveCount(4)->and($this->purger->waits)->toBeEmpty();
});

it('stops on permanent and exhausted failures without reporting completion', function(int $status, int $attempt) {
    $this->http->append(new Response($status));
    $counts = [];
    $run = function() use ($attempt, &$counts) {
        $this->purger->resumeBunnyPurge(['urls' => ['https://example.test/page'], 'attempt' => $attempt, 'tail' => []],
            function($count) use (&$counts) { $counts[] = $count; });
    };
    expect($run)->toThrow(PurgeException::class)->and($counts)->toBe([0])->and($this->jobs)->toBeEmpty();
})->with([[401, 0], [429, 1], [503, 1]]);

it('queues continuations that resume through the selected Bunny purger', function() {
    $this->http->append(new Response(429), new Response(200));
    $this->purger->resumeBunnyPurge(['urls' => ['https://example.test/a'], 'attempt' => 0, 'tail' => []], static function() {});
    $job = unserialize(serialize($this->jobs[0]->job));
    expect($job)->toBeInstanceOf(BunnyPurgeJob::class)->and($job->work)->toBe(['urls' => ['https://example.test/a'], 'attempt' => 1, 'tail' => []]);
    Blitz::$plugin->set('cachePurger', $this->purger);
    $job->execute(Blitz::$plugin->queue);
    expect($this->requests)->toHaveCount(2)->and($this->jobs)->toHaveCount(1);
});

it('lets Blitz release pending continuations but not reserved or unrelated jobs', function() {
    $this->http->append(new Response(429));
    $this->purger->resumeBunnyPurge(['urls' => ['https://example.test/a'], 'attempt' => 0, 'tail' => []], static function() {});
    $job = $this->jobs[0]->job;
    $other = new DriverJob(['driverId' => CacheGeneratorHelper::DRIVER_ID, 'driverMethod' => 'generateUrisWithProgress']);
    $socket = getenv('BUNNY_TEST_MYSQL_SOCKET');
    if (!$socket) {
        throw new RuntimeException('Run the suite with: bash scripts/with-test-mysql.sh vendor/bin/pest');
    }
    // Blitz clears its shared pending-URL tables before releasing jobs.
    $db = new Connection(['dsn' => "mysql:unix_socket={$socket};dbname=bunny_queue_test", 'username' => 'root']);
    $db->createCommand('CREATE TEMPORARY TABLE blitz_queuesiteuris (id INT)')->execute();
    $db->createCommand('CREATE TEMPORARY TABLE blitz_driverqueue (siteUriId INT, driverId VARCHAR(255), driverMethod VARCHAR(255))')->execute();
    $jobs = [1 => [$job, 'pending'], 2 => [$job, 'reserved'], 3 => [$other, 'pending']];
    $status = fn(string $name) => $name === 'reserved' ? \craft\queue\Queue::STATUS_RESERVED : \craft\queue\Queue::STATUS_WAITING;
    $queue = $this->getMockBuilder(\craft\queue\Queue::class)->disableOriginalConstructor()->onlyMethods(['getJobInfo', 'getJobDetails', 'release'])->getMock();
    // The job list does not show the reservation, which a worker can take in the meantime.
    $queue->method('getJobInfo')->willReturn(array_map(fn($id) => ['id' => (string) $id, 'status' => \craft\queue\Queue::STATUS_WAITING], array_keys($jobs)));
    $queue->method('getJobDetails')->willReturnCallback(fn(string $id) => ['job' => unserialize(serialize($jobs[$id][0])), 'status' => $status($jobs[$id][1])]);
    $queue->expects($this->once())->method('release')->with('1');
    $mutex = $this->createMock(\yii\mutex\Mutex::class);
    $mutex->method('acquire')->willReturn(true);
    $app = $this->getMockBuilder(\craft\console\Application::class)->disableOriginalConstructor()->onlyMethods(['getQueue', 'getDb', 'getMutex'])->getMock();
    $app->method('getQueue')->willReturn($queue);
    $app->method('getDb')->willReturn($db);
    $app->method('getMutex')->willReturn($mutex);
    Blitz::$plugin->queue = $queue;
    Craft::$app = $app;
    try {
        CachePurgerHelper::releasePurgerJobs();
    } finally {
        Craft::$app = null;
    }
});

it('registers the distinct generator and prevents Blitz from retrying a terminal Bunny failure', function() {
    (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor()->init();
    try {
        $types = new RegisterComponentTypesEvent();
        Event::trigger(CacheGeneratorHelper::class, CacheGeneratorHelper::EVENT_REGISTER_GENERATOR_TYPES, $types);
        expect($types->types)->toContain(HttpGenerator::class)->and(HttpGenerator::displayName())->toBe('Bunny HTTP Generator');
        $event = new ExecEvent(['job' => new BunnyPurgeJob(), 'retry' => true, 'error' => new PurgeException('terminal')]);
        Blitz::$plugin->queue->trigger(Queue::EVENT_AFTER_ERROR, $event);
        expect($event->retry)->toBeFalse();
        $event = new ExecEvent(['job' => new BunnyPurgeJob(), 'retry' => true, 'error' => new RuntimeException('transient')]);
        Blitz::$plugin->queue->trigger(Queue::EVENT_AFTER_ERROR, $event);
        expect($event->retry)->toBeTrue();
    } finally {
        Event::off(CacheGeneratorHelper::class, CacheGeneratorHelper::EVENT_REGISTER_GENERATOR_TYPES);
        Event::off(CachePurgerHelper::class, CachePurgerHelper::EVENT_REGISTER_PURGER_TYPES);
        Event::off(\yii\queue\Queue::class, Queue::EVENT_AFTER_ERROR);
    }
});
