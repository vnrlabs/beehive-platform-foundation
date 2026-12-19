<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformFoundation\Translation\FoundationMessages;

final class FoundationMessagesTest extends TestCase
{
    public function test_host_locale_overrides_fallback_and_parameter_allowlist(): void
    {
        $app = Application::configure(getcwd())->create();
        try {
            $app->make(Kernel::class)->bootstrap();
            $app['translator']->setFallback('en');
            $app['translator']->addLines([
                'errors.validation' => 'Vérifiez les champs.',
                'errors.max' => 'Limite :max. :token',
            ], 'fr', 'platform-foundation');
            $app->setLocale('fr');
            $messages = $app->make(FoundationMessages::class);

            $this->assertSame('Vérifiez les champs.', $messages->render(FoundationMessages::PREFIX.'validation'));
            $key = FoundationMessages::PREFIX.'max';
            $this->assertSame(['max' => 12], $messages->safeParameters($key, ['max' => 12, 'token' => 'private']));
            $this->assertSame('Limite 12. :token', $messages->render($key, ['max' => 12, 'token' => 'private']));
            $this->assertSame('This field is required.', $messages->render(FoundationMessages::PREFIX.'required'));
            $this->assertSame('Something went wrong.', $messages->render(FoundationMessages::PREFIX.'missing'));

            $catalog = require __DIR__.'/../resources/lang/en/errors.php';
            $app->setLocale('en');
            foreach ($catalog as $key => $text) {
                $this->assertSame($text, $app['translator']->get(FoundationMessages::PREFIX.$key));
            }
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }
}
