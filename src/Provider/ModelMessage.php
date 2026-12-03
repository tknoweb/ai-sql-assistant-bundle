<?php

namespace Tknoweb\AiSqlAssistantBundle\Provider;

/**
 * Answer of a model, read the same way whatever its provider: its texts, the tool it calls if any, why it stopped and the tokens it used. The raw message is what the provider stores in the
 * history and sends back on the next calls.
 */
final class ModelMessage
{
    // The model calls a tool and waits for its result
    public const STOP_TOOL_USE = 'tool_use';
    public const STOP_END = 'end';
    public const STOP_REFUSAL = 'refusal';
    public const STOP_MAX_TOKENS = 'max_tokens';
    // The API paused a long turn of its own tools (a web search): the message is sent back as it is for the model to go on
    public const STOP_PAUSE = 'pause';

    public function __construct(
        public readonly array $raw,
        // Model that actually answered, a fallback one possibly
        public readonly string $model,
        public readonly array $texts,
        public readonly ?ToolCall $toolCall,
        public readonly string $stopReason,
        // Input tokens billed at the full price, the cached ones being counted apart
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
        public readonly int $cacheCreationInputTokens = 0,
        public readonly int $cacheReadInputTokens = 0,
        // Web pages each text cites, by index of $texts: lists of ["url", "title"], each page once
        public readonly array $sources = [],
        // Searches the API ran on the web for this message, billed apart from the tokens
        public readonly int $webSearchRequests = 0,
    ) {
    }
}
