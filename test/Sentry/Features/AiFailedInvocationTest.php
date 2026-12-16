<?php

namespace Sentry\Laravel\Tests\Features;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\AiServiceProvider;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Promptable;
use Laravel\Ai\Tools\Request;
use Sentry\Laravel\Tests\TestCase;
use Sentry\SentrySdk;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\Transaction;

class AiFailedInvocationTest extends TestCase
{
    protected $defaultSetupConfig = ['sentry.tracing.http_client_requests' => false];

    protected function getPackageProviders($app): array
    {
        $providers = parent::getPackageProviders($app);
        if (class_exists(AiServiceProvider::class)) {
            $providers[] = AiServiceProvider::class;
        }

        return $providers;
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(AgentFailed::class)) {
            $this->markTestSkipped('Requires the SDK AgentFailed event.');
        }

        config(['ai.providers.fixture' => [
            'driver' => 'openai-compatible',
            'url' => 'https://model.test/v1',
            'key' => 'fixture-key',
        ]]);
        Http::preventStrayRequests();
    }

    public function testFailureClosesTheInvocationAndRestoresTheParentForTheNextRequest(): void
    {
        Http::fakeSequence()
            ->push($this->answer(), 200)
            ->push(['error' => ['message' => 'upstream failed']], 500)
            ->push($this->answer(), 200);

        $failure = null;
        $this->app['events']->listen(AgentFailed::class, function (AgentFailed $event) use (&$failure): void {
            $failure = $event;
        });
        $transaction = $this->startTransaction();
        $scope = SentrySdk::getIsolationScope();
        $agent = $this->agent();

        $agent->prompt('first', [], 'fixture', 'test-model');
        $this->assertSame($transaction, $scope->getSpan());

        try {
            $agent->prompt('second', [], 'fixture', 'test-model');
            $this->fail('Expected the upstream exception.');
        } catch (RequestException $exception) {
            $this->assertSame(500, $exception->response->status());
        }

        $this->assertSame($transaction, $scope->getSpan());
        $invocations = $this->spans($transaction, 'gen_ai.invoke_agent');
        $this->assertCount(2, $invocations);
        $this->assertEquals(SpanStatus::internalError(), $invocations[1]->getStatus());
        $this->assertNotNull($invocations[1]->getEndTimestamp());

        $this->assertInstanceOf(AgentFailed::class, $failure);
        $beforeRepeat = count($transaction->getSpanRecorder()->getSpans());
        $this->dispatchLaravelEvent($failure);
        $this->assertCount($beforeRepeat, $transaction->getSpanRecorder()->getSpans());
        $this->assertSame($transaction, $scope->getSpan());

        $agent->prompt('third', [], 'fixture', 'test-model');
        $this->assertSame($transaction, $scope->getSpan());
        $this->assertCount(3, $this->spans($transaction, 'gen_ai.chat'));
        foreach ($this->spans($transaction, 'gen_ai.invoke_agent') as $span) {
            $this->assertNotNull($span->getEndTimestamp());
            $this->assertEquals($transaction->getSpanId(), $span->getParentSpanId());
        }
        Http::assertSentCount(3);
    }

    public function testProviderFailureKeepsTheCompletedToolStep(): void
    {
        $this->checkFailedToolTurn(false, true);
    }

    public function testStreamFailureKeepsTheCompletedToolStep(): void
    {
        $this->checkFailedToolTurn(true, true);
    }

    public function testProviderFailureRespectsDisabledContentCollection(): void
    {
        $this->checkFailedToolTurn(false, false);
    }

    private function checkFailedToolTurn(bool $stream, bool $record): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => ['gen_ai' => ['inputs' => $record, 'outputs' => $record]],
            'sentry.tracing.http_client_requests' => false,
        ]);
        config(['ai.providers.openrouter.key' => 'fixture-key']);
        Http::preventStrayRequests();

        $first = [
            'model' => 'test-model',
            'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 5],
            'choices' => [[
                'finish_reason' => 'tool_calls',
                ($stream ? 'delta' : 'message') => [
                    'role' => 'assistant',
                    'tool_calls' => [[
                        'index' => 0,
                        'id' => 'call_1',
                        'type' => 'function',
                        'function' => ['name' => 'OrderStatus', 'arguments' => '{}'],
                    ]],
                ],
            ]],
        ];
        Http::fakeSequence()
            ->push($stream ? 'data: ' . json_encode($first) . "\n\ndata: [DONE]\n\n" : $first)
            ->push(['error' => ['code' => 400, 'message' => 'Invalid request']], 400);

        $transaction = $this->startTransaction();
        $tool = new class implements Tool {
            public function name(): string
            {
                return 'OrderStatus';
            }

            public function description(): string
            {
                return 'Look up the current order.';
            }

            public function schema(JsonSchema $schema): array
            {
                return [];
            }

            public function handle(Request $request): string
            {
                return 'shipped';
            }
        };
        $agent = \Laravel\Ai\agent('', [], [$tool]);
        $prompt = 'Where is order 1029?';
        try {
            if ($stream) {
                iterator_to_array($agent->stream($prompt, [], 'openrouter', 'test-model'));
            } else {
                $agent->prompt($prompt, [], 'openrouter', 'test-model');
            }
            $this->fail('Expected the second request to fail.');
        } catch (RequestException $exception) {
            $this->assertSame(400, $exception->response->status());
        }

        $chats = $this->spans($transaction, 'gen_ai.chat');
        $this->assertCount(2, $chats);
        $this->assertSame(20, $chats[0]->getData()['gen_ai.usage.input_tokens'] ?? null);
        $this->assertSame(5, $chats[0]->getData()['gen_ai.usage.output_tokens'] ?? null);
        if (!$record) {
            foreach ($chats as $chat) {
                $this->assertArrayNotHasKey('gen_ai.input.messages', $chat->getData());
                $this->assertArrayNotHasKey('gen_ai.output.messages', $chat->getData());
            }
            return;
        }
        $this->assertStringContainsString($prompt, $chats[0]->getData()['gen_ai.input.messages'] ?? '');
        $this->assertStringContainsString('OrderStatus', $chats[0]->getData()['gen_ai.output.messages'] ?? '');
        $nextInput = json_decode($chats[1]->getData()['gen_ai.input.messages'] ?? '[]', true);
        $this->assertSame('assistant', $nextInput[0]['role'] ?? null);
        $this->assertSame('OrderStatus', $nextInput[0]['parts'][0]['name'] ?? null);
        $this->assertSame('shipped', $nextInput[1]['parts'][0]['content'] ?? null);
    }

    private function agent(): Agent
    {
        return new class implements Agent {
            use Promptable;

            public function instructions(): string
            {
                return '';
            }

            public function maxSteps(): int
            {
                return 1;
            }
        };
    }

    private function answer(): array
    {
        return ['model' => 'test-model', 'choices' => [[
            'message' => ['role' => 'assistant', 'content' => 'ok'],
            'finish_reason' => 'stop',
        ]], 'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 5]];
    }

    private function spans(Transaction $transaction, string $operation): array
    {
        return array_values(array_filter($transaction->getSpanRecorder()->getSpans(), function (Span $span) use ($operation): bool {
            return $span->getOp() === $operation;
        }));
    }
}
