<?php

namespace Tknoweb\AiSqlAssistantBundle\Contract;

use Tknoweb\AiSqlAssistantBundle\Tool\ToolResult;

/**
 * A tool of the application the model may call besides its queries, e.g. a computation the database cannot do by a query (a planning proposal...). Every service implementing it is offered
 * to the model, sorted by name. Like a query, its result is displayed to the user and never sent to the model, which only learns what ToolResult::$modelMessage tells it: the tool must keep
 * any stored value out of that message. The result is never stored either: the page runs the tool again, with the same input, each time it displays it.
 */
interface AssistantToolInterface
{
    /**
     * Name the model calls the tool by, in snake case, different from the tools of the bundle (ask_user, run_query, describe_tables...).
     */
    public function getName(): string;

    /**
     * What the tool does and when to call it, for the model, in English like the rest of the prompt. It must stay identical from one request to the next, since the tool definitions are cached
     * with the system prompt.
     */
    public function getDescription(): string;

    /**
     * JSON schema of the input, in strict mode: every property required (a nullable one for an optional value) and no other property allowed.
     */
    public function getInputSchema(): array;

    /**
     * Label of the step shown to the user while the tool runs, in the language of the user, e.g. "Cherche des propositions de planning…".
     */
    public function getProgressLabel(): string;

    /**
     * Run the tool on the input the model gave, already checked against the schema by the API in strict mode, for the current user: a tool the user may not use answers
     * ToolResult::error() rather than throwing. An InvalidArgumentException is taken as such an error, its message going back to the model: it must hold no stored value either.
     * The input may come again from a conversation stored long ago, when the page displays its result once more.
     */
    public function run(array $input): ToolResult;
}
