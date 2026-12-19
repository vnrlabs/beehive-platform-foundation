<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use VnrLabs\Beehive\PlatformContracts\CorrelationId;
use VnrLabs\Beehive\PlatformContracts\DescribesFailure;
use VnrLabs\Beehive\PlatformContracts\FailureInformation;
use VnrLabs\Beehive\PlatformContracts\RequestId;
use VnrLabs\Beehive\PlatformFoundation\Context\RequestIdScope;
use VnrLabs\Beehive\PlatformFoundation\Exceptions\ExceptionProblemMapper;
use VnrLabs\Beehive\PlatformFoundation\Exceptions\ProblemMappingRegistry;

final class ExceptionProblemMapperTest extends TestCase
{
    public function test_independent_domain_contributions_and_framework_fallback_share_one_mapper(): void
    {
        $app = Application::configure(getcwd())->create();
        try {
            $app->make(Kernel::class)->bootstrap();
            $app['config']->set('platform-foundation.exception_mappings', [
                [TaskLimitFixture::class, 409, 'tasks.limit', 'tasks::errors.limit', ['max']],
            ]);
            $registry = $app->make(ProblemMappingRegistry::class);
            $registry->register(NoteConflictFixture::class, 409, 'notes.conflict', 'notes::errors.conflict');
            $app['translator']->addLines(['errors.limit' => 'Maximum :max.'], 'en', 'tasks');
            $app['translator']->addLines(['errors.limit' => 'Limite :max.'], 'fr', 'tasks');
            $app['translator']->addLines(['errors.conflict' => 'Note conflicts.'], 'en', 'notes');
            $mapper = $app->make(ExceptionProblemMapper::class);
            $request = Request::create('/api/tasks?secret=credentials');

            $app->make(RequestIdScope::class)->run(new RequestId('A1'), new CorrelationId('C1'), function () use ($app, $mapper, $request): void {
                $task = new TaskLimitFixture('unsafe SQL');
                $app->setLocale('en');
                $en = $mapper->map($task, $request)->jsonSerialize();
                $app->setLocale('fr');
                $fr = $mapper->map($task, $request)->jsonSerialize();
                $this->assertSame('Maximum 12.', $en['title']);
                $this->assertSame(array_replace($en, ['title' => 'Limite 12.']), $fr);
                $this->assertSame(['max' => 12], $en['title_params']);
                $this->assertSame(['A1', 'C1', '/api/tasks'], [$en['request_id'], $en['correlation_id'], $en['instance']]);
                $this->assertSame('notes.conflict', $mapper->map(new NoteConflictFixture, $request)->code);
                $this->assertSame('access.denied', $mapper->map(new AccessDeniedHttpException, $request)->code);
                $unknown = $mapper->map(new RuntimeException('unsafe SQL credentials'), $request);
                $this->assertSame(500, $unknown->status);
                $this->assertStringNotContainsString('unsafe SQL', json_encode($unknown, JSON_THROW_ON_ERROR));
                $this->assertArrayNotHasKey('detail', $unknown->jsonSerialize());
            });

            $this->expectExceptionMessage('platform-foundation::errors.duplicate_problem_mapping');
            $registry->register(TaskLimitFixture::class, 409, 'tasks.limit', 'tasks::errors.limit');
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }
}

final class TaskLimitFixture extends RuntimeException implements DescribesFailure
{
    public function failureInformation(): FailureInformation
    {
        return new FailureInformation('tasks.limit', 'tasks::errors.limit', ['max' => 12, 'secret' => 'credentials']);
    }
}

final class NoteConflictFixture extends RuntimeException implements DescribesFailure
{
    public function failureInformation(): FailureInformation
    {
        return new FailureInformation('notes.conflict', 'notes::errors.conflict');
    }
}
