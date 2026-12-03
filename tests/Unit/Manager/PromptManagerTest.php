<?php

namespace Tknoweb\AiSqlAssistantBundle\Tests\Unit\Manager;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Translator;
use Tknoweb\AiSqlAssistantBundle\Dialect\SqlServerDialect;
use Tknoweb\AiSqlAssistantBundle\Manager\PromptManager;
use Tknoweb\AiSqlAssistantBundle\Manager\QueryManager;
use Tknoweb\AiSqlAssistantBundle\Manager\SchemaManager;

/**
 * The system prompt without the optional documents of the application. With all of them, it is checked in the test application (Functional\PromptManagerTest).
 */
class PromptManagerTest extends TestCase
{
    public function testBuildsThePromptFromTheBaseInstructionsAndTheTableList(): void
    {
        $schemaManager = $this->createStub(SchemaManager::class);
        $schemaManager->method('getTableList')->willReturn('- `store`');

        $systemTexts = $this->createPromptManager($schemaManager, null)->getSystemTexts();

        $this->assertCount(2, $systemTexts);
        $instructions = trim(file_get_contents(dirname(__DIR__, 3).'/resources/prompt/instructions.md'));
        $this->assertStringContainsString('{sql_dialect}', $instructions);
        $this->assertStringContainsString('{max_decimals}', $instructions);
        $this->assertStringContainsString('{out_of_domain_rule}', $instructions);
        $refusedRule = trim(file_get_contents(dirname(__DIR__, 3).'/resources/prompt/out_of_domain_refused.md'));
        $this->assertSame(str_replace(['{sql_dialect}', '{max_decimals}', '{out_of_domain_rule}'], ['SQL Server (Transact-SQL)', '3', $refusedRule], $instructions), $systemTexts[0]);
        $this->assertStringContainsString('in SQL Server (Transact-SQL) syntax', $systemTexts[0]);
        $this->assertStringContainsString('to 3 decimals at most', $systemTexts[0]);
        $this->assertSame("<database>\n## Database tables\n\n- `store`\n</database>", $systemTexts[1]);
    }

    public function testAnswersTheGeneralQuestionsOfTheDomainWhenTheApplicationAllowsIt(): void
    {
        $refusing = $this->createPromptManager($this->createStub(SchemaManager::class), null)->getSystemTexts()[0];
        $answering = $this->createPromptManager($this->createStub(SchemaManager::class), null, true)->getSystemTexts()[0];

        $this->assertStringContainsString('is not answered: say in one sentence that you only answer questions about this data', $refusing);
        $this->assertStringNotContainsString('is answered directly, in text', $refusing);
        $this->assertStringContainsString('A question about the domain of the application that needs none of its data', $answering);
        $this->assertStringContainsString('A web search holds general notions only', $answering);
        $this->assertStringContainsString('A request outside the domain of the application', $answering);
        $this->assertStringNotContainsString('{out_of_domain_rule}', $answering);
    }

    public function testRefusesADocumentItCannotRead(): void
    {
        $promptManager = $this->createPromptManager($this->createStub(SchemaManager::class), '/missing/instructions.md');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The assistant document "/missing/instructions.md" cannot be read.');
        $promptManager->getSystemTexts();
    }

    private function createPromptManager(SchemaManager $schemaManager, ?string $instructions, bool $generalQuestions = false): PromptManager
    {
        $queryManager = $this->createStub(QueryManager::class);
        $queryManager->method('getDialect')->willReturn(new SqlServerDialect());
        $queryManager->method('getMaxDecimals')->willReturn(3);

        return new PromptManager(new Translator('en'), $schemaManager, $queryManager, ['instructions' => $instructions, 'dictionary' => null, 'database' => null], [], 'messages', 'en', $generalQuestions);
    }
}
