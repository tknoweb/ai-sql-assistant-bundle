<?php

namespace Tknoweb\AiSqlAssistantBundle\Tool;

/**
 * Result of a tool of the application (AssistantToolInterface): either a table displayed to the user like the result of a query, or an error the model reads to explain the problem or call
 * the tool again. The model never sees the table: it reads $modelMessage only, which must hold no stored value.
 */
final class ToolResult
{
    private function __construct(
        public readonly ?string $title,
        // Sentence stating exactly what the table lists, shown above it, in the language of the user
        public readonly ?string $interpretation,
        // Column names in snake case, turned into the headers like the aliases of a query
        public readonly array $columns,
        // Rows keyed by column name
        public readonly array $rows,
        // What the model learns: null for the default message of the bundle (the result is displayed, or nothing was found)
        public readonly ?string $modelMessage,
        public readonly bool $isError,
    ) {
    }

    /**
     * A table displayed to the user. $modelMessage replaces the default message the model reads, e.g. to ask it to have the user choose among several rows matching a name.
     */
    public static function table(string $title, string $interpretation, array $columns, array $rows, ?string $modelMessage = null): self
    {
        return new self($title, $interpretation, array_values($columns), array_values($rows), $modelMessage, false);
    }

    /**
     * Nothing displayed: the model reads $message, in English, and explains the problem to the user or calls the tool again.
     */
    public static function error(string $message): self
    {
        return new self(null, null, [], [], $message, true);
    }
}
