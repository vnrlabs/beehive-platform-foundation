<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformContracts\ActorReference;
use VnrLabs\Beehive\PlatformContracts\PrincipalClaim;
use VnrLabs\Beehive\PlatformContracts\PrincipalContext;
use VnrLabs\Beehive\PlatformContracts\PrincipalUser;
use VnrLabs\Beehive\PlatformFoundation\Context\PrincipalScope;
use VnrLabs\Beehive\PlatformFoundation\Http\Middleware\ScopePrincipal;

final class PrincipalScopeTest extends TestCase
{
    public function test_trusted_integrations_share_a_reader_and_request_lifecycles_clear_identity(): void
    {
        $app = Application::configure(getcwd())->create();
        try {
            $app->make(Kernel::class)->bootstrap();
            $scope = $app->make(PrincipalScope::class);
            $reader = $app->make(PrincipalContext::class);
            $middleware = $app->make(ScopePrincipal::class);
            $guest = Request::create('/', server: ['HTTP_X_ACTOR_ID' => 'forged']);
            $local = new PrincipalUser(new ActorReference('user', '1'), 'session', 'local', '1', [new PrincipalClaim('active', true, 'local')]);
            $external = (new PrincipalUser(new ActorReference('user', '2'), 'oidc', 'issuer.example', '1'))
                ->withEnrichment('hr', [new PrincipalClaim('hr.level', 3, 'hr')]);

            $middleware->handle($guest, function () use ($reader) {
                $this->assertNull($reader->principal());

                return response('', 401);
            });
            $middleware->handle(Request::create('/'), function () use ($app, $scope, $reader, $local) {
                $scope->publish($local);
                $this->assertSame($local, $reader->principal());
                $this->assertTrue($reader->principal()->claim('active')->value);
                $app['events']->dispatch(new Logout('web', null));
                $this->assertNull($reader->principal());

                return response('');
            });

            $failure = new RuntimeException('fixture failure');
            try {
                $middleware->handle(Request::create('/'), function () use ($scope, $reader, $external, $failure) {
                    $scope->publish($external);
                    $this->assertSame($external, $reader->principal());
                    $this->assertSame(3, $reader->principal()->claim('hr.level')->value);
                    throw $failure;
                });
                $this->fail('Expected the fixture failure.');
            } catch (RuntimeException $caught) {
                $this->assertSame($failure, $caught);
            }
            $this->assertNull($reader->principal());
            $this->assertFalse(InstalledVersions::isInstalled('vnrlabs/identity'));
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }
}
