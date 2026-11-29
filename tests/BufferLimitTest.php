<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/GlobalStubs.php';
include_once __DIR__ . '/stubs/KernelStubs.php';
include_once __DIR__ . '/stubs/ModuleStubs.php';
include_once __DIR__ . '/stubs/ConstantStubs.php';
include_once __DIR__ . '/stubs/MessageStubs.php';

use PHPUnit\Framework\TestCase;

/**
 * Limits of instance buffers, measured on 29.11.2026 on two Symcon 9.1 systems (and modelled the same way by the
 * kernel stub): above 256 kB the kernel logs a warning on every SetBuffer, above 512 kB it keeps only the last 512 kB,
 * and if all buffers of an instance exceed 1024 kB together it clears every one of them.
 *
 * On a real system the backup stopped for two months: FileCache had grown to 548 kB (36,000 files, most of them loose
 * git objects), so SaveSyncState() refused to save and the sync halted.
 *
 * Fixture: tests/fixtures/dateiliste_modules_20261129.json.gz, the files of 26 public module repositories as they were
 * on that system on 29.11.2026 (tracked files plus .git internals without refs and logs), path => mtime.
 */
class BufferLimitTest extends TestCase
{
    private const WARN_LIMIT = 256 * 1024;
    private const INSTANCE_LIMIT = 1024 * 1024;

    private $instanceID;

    protected function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/CoreStubs/library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        $this->instanceID = IPS_CreateInstance('{E3A349A9-A733-A6D6-E20E-EC87B150BEB6}');
        parent::setUp();
    }

    public function testPathFilterIgnoresCase(): void
    {
        // The filter as entered on that system, plus a blank and a trailing semicolon. The file names are real ones
        // from those folders.
        IPS_SetProperty($this->instanceID, 'PathFilter', 'logs/; GLPK/;LPSolve/;');
        IPS_ApplyChanges($this->instanceID);

        $this->assertTrue($this->callProtected('IgnorePath', 'GLPK/w64/Build_CLI.bat'));
        $this->assertTrue($this->callProtected('IgnorePath', 'LPSolve/Testcase_V10_20250822_105500.json'));
        $this->assertTrue($this->callProtected('IgnorePath', 'logs/logfile.log'));
        $this->assertFalse($this->callProtected('IgnorePath', 'scripts/12345.ips.php'));
    }

    public function testLargeFileCacheIsSavedWithoutReachingTheWarnLimit(): void
    {
        $fileCache = $this->fixtureFileCache();
        $this->assertGreaterThan(512 * 1024, strlen(gzencode(json_encode($fileCache))), 'Fixture: FileCache over 512 kB, as on the real system');

        $saved = $this->callProtected('SaveSyncState', $fileCache, ['add' => [], 'update' => [], 'delete' => []], 'Test');

        $this->assertTrue($saved, 'Sync must not halt below the instance limit');
        $this->assertSame('', $this->callProtected('GetBuffer', 'LimitError'));
        $this->assertLessThan(self::WARN_LIMIT, max($this->bufferSizes()), 'No buffer above 256 kB: ' . json_encode($this->bufferSizes()));
        $this->assertLessThan(self::INSTANCE_LIMIT, array_sum($this->bufferSizes()));

        $this->assertTrue(method_exists($this->instance(), 'LoadSyncState'), 'LoadSyncState() reads the state back');
        $state = $this->callProtected('LoadSyncState');
        $this->assertSame($fileCache, $state['fileCache']);
        $this->assertSame(['add' => [], 'update' => [], 'delete' => []], $state['fileQueue']);
    }

    public function testStateAboveInstanceLimitHaltsAndKeepsOtherBuffers(): void
    {
        // First sync of the whole list: every file is in the cache and in the queue (about 1.3 MB together).
        $fileCache = $this->fixtureFileCache();
        $fileQueue = ['add' => array_keys($this->fixture()), 'update' => [], 'delete' => []];
        $this->callProtected('SetBuffer', 'AccessToken', json_encode(['Token' => 'abc', 'Expires' => time() + 3600]));

        $saved = $this->callProtected('SaveSyncState', $fileCache, $fileQueue, 'Test');

        $this->assertFalse($saved);
        $this->assertSame(IS_EBASE + 1, $this->callProtected('GetStatus'));
        $this->assertNotSame('', $this->callProtected('GetBuffer', 'LimitError'));
        $this->assertNotSame('', $this->callProtected('GetBuffer', 'AccessToken'), 'The kernel must not have cleared the other buffers');
        $this->assertLessThan(self::INSTANCE_LIMIT, array_sum($this->bufferSizes()));
    }

    public function testMissingStateStartsAFullSyncInsteadOfCrashing(): void
    {
        // After a kernel restart, or after the kernel cleared all buffers, FileQueue and FileCache are empty.
        $this->callProtected('SetTimerInterval', 'Sync', 0);
        $this->instance()->ReSync();

        $this->assertGreaterThan(0, $this->callProtected('GetTimerInterval', 'Sync'), 'A full sync rebuilds the state');
    }

    public function testShrinkingStateLeavesNoStaleParts(): void
    {
        $this->callProtected('SaveSyncState', $this->fixtureFileCache(), ['add' => [], 'update' => [], 'delete' => []], 'Test');
        $small = array_slice($this->fixtureFileCache(), 0, 100, true);

        $this->callProtected('SaveSyncState', $small, ['add' => [], 'update' => [], 'delete' => []], 'Test');

        $this->assertLessThan(20 * 1024, array_sum($this->bufferSizes()), 'Old parts are removed: ' . json_encode($this->bufferSizes()));
        $this->assertSame($small, $this->callProtected('LoadSyncState')['fileCache']);
    }

    private function fixture(): array
    {
        static $fixture = null;
        return $fixture ??= json_decode(gzdecode(file_get_contents(__DIR__ . '/fixtures/dateiliste_modules_20261129.json.gz')), true);
    }

    /** FileCache as the module builds it: lower case Dropbox path => mtime. */
    private function fixtureFileCache(): array
    {
        $cache = [];
        foreach ($this->fixture() as $path => $mtime) {
            $cache[mb_strtolower('/' . IPS_GetLicensee() . '/' . $path)] = $mtime;
        }
        return $cache;
    }

    /** @return array<string, int> */
    private function bufferSizes(): array
    {
        $sizes = [0];
        foreach ($this->callProtected('GetBufferList') as $name) {
            $sizes[$name] = strlen($this->callProtected('GetBuffer', $name));
        }
        return $sizes;
    }

    private function instance()
    {
        return IPS\InstanceManager::getInstanceInterface($this->instanceID);
    }

    private function callProtected(string $method, ...$args)
    {
        $reflection = new ReflectionMethod($this->instance(), $method);
        $reflection->setAccessible(true);
        return $reflection->invoke($this->instance(), ...$args);
    }
}
