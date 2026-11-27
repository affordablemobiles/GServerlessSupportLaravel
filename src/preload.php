<?php

declare(strict_types=1);

use AffordableMobiles\GServerlessSupportLaravel\Integration\ErrorReporting\Report as ErrorBootstrap;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Guzzle\GuzzleInstrumentation;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Propagator\CloudTracePropagator;
use AffordableMobiles\OpenTelemetry\CloudTrace\SpanExporterFactory;
use App\Trace\InstrumentationLoader;
use Google\Cloud\Storage\StorageClient;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Sdk;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOffSampler;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;

require __DIR__.'/helpers.php';

// Load in the Laravel support helpers, for the "env()" function,
// as we may be loading before them, resulting in undefined function errors
// in the Trace initialisation.
$helpers = [
    __DIR__.'/../../../laravel/framework/src/Illuminate/Support/helpers.php',
    __DIR__.'/../../../laravel/framework/src/Illuminate/Collections/helpers.php',
    __DIR__.'/../../../laravel/framework/src/Illuminate/Foundation/helpers.php',
];
foreach ($helpers as $helper) {
    if (is_file($helper)) {
        require $helper;
    }
}

if (is_g_serverless() && (PHP_SAPI !== 'cli')) {
    putenv('GOOGLE_CLOUD_BATCH_DAEMON_FAILURE_DIR=false');

    // Register FastCGI response flush first in FIFO shutdown order so diefast() or fatal
    // errors close the client HTTP connection before Error Reporting or OpenTelemetry run.
    register_shutdown_function(static function (): void {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
    });

    // Properly set REMOTE_ADDR from a trustworthy source (hopefully) before Error Reporting initialises.
    $sourceIPHeader = 'HTTP_'.strtoupper(
        str_replace(
            '-',
            '_',
            env('SOURCE_IP_HEADER', 'X-AppEngine-User-IP'),
        ),
    );

    if (!empty($_SERVER[$sourceIPHeader])) {
        $_SERVER['REMOTE_ADDR'] = $_SERVER[$sourceIPHeader];
    } elseif (!empty($_SERVER['HTTP_X_APPENGINE_USER_IP'])) {
        $_SERVER['REMOTE_ADDR'] = $_SERVER['HTTP_X_APPENGINE_USER_IP'];
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $forwards               = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        $_SERVER['REMOTE_ADDR'] = trim(array_shift($forwards));
    }
    g_serverless_basic_log('audit', 'INFO', 'Correcting Source IP Address (REMOTE_ADDR) to '.($_SERVER['REMOTE_ADDR'] ?? ''), ['ip_address' => $_SERVER['REMOTE_ADDR'] ?? '']);

    // Initialise Error Reporting before OpenTelemetry's setAutoShutdown(true) so that on
    // fatal PHP errors, Report::shutdownHandler() logs the error and closes open spans
    // BEFORE OpenTelemetry flushes and shuts down the exporter.
    ErrorBootstrap::init();

    if (extension_loaded('opentelemetry')) {
        try {
            putenv('OTEL_PHP_DETECTORS=none');

            require __DIR__.'/AffordableMobiles/GServerlessSupportLaravel/Trace/Propagator/_register.php';

            Context::getCurrent()->withContextValue(
                Span::wrap(
                    g_serverless_trace_context(),
                ),
            )->activate();

            $instrumentation = new CachedInstrumentation('g-serverless-support-laravel.opentelemetry.low-level');

            $loaderInterface = InstrumentationLoader::class;
            if (!class_exists($loaderInterface)) {
                $loaderInterface = AffordableMobiles\GServerlessSupportLaravel\Trace\InstrumentationLoader::class;
            }
            $preregisterList = [
                GuzzleInstrumentation::class,
            ];
            $instrumentationList = $loaderInterface::getInstrumentation();

            foreach ($preregisterList as $pre) {
                if (in_array($pre, $instrumentationList, true)) {
                    $instrumentationList = array_filter($instrumentationList, static fn ($var) => $var !== $pre);
                    $pre::register($instrumentation);
                }
            }

            $propagator = CloudTracePropagator::getInstance();

            $spanProcessor = new SimpleSpanProcessor(
                (new SpanExporterFactory())->create(),
            );

            $sampler = new ParentBased(
                new AlwaysOnSampler(),
            );
            if (!empty($_SERVER['G_SERVERLESS_TRACE_STOP'])) {
                $sampler = new AlwaysOffSampler();
            } elseif (is_g_serverless_development()) {
                $sampler = new AlwaysOnSampler();
            }

            $tracerProvider = (new TracerProviderBuilder())
                ->addSpanProcessor($spanProcessor)
                ->setSampler($sampler)
                ->build()
            ;

            foreach ($instrumentationList as $inst) {
                $inst::register($instrumentation);
            }

            Sdk::builder()
                ->setTracerProvider($tracerProvider)
                ->setPropagator($propagator)
                ->setAutoShutdown(true)
                ->buildAndRegisterGlobal()
            ;
        } catch (Throwable $ex) {
            ErrorBootstrap::init();
            ErrorBootstrap::exceptionHandler($ex, 200);
        }
    } else {
        if (empty($_SERVER['G_SERVERLESS_TRACE_STOP'])) {
            g_serverless_basic_log('exception', 'WARNING', 'OpenTelemetry Tracing disabled as module isn\'t loaded. Add "extension=opentelemetry.so" to "php.ini".');
        }
    }

    if (!empty($_SERVER['HTTP_X_APPENGINE_HTTPS'])) {
        // Turn HTTPS on for Laravel
        $_SERVER['HTTPS'] = $_SERVER['HTTP_X_APPENGINE_HTTPS'];
    }

    $storage = new StorageClient([
        'projectId' => g_project(),
    ]);
    $storage->registerStreamWrapper();
}
