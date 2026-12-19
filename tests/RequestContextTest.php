<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Log\Context\Repository;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformContracts\CorrelationId;
use VnrLabs\Beehive\PlatformContracts\RequestContext;
use VnrLabs\Beehive\PlatformContracts\RequestId;
use VnrLabs\Beehive\PlatformFoundation\Context\RequestIdScope;

final class RequestContextTest extends TestCase
{
    public function test_scopes_read_shared_values_and_clear_only_owned_keys(): void
    {
        $app = Application::configure(getcwd())->create();
        try {
            $app->make(Kernel::class)->bootstrap();
            $scope = $app->make(RequestIdScope::class);
            $reader = $app->make(RequestContext::class);
            $context = $app->make(Repository::class);
            $context->add('host', 'present');
            $scope->run(new RequestId('A1'), new CorrelationId('C1'), function () use ($reader): void {
                $this->assertEquals(new RequestId('A1'), $reader->requestId());
                $this->assertEquals(new CorrelationId('C1'), $reader->correlationId());
            });
            $this->assertNull($reader->requestId());
            $this->assertNull($reader->correlationId());

            $failure = new RuntimeException('Fixture failure');
            try {
                $scope->run(null, new CorrelationId('C1'), function () use ($reader, $failure): void {
                    $this->assertNull($reader->requestId());
                    $this->assertEquals(new CorrelationId('C1'), $reader->correlationId());
                    throw $failure;
                });
                $this->fail('Expected the fixture failure.');
            } catch (RuntimeException $caught) {
                $this->assertSame($failure, $caught);
            }

            $this->assertNull($reader->requestId());
            $this->assertNull($reader->correlationId());
            $this->assertSame('present', $context->get('host'));
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }
}
