<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformFoundation\Exceptions\FoundationProblemRendering;
use VnrLabs\Beehive\PlatformFoundation\Http\Middleware\CorrelateRequest;

final class ValidationProblemTest extends TestCase
{
    public function test_failed_rules_are_localized_and_keep_paths_without_exposing_values(): void
    {
        $app = Application::configure(getcwd())->withExceptions(FoundationProblemRendering::register(...))->create();
        try {
            $app->make(ConsoleKernel::class)->bootstrap();
            $app['config']->set('platform-foundation.validation_rule_mappings', [
                ApprovedFixtureRule::class => ['code' => 'tasks.restricted', 'key' => 'tasks::validation.restricted'],
            ]);
            $app['translator']->addLines(['validation.restricted' => 'Choose another value.'], 'en', 'tasks');
            $app['translator']->addLines(['errors.max' => 'Limite :max.'], 'fr', 'platform-foundation');
            $app['translator']->setFallback('en');
            $app['router']->post('/api/validate', static function (Request $request) {
                validator($request->all(), [
                    'email' => 'email|max:3',
                    'items.*.label' => [new ApprovedFixtureRule],
                    'kind' => 'in:approved',
                ])->validate();
            })->middleware(CorrelateRequest::class);
            $app['config']->set('session.driver', 'array');
            $app['router']->post('/browser-form', static function () {
                validator([], ['title' => 'required'])->validate();
            })->middleware(StartSession::class);
            $kernel = $app->make(Kernel::class);
            $browser = $kernel->handle(Request::create('/browser-form', 'POST', server: [
                'HTTP_ACCEPT' => 'text/html', 'HTTP_REFERER' => 'http://localhost/form',
            ]));
            $this->assertSame(302, $browser->getStatusCode());
            $this->assertSame('http://localhost/form', $browser->headers->get('Location'));
            $request = static fn () => Request::create('/api/validate', 'POST', [
                'email' => 'private-secret', 'items' => [['label' => 'private-secret']], 'kind' => 'private-secret',
            ]);
            $response = $kernel->handle($request());
            $en = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR);
            $this->assertSame(422, $response->getStatusCode());
            $this->assertSame('application/problem+json', $response->headers->get('Content-Type'));
            $this->assertSame('validation.failed', $en->code);
            $this->assertSame($en->request_id, $response->headers->get('X-Request-ID'));
            $this->assertSame($en->correlation_id, $response->headers->get('X-Correlation-ID'));
            $this->assertSame(['validation.email', 'validation.max'], array_column($en->errors->email, 'code'));
            $this->assertSame('tasks.restricted', $en->errors->{'items.0.label'}[0]->code);
            $this->assertSame('validation.invalid', $en->errors->kind[0]->code);
            $this->assertStringNotContainsString('private-secret', $response->getContent());
            $schema = json_decode(file_get_contents(InstalledVersions::getInstallPath('vnrlabs/platform-contracts').'/schemas/problem-details.v1.json'), flags: JSON_THROW_ON_ERROR);
            $this->assertTrue(new Validator()->validate($en, $schema)->isValid());

            $field = $en->errors->email[1];
            $renderClientMessage = static function (object $error, array $catalog): string {
                $template = $catalog[$error->message_key] ?? $error->message;
                $parameters = [];
                foreach ((array) ($error->message_params ?? []) as $name => $value) {
                    $parameters[':'.$name] = (string) $value;
                }

                return strtr($template, $parameters);
            };

            $this->assertSame('validation.max', $field->code);
            $this->assertSame('platform-foundation::errors.max', $field->message_key);
            $this->assertSame(['max' => 3], (array) $field->message_params);
            $this->assertSame('Límite: 3.', $renderClientMessage($field, [$field->message_key => 'Límite: :max.']));
            $this->assertSame('Enter a value that stays within the maximum of 3.', $renderClientMessage($field, []));

            $app->setLocale('fr');
            $fr = json_decode($kernel->handle($request())->getContent(), flags: JSON_THROW_ON_ERROR);
            $this->assertSame('Limite 3.', $fr->errors->email[1]->message);
            $this->assertSame($en->errors->email[1]->message_key, $fr->errors->email[1]->message_key);
            $this->assertSame((array) $en->errors->email[1]->message_params, (array) $fr->errors->email[1]->message_params);
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }
}

final class ApprovedFixtureRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $fail('Internal fixture value: '.(string) $value);
    }
}
