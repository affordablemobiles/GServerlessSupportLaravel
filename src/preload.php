<?php

declare(strict_types=1);

use AffordableMobiles\GServerlessSupportLaravel\Integration\ErrorReporting\Report as ErrorBootstrap;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Datastore\Eloquent\EloquentDatastoreInstrumentation;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Datastore\GDS\GDSInstrumentation;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Guzzle\GuzzleInstrumentation;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\LaravelBootInstrumentation;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\MongoDB\MongoDBInstrumentation;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Propagator\CloudTracePropagator;
use AffordableMobiles\OpenTelemetry\CloudTrace\SpanExporterFactory;
use App\Trace\InstrumentationLoader;
use Google\Cloud\Storage\StorageClient;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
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

    $tracerProvider = null;

    // Defer FastCGI flush, fatal-error span cleanup, and trace export until after any
    // shutdown handlers registered later in the request (such as Laravel's
    // HandleExceptions::handleShutdown(), which renders fatal 500 error responses) run.
    // Snapshot any fatal error before later shutdown handlers can overwrite error_get_last().
    register_shutdown_function(static function () use (&$tracerProvider): void {
        $capturedError = ErrorBootstrap::captureFatalError();

        register_shutdown_function(static function () use (&$tracerProvider, $capturedError): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }

            LaravelBootInstrumentation::finalizeBootstrapSpan($capturedError);
            ErrorBootstrap::shutdownHandler($capturedError);

            if (null !== $tracerProvider) {
                $previousErrorReporting = error_reporting(E_ALL);
                set_error_handler([ErrorBootstrap::class, 'errorHandler']);

                try {
                    $tracerProvider->shutdown();
                } catch (Throwable $ex) {
                    ErrorBootstrap::exceptionHandler($ex, 200, [], 'warning');
                } finally {
                    restore_error_handler();
                    error_reporting($previousErrorReporting);
                }
            }
        });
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

    if (extension_loaded('opentelemetry')) {
        try {
            putenv('OTEL_PHP_DETECTORS=none');

            require __DIR__.'/AffordableMobiles/GServerlessSupportLaravel/Trace/Propagator/_register.php';

            $instrumentation = new CachedInstrumentation('g-serverless-support-laravel.opentelemetry.low-level');

            $loaderInterface = InstrumentationLoader::class;
            if (!class_exists($loaderInterface)) {
                $loaderInterface = AffordableMobiles\GServerlessSupportLaravel\Trace\InstrumentationLoader::class;
            }

            // Register C-extension function hooks BEFORE any client libraries (Guzzle,
            // Datastore, LoggingClient, StorageClient) are instantiated or invoked for
            // the first time, as zend_observer cannot hook functions after first execution.
            $preregisterList = [
                GuzzleInstrumentation::class,
                EloquentDatastoreInstrumentation::class,
                GDSInstrumentation::class,
                MongoDBInstrumentation::class,
            ];
            $instrumentationList = $loaderInterface::getInstrumentation();

            foreach ($preregisterList as $pre) {
                if (in_array($pre, $instrumentationList, true)) {
                    $instrumentationList = array_filter($instrumentationList, static fn ($var) => $var !== $pre);
                    $pre::register($instrumentation);
                }
            }

            Context::getCurrent()->withContextValue(
                Span::wrap(
                    g_serverless_trace_context(),
                ),
            )->activate();

            $propagator = CloudTracePropagator::getInstance();

            $exporterErrorReporter = static function (string $message, ?Throwable $exception = null): void {
                ErrorBootstrap::exceptionHandler(
                    $exception ?? new ErrorException($message, 0, E_USER_WARNING),
                    200,
                    ['exporter_warning' => $message],
                    'warning',
                );
            };
            $exporterFactory = (null !== (new ReflectionClass(SpanExporterFactory::class))->getConstructor())
                ? new SpanExporterFactory($exporterErrorReporter)
                : new SpanExporterFactory();

            $spanProcessor = new SimpleSpanProcessor(
                $exporterFactory->create(),
            );

            $sampler = new ParentBased(
                new AlwaysOnSampler(),
            );
            if (!empty($_SERVER['G_SERVERLESS_TRACE_STOP'])) {
                $sampler = new AlwaysOffSampler();
            } elseif (is_g_serverless_development()) {
                $sampler = new AlwaysOnSampler();
            }

            $defaultResource    = ResourceInfoFactory::defaultResource();
            $resourceAttributes = [];

            $projectId = g_project();
            if (is_string($projectId) && '' !== $projectId) {
                $resourceAttributes['gcp.project_id']    = $projectId;
                $resourceAttributes['service.namespace'] = $projectId;
            }

            $serviceName = g_service();
            if (is_string($serviceName) && '' !== $serviceName) {
                if ('unknown_service:php' === $defaultResource->getAttributes()->get('service.name')) {
                    $resourceAttributes['service.name'] = ('default' === $serviceName && is_string($projectId) && '' !== $projectId)
                        ? $projectId
                        : $serviceName;
                }
                $resourceAttributes['faas.name'] = $serviceName;
            }

            $serviceVersion = g_version();
            if (is_string($serviceVersion) && '' !== $serviceVersion) {
                $resourceAttributes['service.version'] = $serviceVersion;
                $resourceAttributes['faas.version']    = $serviceVersion;
            }

            $resource = [] !== $resourceAttributes
                ? $defaultResource->merge(ResourceInfo::create(Attributes::create($resourceAttributes)))
                : $defaultResource;

            $tracerProvider = (new TracerProviderBuilder())
                ->addSpanProcessor($spanProcessor)
                ->setResource($resource)
                ->setSampler($sampler)
                ->build()
            ;

            // Install the tracer provider globally BEFORE registering remaining instrumentations
            // so eager spans (such as LaravelBootInstrumentation's laravel/bootstrap) resolve
            // the configured provider instead of the default no-op provider.
            Sdk::builder()
                ->setTracerProvider($tracerProvider)
                ->setPropagator($propagator)
                ->setAutoShutdown(false)
                ->buildAndRegisterGlobal()
            ;

            foreach ($instrumentationList as $inst) {
                $inst::register($instrumentation);
            }
        } catch (Throwable $ex) {
            ErrorBootstrap::init(null, false);
            ErrorBootstrap::exceptionHandler($ex, 200);
        }
    } else {
        if (empty($_SERVER['G_SERVERLESS_TRACE_STOP'])) {
            g_serverless_basic_log('exception', 'WARNING', 'OpenTelemetry Tracing disabled as module isn\'t loaded. Add "extension=opentelemetry.so" to "php.ini".');
        }
    }

    // Initialise Error Reporting after OpenTelemetry C-extension hooks are registered so
    // LoggingClient does not invoke Guzzle prior to GuzzleInstrumentation::register().
    ErrorBootstrap::init(null, false);

    // Emit the REMOTE_ADDR audit log AFTER OpenTelemetry hooks and Error Reporting are
    // initialised so g_serverless_basic_log() -> g_project() -> Metadata::getProjectId()
    // cannot invoke Guzzle prior to GuzzleInstrumentation::register() when GOOGLE_CLOUD_PROJECT
    // is unset (e.g. Cloud Run).
    g_serverless_basic_log('audit', 'INFO', 'Correcting Source IP Address (REMOTE_ADDR) to '.($_SERVER['REMOTE_ADDR'] ?? ''), ['ip_address' => $_SERVER['REMOTE_ADDR'] ?? '']);

    if (!empty($_SERVER['HTTP_X_APPENGINE_HTTPS'])) {
        // Turn HTTPS on for Laravel
        $_SERVER['HTTPS'] = $_SERVER['HTTP_X_APPENGINE_HTTPS'];
    }

    $storage = new StorageClient([
        'projectId' => g_project(),
    ]);
    $storage->registerStreamWrapper();
}
