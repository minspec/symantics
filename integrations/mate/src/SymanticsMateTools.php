<?php

declare(strict_types=1);

namespace Minspec\Symantics\Mate;

use Symfony\AI\Mate\Attribute\MateTool;

final class SymanticsMateTools
{
    /**
     * Discover Symantics domains and snapshot for a project workspace.
     *
     * @param string $projectRoot Workspace root directory path
     *
     * @return array<string, mixed>
     */
    #[MateTool(name: 'symantics-discover', description: 'Discover Symantics domains and snapshot')]
    public function discover(string $projectRoot): array
    {
        return [
            'version' => 1,
            'ok' => false,
            'error' => [
                'code' => 'tool_failure',
                'message' => 'symantics-discover Mate bridge not implemented yet',
            ],
        ];
    }

    /**
     * Resolve a Symantics key or source site in a workspace.
     *
     * @param string $projectRoot      Workspace root directory path
     * @param string $expectedSnapshot Expected snapshot hash (optional)
     * @param string $domain           Semantic domain (for key lookup)
     * @param string $value            Semantic value (for key lookup)
     * @param string $file             Workspace-relative file path (for site lookup)
     * @param int    $line             1-based line number (for site lookup)
     * @param int    $byte             0-based byte offset (for site lookup, -1 if unused)
     *
     * @return array<string, mixed>
     */
    #[MateTool(name: 'symantics-resolve', description: 'Resolve a Symantics key or source site')]
    public function resolve(
        string $projectRoot,
        string $expectedSnapshot = '',
        string $domain = '',
        string $value = '',
        string $file = '',
        int $line = 0,
        int $byte = -1,
    ): array {
        return [
            'version' => 1,
            'ok' => false,
            'error' => [
                'code' => 'tool_failure',
                'message' => 'symantics-resolve Mate bridge not implemented yet',
            ],
        ];
    }
}
