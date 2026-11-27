<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation;

use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SemConv\TraceAttributes;

class SimpleSpan
{
    public static function pre(CachedInstrumentation $instrumentation, string $name, array $attributes = [], ?ContextInterface $parentContext = null): void
    {
        $parentContext ??= Context::getCurrent();

        $builder = $instrumentation->tracer()
            ->spanBuilder($name)
            ->setParent($parentContext)
        ;

        foreach ($attributes as $k => $v) {
            $builder->setAttribute($k, $v);
        }

        $span = $builder->startSpan();

        $context = $span->storeInContext($parentContext);

        Context::storage()->attach($context);
    }

    public static function post(array $attributes = [], ?\Throwable $exception = null): void
    {
        $scope = Context::storage()->scope();
        $scope?->detach();

        if (!$scope || $scope->context() === Context::getCurrent()) {
            return;
        }

        $span = Span::fromContext($scope->context());

        foreach ($attributes as $k => $v) {
            $span->setAttribute($k, $v);
        }

        if (null !== $exception && $span->isRecording()) {
            $span->recordException($exception, [TraceAttributes::EXCEPTION_ESCAPED => true]);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
        }

        $span->end();
    }
}
