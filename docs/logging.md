# Cloud Logging Integration

This library includes support for fully integrating with Cloud Logging in GCP using the most performant method on each platform (writing to `stderr`).

**The main stand-out feature is linking log entries to the request and exact trace sub-span that generated them**, which you'll see in the below screenshot:

![Cloud Logging Example Screenshot](images/logging-example.png)

We've found this to be a fantastic developer friendly feature, which has a dramatic impact on the ease of debugging any application deployed on the platform.

This log attribution is accomplished by tagging each structured log entry with Google Cloud Logging's trace correlation fields (`logging.googleapis.com/trace`, `logging.googleapis.com/spanId`, and `logging.googleapis.com/trace_sampled`) resolved from the currently active OpenTelemetry span—falling back to the incoming `X-Cloud-Trace-Context` request header when no span is active (see [Cloud Trace Integration](trace.md)). When no valid trace context is present (such as CLI commands or local unit tests), `spanId` and `trace_sampled` are omitted cleanly.

## Error Reporting

Taking this a step further, we also have out-of-the-box integration with GCP's Error Reporting for logging exceptions:

Laravel's exception handler is automatically configured to log exceptions to Cloud Logging, but in a specific format that is recognised by Error Reporting and tagged with all relevant metadata.

![Error Reporting Example Screenshot](images/error-reporting-example.png)

To ensure a full stack trace is preserved, we submit these exception reports directly to the [Logging API](https://cloud.google.com/logging/docs/api/enable-api), so you'll need to ensure:
* The Logging API is [enabled](https://cloud.google.com/logging/docs/api/enable-api) for your project.
* The service account running your app has `Logs Writer` permissions.

To log the users affected by any exception, by default the currently signed in user via Google's IAP is used: if you are using another login method, define `ERROR_REPORTING_USER` with the username, or alternatively for an unauthenticated app, the session ID.
