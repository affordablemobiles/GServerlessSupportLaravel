<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Integration\ErrorReporting;

use AffordableMobiles\GServerlessSupportLaravel\Log\Metadata\MetadataProvider;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\LaravelBootInstrumentation;
use Google\Cloud\Logging\LoggingClient;
use Google\Cloud\Logging\PsrLogger;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use Psr\Log\LogLevel;

/**
 * Static methods for bootstrapping Stackdriver Error Reporting.
 */
class Report
{
    public const DEFAULT_LOGNAME = 'exception';

    private const FATAL_ERROR_TYPES = [
        E_ERROR,
        E_PARSE,
        E_COMPILE_ERROR,
        E_CORE_ERROR,
        E_USER_ERROR,
    ];

    /** @var PsrLogger */
    public static $psrLogger;

    private static bool $initialized     = false;
    private static bool $shutdownHandled = false;

    /**
     * Register hooks for error reporting.
     *
     * @codeCoverageIgnore
     */
    public static function init(?PsrLogger $psrLogger = null, bool $registerShutdownHandler = true): void
    {
        if (self::$initialized && null === $psrLogger) {
            return;
        }

        $options = [
            'metadataProvider' => MetadataProvider::instance(),
            'batchEnabled'     => false,
        ];

        self::$psrLogger = $psrLogger ?: (new LoggingClient(['projectId' => g_project()]))
            ->psrLogger(self::DEFAULT_LOGNAME, $options)
        ;

        if (!self::$initialized) {
            if ($registerShutdownHandler) {
                register_shutdown_function([self::class, 'shutdownHandler']);
            }
            set_exception_handler([self::class, 'exceptionHandler']);
            set_error_handler([self::class, 'errorHandler']);
            self::$initialized = true;
        }
    }

    public static function exceptionHandler(\Throwable $ex, int $status_code = 500, array $context = [], string $level = LogLevel::ERROR): void
    {
        static $isLogging = false;

        $activeSpan = Span::getCurrent();
        if ($activeSpan->isRecording()) {
            $activeSpan->recordException($ex);
            if ($status_code >= 500) {
                $activeSpan->setStatus(StatusCode::STATUS_ERROR, $ex->getMessage());
            }
        }

        // Service-provider boot failures occur inside Kernel::handle() while the HTTP span is
        // already active; still annotate any pending laravel/bootstrap span (avoiding duplicates).
        LaravelBootInstrumentation::recordBootstrapException($ex, $status_code, $activeSpan);

        $message = \sprintf('PHP Notice: %s', (string) $ex);

        if ($isLogging) {
            g_serverless_basic_log(self::DEFAULT_LOGNAME, 'ERROR', 'GCP Error Reporter: recursion detected during exceptionHandler', [
                'exception' => $ex->getMessage(),
                'file'      => $ex->getFile(),
                'line'      => $ex->getLine(),
                'trace'     => $ex->getTraceAsString(),
            ]);

            return;
        }

        if (self::$psrLogger) {
            $logContext = [
                'context' => array_merge($context, [
                    'reportLocation' => [
                        'filePath'     => $ex->getFile(),
                        'lineNumber'   => $ex->getLine(),
                        'functionName' => self::getFunctionNameForReport(
                            $ex->getTrace()
                        ),
                    ],
                    'httpRequest' => [
                        'method'             => $_SERVER['REQUEST_METHOD'] ?? null,
                        'url'                => ($_SERVER['HTTP_HOST'] ?? '').($_SERVER['REQUEST_URI'] ?? ''),
                        'userAgent'          => $_SERVER['HTTP_USER_AGENT'] ?? '',
                        'referrer'           => $_SERVER['HTTP_REFERER']    ?? '',
                        'responseStatusCode' => $status_code,
                        'remoteIp'           => $_SERVER['REMOTE_ADDR'] ?? '',
                    ],
                    'user' => self::getUserNameForReport($context['userId'] ?? null),
                ]),
                'serviceContext' => [
                    'service' => g_service(),
                    'version' => g_version(),
                ],
            ];

            $isLogging = true;

            try {
                method_exists(self::$psrLogger, $level)
                    ? self::$psrLogger->{$level}($message, $logContext)
                    : self::$psrLogger->log($level, $message, $logContext);
            } catch (\Throwable $e) {
                g_serverless_basic_log(self::DEFAULT_LOGNAME, 'ERROR', 'GCP Error Reporter: failed to log exception via PsrLogger', [
                    'reporter_exception' => $e->getMessage(),
                    'reporter_file'      => $e->getFile(),
                    'reporter_line'      => $e->getLine(),
                    'reporter_trace'     => $e->getTraceAsString(),
                    'original_exception' => $ex->getMessage(),
                    'original_file'      => $ex->getFile(),
                    'original_line'      => $ex->getLine(),
                    'original_trace'     => $ex->getTraceAsString(),
                ]);
            } finally {
                $isLogging = false;
            }
        }
    }

    /**
     * @param int    $level   the error level
     * @param string $message the error message
     * @param string $file    the filename that the error was raised in
     * @param int    $line    the line number that the error was raised at
     */
    public static function errorHandler(int $level, string $message, string $file, int $line): bool
    {
        static $isLogging = false;

        if (!($level & error_reporting())) {
            return true;
        }
        $message = \sprintf(
            '%s: %s in %s on line %d',
            self::getErrorPrefix($level),
            $message,
            $file,
            $line
        );

        if ($isLogging) {
            g_serverless_basic_log(self::DEFAULT_LOGNAME, 'ERROR', 'GCP Error Reporter: recursion detected during errorHandler', [
                'error' => $message,
                'file'  => $file,
                'line'  => $line,
            ]);

            return true;
        }

        if (!self::$psrLogger) {
            return false;
        }
        $context = [
            'context' => [
                'reportLocation' => [
                    'filePath'     => $file,
                    'lineNumber'   => $line,
                    'functionName' => self::getFunctionNameForReport(),
                ],
                'httpRequest' => [
                    'method'             => $_SERVER['REQUEST_METHOD'] ?? null,
                    'url'                => ($_SERVER['HTTP_HOST'] ?? '').($_SERVER['REQUEST_URI'] ?? ''),
                    'userAgent'          => $_SERVER['HTTP_USER_AGENT'] ?? null,
                    'referrer'           => $_SERVER['HTTP_REFERER']    ?? null,
                    'responseStatusCode' => null,
                    'remoteIp'           => $_SERVER['REMOTE_ADDR'] ?? null,
                ],
                'user' => self::getUserNameForReport(),
            ],
            'serviceContext' => [
                'service' => g_service(),
                'version' => g_version(),
            ],
        ];

        $isLogging = true;

        try {
            self::$psrLogger->log(
                self::getErrorLevelString($level),
                $message,
                $context
            );
        } catch (\Throwable $e) {
            g_serverless_basic_log(self::DEFAULT_LOGNAME, 'ERROR', 'GCP Error Reporter: failed to log error via PsrLogger', [
                'reporter_exception' => $e->getMessage(),
                'reporter_file'      => $e->getFile(),
                'reporter_line'      => $e->getLine(),
                'reporter_trace'     => $e->getTraceAsString(),
                'original_error'     => $message,
                'original_file'      => $file,
                'original_line'      => $line,
            ]);
        } finally {
            $isLogging = false;
        }

        return true;
    }

    /**
     * Snapshot the last PHP error if it represents a fatal error.
     *
     * @return null|array{type: int, message: string, file: string, line: int}
     */
    public static function captureFatalError(): ?array
    {
        return self::normalizeFatalError(error_get_last());
    }

    /**
     * @param null|array{type: int, message: string, file: string, line: int} $capturedError
     */
    public static function attachFatalErrorIfPresent(SpanInterface $span, ?array $capturedError = null): void
    {
        if (!$span->isRecording()) {
            return;
        }

        $err = self::normalizeFatalError($capturedError) ?? self::captureFatalError();
        if (null === $err) {
            return;
        }

        $message = \sprintf(
            '%s: %s in %s on line %d',
            self::getErrorPrefix($err['type']),
            $err['message'],
            $err['file'],
            $err['line']
        );

        self::attachFatalErrorToSpan($span, $message, $err);
    }

    /**
     * Called at exit, to check there's a fatal error and report the error if
     * any.
     *
     * @param null|array{type: int, message: string, file: string, line: int} $capturedError
     */
    public static function shutdownHandler(?array $capturedError = null): void
    {
        if (self::$shutdownHandled) {
            return;
        }
        self::$shutdownHandled = true;

        $err = self::normalizeFatalError($capturedError) ?? self::captureFatalError();
        if (null !== $err) {
            switch ($err['type']) {
                case E_ERROR:
                case E_PARSE:
                case E_COMPILE_ERROR:
                case E_CORE_ERROR:
                case E_USER_ERROR:
                    $message = \sprintf(
                        '%s: %s in %s on line %d',
                        self::getErrorPrefix($err['type']),
                        $err['message'],
                        $err['file'],
                        $err['line']
                    );

                    self::closeOpenSpansOnFatalError($message, $err);

                    $context = [
                        'context' => [
                            'reportLocation' => [
                                'filePath'     => $err['file'],
                                'lineNumber'   => $err['line'],
                                'functionName' => self::getFunctionNameForReport(),
                            ],
                            'httpRequest' => [
                                'method'             => $_SERVER['REQUEST_METHOD'] ?? null,
                                'url'                => ($_SERVER['HTTP_HOST'] ?? '').($_SERVER['REQUEST_URI'] ?? ''),
                                'userAgent'          => $_SERVER['HTTP_USER_AGENT'] ?? null,
                                'referrer'           => $_SERVER['HTTP_REFERER']    ?? null,
                                'responseStatusCode' => null,
                                'remoteIp'           => $_SERVER['REMOTE_ADDR'] ?? null,
                            ],
                            'user' => self::getUserNameForReport(),
                        ],
                        'serviceContext' => [
                            'service' => g_service(),
                            'version' => g_version(),
                        ],
                    ];
                    if (self::$psrLogger) {
                        try {
                            self::$psrLogger->log(
                                self::getErrorLevelString($err['type']),
                                $message,
                                $context
                            );
                        } catch (\Throwable $e) {
                            g_serverless_basic_log(self::DEFAULT_LOGNAME, 'ERROR', 'GCP Error Reporter: failed to log fatal error via PsrLogger', [
                                'reporter_exception' => $e->getMessage(),
                                'original_error'     => $message,
                                'original_file'      => $err['file'],
                                'original_line'      => $err['line'],
                            ]);
                        }
                    }

                    break;
            }
        }
    }

    /**
     * Return a string prefix for the given error level.
     *
     * @return string a string prefix for reporting the error
     */
    protected static function getErrorPrefix(int $level)
    {
        switch ($level) {
            case E_PARSE:
                $prefix = 'PHP Parse error';

                break;

            case E_ERROR:
            case E_CORE_ERROR:
            case E_COMPILE_ERROR:
                $prefix = 'PHP Fatal error';

                break;

            case E_USER_ERROR:
            case E_RECOVERABLE_ERROR:
                $prefix = 'PHP error';

                break;

            case E_WARNING:
            case E_CORE_WARNING:
            case E_COMPILE_WARNING:
            case E_USER_WARNING:
                $prefix = 'PHP Warning';

                break;

            case E_NOTICE:
            case E_USER_NOTICE:
                $prefix = 'PHP Notice';

                break;

            case E_STRICT:
                $prefix = 'PHP Debug';

                break;

            default:
                $prefix = 'PHP Notice';
        }

        return $prefix;
    }

    /**
     * Return an error level string for the given PHP error level.
     *
     * @return string an error level string
     */
    protected static function getErrorLevelString(int $level)
    {
        switch ($level) {
            case E_PARSE:
                return 'CRITICAL';

            case E_ERROR:
            case E_CORE_ERROR:
            case E_COMPILE_ERROR:
            case E_USER_ERROR:
            case E_RECOVERABLE_ERROR:
                return 'ERROR';

            case E_WARNING:
            case E_CORE_WARNING:
            case E_COMPILE_WARNING:
            case E_USER_WARNING:
                return 'WARNING';

            case E_NOTICE:
            case E_USER_NOTICE:
                return 'NOTICE';

            case E_STRICT:
                return 'DEBUG';

            default:
                return 'NOTICE';
        }
    }

    /**
     * @param null|array<string, mixed> $err
     *
     * @return null|array{type: int, message: string, file: string, line: int}
     */
    private static function normalizeFatalError(?array $err): ?array
    {
        if (
            null === $err
            || !isset($err['type'], $err['message'], $err['file'], $err['line'])
            || !\in_array((int) $err['type'], self::FATAL_ERROR_TYPES, true)
        ) {
            return null;
        }

        return [
            'type'    => (int) $err['type'],
            'message' => (string) $err['message'],
            'file'    => (string) $err['file'],
            'line'    => (int) $err['line'],
        ];
    }

    private static function attachFatalErrorToSpan(SpanInterface $span, string $message, array $err): void
    {
        $span->addEvent('exception', [
            'exception.type'     => self::getErrorPrefix($err['type']),
            'exception.message'  => $message,
            'exception.filepath' => (string) ($err['file'] ?? ''),
            'exception.lineno'   => (int) ($err['line'] ?? 0),
        ]);
        $span->setStatus(StatusCode::STATUS_ERROR, $message);
    }

    private static function closeOpenSpansOnFatalError(string $message, array $err): void
    {
        while ($scope = Context::storage()->scope()) {
            $scope->detach();
            $span = Span::fromContext($scope->context());

            if ($span->isRecording()) {
                self::attachFatalErrorToSpan($span, $message, $err);
                $span->end();
            }
        }
    }

    /**
     * Format the function name from a stack trace. This could be a global
     * function (function_name), a class function (Class->function), or a static
     * function (Class::function).
     *
     * @param array $trace The stack trace returned from Exception::getTrace()
     */
    private static function getFunctionNameForReport(?array $trace = null)
    {
        if (null === $trace) {
            return '<unknown function>';
        }
        if (empty($trace[0]['function'])) {
            return '<none>';
        }
        $functionName = [$trace[0]['function']];
        if (isset($trace[0]['type'])) {
            $functionName[] = $trace[0]['type'];
        }
        if (isset($trace[0]['class'])) {
            $functionName[] = $trace[0]['class'];
        }

        return implode('', array_reverse($functionName));
    }

    private static function getUserNameForReport($userId = null)
    {
        if (!empty($userId)) {
            return $userId;
        }

        if (\defined('ERROR_REPORTING_USER')) {
            return ERROR_REPORTING_USER;
        }

        return empty($_SERVER['HTTP_X_GOOG_AUTHENTICATED_USER_EMAIL']) ? null : str_replace('accounts.google.com:', '', $_SERVER['HTTP_X_GOOG_AUTHENTICATED_USER_EMAIL']);
    }
}
