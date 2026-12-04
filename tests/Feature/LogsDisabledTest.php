<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Feature;

use Illuminate\Contracts\Redis\Factory as Redis;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Jurager\Microservice\Events\MessagePublished;
use Jurager\Microservice\Tests\Fakes\ArrayRedis;
use Jurager\Microservice\Tests\TestCase;

/**
 * Keep no log records when logs are off.
 */
class LogsDisabledTest extends TestCase
{
    private ArrayRedis $redis;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('microservice.logs.enabled', false);
        $app['config']->set('logging.default', 'stack');
        $app['config']->set('logging.channels.stack', ['driver' => 'stack', 'channels' => ['null']]);

        $app->instance(Redis::class, $this->redis = new ArrayRedis());
    }

    public function test_nothing_is_kept(): void
    {
        Log::error('Payment declined');
        DB::select('select 1');
        Event::dispatch(new MessagePublished('pim.product.updated', 'id-1'));

        $this->assertSame(['null'], config('logging.channels.stack.channels'));
        $this->assertSame([], $this->redis->lists);
    }
}
