<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules\Tests\Unit\Wp;

use RuntimeException;

/** What happens when several visitors do the same at the same moment: each is a process with a WordPress of its own, on the one database. The same in every companion plugin that locks, but for its namespace. */
final class Together
{
    /**
     * @param array{class-string, string} $do a static method
     * @param list<int|string> $with its arguments
     * @return list<mixed> what each returned, or the message of what it threw
     */
    public static function run(int $visitors, array $do, array $with): array
    {
        $job = json_encode([implode('::', $do), $with], JSON_THROW_ON_ERROR);
        $running = [];
        for ($visitor = 0; $visitor < $visitors; ++$visitor) {
            $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/together.php', WP_CONTENT_DIR, $job], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
            if ($process === false) {
                throw new RuntimeException('A process could not be started.');
            }
            $running[] = [$process, $pipes[0], $pipes[1]];
        }
        foreach ($running as [, , $output]) {
            if (fgets($output) !== "ready\n") {
                throw new RuntimeException('A process could not load WordPress: ' . stream_get_contents($output));
            }
        }
        foreach ($running as [, $input]) {
            fwrite($input, "go\n");
        }
        $answers = [];
        foreach ($running as [$process, $input, $output]) {
            $answers[] = json_decode((string) stream_get_contents($output), true, 512, JSON_THROW_ON_ERROR);
            fclose($input);
            fclose($output);
            proc_close($process);
        }

        return $answers;
    }
}
