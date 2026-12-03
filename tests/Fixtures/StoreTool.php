<?php

namespace Tknoweb\AiSqlAssistantBundle\Tests\Fixtures;

use Tknoweb\AiSqlAssistantBundle\Contract\AssistantToolInterface;
use Tknoweb\AiSqlAssistantBundle\Tool\ToolResult;

/**
 * Tool of the application of the tests: proposes the stores of a city, or answers what its input asks for (an error, an exception, nothing, a message of its own). Its rows hold a value
 * the model must never see.
 */
class StoreTool implements AssistantToolInterface
{
    public const NAME = 'propose_stores';
    public const STORED_VALUE = 'S3CR3T-TOOL-VALUE';

    // Inputs it ran with, in their order
    public array $runs = [];

    public function __construct(private readonly string $name = self::NAME)
    {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): string
    {
        return 'Propose the stores of a city.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'city' => ['type' => 'string'],
                'mode' => ['anyOf' => [['type' => 'string'], ['type' => 'null']]],
            ],
            'required' => ['city', 'mode'],
            'additionalProperties' => false,
        ];
    }

    public function getProgressLabel(): string
    {
        return 'Looks for stores…';
    }

    public function run(array $input): ToolResult
    {
        $this->runs[] = $input;

        return match ($input['mode'] ?? null) {
            'error' => ToolResult::error('No city of that name: ask the user for another one.'),
            'exception' => throw new \InvalidArgumentException('The city is missing.'),
            'empty' => ToolResult::table('Stores', 'The stores of the city.', ['store'], []),
            'ambiguous' => ToolResult::table('Cities', 'The cities matching the name.', ['city'], [['city' => self::STORED_VALUE]], 'Several cities match: ask the user which one.'),
            default => ToolResult::table(
                'Stores of '.$input['city'],
                'The stores proposed in '.$input['city'].', the closest first.',
                ['store', 'distance_km'],
                [['store' => self::STORED_VALUE, 'distance_km' => 2], ['store' => 'Other store', 'distance_km' => 5], ['store' => 'Far store', 'distance_km' => 40]],
            ),
        };
    }
}
