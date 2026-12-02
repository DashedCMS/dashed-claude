<?php

use Dashed\DashedClaude\ClaudeProvider;

it('skips a leading thinking block and returns the answer text', function () {
    expect(ClaudeProvider::answerText([
        ['type' => 'thinking', 'thinking' => '', 'signature' => 'x'],
        ['type' => 'text', 'text' => '{"status": "ok"}'],
    ]))->toBe('{"status": "ok"}');
});

it('joins several text blocks', function () {
    expect(ClaudeProvider::answerText([
        ['type' => 'text', 'text' => 'a'],
        ['type' => 'text', 'text' => 'b'],
    ]))->toBe('ab');
});

it('returns null without text', function () {
    expect(ClaudeProvider::answerText([['type' => 'thinking', 'thinking' => '']]))->toBeNull()
        ->and(ClaudeProvider::answerText(null))->toBeNull();
});
