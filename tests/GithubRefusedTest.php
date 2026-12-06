<?php

declare(strict_types=1);

namespace Charm\ComposerPie\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Regression: on a first start behind a busy IP address, GitHub's API refused PIE (anonymous limit: 60 requests an
 * hour) and the install failed. An invalid token gets the same refusal from GitHub, so it stands in for the rate limit
 * here; the release asset's public URL must still be used. Needs network.
 */
final class GithubRefusedTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = realpath(sys_get_temp_dir()) . '/composer-pie-gh-' . bin2hex(random_bytes(4));
        mkdir($this->project);
        file_put_contents($this->project . '/composer.json', json_encode([
            'name' => 'test/project',
            'repositories' => [['type' => 'path', 'url' => dirname(__DIR__), 'options' => ['symlink' => true]]],
            'minimum-stability' => 'dev',
        ]));
        $this->sh('COMPOSER_ROOT_VERSION=1.0.0 composer require charm/composer-pie:@dev --no-interaction');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->project));
    }

    private function sh(string $command): string
    {
        exec('cd ' . escapeshellarg($this->project) . ' && ' . $command . ' 2>&1', $out, $status);
        $out = implode("\n", $out);
        $this->assertSame(0, $status, "$command\n$out");

        return $out;
    }

    public function testInstallsFromTheReleaseDownloadWhenGithubsApiRefusesPie(): void
    {
        $out = $this->sh("COMPOSER_AUTH='{\"github-oauth\":{\"github.com\":\"ghp_invalid000000000000000000000000000000\"}}' vendor/bin/pie install phasync/ext-phasync");
        $this->assertStringContainsString('downloaded from the GitHub release', $out);
        $this->assertMatchesRegularExpression("/installed phasync\\/ext-phasync:\\S+ \\(pre-built binary, downloaded from the GitHub release because GitHub's API refused PIE, sha256 verified against the release's SHA256SUMS\\)/", $out);
        $this->assertSame('1', $this->sh('vendor/bin/php -r ' . escapeshellarg('echo (int) extension_loaded("phasync");')));
    }
}
