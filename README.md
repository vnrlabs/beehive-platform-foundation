# Beehive Platform Foundation

`vnrlabs/platform-foundation` provides shared infrastructure for Laravel 13 hosts running PHP 8.5. It requires Platform Contracts. An API-only host can install it independently of UI Shell and other capabilities.

## Install

Add Foundation and Platform Contracts to the host's Composer dependencies. For a monorepo checkout, configure their directories as path repositories in the host manifest. While the packages are untagged, map both path packages to `1.x-dev` using Composer's repository `options.versions` and allow the dev line explicitly in the host. The [clean-host test](tests/install-host.sh) constructs a complete example manifest. Use compatible stable tags when available.

Laravel discovers `FoundationServiceProvider`. Its configuration namespace is `platform-foundation`. The reserved `exception_mappings` setting defaults to an empty array and can be overridden by the host. Composer installation requires no Foundation setup scripts or config publication. The package owns no data, routes, permissions, or events.

## Verify

From this directory with PHP 8.5 and Composer:

```sh
composer validate --strict --no-check-lock
composer test
```

The test installs Foundation in a temporary Laravel 13 host with its own Composer autoloader. To use the repository Docker runtime, run the checks from the repository root:

```sh
docker build -t hello-beehive-checks .
docker run --rm --user "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer \
  -v "$PWD:/var/www/html" -w /var/www/html/packages/platform-foundation \
  hello-beehive-checks sh -ec 'composer validate --strict --no-check-lock && composer test'
```

## Shared controller

For API or browser routes, extend `VnrLabs\Beehive\PlatformFoundation\Http\Controllers\Controller`. Apply middleware and authorization through Laravel's normal route and policy APIs. Put business rules in the owning capability.

## Request context

Inject Platform Contracts' `RequestContext` to read typed request and correlation IDs from Laravel Context. Missing IDs return null independently. Runtime adapters own the two lifecycle keys via `RequestIdScope`. Use `run()` when the callback covers the entire work lifecycle, including handling failures. For HTTP work that renders outside the callback, pair `begin()` with `clear()` after response rendering. The scope preserves unrelated Laravel Context.

### Inbound correlation

Prepend `CorrelateRequest` to the relevant Laravel middleware stack so the IDs are available to later middleware, controllers, and the exception renderer. Add only gateway addresses controlled by the host to `platform-foundation.trusted_upstreams` using IPs or CIDRs. The check uses the direct peer address. Configure the gateway to preserve or set the correlation header for its authenticated peers. Foundation generates a new local request UUID and accepts a single trusted correlation value of up to 128 ASCII letters, digits, dots, underscores, or hyphens beginning with a letter or digit. Otherwise it generates a correlation UUID.

### Queued correlation

Laravel Context transports correlation through the normal queue payload lifecycle. Foundation clears the parent HTTP ID before an asynchronous job runs and clears both owned identifiers after each attempt. Retries and related jobs keep the correlation value through Laravel's serialization. The sync queue executes inline in the caller's scope.

### Structured logging

Laravel channels using the native Context processor include active IDs in record extras. An alternate PSR logger can opt into the same fields by wrapping its sink in `CorrelatedLogger`, passing the container's `CorrelationLogContext`. The wrapper reserves both ID fields and leaves the host's logger binding alone.

For exception reporting, register `$exceptions->context(static fn (Throwable $error): array => app(CorrelationLogContext::class)->identifiers($error))` in the host's Laravel `withExceptions` callback. The callback supplies active IDs and remembers a failed asynchronous attempt's IDs for that exception object after queue cleanup.

## Error localization

The provider registers the `platform-foundation` translation namespace. It ships an English catalog, and hosts can override values under `lang/vendor/platform-foundation/<locale>/errors.php`. `FoundationMessages` resolves errors with Laravel's current locale and configured fallback and returns generic readable text for an unknown key. The renderer permits only documented numeric limits for its min and max translations. Callers must keep raw input and credentials out of translation data.

## Exception reporting

Call `FoundationExceptionReporting::register($exceptions)` in the Laravel host's `withExceptions` callback instead of manually adding the correlation context callback. It adds safe identifiers and enables Laravel's same-object duplicate reporting protection. Laravel retains the expected-exception exclusions, severity rules, host callbacks, and console and queue failure behavior. Keep the host's diagnostics sink protected and apply its normal redaction policy to diagnostic exception data.

## Optional OpenTelemetry integration

In an instrumented host that has OpenTelemetry installed, resolve `OpenTelemetryCorrelation` and call `enrichSpan($span)` or `enrichLog($record)` while the request or job context is active. For an inbound span opened before request middleware, enrich it after correlation initialization. Use the same adapter in queue-job instrumentation while correlation is active. Search exported spans or logs by `correlation_id` across services and by `request_id` for the service-local request. The host configures span creation, sampling, log export, and W3C propagation. Foundation only sets the two searchable attributes; it does not use them on metrics. The package suite validates actual exports in memory.

## Authenticated principal

Put `ScopePrincipal` before authentication middleware. The host chooses its guard or provider. After successful verification and claim enrichment, the trusted adapter calls `PrincipalScope::publish($principal)`. Domains inject the read-only `PrincipalContext`. Call `clear()` if your authentication integration invalidates the current principal. Foundation also clears at Laravel logout, HTTP scope exit, and asynchronous job boundaries. It never reads an actor header or serializes a principal into queue work.

### Domain mappings

An adapter or domain service provider can register a mapping on the shared `ProblemMappingRegistry` during boot, or the host can list registration arguments in `platform-foundation.exception_mappings`. Each exact throwable class implementing `DescribesFailure` has at most one mapping. Register its approved 4xx status, code, namespaced title and optional detail keys, and the permitted parameter names. Duplicate classes fail visibly. Framework HTTP errors retain their framework status; mismatched or unregistered domain failures become generic 500 problems. The mapper uses a path-only instance and never uses exception messages as client text.

### API exception responses

Add `FoundationProblemRendering::register($exceptions)` in the same Laravel `withExceptions` callback as Foundation reporting. By default it selects `api` and `api/*` paths or requests that negotiate JSON. Supply a Laravel request predicate as the second argument when the host needs a different selection policy. Browser rendering remains Laravel's responsibility. Register correlation middleware before handling API routes. The renderer sends `application/problem+json`, includes matching ID headers when available, and preserves applicable protocol headers such as `WWW-Authenticate`, `Allow`, and `Retry-After`.

Validation uses Laravel's failed-rule metadata. The renderer supports required, email, min, and max rules and preserves multiple failures per field. Only numeric rule limits are interpolated. To expose an approved custom rule, set `platform-foundation.validation_rule_mappings` with its exact class as the key and a stable `code` and namespaced translation `key` as its value. Unmapped rules use a generic field error. Keep validator field paths public and stable, including nested keys. The renderer discards Laravel's rendered messages and rejected values. Browser validation still uses Laravel's native redirect flow.

Clients may resolve a field error's `message_key` with their own locale catalog and interpolate `message_params`. If the key is missing, show the supplied readable `message`. The server locale may differ from the client's selected language.

## Host composition and upgrade

From a Laravel 13 host, opt into the HTTP scope and rendering integration in `bootstrap/app.php`. Import the classes from the namespaces above.

```php
->withMiddleware(function (Illuminate\Foundation\Configuration\Middleware $middleware): void {
    $middleware->prepend([CorrelateRequest::class, ScopePrincipal::class]);
})
->withExceptions(function (Illuminate\Foundation\Configuration\Exceptions $exceptions): void {
    FoundationExceptionReporting::register($exceptions);
    FoundationProblemRendering::register($exceptions);
})
```

Start with an empty trusted upstream list. Configure only the IPs or CIDRs for gateways that enforce the correlation header policy. Foundation exposes scoped context for other packages to consume. Outbound HTTP and service authentication belong to independently composed packages. Select a host authentication adapter before publishing a principal. Laravel Gate and policies remain responsible for authorization. A standalone Foundation host can use native logging and the English translations with the optional SDK absent. To verify that configuration, run `FOUNDATION_RUNTIME_ONLY=1 composer test`.

The full test command covers an API-only host, separate trusted inbound request fixtures and a serialized SQLite queue, OpenTelemetry in-memory exports, examples of claims publication and cleanup, and the shared API schema. It also covers Laravel's native browser, console, and queue semantics. No fixture routes are installed into consumer apps. Upgrades within this package's supported Composer version range need no database migrations. Preserve configuration overrides and stable public translation keys.

## Package permission registration

In the publishing package's service provider, resolve its own Composer manifest and bind the consumers that publish on its behalf.

```php
$identity = PackageIdentityResolver::fromManifest(__DIR__.'/../composer.json');
PackageBindings::register($this->app, $identity, ProjectPermissionContributor::class);
$this->app->tag(ProjectPermissionContributor::class, 'beehive.permissions');
```

The contributor can inject `PermissionDefinitionFactory` and optionally `PackageIdentity`. Foundation supplies the neutral `PermissionCatalog` through Laravel's container and reads current tagged contributors on discovery. Hosts may bind their own catalogue. The default audit-read label and group use the Platform Contracts translation namespace. A publisher can override either key, and consumers can display the definition's `packageName` next to the translated label.

For standalone Laravel packages, bind the neutral factory to the trusted `PackageIdentity` through contextual DI, bind `PermissionCatalog` with a lazy provider such as `fn () => $app->tagged('beehive.permissions')`, and load the installed Platform Contracts `lang` directory under the `platform-contracts` namespace.


## Package audit registration

Pass audit publisher classes alongside permission contributors when calling `PackageBindings::register()`. Publishers inject `AuditEntryFactory`. The factory resolves a fresh snapshot from `RequestContext`, `PrincipalContext`, and the trusted Laravel Context keys `operation_id` and `tenant_id`. The host manages those keys in its request and job lifecycle. Unavailable IDs remain null. The factory resolves the current `AuditRecorder` only when recording, so an entry can be built without a recorder.

A trusted integration can scope an `AuditContext` binding to supply explicit actual and effective actors, returning null when no override applies. A non-null override supplies both actor fields, including explicit null, while available request and operation IDs still fill missing IDs. Supply both actors for a delegated operation. Use trusted principal publication or an explicit audit context for verified native authentication. Foundation reads neither request fields nor principal claims for impersonation.

A standalone Laravel provider can bind the neutral factory contextually without Foundation. Resolve its identity once, then register the binding with server-side context and recorder resolvers.

```php
$app->when(ProjectAuditPublisher::class)->needs(AuditEntryFactory::class)
    ->give(static fn () => new AuditEntryFactory(
        $identity,
        context: static fn () => $trustedAuditContext->snapshot(),
        recorder: static fn () => $app->bound(AuditRecorder::class)
            ? $app->make(AuditRecorder::class)
            : null,
    ));
```

## Access restriction contracts

Bind `AccessRestrictionEvaluator` and `AccessRestrictionDecisionHandler` from the Foundation `Authorization` namespace independently through the Laravel container. The evaluator receives a trusted authenticated user and operation and returns matched namespaced conditions with safe values. An empty array means no match. The handler receives that array and returns null to abstain or a native denied Laravel response with a safe reason code. An affirmative response is invalid.

Compose multiple condition sources inside the selected host evaluator. Choose a deterministic denial in the selected handler and keep a binding denial when another input abstains. The contracts do not impose account-specific rules.

### Enforce selected restrictions

To opt in, bind the two contracts and call `AccessRestrictions::registerGate($app->make(Gate::class), $app)` in explicit host registration before all grant-producing callbacks. For packages such as Spatie that register grants in provider boot, register the restriction in the host's provider registration phase. Native Gate runs before callbacks in registration order, so hosts that register grants earlier must change that ordering. Inline Gate checks such as `allowIf` bypass native before callbacks. Use ordinary Gate checks at protected service boundaries.

After authentication, attach `EnforceAccessRestrictions::class.':fixture.read'` for routes needing a restriction check without a service Gate call. The route declares a trusted operation. Middleware reads the authenticated user and forwards a denial through Laravel authorization. Abstention continues the request, including all subsequent authorization checks. Bind both contracts when opting in.

Register public restriction reasons with `ProblemMappingRegistry::registerRestriction($code, $titleKey, $detailKey)`. Use a stable string code on the native denied response. Foundation's API error renderer uses the registered translation keys and existing request context. Ordinary and unknown denials keep the generic forbidden response. A host browser renderer can call `restrictionFor($exception)` for the same approved metadata and choose its presentation.
