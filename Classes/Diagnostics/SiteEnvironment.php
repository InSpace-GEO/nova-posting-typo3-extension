<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Diagnostics;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Package\PackageManager;

/**
 * What runs on this site: TYPO3 and PHP version, install mode and the active non-core
 * extensions with their versions. Shown on the connection screen ("Site details") so the
 * agency or support can see which extension may be involved when TYPO3 refuses a save.
 * It stays in TYPO3; it is never sent to NOVA.
 */
final class SiteEnvironment
{
    public function __construct(private readonly PackageManager $packageManager) {}

    /** @return array{typo3: string, php: string, mode: string, extensions: array<string, string>} */
    public function describe(): array
    {
        $extensions = [];
        foreach ($this->packageManager->getActivePackages() as $key => $package) {
            $meta = $package->getPackageMetaData();
            if ($meta->isFrameworkType()) {
                continue; // TYPO3 system extensions: covered by the TYPO3 version
            }
            $extensions[(string)$key] = (string)($meta->getVersion() ?: '?');
        }
        ksort($extensions);
        return [
            'typo3' => (new Typo3Version())->getVersion(),
            'php' => PHP_VERSION,
            'mode' => Environment::isComposerMode() ? 'Composer' : 'classic',
            'extensions' => $extensions,
        ];
    }

    public function summary(int $maxLength = 600): string
    {
        return self::format($this->describe(), $maxLength);
    }

    /** @param array{typo3: string, php: string, mode: string, extensions: array<string, string>} $env */
    public static function format(array $env, int $maxLength = 600): string
    {
        $head = sprintf('TYPO3 %s (%s), PHP %s; extensions: ', $env['typo3'], $env['mode'], $env['php']);
        $items = [];
        foreach ($env['extensions'] as $key => $version) {
            $items[] = $key . ' ' . $version;
        }
        if ($items === []) {
            return $head . 'none';
        }
        $text = $head . implode(', ', $items);
        if (mb_strlen($text) <= $maxLength) {
            return $text;
        }
        // Too long: keep whole entries and say how many were left out.
        $kept = [];
        foreach ($items as $i => $item) {
            $more = count($items) - $i - 1;
            $candidate = $head . implode(', ', [...$kept, $item]) . ($more > 0 ? sprintf(' … +%d more', $more) : '');
            if (mb_strlen($candidate) > $maxLength) {
                return $head . implode(', ', $kept) . sprintf(' … +%d more', count($items) - count($kept));
            }
            $kept[] = $item;
        }
        return $head . implode(', ', $kept);
    }
}
