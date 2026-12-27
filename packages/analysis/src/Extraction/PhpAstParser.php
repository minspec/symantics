<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Extraction;

use Minspec\Symantics\Analysis\Snapshot\SnapshotFile;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

final class PhpAstParser
{
    private readonly Parser $parser;

    public function __construct()
    {
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
    }

    /**
     * @param array<string, SnapshotFile> $files
     * @return array<string, ParsedPhpFile>
     */
    public function parseAll(array $files): array
    {
        $parsed = [];
        foreach ($files as $path => $file) {
            if (!str_ends_with(strtolower($path), '.php')) {
                continue;
            }
            $parsed[$path] = $this->parseFile($file);
        }

        return $parsed;
    }

    public function parseFile(SnapshotFile $file): ParsedPhpFile
    {
        $errorHandler = new Collecting();
        $stmts = $this->parser->parse($file->content, $errorHandler);

        $errors = [];
        foreach ($errorHandler->getErrors() as $err) {
            $errors[] = [
                'line' => max(1, $err->getStartLine()),
                'message' => $err->getMessage(),
            ];
        }

        if ($stmts !== null) {
            $traverser = new NodeTraverser();
            $traverser->addVisitor(new NameResolver(null, [
                'preserveOriginalNames' => true,
                'replaceNodes' => true,
            ]));
            /** @var list<\PhpParser\Node\Stmt> $resolved */
            $resolved = $traverser->traverse($stmts);
            $stmts = $resolved;
        }

        return new ParsedPhpFile(
            file: $file,
            stmts: $stmts,
            errors: $errors,
        );
    }
}
