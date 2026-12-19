<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformFoundation\FoundationServiceProvider;

final class FoundationInstallTest extends TestCase
{
    public function test_fresh_host_discovers_one_provider_and_preserves_its_override_across_boots(): void
    {
        file_put_contents('config/platform-foundation.php', '<?php return ["exception_mappings" => [], "trusted_upstreams" => ["192.0.2.1"]];');
        $beehivePackages = array_values(array_filter(
            InstalledVersions::getInstalledPackages(),
            static fn (string $package): bool => str_starts_with($package, 'vnrlabs/'),
        ));
        sort($beehivePackages);
        $this->assertSame(['vnrlabs/platform-contracts', 'vnrlabs/platform-foundation'], $beehivePackages);
        $this->assertFalse(class_exists('VnrLabs\\Beehive\\PlatformFoundation\\Http\\CorrelatedHttpClient'));

        for ($boot = 0; $boot < 2; $boot++) {
            $app = Application::configure(basePath: getcwd())->create();
            try {
                $app->make(Kernel::class)->bootstrap();
            } finally {
                restore_exception_handler();
                restore_error_handler();
            }

            $this->assertCount(1, $app->getProviders(FoundationServiceProvider::class));
            $this->assertFalse($app['config']->has('platform-foundation.trusted_downstream_origins'));
            $this->assertSame(['192.0.2.1'], $app['config']->get('platform-foundation.trusted_upstreams'));
            $this->assertSame('<?php return ["exception_mappings" => [], "trusted_upstreams" => ["192.0.2.1"]];', file_get_contents('config/platform-foundation.php'));
        }
    }
}
