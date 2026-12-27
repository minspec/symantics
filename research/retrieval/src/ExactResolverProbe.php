<?php

declare(strict_types=1);

namespace Minspec\Symantics\Research\Retrieval;

use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Verifies that consumer-installed vendor/bin/symantics exact discovery and
 * exact site/key resolution remain intact independently of whether embeddings
 * are enabled or disabled. Operates generically on any workspace without
 * hardcoding fixture domains or values.
 */
final class ExactResolverProbe
{
    /**
     * @return array{
     *     preserved: bool,
     *     checked: bool,
     *     reason: ?string,
     *     snapshot: ?string,
     *     domains: list<string>,
     *     sample_resolution: ?array<string, mixed>
     * }
     */
    public static function verify(?string $symanticsBin, ?string $workspaceDir): array
    {
        if ($symanticsBin === null || trim($symanticsBin) === '' || $workspaceDir === null || trim($workspaceDir) === '') {
            return [
                'preserved' => true,
                'checked' => false,
                'reason' => 'No --symantics-bin or --workspace provided; exact resolver operates independently of retrieval.',
                'snapshot' => null,
                'domains' => [],
                'sample_resolution' => null,
            ];
        }

        if (!is_file($symanticsBin) || !is_dir($workspaceDir)) {
            return [
                'preserved' => false,
                'checked' => true,
                'reason' => sprintf('Exact resolver binary (%s) or workspace (%s) not found.', $symanticsBin, $workspaceDir),
                'snapshot' => null,
                'domains' => [],
                'sample_resolution' => null,
            ];
        }

        $discover = self::runCli([
            PHP_BINARY,
            $symanticsBin,
            'discover',
            '--project-root=' . $workspaceDir,
            '--format=json',
        ], $workspaceDir);

        if ($discover['exit_code'] !== 0 || !is_array($discover['json']) || ($discover['json']['ok'] ?? null) !== true) {
            return [
                'preserved' => false,
                'checked' => true,
                'reason' => sprintf('Exact symantics discover failed (exit %d): %s', $discover['exit_code'], $discover['stderr']),
                'snapshot' => null,
                'domains' => [],
                'sample_resolution' => null,
            ];
        }

        $snapshot = is_string($discover['json']['snapshot'] ?? null) ? $discover['json']['snapshot'] : null;
        $domains = is_array($discover['json']['domains'] ?? null)
            ? array_values(array_map('strval', $discover['json']['domains']))
            : [];
        $sources = is_array($discover['json']['config']['sources'] ?? null)
            ? array_values(array_map('strval', $discover['json']['config']['sources']))
            : ['src'];

        // Locate a real attribute binding site in the workspace's configured source roots
        // and verify `resolve --file=... --line=...` returns state === "resolved".
        $sampleResolution = null;
        foreach (self::findCandidateAttributeSites($workspaceDir, $sources) as $candidate) {
            $cmd = [
                PHP_BINARY,
                $symanticsBin,
                'resolve',
                '--project-root=' . $workspaceDir,
                '--format=json',
                '--file=' . $candidate['file'],
                '--line=' . (string) $candidate['line'],
            ];
            if ($snapshot !== null) {
                $cmd[] = '--expected-snapshot=' . $snapshot;
            }
            $res = self::runCli($cmd, $workspaceDir);
            if ($res['exit_code'] === 0
                && is_array($res['json'])
                && ($res['json']['ok'] ?? null) === true
                && is_array($res['json']['result'] ?? null)
                && ($res['json']['result']['state'] ?? null) === 'resolved'
            ) {
                $sampleResolution = [
                    'file' => $candidate['file'],
                    'line' => $candidate['line'],
                    'key' => $res['json']['result']['key'] ?? null,
                    'state' => $res['json']['result']['state'],
                    'definitions_count' => count($res['json']['result']['definitions'] ?? []),
                ];
                break;
            }
        }

        $preserved = $snapshot !== null && ($sampleResolution !== null || $domains === []);

        return [
            'preserved' => $preserved,
            'checked' => true,
            'reason' => $preserved ? null : 'Exact resolver discover succeeded, but no resolvable workspace site returned state=resolved.',
            'snapshot' => $snapshot,
            'domains' => $domains,
            'sample_resolution' => $sampleResolution,
        ];
    }

    /**
     * @param list<string> $sources
     * @return list<array{file: string, line: int}>
     */
    private static function findCandidateAttributeSites(string $workspaceDir, array $sources): array
    {
        $root = rtrim($workspaceDir, '/');
        $candidates = [];

        foreach ($sources as $relSource) {
            $normSource = ltrim(str_replace('\\', '/', $relSource), './');
            $absSource = $root . '/' . $normSource;
            if (!is_dir($absSource)) {
                continue;
            }
            $files = [];
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($absSource, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                /** @var SplFileInfo $file */
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
            sort($files, SORT_STRING);

            foreach ($files as $absPath) {
                $relPath = ltrim(substr($absPath, strlen($root) + 1), '/');
                $lines = @file($absPath, FILE_IGNORE_NEW_LINES);
                if (!is_array($lines)) {
                    continue;
                }
                foreach ($lines as $idx => $lineText) {
                    if (str_contains($lineText, '#[')) {
                        $candidates[] = ['file' => $relPath, 'line' => $idx + 1];
                        if (count($candidates) >= 24) {
                            return $candidates;
                        }
                    }
                }
            }
        }

        return $candidates;
    }

    /**
     * @param list<string> $cmd
     * @return array{exit_code: int, stdout: string, stderr: string, json: ?array<string, mixed>}
     */
    private static function runCli(array $cmd, string $cwd): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes, $cwd);
        if (!is_resource($proc)) {
            return ['exit_code' => -1, 'stdout' => '', 'stderr' => 'proc_open failed', 'json' => null];
        }

        fclose($pipes[0]);
        $stdout = trim((string) stream_get_contents($pipes[1]));
        $stderr = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        $decoded = null;
        if ($stdout !== '') {
            try {
                $tmp = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($tmp)) {
                    /** @var array<string, mixed> $tmp */
                    $decoded = $tmp;
                }
            } catch (JsonException) {
                $decoded = null;
            }
        }

        return [
            'exit_code' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'json' => $decoded,
        ];
    }
}
