<?php

use Tests\TestCase;
use Illuminate\Support\Facades\Http;
use Dashed\DashedClaude\ClaudeProvider;

uses(TestCase::class);

/**
 * Overrides only the DB-backed credential lookup so the payload-building
 * logic (the feature under test) runs for real without a migrated database.
 */
class CachingTestProvider extends ClaudeProvider
{
    public array $tracked = [];

    protected function apiKey(): ?string
    {
        return 'test-key';
    }

    protected function trackUsage(int $inputTokens, int $outputTokens, int $cacheReadTokens = 0, int $cacheWriteTokens = 0): void
    {
        $this->tracked[] = [$inputTokens, $outputTokens, $cacheReadTokens, $cacheWriteTokens];
    }
}

beforeEach(function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => 'ok']],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
        ], 200),
    ]);
});

it('adds cache_control to the system prompt and last tool when cache is enabled', function () {
    $provider = new CachingTestProvider();

    $provider->messages(
        [['role' => 'user', 'content' => 'Hallo']],
        [
            'system' => str_repeat('Je bent een behulpzame assistent. ', 5),
            'tools' => [
                ['name' => 'a', 'description' => 'tool a', 'input_schema' => ['type' => 'object']],
                ['name' => 'b', 'description' => 'tool b', 'input_schema' => ['type' => 'object']],
            ],
            'cache' => true,
        ]
    );

    Http::assertSent(function ($request) {
        $body = $request->data();

        // system is converted to a content-block array with cache_control on the last block
        expect($body['system'])->toBeArray();
        $lastSystem = end($body['system']);
        expect($lastSystem['type'])->toBe('text');
        expect($lastSystem['cache_control'])->toBe(['type' => 'ephemeral']);

        // cache_control sits on the last tool, not the first
        expect($body['tools'][0])->not->toHaveKey('cache_control');
        expect(end($body['tools'])['cache_control'])->toBe(['type' => 'ephemeral']);

        return true;
    });
});

it('leaves the payload untouched when cache is not enabled', function () {
    $provider = new CachingTestProvider();

    $provider->messages(
        [['role' => 'user', 'content' => 'Hallo']],
        [
            'system' => 'Je bent een behulpzame assistent.',
            'tools' => [
                ['name' => 'a', 'description' => 'tool a', 'input_schema' => ['type' => 'object']],
            ],
        ]
    );

    Http::assertSent(function ($request) {
        $body = $request->data();

        expect($body['system'])->toBe('Je bent een behulpzame assistent.');
        expect($body['tools'][0])->not->toHaveKey('cache_control');
        expect($body)->not->toHaveKey('cache_control');

        return true;
    });
});

it('caches the system prompt in streamMessages when cache is enabled', function () {
    $provider = new CachingTestProvider();

    try {
        $provider->streamMessages(
            [['role' => 'user', 'content' => 'Hallo']],
            [
                'system' => str_repeat('Je bent een behulpzame assistent. ', 5),
                'cache' => true,
            ],
            fn () => null
        );
    } catch (\Throwable $e) {
        // The faked response has no streamable PSR body; we only assert the request payload.
    }

    Http::assertSent(function ($request) {
        $body = $request->data();

        expect($body['system'])->toBeArray();
        expect(end($body['system'])['cache_control'])->toBe(['type' => 'ephemeral']);

        return true;
    });
});

it('enables automatic caching for the conversation tail when cache is enabled', function () {
    $provider = new CachingTestProvider();

    $provider->messages(
        [['role' => 'user', 'content' => 'Hallo']],
        ['system' => 'Je bent een behulpzame assistent.', 'cache' => true]
    );

    Http::assertSent(function ($request) {
        expect($request->data()['cache_control'])->toBe(['type' => 'ephemeral']);

        return true;
    });
});

it('uses the one hour ttl on every breakpoint when cache is 1h', function () {
    $provider = new CachingTestProvider();

    $provider->messages(
        [['role' => 'user', 'content' => 'Hallo']],
        [
            'system' => 'Je bent een behulpzame assistent.',
            'tools' => [
                ['name' => 'a', 'description' => 'tool a', 'input_schema' => ['type' => 'object']],
            ],
            'cache' => '1h',
        ]
    );

    Http::assertSent(function ($request) {
        $body = $request->data();
        $oneHour = ['type' => 'ephemeral', 'ttl' => '1h'];

        expect($body['cache_control'])->toBe($oneHour);
        expect($body['system'][0]['cache_control'])->toBe($oneHour);
        expect($body['tools'][0]['cache_control'])->toBe($oneHour);

        return true;
    });
});

it('tracks cache reads and writes for messages', function () {
    // The stub from beforeEach would win otherwise: the first registered fake matches.
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => 'ok']],
            'stop_reason' => 'end_turn',
            'usage' => [
                'input_tokens' => 10,
                'output_tokens' => 2,
                'cache_read_input_tokens' => 3000,
                'cache_creation_input_tokens' => 150,
            ],
        ], 200),
    ]);

    $provider = new CachingTestProvider();
    $provider->messages([['role' => 'user', 'content' => 'Hallo']], ['cache' => true]);

    expect($provider->tracked)->toBe([[10, 2, 3000, 150]]);
});

it('returns and tracks cache reads and writes for streamMessages', function () {
    $sse = implode("\n\n", [
        'event: message_start' . "\n" . 'data: ' . json_encode(['type' => 'message_start', 'message' => ['usage' => [
            'input_tokens' => 10,
            'cache_read_input_tokens' => 3000,
            'cache_creation_input_tokens' => 150,
        ]]]),
        'event: content_block_delta' . "\n" . 'data: ' . json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'ok']]),
        'event: message_delta' . "\n" . 'data: ' . json_encode(['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 2]]),
    ]) . "\n\n";

    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['api.anthropic.com/*' => Http::response($sse, 200)]);

    $provider = new CachingTestProvider();
    $result = $provider->streamMessages([['role' => 'user', 'content' => 'Hallo']], ['cache' => true], fn () => null);

    expect($result['usage'])->toBe([
        'input_tokens' => 10,
        'output_tokens' => 2,
        'cache_read_input_tokens' => 3000,
        'cache_creation_input_tokens' => 150,
    ]);
    expect($provider->tracked)->toBe([[10, 2, 3000, 150]]);
});

it('puts the tone of voice brief in a cached system block and keeps the message bare for text()', function () {
    $provider = new CachingTestProvider();
    $brief = rtrim(str_repeat('Schrijf warm en direct, zonder jargon. ', 40));

    $provider->text('Genereer een meta-titel.', [
        'tone_of_voice' => $brief,
        'system' => 'Antwoord in het Frans.',
        'cache' => true,
    ]);

    Http::assertSent(function ($request) use ($brief) {
        $body = $request->data();

        // Stable part first (brand rules + brief), with the breakpoint on it.
        expect($body['system'])->toBeArray()->toHaveCount(2);
        expect($body['system'][0]['text'])->toContain('## Globale regels')->toContain($brief);
        expect($body['system'][0]['cache_control'])->toBe(['type' => 'ephemeral']);

        // Caller's task-specific system prompt after the breakpoint.
        expect($body['system'][1]['text'])->toBe('Antwoord in het Frans.');
        expect($body['system'][1])->not->toHaveKey('cache_control');

        // The message itself is untouched and carries no breakpoint.
        expect($body['messages'])->toBe([['role' => 'user', 'content' => 'Genereer een meta-titel.']]);
        expect($body)->not->toHaveKey('cache_control');

        return true;
    });
});

it('sends the brief inside the plain system string when cache is off', function () {
    $provider = new CachingTestProvider();

    $provider->text('Genereer een meta-titel.', ['tone_of_voice' => 'Warm en direct.', 'system' => 'Taak.']);

    Http::assertSent(function ($request) {
        $body = $request->data();

        expect($body['system'])->toBeString()
            ->toContain('## Globale regels')
            ->toContain('Warm en direct.')
            ->toContain('Taak.');
        expect($body['messages'][0]['content'])->toBe('Genereer een meta-titel.');

        return true;
    });
});

it('does not add a cache breakpoint when there is no stable system part', function () {
    $provider = new CachingTestProvider();

    $provider->text('Hallo', ['disable_brand_rules' => true, 'system' => 'Taak.', 'cache' => true]);

    Http::assertSent(function ($request) {
        $body = $request->data();

        expect($body['system'])->toBe([['type' => 'text', 'text' => 'Taak.']]);
        expect($body)->not->toHaveKey('cache_control');

        return true;
    });
});

it('caches the stable system block for vision() too', function () {
    $provider = new CachingTestProvider();

    $provider->vision('Wat staat er op de foto?', base64_encode('x'), 'image/png', ['tone_of_voice' => 'Warm.', 'cache' => true]);

    Http::assertSent(function ($request) {
        $body = $request->data();

        expect($body['system'][0]['cache_control'])->toBe(['type' => 'ephemeral']);
        expect($body['system'][0]['text'])->toContain('Warm.');

        return true;
    });
});

it('tracks cache reads and writes for text()', function () {
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => 'ok']],
            'stop_reason' => 'end_turn',
            'usage' => [
                'input_tokens' => 10,
                'output_tokens' => 2,
                'cache_read_input_tokens' => 2800,
                'cache_creation_input_tokens' => 0,
            ],
        ], 200),
    ]);

    $provider = new CachingTestProvider();
    $provider->text('Hallo', ['tone_of_voice' => 'Warm.', 'cache' => true]);

    expect($provider->tracked)->toBe([[10, 2, 2800, 0]]);
});

it('sends effort as output_config and reads the text after a thinking block in vision', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'x'], ['type' => 'text', 'text' => '{"status":"ok"}']],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
        ], 200),
    ]);

    $antwoord = (new CachingTestProvider())->vision('Kijk', base64_encode('x'), 'image/jpeg', ['effort' => 'low']);

    expect($antwoord)->toBe('{"status":"ok"}');
    Http::assertSent(fn ($request) => $request->data()['output_config'] === ['effort' => 'low']);
});
