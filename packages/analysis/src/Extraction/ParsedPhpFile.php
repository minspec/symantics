<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Extraction;

use Minspec\Symantics\Analysis\Snapshot\SnapshotFile;
use PhpParser\Node;

final readonly class ParsedPhpFile
{
    /**
     * @param list<Node\Stmt>|null $stmts
     * @param list<array{line: int, message: string}> $errors
     */
    public function __construct(
        public SnapshotFile $file,
        public ?array $stmts,
        public array $errors,
    ) {
    }
}
