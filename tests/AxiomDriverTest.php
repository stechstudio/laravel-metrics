<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use STS\Metrics\Drivers\Axiom;
use STS\Metrics\Facades\Metrics;

class AxiomDriverTest extends TestCase
{
    private Axiom $driver;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'metrics.default' => 'axiom',
            'metrics.backends.axiom' => [
                'token' => 'test-token',
                'dataset' => 'product-usage',
                'region' => 'edge.example.test',
            ],
        ]);

        Http::preventStrayRequests();
        Metrics::resolveUserIdUsing(fn () => 42);
        $this->driver = Metrics::driver();
    }

    public function testFlushBatchesEventsWithIdentityAndOriginalTimestamp(): void
    {
        Http::fake(fn () => Http::response(['ingested' => 2, 'failed' => 0]));

        Metrics::setTags(['app' => 'hivebase']);
        Metrics::setExtra(fn () => ['company_id' => 17, 'plan' => 'free']);
        Metrics::create('search', 0)
            ->setTimestamp(new DateTimeImmutable('2026-01-02T03:04:05.123456+00:00'))
            ->setUnit('Count')
            ->setTags(['plan' => 'paid'])
            ->setExtra(fn () => ['event' => 'overwrite', 'user_id' => 99, 'cached' => false]);
        Metrics::create('download')->setExtra(['value' => 10]);

        Http::assertNothingSent();
        $this->driver->flush()->flush();
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            $this->assertSame('POST', $request->method());
            $this->assertSame('https://edge.example.test/v1/ingest/product-usage', $request->url());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer test-token'));
            $this->assertCount(2, $request->data());
            [$first, $second] = $request->data();
            $this->assertSame('2026-01-02T03:04:05.123456+00:00', $first['_time']);
            $this->assertTrue(Str::isUuid($first['event_id']));
            $this->assertNotSame($first['event_id'], $second['event_id']);
            $this->assertSame('search', $first['event']);
            $this->assertSame('42', $first['user_id']);
            $this->assertSame(0, $first['value']);
            $this->assertSame('Count', $first['unit']);
            $this->assertFalse($first['cached']);
            $this->assertSame('paid', $first['plan']);
            $this->assertSame('free', $second['plan']);
            $this->assertSame('hivebase', $second['app']);
            $this->assertSame(17, $second['company_id']);
            $this->assertArrayNotHasKey('value', $second);

            return true;
        });
    }

    public function testCustomEndpointWithoutToken(): void
    {
        Http::fake();
        $driver = new Axiom(['endpoint' => 'http://127.0.0.1:8687/metrics']);
        $driver->resolveUserIdUsing(fn () => 'guest');
        $driver->create('search');
        $driver->flush();

        Http::assertSent(fn (Request $request) =>
            $request->url() === 'http://127.0.0.1:8687/metrics' && !$request->hasHeader('Authorization')
        );
    }

    public function testSplitsAtAxiomBatchLimit(): void
    {
        Http::fake();
        for ($i = 0; $i < 10001; $i++) {
            $this->driver->create('download');
        }

        $this->driver->flush();

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => count($request->data()) === 10000);
        Http::assertSent(fn (Request $request) => count($request->data()) === 1);
    }

    public function testReportsPartialAndHttpFailuresWithoutReplayingBatches(): void
    {
        Http::fakeSequence()
            ->push(['ingested' => 1, 'failed' => 1])
            ->push('Unavailable', 503);
        Log::spy();

        $this->driver->create('first');
        $this->driver->create('second');
        $this->driver->flush();
        $this->driver->create('third');
        $this->driver->flush()->flush();

        Http::assertSentCount(2);
        Log::shouldHaveReceived('warning')->with('Axiom rejected metrics.', ['status' => 200, 'failed' => 1])->once();
        Log::shouldHaveReceived('warning')->with('Axiom rejected metrics.', ['status' => 503, 'failed' => 1])->once();
    }

    public function testConnectionFailureClearsBufferAndDoesNotEscape(): void
    {
        Http::fake(fn () => throw new ConnectionException('Timeout'));
        Log::spy();
        $this->driver->create('download');
        $this->driver->flush();

        $this->assertSame([], $this->driver->getMetrics());
        Log::shouldHaveReceived('warning')->with('Axiom flush failed.', [
            'exception_type' => ConnectionException::class,
        ])->once();
    }
}
