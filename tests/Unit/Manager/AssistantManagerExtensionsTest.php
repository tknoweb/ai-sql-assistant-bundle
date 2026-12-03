<?php

namespace Tknoweb\AiSqlAssistantBundle\Tests\Unit\Manager;

use Tknoweb\AiSqlAssistantBundle\Manager\AssistantManager;
use Tknoweb\AiSqlAssistantBundle\Provider\ModelMessage;
use Tknoweb\AiSqlAssistantBundle\Tests\Fixtures\ScriptedModelProvider;
use Tknoweb\AiSqlAssistantBundle\Tests\Fixtures\StoreTool;

/**
 * What the conversation loop adds around the queries: the date of each request read by the model, the tools of the application, the turns the API pauses, the web pages a text cites and
 * the cost of the web searches.
 */
class AssistantManagerExtensionsTest extends AssistantManagerTestCase
{
    private const TOOL_SUCCESS_RESULT = 'The tool ran successfully. Its result is displayed to the user, you cannot see it.';

    public function testGivesTheModelTheDateOfEachRequestWithoutStoringItInTheRequest(): void
    {
        $assistantManager = $this->createAssistantManager();
        $this->provider->queue(ScriptedModelProvider::question('toolu_q', 'Which year?', ['2025', '2026']), ScriptedModelProvider::text('Done.'));

        $history = $assistantManager->continueConversation([], self::MODEL_KEY, 'How many stores last November?')['history'];
        $history = $assistantManager->continueConversation($history, self::MODEL_KEY, '2026')['history'];

        // The model reads the date at the beginning of the request, the answer to its question going without one
        $sentHistory = $this->provider->calls[1]['history'];
        $this->assertSame("[Date of this request: Wednesday 2 December 2026]\n\nHow many stores last November?", $sentHistory[0]['content']);
        $this->assertArrayNotHasKey('date', $sentHistory[0]);
        $this->assertSame('2026', $sentHistory[2]['content'][0]['content']);

        // The stored history keeps the request as typed, with its date apart, and the timeline shows it as typed
        $this->assertSame(['role' => 'user', 'content' => 'How many stores last November?', 'date' => self::TODAY], $history[0]);
        $this->assertSame('How many stores last November?', $assistantManager->getTimeline($history)[0]['text']);
    }

    public function testSendsARequestStoredWithoutDateAsItIs(): void
    {
        $this->provider->queue(ScriptedModelProvider::text('Hello again.'));
        $legacyHistory = [
            ['role' => 'user', 'content' => 'Hi'],
            ['role' => 'assistant', 'provider' => 'scripted', 'message' => ScriptedModelProvider::text('Hello.')],
        ];

        $this->createAssistantManager()->continueConversation($legacyHistory, self::MODEL_KEY, 'And now?');

        $sentHistory = $this->provider->calls[0]['history'];
        $this->assertSame('Hi', $sentHistory[0]['content']);
        $this->assertSame("[Date of this request: Wednesday 2 December 2026]\n\nAnd now?", $sentHistory[2]['content']);
    }

    public function testOffersTheToolsOfTheApplicationAfterThoseOfTheBundleSortedByName(): void
    {
        $this->provider->queue(ScriptedModelProvider::text('Hello.'));

        $this->createAssistantManager(tools: [new StoreTool('propose_stores'), new StoreTool('count_stores')])->continueConversation([], self::MODEL_KEY, 'Hi');

        $tools = $this->provider->calls[0]['tools'];
        $this->assertSame(['count_stores', 'propose_stores'], array_slice(array_column($tools, 'name'), -2));
        $this->assertSame(['name' => 'propose_stores', 'description' => 'Propose the stores of a city.', 'strict' => true, 'inputSchema' => (new StoreTool())->getInputSchema()], end($tools));
    }

    public function testRefusesAToolNamedLikeATool(): void
    {
        foreach ([[new StoreTool(AssistantManager::TOOL_RUN_QUERY)], [new StoreTool('Bad Name')], [new StoreTool(), new StoreTool()]] as $tools) {
            try {
                $this->createAssistantManager(tools: $tools);
                $this->fail('A tool needs a snake case name of its own.');
            } catch (\LogicException $exception) {
                $this->assertStringContainsString('needs a snake case name of its own', $exception->getMessage());
            }
        }
    }

    public function testDisplaysTheResultOfAToolWithoutTheModelEverSeeingIt(): void
    {
        $tool = new StoreTool();
        $assistantManager = $this->createAssistantManager(tools: [$tool]);
        $steps = [];
        $this->provider->queue(
            ScriptedModelProvider::toolCall('toolu_t', StoreTool::NAME, ['city' => 'Lyon', 'mode' => null]),
            ScriptedModelProvider::text('Here are the stores.'),
        );

        $turn = $assistantManager->continueConversation([], self::MODEL_KEY, 'Which stores in Lyon?', function (array $step) use (&$steps): void {
            $steps[] = $step;
        });

        $this->assertSame([['city' => 'Lyon', 'mode' => null]], $tool->runs);
        $this->assertContains(['type' => AssistantManager::STEP_RUNNING_TOOL, 'title' => 'Looks for stores…'], $steps);

        // The rows are displayed...
        $event = $turn['events'][0];
        $this->assertSame(AssistantManager::EVENT_QUERY, $event['type']);
        $this->assertSame(StoreTool::NAME, $event['tool']);
        $this->assertSame(['city' => 'Lyon', 'mode' => null], $event['input']);
        $this->assertSame('Stores of Lyon', $event['title']);
        $this->assertSame('The stores proposed in Lyon, the closest first.', $event['interpretation']);
        $this->assertSame(['store', 'distance_km'], $event['result']['columns']);
        $this->assertSame(StoreTool::STORED_VALUE, $event['result']['rows'][0]['store']);
        $this->assertSame(AssistantManager::OUTPUT_TABLE, $event['output']);
        $this->assertNull($event['sql']);
        $this->assertArrayNotHasKey('modelMessage', $event);

        // ...but neither sent to the model nor stored in the history
        $this->assertStringNotContainsString(StoreTool::STORED_VALUE, json_encode($this->provider->calls, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString(StoreTool::STORED_VALUE, json_encode($turn['history'], JSON_THROW_ON_ERROR));
        $this->assertSame([['type' => 'tool_result', 'toolUseID' => 'toolu_t', 'content' => self::TOOL_SUCCESS_RESULT]], $turn['history'][2]['content']);
    }

    public function testRunsAToolAgainToDisplayItsResultInAStoredConversation(): void
    {
        $tool = new StoreTool();
        $assistantManager = $this->createAssistantManager(tools: [$tool]);
        $this->provider->queue(
            ScriptedModelProvider::toolCall('toolu_t', StoreTool::NAME, ['city' => 'Lyon', 'mode' => null]),
            ScriptedModelProvider::text('Here are the stores.'),
        );
        $history = $assistantManager->continueConversation([], self::MODEL_KEY, 'Which stores in Lyon?')['history'];

        // The timeline knows the tool was called, its title and interpretation coming with its result
        $this->assertSame(
            ['type' => AssistantManager::EVENT_QUERY, 'toolUseId' => 'toolu_t', 'tool' => StoreTool::NAME, 'title' => null, 'interpretation' => null, 'sql' => null, 'error' => null],
            $assistantManager->getTimeline($history)[1],
        );
        $this->assertSame([StoreTool::NAME => 1], $assistantManager->getToolCallCounts($history));

        // The page runs it again with the same input, the display keeping its own row limit
        $event = $assistantManager->runStoredQuery($history, 'toolu_t', 2);
        $this->assertCount(2, $tool->runs);
        $this->assertSame('Stores of Lyon', $event['title']);
        $this->assertCount(2, $event['result']['rows']);
        $this->assertTrue($event['result']['truncated']);
        $this->assertSame('toolu_t', $event['toolUseId']);
        $this->assertArrayNotHasKey('modelMessage', $event);

        // A tool the application does not offer anymore gives an error rather than a crash
        $event = $this->createAssistantManager()->runStoredQuery($history, 'toolu_t');
        $this->assertSame('This tool is not available anymore.', $event['error']);
        $this->assertNull($event['result']);
    }

    public function testSendsTheErrorOfAToolBackToTheModel(): void
    {
        $assistantManager = $this->createAssistantManager(tools: [new StoreTool()]);
        foreach (['error' => 'No city of that name: ask the user for another one.', 'exception' => 'The city is missing.'] as $mode => $error) {
            $this->provider->queue(
                ScriptedModelProvider::toolCall('toolu_'.$mode, StoreTool::NAME, ['city' => 'Nowhere', 'mode' => $mode]),
                ScriptedModelProvider::text('That city is unknown.'),
            );

            $turn = $assistantManager->continueConversation([], self::MODEL_KEY, 'Stores in Nowhere?');

            $this->assertSame([['type' => 'tool_result', 'toolUseID' => 'toolu_'.$mode, 'content' => $error, 'isError' => true]], $turn['history'][2]['content'], $mode);
            $this->assertSame($error, $turn['events'][0]['error'], $mode);
            $this->assertNull($turn['events'][0]['result'], $mode);
            // A failed call is left out of the display, like a failed query
            $this->assertSame($error, $assistantManager->getTimeline($turn['history'])[1]['error'], $mode);
        }
    }

    public function testGivesTheModelTheMessageOfTheToolOrTellsItWhenNothingWasFound(): void
    {
        $this->provider->queue(
            ScriptedModelProvider::toolCall('toolu_a', StoreTool::NAME, ['city' => 'Saint', 'mode' => 'ambiguous']),
            ScriptedModelProvider::question('toolu_q', 'Which city?', ['Saint-Étienne', 'Saint-Malo']),
        );
        $turn = $this->createAssistantManager(tools: [new StoreTool()])->continueConversation([], self::MODEL_KEY, 'Stores in Saint?');
        $this->assertSame('Several cities match: ask the user which one.', $turn['history'][2]['content'][0]['content']);
        $this->assertStringNotContainsString(StoreTool::STORED_VALUE, json_encode($this->provider->calls, JSON_THROW_ON_ERROR));

        foreach ([false => self::TOOL_SUCCESS_RESULT, true => 'The tool ran successfully but found nothing, which is all you learn of its result: tell the user so, and offer to search with other criteria.'] as $reportEmptyResults => $expectedResult) {
            $this->provider->queue(ScriptedModelProvider::toolCall('toolu_e', StoreTool::NAME, ['city' => 'Lyon', 'mode' => 'empty']), ScriptedModelProvider::text('Nothing.'));
            $turn = $this->createAssistantManager(reportEmptyResults: (bool) $reportEmptyResults, tools: [new StoreTool()])->continueConversation([], self::MODEL_KEY, 'Stores in Lyon?');
            $this->assertSame($expectedResult, $turn['history'][2]['content'][0]['content']);
        }
    }

    public function testWaitsForTheTypedAnswerOfAnOpenQuestion(): void
    {
        $assistantManager = $this->createAssistantManager(tools: [new StoreTool()]);
        $this->provider->queue(ScriptedModelProvider::question('toolu_q', 'Which technician?', []));

        $turn = $assistantManager->continueConversation([], self::MODEL_KEY, 'Plan a visit');

        $this->assertSame([['type' => AssistantManager::EVENT_QUESTION, 'toolUseId' => 'toolu_q', 'question' => 'Which technician?', 'options' => []]], $turn['events']);
        $this->assertTrue($assistantManager->isWaitingForAnswer($turn['history']));

        $this->provider->queue(ScriptedModelProvider::toolCall('toolu_t', StoreTool::NAME, ['city' => 'Lyon', 'mode' => null]), ScriptedModelProvider::text('Done.'));
        $turn = $assistantManager->continueConversation($turn['history'], self::MODEL_KEY, 'DUPONT Jean');

        $this->assertSame([['type' => 'tool_result', 'toolUseID' => 'toolu_q', 'content' => 'DUPONT Jean']], $turn['history'][2]['content']);
        $this->assertSame(StoreTool::NAME, $turn['events'][0]['tool']);
    }

    public function testGoesOnWithATurnTheApiPaused(): void
    {
        $this->provider->queue(
            ScriptedModelProvider::answer(['Let me search the web.'], null, ModelMessage::STOP_PAUSE),
            ScriptedModelProvider::text('An automatic door opens by itself.'),
        );

        $turn = $this->createAssistantManager()->continueConversation([], self::MODEL_KEY, 'What is an automatic door?');

        $this->assertCount(2, $this->provider->calls);
        // The paused message is sent back as it is, with no tool result after it
        $this->assertSame('assistant', end($this->provider->calls[1]['history'])['role']);
        $this->assertSame(['Let me search the web.', 'An automatic door opens by itself.'], array_column($turn['events'], 'text'));
        $this->assertNotContains(AssistantManager::EVENT_INTERRUPTED, $this->getEventTypes($turn['events']));
    }

    public function testGivesEachTextTheWebPagesItCitesAndAddsTheCostOfTheSearches(): void
    {
        $sources = [['url' => 'https://www.legifrance.gouv.fr/article', 'title' => 'Article'], ['url' => 'https://www.inrs.fr/guide', 'title' => 'Guide']];
        $answer = ScriptedModelProvider::answer(['Searching.', 'The control is yearly.'], null, ModelMessage::STOP_END, usage: ['input' => 1000, 'output' => 100, 'webSearch' => 2]);
        $answer['sources'] = [[], $sources];
        $this->provider->queue($answer);
        $prices = self::PRICES;
        $prices[self::MODEL_ID]['webSearch'] = 0.01;
        $assistantManager = $this->createAssistantManager(prices: $prices);

        $turn = $assistantManager->continueConversation([], self::MODEL_KEY, 'How often is a door controlled?');

        $this->assertSame([
            ['type' => AssistantManager::EVENT_TEXT, 'text' => 'Searching.', 'sources' => []],
            ['type' => AssistantManager::EVENT_TEXT, 'text' => 'The control is yearly.', 'sources' => $sources],
        ], $turn['events']);
        $this->assertSame(2, $turn['usage']['webSearchRequests']);
        // 1000 input tokens at 2 dollars and 100 output tokens at 10 dollars per million, then 2 searches at 1 cent
        $this->assertEqualsWithDelta(0.002 + 0.001 + 0.02, $turn['usage']['cost'], 1e-9);
        $this->assertSame($sources, $assistantManager->getTimeline($turn['history'])[2]['sources']);
    }
}
