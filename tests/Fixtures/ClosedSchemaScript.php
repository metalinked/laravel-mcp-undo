<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Name;

// Its output schema allows nothing else
#[Name('closed_schema_script')]
class ClosedSchemaScript extends StructuredScript
{
    public function outputSchema(JsonSchema $schema): array
    {
        return ['saved' => $schema->boolean()->required()];
    }

    public function toArray(): array
    {
        $tool = parent::toArray();
        $tool['outputSchema']['additionalProperties'] = false;

        return $tool;
    }
}
