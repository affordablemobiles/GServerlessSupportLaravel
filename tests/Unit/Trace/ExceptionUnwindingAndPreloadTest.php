<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Trace;

use AffordableMobiles\GServerlessSupportLaravel\Integration\ErrorReporting\Report;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\LaravelBootInstrumentation;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\SimpleSpan;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Sdk;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOffSampler;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use OpenTelemetry\SemConv\TraceAttributes;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Integration\ErrorReporting\Report
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\LaravelBootInstrumentation
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\SimpleSpan
 */
final class ExceptionUnwindingAndPreloadTest extends TestCase
{
    /** @var \ArrayObject<int, SpanDataInterface> */
    private \ArrayObject $exportedSpans;

    private TracerProvider $tracerProvider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->exportedSpans  = new \ArrayObject();
        $this->tracerProvider = new TracerProvider(
            new SimpleSpanProcessor(new InMemoryExporter($this->exportedSpans)),
            new AlwaysOnSampler(),
        );

        Sdk::builder()
            ->setTracerProvider($this->tracerProvider)
            ->setAutoShutdown(false)
            ->buildAndRegisterGlobal()
        ;

        $this->resetReportStaticState();
        $this->resetBootSpanStaticState();
    }

    protected function tearDown(): void
    {
        while ($scope = Context::storage()->scope()) {
            $scope->detach();
        }

        $this->resetReportStaticState();
        $this->resetBootSpanStaticState();

        parent::tearDown();
    }

    public function testSimpleSpanPostForwardsExceptionsAndCapturesRecordingStackTrace(): void
    {
        $instrumentation = new CachedInstrumentation('test.simple-span');

        SimpleSpan::pre($instrumentation, 'sql SELECT', ['db.system' => 'mysql'], captureStackTrace: true);
        SimpleSpan::post(['db.rows' => 0], new \RuntimeException('Deadlock found'));

        self::assertCount(1, $this->exportedSpans);
        $span = $this->exportedSpans[0];

        self::assertSame('sql SELECT', $span->getName());
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame('Deadlock found', $span->getStatus()->getDescription());
        self::assertTrue($span->getAttributes()->has('stackTrace'));
        self::assertTrue($span->getAttributes()->has(TraceAttributes::CODE_FILEPATH));
        self::assertTrue($span->getAttributes()->has(TraceAttributes::CODE_LINENO));

        $frames = unserialize((string) $span->getAttributes()->get('stackTrace'), ['allowed_classes' => false]);
        self::assertIsArray($frames);
        self::assertNotEmpty($frames);
        self::assertLessThanOrEqual(30, \count($frames));

        // Internal Trace\Instrumentation file frames (SimpleSpan::attachStackTrace / watchers)
        // must be stripped so the caller sits at the top of the trace.
        foreach ($frames as $frame) {
            self::assertStringNotContainsString('/Trace/Instrumentation/', (string) ($frame['file'] ?? ''));
        }
        self::assertSame(__FILE__, $frames[0]['file'] ?? null);

        $events = $span->getEvents();
        self::assertCount(1, $events);
        self::assertSame('exception', $events[0]->getName());
        self::assertTrue($events[0]->getAttributes()->get(TraceAttributes::EXCEPTION_ESCAPED));
    }

    public function testSimpleSpanAttachStackTraceCanBeCalledDirectlyAndRespectsRecordingFlag(): void
    {
        $tracer = $this->tracerProvider->getTracer('test');
        $span   = $tracer->spanBuilder('GuzzleHttp/request')->startSpan();

        SimpleSpan::attachStackTrace($span);
        $span->end();

        self::assertCount(1, $this->exportedSpans);
        $exported = $this->exportedSpans[0];

        self::assertSame(__FILE__, $exported->getAttributes()->get(TraceAttributes::CODE_FILEPATH));
        self::assertTrue($exported->getAttributes()->has(TraceAttributes::CODE_LINENO));
        self::assertSame(__FUNCTION__, $exported->getAttributes()->get(TraceAttributes::CODE_FUNCTION));
        self::assertSame(self::class, $exported->getAttributes()->get(TraceAttributes::CODE_NAMESPACE));
        self::assertTrue($exported->getAttributes()->has('stackTrace'));

        $frames = unserialize((string) $exported->getAttributes()->get('stackTrace'), ['allowed_classes' => false]);
        self::assertIsArray($frames);
        self::assertSame(__FILE__, $frames[0]['file'] ?? null);
    }

    public function testSimpleSpanSkipsStackTraceCaptureWhenUnsampled(): void
    {
        $unsampledSpans    = new \ArrayObject();
        $unsampledProvider = new TracerProvider(
            new SimpleSpanProcessor(new InMemoryExporter($unsampledSpans)),
            new AlwaysOffSampler(),
        );
        Sdk::builder()
            ->setTracerProvider($unsampledProvider)
            ->setAutoShutdown(false)
            ->buildAndRegisterGlobal()
        ;

        $instrumentation = new CachedInstrumentation('test.unsampled');

        SimpleSpan::pre($instrumentation, 'sql SELECT', [], captureStackTrace: true);
        SimpleSpan::post([], new \RuntimeException('Should not export'));

        self::assertCount(0, $unsampledSpans);
    }

    public function testReportExceptionHandlerRecordsOnActiveSpanAndRespectsStatusCode(): void
    {
        $tracer = $this->tracerProvider->getTracer('test');
        $span   = $tracer->spanBuilder('GET /orders')->startSpan();
        $scope  = $span->activate();

        try {
            Report::exceptionHandler(new \RuntimeException('Not found'), 404);
            self::assertTrue($span->isRecording());

            Report::exceptionHandler(new \RuntimeException('Payment gateway timeout'), 500);
        } finally {
            $scope->detach();
            $span->end();
        }

        self::assertCount(1, $this->exportedSpans);
        $exported = $this->exportedSpans[0];

        self::assertSame(StatusCode::STATUS_ERROR, $exported->getStatus()->getCode());
        self::assertSame('Payment gateway timeout', $exported->getStatus()->getDescription());
        self::assertCount(2, $exported->getEvents());
    }

    public function testReportExceptionHandlerRecordsOnBothActiveSpanAndPendingBootstrapSpan(): void
    {
        $tracer    = $this->tracerProvider->getTracer('test');
        $bootSpan  = $tracer->spanBuilder('laravel/bootstrap')->startSpan();
        $this->setBootSpan($bootSpan);

        $httpSpan  = $tracer->spanBuilder('GET /boot-fail')->startSpan();
        $httpScope = $httpSpan->activate();

        try {
            Report::exceptionHandler(new \RuntimeException('Service provider boot failed'), 500);
        } finally {
            $httpScope->detach();
            $httpSpan->end();
            LaravelBootInstrumentation::finalizeBootstrapSpan();
        }

        self::assertCount(2, $this->exportedSpans);

        $byName = [];
        foreach ($this->exportedSpans as $exported) {
            $byName[$exported->getName()] = $exported;
        }

        foreach (['GET /boot-fail', 'laravel/bootstrap'] as $name) {
            self::assertArrayHasKey($name, $byName);
            self::assertSame(StatusCode::STATUS_ERROR, $byName[$name]->getStatus()->getCode());
            self::assertSame('Service provider boot failed', $byName[$name]->getStatus()->getDescription());
            self::assertCount(1, $byName[$name]->getEvents());
        }
    }

    public function testReportExceptionHandlerFallsBackToBootstrapSpanWhenNoActiveSpan(): void
    {
        $tracer   = $this->tracerProvider->getTracer('test');
        $bootSpan = $tracer->spanBuilder('laravel/bootstrap')->startSpan();
        $this->setBootSpan($bootSpan);

        Report::exceptionHandler(new \RuntimeException('Service provider boot failed'), 500);
        LaravelBootInstrumentation::finalizeBootstrapSpan();

        self::assertCount(1, $this->exportedSpans);
        $exported = $this->exportedSpans[0];

        self::assertSame('laravel/bootstrap', $exported->getName());
        self::assertSame(StatusCode::STATUS_ERROR, $exported->getStatus()->getCode());
        self::assertSame('Service provider boot failed', $exported->getStatus()->getDescription());
        self::assertCount(1, $exported->getEvents());
    }

    public function testShutdownHandlerUnwindsLeakedScopesUsingCapturedFatalErrorSnapshot(): void
    {
        $tracer    = $this->tracerProvider->getTracer('test');
        $rootSpan  = $tracer->spanBuilder('POST /checkout')->startSpan();
        $rootScope = $rootSpan->activate();

        $childSpan  = $tracer->spanBuilder('laravel/view')->startSpan();
        $childScope = $childSpan->activate();

        $bootSpan = $tracer->spanBuilder('laravel/bootstrap')->startSpan();
        $this->setBootSpan($bootSpan);

        $capturedFatal = [
            'type'    => E_ERROR,
            'message' => 'Allowed memory size of 134217728 bytes exhausted',
            'file'    => '/workspace/app/Http/Controllers/CheckoutController.php',
            'line'    => 99,
        ];

        // Even if error_get_last() is later overwritten by a non-fatal warning in another
        // shutdown handler, the captured fatal snapshot must still annotate and unwind all spans.
        LaravelBootInstrumentation::finalizeBootstrapSpan($capturedFatal);
        Report::shutdownHandler($capturedFatal);
        // Repeat call must be a no-op (idempotent).
        Report::shutdownHandler($capturedFatal);

        self::assertNull(Context::storage()->scope());
        self::assertCount(3, $this->exportedSpans);

        $byName = [];
        foreach ($this->exportedSpans as $exported) {
            $byName[$exported->getName()] = $exported;
        }

        foreach (['laravel/bootstrap', 'laravel/view', 'POST /checkout'] as $expectedName) {
            self::assertArrayHasKey($expectedName, $byName);
            self::assertSame(StatusCode::STATUS_ERROR, $byName[$expectedName]->getStatus()->getCode());
            self::assertStringContainsString('Allowed memory size', (string) $byName[$expectedName]->getStatus()->getDescription());
            self::assertCount(1, $byName[$expectedName]->getEvents());
            self::assertSame('exception', $byName[$expectedName]->getEvents()[0]->getName());
        }

        // Prevent unused variable static warnings; scopes were already detached by shutdownHandler().
        unset($rootScope, $childScope);
    }

    public function testAttachFatalErrorIfPresentIgnoresNonFatalSnapshots(): void
    {
        $tracer = $this->tracerProvider->getTracer('test');
        $span   = $tracer->spanBuilder('laravel/bootstrap')->startSpan();

        Report::attachFatalErrorIfPresent($span, [
            'type'    => E_WARNING,
            'message' => 'Suppressed unlink warning',
            'file'    => '/workspace/bootstrap/cache.php',
            'line'    => 12,
        ]);

        $span->end();

        self::assertCount(1, $this->exportedSpans);
        self::assertSame(StatusCode::STATUS_UNSET, $this->exportedSpans[0]->getStatus()->getCode());
        self::assertCount(0, $this->exportedSpans[0]->getEvents());
    }

    public function testPreloadRegistersGuzzleAndClientHooksBeforeAnyClientOrMetadataLookup(): void
    {
        $preloadPath = \dirname(__DIR__, 3).'/src/preload.php';
        $source      = file_get_contents($preloadPath);
        self::assertIsString($source);

        $guzzlePreregisterPos = strpos($source, 'GuzzleInstrumentation::class');
        $preregisterLoopPos   = strpos($source, '$pre::register($instrumentation)');
        $firstGProjectPos     = strpos($source, 'g_project(');
        $firstBasicLogPos     = strpos($source, 'g_serverless_basic_log(');
        $firstErrorInitPos    = strpos($source, 'ErrorBootstrap::init(');
        $firstStoragePos      = strpos($source, 'new StorageClient(');
        $captureFatalPos      = strpos($source, 'ErrorBootstrap::captureFatalError()');

        self::assertIsInt($guzzlePreregisterPos);
        self::assertIsInt($preregisterLoopPos);
        self::assertIsInt($firstGProjectPos);
        self::assertIsInt($firstBasicLogPos);
        self::assertIsInt($firstErrorInitPos);
        self::assertIsInt($firstStoragePos);
        self::assertIsInt($captureFatalPos);

        // Pre-registration of Guzzle/Datastore/GDS/MongoDB C-extension hooks MUST occur
        // before anything that could instantiate Guzzle or call GCE metadata endpoints.
        self::assertLessThan($preregisterLoopPos, $guzzlePreregisterPos);
        self::assertLessThan($firstGProjectPos, $preregisterLoopPos);
        self::assertLessThan($firstBasicLogPos, $preregisterLoopPos);
        self::assertLessThan($firstErrorInitPos, $preregisterLoopPos);
        self::assertLessThan($firstStoragePos, $preregisterLoopPos);
    }

    private function resetReportStaticState(): void
    {
        $reflection = new \ReflectionClass(Report::class);

        $psrLogger = $reflection->getProperty('psrLogger');
        $psrLogger->setValue(null, null);

        $initialized = $reflection->getProperty('initialized');
        $initialized->setValue(null, false);

        $shutdownHandled = $reflection->getProperty('shutdownHandled');
        $shutdownHandled->setValue(null, false);
    }

    private function resetBootSpanStaticState(): void
    {
        $this->setBootSpan(null);
    }

    private function setBootSpan(mixed $span): void
    {
        $reflection = new \ReflectionClass(LaravelBootInstrumentation::class);
        $bootSpan   = $reflection->getProperty('bootSpan');
        $bootSpan->setValue(null, $span);
    }
}
