# Changelog

## Unreleased

- Added the independently installable Laravel Foundation package and its discoverable provider.
- Added the thin shared Laravel controller base.
- Bound the shared request context to Laravel Context with lifecycle cleanup.
- Added HTTP request and trusted correlation middleware.
- Added an opt-in HTTP client for trusted downstream correlation.
- Preserved correlation across serialized Laravel queue jobs and retries.
- Integrated request and correlation IDs with Laravel and opt-in PSR logging.
- Registered Foundation error translations and safe message rendering.
- Added opt-in Laravel exception reporting hooks with scoped diagnostics.
- Added opt-in OpenTelemetry attributes for host spans and log records.
- Bound the read-only principal contract to a trusted Laravel authentication scope.
- Added the central Problem Details mapper and deterministic domain mapping registry.
- Render ordinary API exceptions as safe Problem Details through Laravel.
- Mapped Laravel validation failures to localized field errors using the shared problem factory.
- Removed the legacy outbound HTTP helper and its configuration. Foundation continues to supply inbound correlation and scoped request context.
