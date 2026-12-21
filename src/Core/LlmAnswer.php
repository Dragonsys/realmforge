<?php

declare(strict_types=1);

namespace RealmForge\Core;

/** What one call to the language model came back with (ComputerLlm::complete()): its text and tool calls, its usage and cost, or why it failed. */
final class LlmAnswer
{
    /**
     * @param list<mixed> $toolCalls
     * @param ?string $error why the call failed (already redacted), null when it did not
     */
    public function __construct(
        public readonly bool $ok,
        public readonly string $content = '',
        public readonly array $toolCalls = [],
        public readonly int $promptTokens = 0,
        public readonly int $completionTokens = 0,
        public readonly int $costMicro = 0,
        public readonly ?string $error = null,
    ) {}

    public static function failed(string $error, int $costMicro = 0): self
    {
        return new self(false, '', [], 0, 0, $costMicro, $error);
    }
}
