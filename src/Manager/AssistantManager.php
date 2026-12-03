<?php

namespace Tknoweb\AiSqlAssistantBundle\Manager;

use Doctrine\DBAL\Exception as DBALException;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Tknoweb\AiSqlAssistantBundle\Contract\AssistantToolInterface;
use Tknoweb\AiSqlAssistantBundle\Contract\ModelProviderInterface;
use Tknoweb\AiSqlAssistantBundle\Contract\ReferentialProviderInterface;
use Tknoweb\AiSqlAssistantBundle\Provider\ModelMessage;
use Tknoweb\AiSqlAssistantBundle\Provider\ToolCall;
use Tknoweb\AiSqlAssistantBundle\TknowebAiSqlAssistantBundle;

/**
 * Conversation loop of the assistant, on the model API of the provider of each model (see the "providers" configuration of the bundle). The loop is written by hand rather than with a tool
 * runner, because the ask_user tool pauses the conversation until the user answers, which happens in another HTTP request.
 * The model never sees any data: the result of run_query, like the one of a tool of the application (AssistantToolInterface), is displayed to the user by the application, and only a SQL
 * error message goes back to the model, plus the fact that a result is empty when the application allows it ("report_empty_results"). The public referentials and the listable values of the
 * application, when it offers some, are the only data it can read, the table descriptions and the catalog of the document fields holding names and labels only. The pages a web search of the
 * API returns, when a provider offers one, are public pages.
 */
class AssistantManager
{
    public const TOOL_ASK_USER = 'ask_user';
    public const TOOL_RUN_QUERY = 'run_query';
    public const TOOL_SEARCH_PUBLIC_REFERENTIAL = 'search_public_referential';
    public const TOOL_DESCRIBE_TABLES = 'describe_tables';
    public const TOOL_SEARCH_DOCUMENT_FIELDS = 'search_document_fields';
    public const TOOL_LIST_VALUES = 'list_values';

    // Message of the user, or answer to a question of the model, only found in the timeline of a stored conversation: during a turn the caller already knows what the user typed
    public const EVENT_USER_MESSAGE = 'userMessage';
    public const EVENT_TEXT = 'text';
    public const EVENT_QUESTION = 'question';
    public const EVENT_QUERY = 'query';
    public const EVENT_REFUSAL = 'refusal';
    public const EVENT_INTERRUPTED = 'interrupted';

    // Steps of a turn reported while it runs, for the display only: the model thinking, correcting its failed query, or waiting for one of its tools
    public const STEP_THINKING = 'thinking';
    public const STEP_CORRECTING_QUERY = 'correctingQuery';
    public const STEP_DESCRIBING_TABLES = 'describingTables';
    public const STEP_SEARCHING_REFERENTIAL = 'searchingReferential';
    public const STEP_SEARCHING_DOCUMENT_FIELDS = 'searchingDocumentFields';
    public const STEP_LISTING_VALUES = 'listingValues';
    public const STEP_RUNNING_QUERY = 'runningQuery';
    public const STEP_RUNNING_TOOL = 'runningTool';

    // Formats a query result can be shown in. The model picks the first one from the request, the user can then switch to any other one available for that result.
    public const OUTPUT_TEXT = 'text';
    public const OUTPUT_TABLE = 'table';
    public const OUTPUT_CHART = 'chart';
    public const OUTPUT_EXCEL = 'excel';
    public const OUTPUTS = [self::OUTPUT_TEXT, self::OUTPUT_TABLE, self::OUTPUT_CHART, self::OUTPUT_EXCEL];

    public const CHART_TYPES = ['bar', 'line', 'pie'];

    // Placeholder of the answer template, which the application fills with the single value of the result since the model never sees it
    public const ANSWER_VALUE_PLACEHOLDER = '{value}';

    // Rows of a query result kept for the display, the Excel export being meant to run the query again without this limit
    public const MAX_DISPLAYED_ROWS = 100;

    // Questions the model may ask for a single request, the user answers not counting as new requests
    public const MAX_QUESTIONS_PER_REQUEST = 10;

    private const MAX_TOKENS = 16000;
    // Safety net against a model looping on its tools: beyond it, the turn stops and the user is told so. A turn may take a few table descriptions and field searches before its query.
    private const MAX_MODEL_CALLS_PER_TURN = 12;
    private const MAX_DESCRIBED_TABLES = 10;
    // Names searched in a public referential by a single call, so that a list of names (the countries of a continent...) takes one call rather than one each
    private const MAX_REFERENTIAL_SEARCHES = 20;

    private const QUERY_SUCCESS_RESULT = 'The query ran successfully. Its result is displayed to the user, you cannot see it.';
    private const EMPTY_QUERY_RESULT = 'The query ran successfully but returned no row, which is all you learn of its result. When an empty result is unexpected, check the exact values its filters compare (a name, a code, a spelling) with your tools, then run it again corrected; otherwise tell the user that nothing matches.';
    private const INTERRUPTED_TOOL_RESULT = 'This tool call was not run, the turn was interrupted before it.';
    private const QUESTION_LIMIT_TOOL_RESULT = 'The question limit of this request is reached, this question was not asked: apply the default rules of the dictionary to the notions left, state them in the interpretation, and run the query.';
    private const MISSING_DESCRIPTION_TOOL_RESULT = 'The query was not run: it needs a title, and an interpretation of at least one full sentence, in the language of the user, stating exactly what it counts or lists: period, scope and every rule applied. Call run_query again with them.';
    private const TOOL_SUCCESS_RESULT = 'The tool ran successfully. Its result is displayed to the user, you cannot see it.';
    private const EMPTY_TOOL_RESULT = 'The tool ran successfully but found nothing, which is all you learn of its result: tell the user so, and offer to search with other criteria.';
    private const UNAVAILABLE_TOOL_RESULT = 'This tool is not available anymore.';

    // Shortest interpretation taken for the sentence the user reads to check what a query counts: anything shorter is a placeholder ("test"...), not a statement of its period, scope and rules
    private const MIN_INTERPRETATION_LENGTH = 30;

    // Name a tool of the application may take: snake case, as the APIs expect
    private const TOOL_NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    // Tools of the application, by name, sorted by name so that their definitions stay identical from one request to the next
    private readonly array $applicationTools;

    /**
     * $applicationTools are the services implementing AssistantToolInterface. $clock gives the date of each request, which the model reads at its beginning.
     */
    public function __construct(
        #[Autowire(service: 'tknoweb_ai_sql_assistant.provider_locator')]
        private readonly ContainerInterface $providers,
        private readonly PromptManager $promptManager,
        private readonly QueryManager $queryManager,
        private readonly SchemaManager $schemaManager,
        private readonly JsonCatalogManager $catalogManager,
        private readonly ValueListManager $valueListManager,
        #[Autowire('%tknoweb_ai_sql_assistant.models%')]
        private readonly array $models,
        #[Autowire('%tknoweb_ai_sql_assistant.model_prices%')]
        private readonly array $modelPrices,
        #[Autowire('%tknoweb_ai_sql_assistant.default_model%')]
        private readonly string $defaultModelKey,
        private readonly ?ReferentialProviderInterface $referentialProvider = null,
        #[Autowire('%tknoweb_ai_sql_assistant.report_empty_results%')]
        private readonly bool $reportEmptyResults = false,
        #[AutowireIterator(TknowebAiSqlAssistantBundle::TOOL_TAG)]
        iterable $applicationTools = [],
        private readonly ?ClockInterface $clock = null,
    ) {
        $bundleToolNames = [self::TOOL_ASK_USER, self::TOOL_RUN_QUERY, self::TOOL_SEARCH_PUBLIC_REFERENTIAL, self::TOOL_DESCRIBE_TABLES, self::TOOL_SEARCH_DOCUMENT_FIELDS, self::TOOL_LIST_VALUES];
        $tools = [];
        foreach ($applicationTools as $tool) {
            if (!$tool instanceof AssistantToolInterface) {
                throw new \LogicException(sprintf('The tool "%s" of the assistant must implement %s.', get_debug_type($tool), AssistantToolInterface::class));
            }

            $name = $tool->getName();
            if (!preg_match(self::TOOL_NAME_PATTERN, $name) || in_array($name, $bundleToolNames, true) || isset($tools[$name])) {
                throw new \LogicException(sprintf('The tool "%s" of the assistant needs a snake case name of its own, different from the tools of the bundle and from the other tools.', $name));
            }
            $tools[$name] = $tool;
        }
        ksort($tools);
        $this->applicationTools = $tools;
    }

    /**
     * Key of the model new conversations run on, as set in the "default_model" configuration of the bundle.
     */
    public function getDefaultModelKey(): string
    {
        if (!isset($this->models[$this->defaultModelKey])) {
            throw new \LogicException(sprintf('The default model "%s" is missing from the "models" configuration of the assistant.', $this->defaultModelKey));
        }

        return $this->defaultModelKey;
    }

    /**
     * Keys of the models a conversation can run on, as set in the "models" configuration of the bundle.
     */
    public function getModelKeys(): array
    {
        return array_keys($this->models);
    }

    /**
     * Add the user input to the conversation, then let the model work until it needs the user again, either to answer one of its questions or to read its answer.
     * $history is the history returned by the previous call, empty for a new conversation, and must be stored as is in between. When it ends on a question of the model, $userInput is the
     * answer to that question. The model must stay the same for the whole conversation, since switching it would invalidate the prompt cache.
     * The returned array holds the updated history, the events of the turn in their order (texts, question, queries with their result) for the display, and the usage of the turn: the models
     * that answered, the tokens used and their cost in dollars. Each model message of the history records the provider that wrote it, which is the only one able to read it back.
     * $onProgress receives each step of the turn as it starts, before each call to the model and each tool, so that the user can follow a turn that takes a while: its STEP_* "type", plus
     * the "title" of a query or the "texts" (a single "text" for the document fields) searched.
     */
    public function continueConversation(array $history, string $modelKey, string $userInput, ?\Closure $onProgress = null): array
    {
        $model = $this->models[$modelKey] ?? throw new \InvalidArgumentException(sprintf('Unknown assistant model "%s".', $modelKey));
        $onProgress ??= static function (array $step): void {
        };

        $pendingQuestion = $this->getLastToolUse($history);
        $history[] = null !== $pendingQuestion && self::TOOL_ASK_USER === $pendingQuestion->name
            ? ['role' => 'user', 'content' => [$this->getToolResult($pendingQuestion->id, $userInput)]]
            // A new request keeps its date, which the model reads at its beginning (getModelHistory()) to understand "this month", "next week"...
            : ['role' => 'user', 'content' => $userInput, 'date' => $this->getToday()->format('Y-m-d')];

        $events = [];
        $usage = ['models' => [], 'inputTokens' => 0, 'outputTokens' => 0, 'cacheCreationInputTokens' => 0, 'cacheReadInputTokens' => 0, 'cost' => 0.0, 'webSearchRequests' => 0];

        $provider = $this->getProvider($model['provider']);
        $step = ['type' => self::STEP_THINKING];
        for ($callCount = 1;; ++$callCount) {
            $onProgress($step);
            $message = $provider->createMessage($model['id'], $this->promptManager->getSystemTexts(), $this->getModelHistory($history), $this->getToolDefinitions(), self::MAX_TOKENS);
            $history[] = ['role' => 'assistant', 'provider' => $model['provider'], 'message' => $message->raw];
            $this->addUsage($usage, $message, $model['id']);

            foreach ($this->getTextEvents($message) as $event) {
                $events[] = $event;
            }

            // A turn of the tools of the API itself (a web search) paused by the API goes on with the paused message sent back as it is
            if (ModelMessage::STOP_PAUSE === $message->stopReason) {
                if ($callCount >= self::MAX_MODEL_CALLS_PER_TURN) {
                    $events[] = ['type' => self::EVENT_INTERRUPTED];

                    break;
                }

                continue;
            }

            $toolUse = $message->toolCall;
            if (ModelMessage::STOP_TOOL_USE !== $message->stopReason || null === $toolUse) {
                if (ModelMessage::STOP_REFUSAL === $message->stopReason) {
                    $events[] = ['type' => self::EVENT_REFUSAL];
                } elseif (ModelMessage::STOP_MAX_TOKENS === $message->stopReason) {
                    $events[] = ['type' => self::EVENT_INTERRUPTED];
                }

                break;
            }

            // The question cap is enforced here rather than left to the model: beyond it, the question is refused and the model goes on with the default rules
            if (self::TOOL_ASK_USER === $toolUse->name && $this->getRequestQuestionCount($history) <= self::MAX_QUESTIONS_PER_REQUEST) {
                $events[] = $this->getQuestionEvent($toolUse);

                break;
            }

            if ($callCount >= self::MAX_MODEL_CALLS_PER_TURN) {
                $events[] = ['type' => self::EVENT_INTERRUPTED];

                break;
            }

            if (self::TOOL_ASK_USER === $toolUse->name) {
                [$toolResult, $event] = [$this->getToolResult($toolUse->id, self::QUESTION_LIMIT_TOOL_RESULT, true), null];
            } else {
                $onProgress($this->getToolStep($toolUse));
                [$toolResult, $event] = $this->runTool($toolUse);
            }
            if (null !== $event) {
                $events[] = $event;
            }

            $history[] = ['role' => 'user', 'content' => [$toolResult]];
            $step = ['type' => self::TOOL_RUN_QUERY === $toolUse->name && ($toolResult['isError'] ?? false) ? self::STEP_CORRECTING_QUERY : self::STEP_THINKING];
        }

        $this->closeUnansweredToolUse($history);

        return [
            'history' => $history,
            'events' => $events,
            'usage' => $usage,
        ];
    }

    /**
     * Questions the model asked since the last request of the user, the answers to them not being new requests. A question refused for exceeding the cap is counted as well.
     */
    public function getRequestQuestionCount(array $history): int
    {
        $questionCount = 0;
        foreach (array_reverse($history) as $entry) {
            if ('user' === $entry['role'] && is_string($entry['content'])) {
                break;
            }

            if ('assistant' === $entry['role'] && self::TOOL_ASK_USER === $this->readMessage($entry)->toolCall?->name) {
                ++$questionCount;
            }
        }

        return $questionCount;
    }

    /**
     * Whether the conversation stopped on a question of the model, the next user input being then the answer to it.
     */
    public function isWaitingForAnswer(array $history): bool
    {
        return self::TOOL_ASK_USER === $this->getLastToolUse($history)?->name;
    }

    /**
     * Events of a stored conversation, in their order, to display it again: messages of the user, texts and questions of the model, queries, refusals and interruptions.
     * The queries come without their result, which is never stored: runStoredQuery() runs one of them again from its "toolUseId".
     */
    public function getTimeline(array $history): array
    {
        $events = [];
        // Name of the tool of each call, to know what the tool results of the following user messages answer
        $toolNames = [];

        foreach ($history as $entry) {
            if ('assistant' === $entry['role']) {
                $message = $this->readMessage($entry);
                foreach ($this->getTextEvents($message) as $event) {
                    $events[] = $event;
                }

                $toolCall = $message->toolCall;
                if (null !== $toolCall) {
                    $toolNames[$toolCall->id] = $toolCall->name;
                    if (self::TOOL_ASK_USER === $toolCall->name) {
                        $events[] = $this->getQuestionEvent($toolCall);
                    } elseif (self::TOOL_RUN_QUERY === $toolCall->name) {
                        $events[] = [
                            'type' => self::EVENT_QUERY,
                            'toolUseId' => $toolCall->id,
                            'tool' => null,
                            'title' => $this->getDisplayText($toolCall->input['title'] ?? ''),
                            'interpretation' => $this->getDisplayText($toolCall->input['interpretation'] ?? ''),
                            'sql' => (string) ($toolCall->input['sql'] ?? ''),
                            'error' => null,
                        ];
                    } elseif (isset($this->applicationTools[$toolCall->name])) {
                        // The title and the interpretation of a tool come with its result, which the page computes again when it displays it
                        $events[] = [
                            'type' => self::EVENT_QUERY,
                            'toolUseId' => $toolCall->id,
                            'tool' => $toolCall->name,
                            'title' => null,
                            'interpretation' => null,
                            'sql' => null,
                            'error' => null,
                        ];
                    }
                }

                if (ModelMessage::STOP_REFUSAL === $message->stopReason) {
                    $events[] = ['type' => self::EVENT_REFUSAL];
                } elseif (ModelMessage::STOP_MAX_TOKENS === $message->stopReason && null === $toolCall) {
                    // A truncated call is followed by an interrupted tool result, which gives the interruption event below
                    $events[] = ['type' => self::EVENT_INTERRUPTED];
                }

                continue;
            }

            if (is_string($entry['content'])) {
                $events[] = ['type' => self::EVENT_USER_MESSAGE, 'text' => $entry['content']];

                continue;
            }

            foreach ($entry['content'] as $toolResult) {
                $toolName = $toolNames[$toolResult['toolUseID']] ?? null;
                if (self::INTERRUPTED_TOOL_RESULT === $toolResult['content']) {
                    // A call the turn stopped before running was never run nor shown, a query as well as a question
                    $events = $this->removeToolCallEvent($events, $toolResult['toolUseID']);
                    $events[] = ['type' => self::EVENT_INTERRUPTED];
                } elseif (self::QUESTION_LIMIT_TOOL_RESULT === $toolResult['content']) {
                    // A question refused for exceeding the cap was never shown to the user
                    $events = $this->removeToolCallEvent($events, $toolResult['toolUseID']);
                } elseif (self::MISSING_DESCRIPTION_TOOL_RESULT === $toolResult['content']) {
                    // A query sent back for its missing title or interpretation was never run nor shown to the user
                    $events = $this->removeToolCallEvent($events, $toolResult['toolUseID']);
                } elseif (self::TOOL_ASK_USER === $toolName) {
                    $events[] = ['type' => self::EVENT_USER_MESSAGE, 'text' => $toolResult['content']];
                } elseif ((self::TOOL_RUN_QUERY === $toolName || isset($this->applicationTools[$toolName])) && ($toolResult['isError'] ?? false)) {
                    $events = $this->setQueryEventError($events, $toolResult['toolUseID'], $toolResult['content']);
                }
            }
        }

        return $events;
    }

    /**
     * Plain transcript of a conversation, to read it in full: user messages, texts of the model, and every tool call with its result, the tool results never holding any database value.
     * Each turn is ["role" => user|assistant|tool_call|tool_result, "content" => string], a tool call carrying its tool "name" and its input as pretty printed JSON.
     */
    public function getTranscript(array $history): array
    {
        $transcript = [];
        foreach ($history as $entry) {
            if ('assistant' === $entry['role']) {
                $message = $this->readMessage($entry);
                foreach ($message->texts as $text) {
                    if ('' !== trim($text)) {
                        $transcript[] = ['role' => 'assistant', 'content' => $text];
                    }
                }
                if (null !== $message->toolCall) {
                    $transcript[] = ['role' => 'tool_call', 'name' => $message->toolCall->name, 'content' => json_encode($message->toolCall->input, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)];
                }

                continue;
            }

            if (is_string($entry['content'])) {
                $transcript[] = ['role' => 'user', 'content' => $entry['content']];

                continue;
            }

            foreach ($entry['content'] as $toolResult) {
                $transcript[] = ['role' => 'tool_result', 'content' => (string) $toolResult['content']];
            }
        }

        return $transcript;
    }

    /**
     * Number of calls of each tool in a conversation, by tool name.
     */
    public function getToolCallCounts(array $history): array
    {
        $toolCallCounts = [];
        foreach ($history as $entry) {
            if ('assistant' !== $entry['role']) {
                continue;
            }

            $toolCall = $this->readMessage($entry)->toolCall;
            if (null !== $toolCall) {
                $toolCallCounts[$toolCall->name] = ($toolCallCounts[$toolCall->name] ?? 0) + 1;
            }
        }

        return $toolCallCounts;
    }

    /**
     * Run again a query, or a tool of the application, of a stored conversation, from the "toolUseId" given by getTimeline(), and return its event with its result as during the turn that
     * ran it first. A tool the application does not offer anymore gives an event with an error.
     */
    public function runStoredQuery(array $history, string $toolUseId, int $maxRows = self::MAX_DISPLAYED_ROWS): array
    {
        foreach ($history as $entry) {
            if ('assistant' !== $entry['role']) {
                continue;
            }

            $toolCall = $this->readMessage($entry)->toolCall;
            if (null === $toolCall || $toolUseId !== $toolCall->id || in_array($toolCall->name, [self::TOOL_ASK_USER, self::TOOL_SEARCH_PUBLIC_REFERENTIAL, self::TOOL_DESCRIBE_TABLES, self::TOOL_SEARCH_DOCUMENT_FIELDS, self::TOOL_LIST_VALUES], true)) {
                continue;
            }

            if (self::TOOL_RUN_QUERY === $toolCall->name) {
                return $this->getQueryEvent($toolCall->input, $maxRows) + ['toolUseId' => $toolUseId];
            }

            $event = $this->getApplicationToolEvent($toolCall->name, $toolCall->input, $maxRows);
            unset($event['modelMessage']);

            return $event + ['toolUseId' => $toolUseId];
        }

        throw new \InvalidArgumentException(sprintf('The conversation holds no query "%s".', $toolUseId));
    }

    private function removeToolCallEvent(array $events, string $toolUseId): array
    {
        return array_values(array_filter($events, fn (array $event) => $toolUseId !== ($event['toolUseId'] ?? null)));
    }

    private function setQueryEventError(array $events, string $toolUseId, string $error): array
    {
        foreach ($events as $index => $event) {
            if (self::EVENT_QUERY === $event['type'] && $toolUseId === $event['toolUseId']) {
                $events[$index]['error'] = $error;
            }
        }

        return $events;
    }

    /**
     * The texts of a model message the user reads, each one with the web pages it cites.
     */
    private function getTextEvents(ModelMessage $message): array
    {
        $events = [];
        foreach ($message->texts as $index => $text) {
            if ('' !== trim($text)) {
                $events[] = ['type' => self::EVENT_TEXT, 'text' => $text, 'sources' => $message->sources[$index] ?? []];
            }
        }

        return $events;
    }

    /**
     * The history as the model reads it: each request of the user starts with its date, so that the model understands the relative periods ("this month", "last November"...) whatever
     * day the conversation goes on. The stored history keeps the request as the user typed it, and a request stored before the dates were recorded goes without one.
     */
    private function getModelHistory(array $history): array
    {
        return array_map(function (array $entry): array {
            if ('user' !== $entry['role'] || !is_string($entry['content'])) {
                return $entry;
            }

            $date = isset($entry['date']) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $entry['date']) : false;
            unset($entry['date']);
            if (false !== $date) {
                $entry['content'] = sprintf("[Date of this request: %s]\n\n%s", $date->format('l j F Y'), $entry['content']);
            }

            return $entry;
        }, $history);
    }

    private function getToday(): \DateTimeImmutable
    {
        return $this->clock?->now() ?? new \DateTimeImmutable();
    }

    private function getQuestionEvent(ToolCall $toolUse): array
    {
        return [
            'type' => self::EVENT_QUESTION,
            'toolUseId' => $toolUse->id,
            'question' => $this->getDisplayText($toolUse->input['question'] ?? ''),
            'options' => array_values(array_map(fn (mixed $option) => $this->getDisplayText($option), (array) ($toolUse->input['options'] ?? []))),
        ];
    }

    /**
     * A text of a tool argument as the user reads it. A model sometimes writes an accent of an argument as an escape sequence ("Année"), which is decoded, or garbles it into a
     * control character, which is removed, the character it stood for being unknown. The history keeps the argument as the model wrote it, since it is sent back as it is.
     */
    private function getDisplayText(mixed $text): string
    {
        $text = preg_replace_callback(
            '/\\\\u[0-9a-fA-F]{4}(?:\\\\u[0-9a-fA-F]{4})?/',
            // A pair of escapes may be the two halves of a character beyond the basic plane; a sequence that decodes to nothing valid stays as it was
            fn (array $matches) => json_decode('"'.$matches[0].'"') ?? $matches[0],
            (string) $text
        );

        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
    }

    private function getProvider(string $name): ModelProviderInterface
    {
        if (!$this->providers->has($name)) {
            throw new \LogicException(sprintf('The provider "%s" is missing from the "providers" configuration of the assistant.', $name));
        }

        return $this->providers->get($name);
    }

    /**
     * Neutral reading of a model message of the history, by the provider that wrote it. A message stored before the providers were recorded was written by the provider of the default model.
     */
    private function readMessage(array $entry): ModelMessage
    {
        return $this->getProvider($entry['provider'] ?? $this->models[$this->getDefaultModelKey()]['provider'])->readMessage($entry['message']);
    }

    /**
     * Tool call of the last message of the history, when that message is a model message: a pending question of the model, or a call the turn stopped before running.
     */
    private function getLastToolUse(array $history): ?ToolCall
    {
        $lastEntry = end($history);
        if (false === $lastEntry || 'assistant' !== $lastEntry['role']) {
            return null;
        }

        return $this->readMessage($lastEntry)->toolCall;
    }

    /**
     * Every tool call needs a result in the next message, otherwise the API refuses the conversation. A turn stopped before running a call (too many calls, truncated answer) therefore
     * gets an error result for it, so that the next user message can follow. A pending question is left as it is, the answer of the user being its result, unless its answer was truncated.
     */
    private function closeUnansweredToolUse(array &$history): void
    {
        $lastEntry = end($history);
        if (false === $lastEntry || 'assistant' !== $lastEntry['role']) {
            return;
        }

        $message = $this->readMessage($lastEntry);
        $toolUse = $message->toolCall;
        if (null !== $toolUse && (self::TOOL_ASK_USER !== $toolUse->name || ModelMessage::STOP_TOOL_USE !== $message->stopReason)) {
            $history[] = ['role' => 'user', 'content' => [$this->getToolResult($toolUse->id, self::INTERRUPTED_TOOL_RESULT, true)]];
        }
    }

    /**
     * Step of a turn a tool call stands for, with what the user may read of its input: the title of a query, or the texts searched. An unknown tool, refused at once, shows as thinking.
     */
    private function getToolStep(ToolCall $toolUse): array
    {
        return match ($toolUse->name) {
            self::TOOL_RUN_QUERY => ['type' => self::STEP_RUNNING_QUERY, 'title' => $this->getDisplayText($toolUse->input['title'] ?? '')],
            self::TOOL_SEARCH_PUBLIC_REFERENTIAL => ['type' => self::STEP_SEARCHING_REFERENTIAL, 'texts' => array_values(array_map(fn (mixed $text) => $this->getDisplayText($text), (array) ($toolUse->input['texts'] ?? [])))],
            self::TOOL_DESCRIBE_TABLES => ['type' => self::STEP_DESCRIBING_TABLES],
            self::TOOL_SEARCH_DOCUMENT_FIELDS => ['type' => self::STEP_SEARCHING_DOCUMENT_FIELDS, 'text' => $this->getDisplayText($toolUse->input['text'] ?? '')],
            self::TOOL_LIST_VALUES => ['type' => self::STEP_LISTING_VALUES],
            default => isset($this->applicationTools[$toolUse->name])
                ? ['type' => self::STEP_RUNNING_TOOL, 'title' => $this->applicationTools[$toolUse->name]->getProgressLabel()]
                : ['type' => self::STEP_THINKING],
        };
    }

    /**
     * Run a tool call of the model, other than ask_user, and return its result for the model along with the event to display, if any.
     */
    private function runTool(ToolCall $toolUse): array
    {
        return match ($toolUse->name) {
            self::TOOL_RUN_QUERY => $this->runQuery($toolUse->id, $toolUse->input),
            self::TOOL_SEARCH_PUBLIC_REFERENTIAL => null !== $this->referentialProvider
                ? $this->searchPublicReferential($this->referentialProvider, $toolUse->id, $toolUse->input)
                : [$this->getToolResult($toolUse->id, 'No public referential is available.', true), null],
            self::TOOL_DESCRIBE_TABLES => $this->describeTables($toolUse->id, $toolUse->input),
            self::TOOL_SEARCH_DOCUMENT_FIELDS => $this->searchDocumentFields($toolUse->id, $toolUse->input),
            self::TOOL_LIST_VALUES => $this->listValues($toolUse->id, $toolUse->input),
            default => isset($this->applicationTools[$toolUse->name])
                ? $this->runApplicationTool($toolUse)
                : [$this->getToolResult($toolUse->id, sprintf('Unknown tool "%s".', $toolUse->name), true), null],
        };
    }

    /**
     * Run a tool of the application: its table is displayed like a query result, the model only reading the message of the tool, or whether it found anything when the application allows
     * it, never a row.
     */
    private function runApplicationTool(ToolCall $toolUse): array
    {
        $event = $this->getApplicationToolEvent($toolUse->name, $toolUse->input, self::MAX_DISPLAYED_ROWS) + ['toolUseId' => $toolUse->id];
        if (null !== $event['error']) {
            return [$this->getToolResult($toolUse->id, $event['error'], true), $event];
        }

        $modelMessage = $event['modelMessage'] ?? null;
        unset($event['modelMessage']);
        if (null === $modelMessage) {
            $modelMessage = $this->reportEmptyResults && [] === $event['result']['rows'] ? self::EMPTY_TOOL_RESULT : self::TOOL_SUCCESS_RESULT;
        }

        return [$this->getToolResult($toolUse->id, $modelMessage), $event];
    }

    /**
     * Run a tool of the application from its input and describe it for the display like a query: its title, its interpretation and its table, at most $maxRows rows of it, or its error.
     */
    private function getApplicationToolEvent(string $name, array $input, int $maxRows): array
    {
        $event = [
            'type' => self::EVENT_QUERY,
            'tool' => $name,
            'input' => $input,
            'title' => null,
            'interpretation' => null,
            'sql' => null,
            'result' => null,
            'error' => null,
            'output' => self::OUTPUT_TABLE,
            'answer' => null,
            'chart' => null,
        ];

        $tool = $this->applicationTools[$name] ?? null;
        if (null === $tool) {
            return ['error' => self::UNAVAILABLE_TOOL_RESULT] + $event;
        }

        try {
            $toolResult = $tool->run($input);
        } catch (\InvalidArgumentException $exception) {
            return ['error' => $exception->getMessage()] + $event;
        }

        if ($toolResult->isError) {
            return ['error' => (string) $toolResult->modelMessage] + $event;
        }

        return [
            'title' => (string) $toolResult->title,
            'interpretation' => (string) $toolResult->interpretation,
            'result' => [
                'columns' => $toolResult->columns,
                'rows' => array_slice($toolResult->rows, 0, $maxRows),
                'truncated' => count($toolResult->rows) > $maxRows,
                'codedColumns' => [],
            ],
            'modelMessage' => $toolResult->modelMessage,
        ] + $event;
    }

    private function runQuery(string $toolUseId, array $input): array
    {
        // The interpretation is how the user checks what was counted: a query without a real one goes back to the model to be described, without being run nor shown
        $title = trim((string) ($input['title'] ?? ''));
        $interpretation = trim((string) ($input['interpretation'] ?? ''));
        if ('' === $title || mb_strlen($interpretation) < self::MIN_INTERPRETATION_LENGTH) {
            return [$this->getToolResult($toolUseId, self::MISSING_DESCRIPTION_TOOL_RESULT, true), null];
        }

        $event = $this->getQueryEvent($input, self::MAX_DISPLAYED_ROWS) + ['toolUseId' => $toolUseId];
        if (null !== $event['error']) {
            // Only the error message goes back to the model, QueryManager having reduced to its code any message of the database that could quote a stored value
            return [$this->getToolResult($toolUseId, 'The query failed: '.$event['error'], true), $event];
        }

        // Whether the result is empty is the only thing the model may learn of it, and only when the application allows it: never the number of rows, nor any value
        $isEmpty = $this->reportEmptyResults && [] === $event['result']['rows'];

        return [$this->getToolResult($toolUseId, $isEmpty ? self::EMPTY_QUERY_RESULT : self::QUERY_SUCCESS_RESULT), $event];
    }

    /**
     * Run a query from the input of its run_query call and describe it for the display: its rows or its error, the answer sentence, the chart and the format to show it in first.
     */
    private function getQueryEvent(array $input, int $maxRows): array
    {
        $event = [
            'type' => self::EVENT_QUERY,
            'tool' => null,
            'title' => $this->getDisplayText($input['title'] ?? ''),
            'interpretation' => $this->getDisplayText($input['interpretation'] ?? ''),
            'sql' => (string) ($input['sql'] ?? ''),
            'result' => null,
            'error' => null,
            'output' => null,
            'answer' => null,
            'chart' => null,
        ];

        try {
            $event['result'] = $this->queryManager->execute($event['sql'], $maxRows);
        } catch (\InvalidArgumentException|DBALException $exception) {
            $event['error'] = $exception->getMessage();

            return $event;
        }

        $event['answer'] = $this->getAnswer($input['answer_template'] ?? null, $event['result']);
        $event['chart'] = $this->getChart($input['chart'] ?? null, $event['result']);
        $event['output'] = $this->getOutput($input['output'] ?? null, $event['answer'], $event['chart']);

        return $event;
    }

    /**
     * Sentence answering the question, when the model gave a template for it and the result is a single value: the application fills the template, the model never knowing that value.
     */
    private function getAnswer(mixed $answerTemplate, array $result): ?string
    {
        if (!is_string($answerTemplate) || !str_contains($answerTemplate, self::ANSWER_VALUE_PLACEHOLDER) || 1 !== count($result['rows']) || 1 !== count($result['columns'])) {
            return null;
        }

        $value = reset($result['rows'][0]);
        if (null === $value || '' === (string) $value) {
            return null;
        }

        return str_replace(self::ANSWER_VALUE_PLACEHOLDER, (string) $value, $this->getDisplayText($answerTemplate));
    }

    /**
     * Chart described by the model, kept only when its columns are actually part of the result and each row has its own label, so that the display can rely on it: the labels a breakdown by
     * two categories repeats would draw bars nobody can tell apart. The model is never told that its chart was dropped, which would reveal something of the result.
     */
    private function getChart(mixed $chart, array $result): ?array
    {
        if (!is_array($chart) || !in_array($chart['type'] ?? null, self::CHART_TYPES, true)) {
            return null;
        }

        $labelColumn = (string) ($chart['label_column'] ?? '');
        $valueColumns = array_values(array_unique(array_map('strval', (array) ($chart['value_columns'] ?? []))));
        if (!in_array($labelColumn, $result['columns'], true) || [] === $valueColumns || [] !== array_diff($valueColumns, $result['columns'])) {
            return null;
        }

        $labels = array_map(fn (array $row) => (string) $row[$labelColumn], $result['rows']);
        if (count($labels) !== count(array_unique($labels))) {
            return null;
        }

        return ['type' => $chart['type'], 'labelColumn' => $labelColumn, 'valueColumns' => $valueColumns];
    }

    /**
     * Format to show the result in first: the one the model picked from the request, unless the result does not allow it (no single value for a text, no usable chart), the table otherwise.
     */
    private function getOutput(mixed $output, ?string $answer, ?array $chart): string
    {
        return match ($output) {
            self::OUTPUT_TEXT => null !== $answer ? self::OUTPUT_TEXT : self::OUTPUT_TABLE,
            self::OUTPUT_CHART => null !== $chart ? self::OUTPUT_CHART : self::OUTPUT_TABLE,
            self::OUTPUT_EXCEL => self::OUTPUT_EXCEL,
            default => self::OUTPUT_TABLE,
        };
    }

    /**
     * Search each name of the call on its own, a refused one only reporting its error: the call only fails when every search does.
     */
    private function searchPublicReferential(ReferentialProviderInterface $referentialProvider, string $toolUseId, array $input): array
    {
        $texts = array_values(array_unique(array_map('strval', (array) ($input['texts'] ?? []))));
        if ([] === $texts || count($texts) > self::MAX_REFERENTIAL_SEARCHES) {
            return [$this->getToolResult($toolUseId, sprintf('Give between 1 and %d names to search.', self::MAX_REFERENTIAL_SEARCHES), true), null];
        }

        $searches = [];
        $failureCount = 0;
        foreach ($texts as $text) {
            try {
                $searches[] = ['text' => $text, 'found' => $referentialProvider->search((string) ($input['referential'] ?? ''), $text)];
            } catch (\InvalidArgumentException $exception) {
                $searches[] = ['text' => $text, 'error' => $exception->getMessage()];
                ++$failureCount;
            }
        }

        return [$this->getToolResult($toolUseId, json_encode($searches, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), count($texts) === $failureCount), null];
    }

    private function describeTables(string $toolUseId, array $input): array
    {
        $tableNames = array_values(array_unique(array_map('strval', (array) ($input['tables'] ?? []))));
        if ([] === $tableNames || count($tableNames) > self::MAX_DESCRIBED_TABLES) {
            return [$this->getToolResult($toolUseId, sprintf('Give between 1 and %d table names.', self::MAX_DESCRIBED_TABLES), true), null];
        }

        return [$this->getToolResult($toolUseId, $this->schemaManager->describeTables($tableNames)), null];
    }

    private function searchDocumentFields(string $toolUseId, array $input): array
    {
        $filters = array_map(fn (mixed $filter) => is_string($filter) && '' !== trim($filter) ? trim($filter) : null, [$input['document_type'] ?? null, $input['template'] ?? null]);

        try {
            $result = $this->catalogManager->search((string) ($input['text'] ?? ''), ...$filters);
        } catch (\InvalidArgumentException $exception) {
            return [$this->getToolResult($toolUseId, $exception->getMessage(), true), null];
        }

        return [$this->getToolResult($toolUseId, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), null];
    }

    private function listValues(string $toolUseId, array $input): array
    {
        if ([] === $this->valueListManager->getSources()) {
            return [$this->getToolResult($toolUseId, 'No value can be listed.', true), null];
        }

        $text = is_string($input['text'] ?? null) && '' !== trim($input['text']) ? trim($input['text']) : null;

        try {
            $result = $this->valueListManager->listValues((string) ($input['source'] ?? ''), $text);
        } catch (\InvalidArgumentException $exception) {
            return [$this->getToolResult($toolUseId, $exception->getMessage(), true), null];
        }

        return [$this->getToolResult($toolUseId, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), null];
    }

    private function getToolResult(string $toolUseId, string $content, bool $isError = false): array
    {
        $toolResult = ['type' => 'tool_result', 'toolUseID' => $toolUseId, 'content' => $content];
        if ($isError) {
            $toolResult['isError'] = true;
        }

        return $toolResult;
    }

    /**
     * Add the tokens of a model message to the usage of the turn, and their cost, from the prices per million tokens of the "models" configuration.
     */
    private function addUsage(array &$usage, ModelMessage $message, string $requestedModel): void
    {
        $inputTokens = $message->inputTokens;
        $outputTokens = $message->outputTokens;
        $cacheCreationInputTokens = $message->cacheCreationInputTokens;
        $cacheReadInputTokens = $message->cacheReadInputTokens;

        // A fallback model may have answered, whose prices are only known when it is listed in the "models" configuration: the requested model prices are the closest estimate otherwise
        $prices = $this->modelPrices[$message->model] ?? $this->modelPrices[$requestedModel]
            ?? throw new \LogicException(sprintf('The prices of the model "%s" are missing from the "models" configuration of the assistant.', $requestedModel));

        // The models that actually answered, a fallback one included
        $answeringModel = '' !== $message->model ? $message->model : $requestedModel;
        if (!in_array($answeringModel, $usage['models'], true)) {
            $usage['models'][] = $answeringModel;
        }

        $usage['inputTokens'] += $inputTokens;
        $usage['outputTokens'] += $outputTokens;
        $usage['cacheCreationInputTokens'] += $cacheCreationInputTokens;
        $usage['cacheReadInputTokens'] += $cacheReadInputTokens;
        $usage['webSearchRequests'] += $message->webSearchRequests;
        $usage['cost'] += (
            $inputTokens * $prices['input']
            + $cacheCreationInputTokens * $prices['cacheWrite']
            + $cacheReadInputTokens * $prices['cacheRead']
            + $outputTokens * $prices['output']
        ) / 1000000
            // The web searches the API ran are billed per search, the pages they return being counted in the input tokens
            + $message->webSearchRequests * ($prices['webSearch'] ?? 0.0);
    }

    /**
     * Tool definitions, in a fixed order and content so that they stay in the prompt cache. Strict mode guarantees that the inputs match their schema.
     */
    private function getToolDefinitions(): array
    {
        $jsonValueTable = $this->schemaManager->getJsonValueViewName();
        $listableSources = $this->valueListManager->getSources();

        return [
            [
                'name' => self::TOOL_ASK_USER,
                'description' => 'Ask the user a question to clarify the request, when it involves a notion of the business dictionary that has no default rule, or when it is too broad. The conversation pauses until the user answers, by picking one of the options or by typing a free answer, and that answer comes back as the result of this tool. One question per call.',
                'strict' => true,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'question' => ['type' => 'string', 'description' => 'The question, in the language of the user, short and without any technical term.'],
                        'options' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Two to four short answers in the language of the user, the recommended one first; none for an open question whose answer the user types (a name, a number, a date).'],
                    ],
                    'required' => ['question', 'options'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => self::TOOL_RUN_QUERY,
                'description' => 'Run a single SELECT statement on the database, its curated views and its tables. The application displays its result to the user in the requested format, you never see it: the tool result only says whether the query ran, with the error message of the database when it failed'
                    .($this->reportEmptyResults ? ', and whether it returned no row.' : '.'),
                'strict' => true,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string', 'description' => 'Short title of the result, in the language of the user, shown above it.'],
                        'interpretation' => ['type' => 'string', 'description' => 'One sentence, in the language of the user, stating exactly what the query counts or lists: period, scope and every rule applied.'],
                        'sql' => ['type' => 'string', 'description' => 'The SELECT statement, in the SQL dialect given by the instructions, naming every selected column (no SELECT * nor t.*, COUNT(*) apart).'],
                        'output' => ['type' => 'string', 'enum' => self::OUTPUTS, 'description' => 'Format to show the result in first, from what the user asked for: text for a single figure, table for a list or a breakdown, chart when a chart is asked for, excel when a file is asked for.'],
                        'answer_template' => [
                            'anyOf' => [['type' => 'string'], ['type' => 'null']],
                            'description' => 'When the query returns a single value: a sentence in the language of the user answering the question, where '.self::ANSWER_VALUE_PLACEHOLDER.' stands for that value and no other figure appears. Null otherwise.',
                        ],
                        'chart' => [
                            'anyOf' => [
                                [
                                    'type' => 'object',
                                    'properties' => [
                                        'type' => ['type' => 'string', 'enum' => self::CHART_TYPES],
                                        'label_column' => ['type' => 'string', 'description' => 'Column of the result giving the label of each row, e.g. the year: a category, never a figure, different on each row.'],
                                        'value_columns' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Numeric columns of the result to draw, a single one for a pie chart.'],
                                    ],
                                    'required' => ['type', 'label_column', 'value_columns'],
                                    'additionalProperties' => false,
                                ],
                                ['type' => 'null'],
                            ],
                            'description' => 'How to draw the result, whenever it lends itself to a chart (a label column and numeric columns), even when another output is asked for, so that the user can switch to it. Null otherwise.',
                        ],
                    ],
                    'required' => ['title', 'interpretation', 'sql', 'output', 'answer_template', 'chart'],
                    'additionalProperties' => false,
                ],
            ],
            ...(null !== $this->referentialProvider ? [[
                'name' => self::TOOL_SEARCH_PUBLIC_REFERENTIAL,
                'description' => trim(sprintf(
                    'Search a public referential by name, to use the exact spelling of the database, or the id of a row, before filtering a query on it. Search every name you need at once, up to %d (all the countries of a list, for instance), rather than one call per name. %s',
                    self::MAX_REFERENTIAL_SEARCHES,
                    $this->referentialProvider->getDescription()
                )),
                'strict' => true,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'referential' => ['type' => 'string', 'enum' => array_values($this->referentialProvider->getReferentials())],
                        'texts' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => sprintf('Parts of the names to search, one per name, %d at most.', self::MAX_REFERENTIAL_SEARCHES)],
                    ],
                    'required' => ['referential', 'texts'],
                    'additionalProperties' => false,
                ],
            ]] : []),
            [
                'name' => self::TOOL_DESCRIBE_TABLES,
                'description' => 'Give the columns of database tables of the list of the database tables: their type, the table and column they reference, and the codes of the coded columns. Describe a table before querying it, rather than guessing its columns. At most '.self::MAX_DESCRIBED_TABLES.' tables per call.',
                'strict' => true,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'tables' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Exact table names, e.g. ["order_item", "product"].'],
                    ],
                    'required' => ['tables'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => self::TOOL_SEARCH_DOCUMENT_FIELDS,
                'description' => 'Search the catalog of the fields of the JSON contents flattened in '.$jsonValueTable.' (forms typed online, stored API payloads...) by words of their path or of their label in the forms. The paths matching the most words come first, grouped by kind of document and template version (8 paths at most per group), each group with the labels of its keys in that version, the beginning its labels share being given once as label_prefix: filter '.$jsonValueTable.'.generic_path on them. At most 25 paths are returned, the latest versions first: give document_type and template to search a single kind of document or version (the version the documents of the period asked for were typed in, for instance), and search again with more precise words, e.g. words of a path found, when the result or a group is truncated.',
                'strict' => true,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'text' => ['type' => 'string', 'description' => 'One to five words to look for in the paths and their labels, e.g. "median price".'],
                        'document_type' => ['anyOf' => [['type' => 'string'], ['type' => 'null']], 'description' => 'Only the paths of this kind of document, as a previous search gave it. Null for every kind.'],
                        'template' => ['anyOf' => [['type' => 'string'], ['type' => 'null']], 'description' => 'Only the paths of this template version, as a previous search gave it. Null for every version.'],
                    ],
                    'required' => ['text', 'document_type', 'template'],
                    'additionalProperties' => false,
                ],
            ],
            ...([] !== $listableSources ? [[
                'name' => self::TOOL_LIST_VALUES,
                'description' => sprintf(
                    'Give the distinct values stored in one of the listed columns or document fields, sorted, %d at most and without any count: list them before filtering a query on a code or a name of these sources whose exact spelling you do not know, rather than guess it. Give a part of the value to look for when the list may be long.',
                    ValueListManager::MAX_VALUES
                ),
                'strict' => true,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'source' => ['type' => 'string', 'enum' => $listableSources, 'description' => 'A column, as "table.column", or the generic path of a document field of '.$jsonValueTable.'.'],
                        'text' => ['anyOf' => [['type' => 'string'], ['type' => 'null']], 'description' => 'Part of the values to look for, the case ignored. Null for every value.'],
                    ],
                    'required' => ['source', 'text'],
                    'additionalProperties' => false,
                ],
            ]] : []),
            ...array_values(array_map(fn (AssistantToolInterface $tool) => [
                'name' => $tool->getName(),
                'description' => $tool->getDescription(),
                'strict' => true,
                'inputSchema' => $tool->getInputSchema(),
            ], $this->applicationTools)),
        ];
    }
}
