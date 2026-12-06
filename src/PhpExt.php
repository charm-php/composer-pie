<?php

declare(strict_types=1);

namespace Charm\ComposerPie;

/**
 * Keeps <vendor>/php-ext/conf.d in step with what PIE has installed into the project.
 *
 * One ini file per extension, `conf.d/<ext>.ini`, whose first line names the PIE package that owns it. The ini
 * files are our ledger: PIE's own record (installed.json) is not usable for that, because with INSTALL_ROOT
 * PIE's status check looks for the .so in the system extension_dir, does not find it, and drops the package
 * from its record the next time anything else is installed.
 */
final class PhpExt
{
    private const MARKER = '; managed by charm/composer-pie: ';

    /**
     * What `vendor/bin/pie install` installs from: composer.json's ext-* requirements and composer.lock's php-ext
     * packages with their versions. install writes it into the stamp; bin/php compares it when composer.json or
     * composer.lock is newer than the stamp, and only then says to run `vendor/bin/pie install` again.
     */
    public static function fingerprint(string $root): string
    {
        $json = json_decode((string) @file_get_contents($root . '/composer.json'), true);
        $lock = json_decode((string) @file_get_contents($root . '/composer.lock'), true);
        $wants = [];
        foreach (['require', 'require-dev'] as $key) {
            foreach ((array) ($json[$key] ?? []) as $name => $constraint) {
                if (str_starts_with((string) $name, 'ext-')) {
                    $wants[] = "$name:$constraint";
                }
            }
        }
        foreach (['packages', 'packages-dev'] as $key) {
            foreach ((array) ($lock[$key] ?? []) as $package) {
                if (\in_array($package['type'] ?? '', ['php-ext', 'php-ext-zend'], true)) {
                    $wants[] = ($package['name'] ?? '') . '@' . ($package['version'] ?? '');
                }
            }
        }
        sort($wants);

        return 'composer-pie extensions ' . sha1(implode("\n", $wants));
    }

    /** Whether PIE's error output says no pre-built binary exists, so building from source is the way on. */
    public static function noBinary(string $stderr): bool
    {
        $flat = preg_replace('/\s+/', '', $stderr);  // PIE wraps its error boxes, even mid-word

        return str_contains($flat, 'allpossibledownloadURLmethodsweresuppressed')
            || str_contains($flat, 'Couldnotfindreleaseassetfor')
            || str_contains($flat, 'Couldnotfindreleasebytagname');  // a tag without a GitHub release
    }

    /** Whether PIE failed because GitHub's API refused it: the anonymous rate limit (60 an hour per IP), or a bad token. */
    public static function githubRefused(string $stderr): bool
    {
        $flat = preg_replace('/\s+/', '', $stderr);

        return str_contains($flat, 'CouldnotauthenticateagainstGitHub')
            || str_contains($flat, 'Couldnotauthenticateagainstgithub.com')
            || str_contains($flat, 'APIratelimit');
    }

    /** Whether PIE found the binary's .zip but cannot open it: no ext-zip and no unzip (the official Docker images). */
    public static function cannotUnzip(string $stderr): bool
    {
        return str_contains(preg_replace('/\s+/', '', $stderr), 'Thezipextensionandunzip/7zcommandsarebothmissing');
    }

    /**
     * The body of an https URL, following redirects only to https URLs (GitHub sends release downloads on to
     * its asset host); null on any other scheme, an error status, or no answer. Sends no credentials.
     */
    public static function fetchHttps(string $url): ?string
    {
        for ($hops = 0; $hops < 5; ++$hops) {
            if (!str_starts_with($url, 'https://')) {
                return null;
            }
            $context = stream_context_create(['http' => ['follow_location' => 0, 'ignore_errors' => true, 'timeout' => 60]]);
            $stream = @fopen($url, 'r', false, $context);
            if ($stream === false) {
                return null;
            }
            $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
            $body = stream_get_contents($stream);
            fclose($stream);
            if ($body === false || !preg_match('#^HTTP/\S+\s+(\d+)#', $headers[0] ?? '', $status)) {
                return null;
            }
            if ($status[1] >= 300 && $status[1] < 400) {
                $location = null;
                foreach ($headers as $header) {
                    if (preg_match('#^Location:\s*(\S+)#i', $header, $m)) {
                        $location = $m[1];
                    }
                }
                if ($location === null) {
                    return null;
                }
                $url = $location;
                continue;
            }

            return $status[1] === '200' ? $body : null;
        }

        return null;
    }

    /**
     * Whether $data is the asset named $asset as the release's SHA256SUMS lists it (`<sha256>  <name>`, or
     * `<sha256> *<name>`). False without SHA256SUMS, or when it does not list the asset: nothing unchecked is loaded.
     */
    public static function sha256Matches(?string $sums, string $asset, string $data): bool
    {
        foreach (preg_split('/\R/', (string) $sums) as $line) {
            if (preg_match('/^([0-9a-f]{64})\s+\*?(\S+)$/i', trim($line), $m) && $m[2] === $asset) {
                return hash_equals(strtolower($m[1]), hash('sha256', $data));
            }
        }

        return false;
    }

    /**
     * The release asset names PIE looks for (PrePackagedBinaryAssetName), most specific first.
     *
     * @param string $os 'linux' or 'darwin'
     * @param string $libc 'glibc', 'musl' or 'bsdlibc'
     * @return list<string>
     */
    public static function assetNames(string $ext, string $version, string $phpMajorMinor, string $arch, string $os, string $libc, bool $zts, bool $debug = false): array
    {
        $base = strtolower("php_{$ext}-{$version}_php{$phpMajorMinor}-{$arch}-{$os}-");
        $d = $debug ? '-debug' : '';
        $libcs = $os === 'linux' ? [$libc, 'anylibc'] : [$libc];
        $names = [];
        foreach ($libcs as $l) {
            foreach (array_unique([$zts ? '-zts' : '', $zts ? '-zts' : '-nts']) as $ts) {
                foreach (['zip', 'tgz'] as $type) {
                    $names[] = "$base$l$d$ts.$type";
                }
            }
        }

        return $names;
    }

    /**
     * The conf.d directory for one PHP binary: named after its resolved path, so `php` and `php8.5` share one.
     * bin/php computes the same name in sh.
     */
    public static function confDirFor(string $phpExtDir, string $phpBinary): string
    {
        $real = realpath($phpBinary) ?: $phpBinary;

        return $phpExtDir . '/conf.d/' . preg_replace('/[^A-Za-z0-9._-]/', '_', ltrim($real, '/'));
    }

    /**
     * @param bool $disabled The system PHP already loads this extension, so loading it again would only warn
     * @return string The ini file contents loading $so
     */
    public static function ini(string $package, string $so, bool $zend, bool $disabled = false): string
    {
        return self::MARKER . $package . "\n"
            . ($disabled ? "; system PHP already loads it, left alone\n;" : '')
            . ($zend ? 'zend_extension' : 'extension') . '=' . $so . "\n";
    }

    /**
     * Write an ini file for every extension PIE has just installed for the target PHP (its .so lies below
     * $soPrefix, INSTALL_ROOT + that PHP's extension_dir), and drop ini files whose .so has gone.
     *
     * @param callable(string): bool $systemLoads Whether the system PHP (without our conf.d) loads extension $name
     * @return array<string, bool> the project's extensions for the target PHP, name => loaded by the project (false: left
     *                             alone because the system PHP already loads it)
     */
    public static function sync(string $phpExtDir, string $confDir, string $soPrefix, callable $systemLoads): array
    {
        foreach (glob($phpExtDir . '/pie/php*/vendor/composer/installed.json') ?: [] as $file) {
            $packages = json_decode((string) file_get_contents($file), true)['packages'] ?? [];
            foreach ($packages as $package) {
                $so = $package['extra']['pie-installed-binary'] ?? null;
                if (!is_string($so) || !str_starts_with($so, $soPrefix) || !str_starts_with($package['type'] ?? '', 'php-ext') || !is_file($so)) {
                    continue;
                }
                $name = basename($so, '.so');
                @mkdir($confDir, 0777, true);
                file_put_contents($confDir . '/' . $name . '.ini', self::ini(
                    $package['name'],
                    $so,
                    $package['type'] === 'php-ext-zend',
                    $systemLoads($name),
                ));
            }
        }

        $present = [];
        foreach (glob($confDir . '/*.ini') ?: [] as $ini) {
            $contents = (string) file_get_contents($ini);
            if (!str_starts_with($contents, self::MARKER)) {
                continue;
            }
            if (preg_match('/^;?(?:zend_)?extension=(.+)$/m', $contents, $m) && !is_file($m[1])) {
                unlink($ini);
            } else {
                $present[basename($ini, '.ini')] = preg_match('/^(?:zend_)?extension=/m', $contents) === 1;
            }
        }

        return $present;
    }

    /**
     * Remove the extension installed from PIE package $package for the PHP with conf.d $confDir: its ini, its .so
     * and, when no other PHP build uses the package either, its pie.json requirement.
     *
     * @return list<string> names of the extensions removed (none: not installed)
     */
    public static function uninstall(string $phpExtDir, string $confDir, string $package): array
    {
        $found = [];
        foreach (glob($confDir . '/*.ini') ?: [] as $ini) {
            $contents = (string) file_get_contents($ini);
            if (!str_starts_with($contents, self::MARKER . $package . "\n")) {
                continue;
            }
            if (preg_match('/^;?(?:zend_)?extension=(.+)$/m', $contents, $m) && str_starts_with($m[1], $phpExtDir . '/root/')) {
                @unlink($m[1]);
            }
            unlink($ini);
            $found[] = basename($ini, '.ini');
        }

        foreach (glob($phpExtDir . '/conf.d/*/*.ini') ?: [] as $other) {
            if (str_starts_with((string) file_get_contents($other), self::MARKER . $package . "\n")) {
                return $found;
            }
        }
        foreach (glob($phpExtDir . '/pie/php*/pie.json') ?: [] as $file) {
            $json = json_decode((string) file_get_contents($file), true);
            if (isset($json['require'][$package])) {
                unset($json['require'][$package]);
                $json['require'] = (object) $json['require'];  // PIE's schema wants {} not []
                file_put_contents($file, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            }
        }

        return $found;
    }
}
