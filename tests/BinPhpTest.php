<?php

declare(strict_types=1);

namespace Charm\ComposerPie\Tests;

use Charm\ComposerPie\PhpExt;
use PHPUnit\Framework\TestCase;

/** bin/php, run the way Composer's vendor/bin proxy runs it, in a fake project. */
final class BinPhpTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = realpath(sys_get_temp_dir()) . '/composer-pie-unit-' . bin2hex(random_bytes(4));
        mkdir($this->project . '/vendor/bin', 0777, true);
        // Stand-in for Composer's generated sh proxy: mentions the package, sets COMPOSER_RUNTIME_BIN_DIR
        file_put_contents($this->project . '/vendor/bin/php', sprintf(
            "#!/bin/sh\n# ../charm/composer-pie/bin\nexport COMPOSER_RUNTIME_BIN_DIR=%s\nexec %s \"\$@\"\n",
            escapeshellarg($this->project . '/vendor/bin'),
            escapeshellarg(dirname(__DIR__) . '/bin/php'),
        ));
        chmod($this->project . '/vendor/bin/php', 0755);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->project));
    }

    private function phpWith(string $env, string $code): string
    {
        $cmd = sprintf('%s %s/vendor/bin/php -r %s 2>&1', $env, escapeshellarg($this->project), escapeshellarg($code));

        return (string) shell_exec($cmd);
    }

    public function testPrependsProjectConfDAndKeepsSystemDir(): void
    {
        $out = $this->phpWith('env -u PHP_INI_SCAN_DIR PATH=' . escapeshellarg($this->project . '/vendor/bin:' . getenv('PATH')), 'echo getenv("PHP_INI_SCAN_DIR");');
        $this->assertSame(':' . PhpExt::confDirFor($this->project . '/vendor/php-ext', PHP_BINARY), $out);
    }

    public function testKeepsExistingScanDirAndDoesNotAddItTwice(): void
    {
        $confd = PhpExt::confDirFor($this->project . '/vendor/php-ext', PHP_BINARY);
        $out = $this->phpWith('PHP_INI_SCAN_DIR=/a:/b', 'echo getenv("PHP_INI_SCAN_DIR");');
        $this->assertSame("/a:/b:$confd", $out);
        $out = $this->phpWith('PHP_INI_SCAN_DIR=:' . $confd, 'echo getenv("PHP_INI_SCAN_DIR");');
        $this->assertSame(":$confd", $out);
    }

    public function testFindsTheRealPhpWhenTheProxyIsFirstOnPath(): void
    {
        $out = $this->phpWith('PATH=' . escapeshellarg($this->project . '/vendor/bin:' . getenv('PATH')), 'echo PHP_SAPI;');
        $this->assertSame('cli', $out);
    }

    public function testComposerPiePhpOverridesPathSearch(): void
    {
        $out = $this->phpWith('COMPOSER_PIE_PHP=' . escapeshellarg(PHP_BINARY) . ' PATH=' . escapeshellarg($this->project . '/vendor/bin:' . getenv('PATH')), 'echo PHP_BINARY;');
        $this->assertSame(PHP_BINARY, $out);
    }

    public function testFailsClearlyWithoutAnyRealPhp(): void
    {
        // a PATH with the coreutils bin/php needs, but no php
        mkdir($this->project . '/tools');
        foreach (['readlink', 'head', 'grep', 'dirname'] as $tool) {
            symlink(trim((string) shell_exec('command -v ' . $tool)), $this->project . '/tools/' . $tool);
        }
        $out = $this->phpWith('PATH=' . escapeshellarg($this->project . '/vendor/bin:' . $this->project . '/tools') . ' COMPOSER_PIE_PHP=', 'echo 1;');
        $this->assertStringContainsString('no real php found', $out);
    }

    public function testHintsOnlyWhenTheExtensionsAskedForChanged(): void
    {
        // blind test 5: `composer require laravel/octane` after the extensions were installed printed the hint
        $code = 'echo "ok";';
        $json = ['require' => ['php' => '^8.3', 'ext-phasync' => '*']];
        $lock = ['packages' => [['name' => 'phasync/ext-phasync', 'version' => '2.1.0', 'type' => 'php-ext'], ['name' => 'a/lib', 'version' => '1.0.0', 'type' => 'library']]];
        file_put_contents($this->project . '/composer.json', json_encode($json));
        file_put_contents($this->project . '/composer.lock', json_encode($lock));
        mkdir($this->project . '/vendor/php-ext');
        $stamp = $this->project . '/vendor/php-ext/stamp';
        file_put_contents($stamp, PhpExt::fingerprint($this->project));
        touch($stamp, time() - 100);

        // another library: composer.json and composer.lock are newer, the extensions are the same
        $json['require']['laravel/octane'] = '^2.0';
        $lock['packages'][] = ['name' => 'laravel/octane', 'version' => '2.9.0', 'type' => 'library'];
        file_put_contents($this->project . '/composer.json', json_encode($json));
        file_put_contents($this->project . '/composer.lock', json_encode($lock));
        $this->assertSame('ok', $this->phpWith('', $code), 'no extension changed: no hint');
        clearstatcache();
        $this->assertGreaterThanOrEqual(filemtime($this->project . '/composer.lock'), filemtime($stamp), 'the stamp is refreshed, so the next run is one stat again');

        touch($stamp, time() - 100);
        $lock['packages'][0]['version'] = '2.1.1';
        file_put_contents($this->project . '/composer.lock', json_encode($lock));
        $this->assertSame("composer-pie: run vendor/bin/pie install to update the project's extensions\nok", $this->phpWith('', $code), 'an extension\'s version changed');

        file_put_contents($stamp, PhpExt::fingerprint($this->project));
        touch($stamp, time() - 100);
        $json['require']['ext-swerve'] = '*';
        file_put_contents($this->project . '/composer.json', json_encode($json));
        $this->assertStringContainsString('run vendor/bin/pie install', $this->phpWith('', $code), 'a new ext-* requirement');
    }

    public function testHintsWhenComposerJsonIsNewerThanTheInstallStamp(): void
    {
        $code = 'echo "ok";';
        touch($this->project . '/composer.json', time() - 100);
        $this->assertSame('ok', $this->phpWith('', $code), 'no stamp: no hint');

        mkdir($this->project . '/vendor/php-ext');
        touch($this->project . '/vendor/php-ext/stamp', time() - 50);
        $this->assertSame('ok', $this->phpWith('', $code), 'stamp newer than composer.json: no hint');

        touch($this->project . '/composer.json');
        $this->assertSame("composer-pie: run vendor/bin/pie install to update the project's extensions\nok", $this->phpWith('', $code));

        touch($this->project . '/vendor/php-ext/stamp', time() + 5);
        touch($this->project . '/composer.lock', time() + 10);
        $this->assertStringContainsString('run vendor/bin/pie install', $this->phpWith('', $code), 'composer.lock counts too');
    }
}
