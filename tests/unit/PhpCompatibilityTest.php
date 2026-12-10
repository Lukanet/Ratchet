<?php
namespace Ratchet;

use PHPUnit\Framework\TestCase;

/**
 * Every class must load on the running PHP version without any notice or deprecation
 * (e.g. implicitly nullable parameters on PHP 8.4, non-canonical casts on PHP 8.5).
 * Applications that turn all errors into exceptions die on these at class load time.
 *
 * The classes are loaded in a fresh PHP process, because the test runner has
 * already loaded most of them before this test starts.
 *
 * @coversNothing
 */
class PhpCompatibilityTest extends TestCase {
    public function testAllClassesLoadWithoutErrors() {
        $process = proc_open(
            [PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', __DIR__ . '/../helpers/load_all_classes.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        $exitCode = proc_close($process);

        $this->assertSame('', $stderr);
        $this->assertSame(0, $exitCode, $stdout);
        $result = json_decode($stdout, true);
        $this->assertGreaterThan(30, $result['loaded']);
        $this->assertSame([], $result['errors']);
    }
}
