<?php

declare(strict_types=1);

namespace NITSAN\NsBasetheme\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class PwaMiddleware implements MiddlewareInterface
{
    public const MANIFEST_NAME = 'site.webmanifest';

    protected ServerRequestInterface $request;

    public function __construct(
        private readonly PageRenderer $pageRenderer,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->request = $request;
        $this->processPwa();

        return $handler->handle($request);
    }

    protected function processPwa(): void
    {
        $configurations = $this->getConfigurations();
        if (($configurations['enabled'] ?? false) !== true && ($configurations['enabled'] ?? false) !== '1') {
            return;
        }

        $site = $this->request->getAttribute('site');
        $siteIdentifier = $site instanceof Site ? $site->getIdentifier() : '';
        $manifestFileName = $this->resolveManifestFileName($siteIdentifier);

        $manifestData = $this->prepareJsonData($configurations);
        $this->addHeaderData($configurations, $manifestData, $manifestFileName);
        $this->processFiles($manifestData, $manifestFileName);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getConfigurations(): array
    {
        $site = $this->request->getAttribute('site');
        if (!$site instanceof Site) {
            return [];
        }

        return $site->getConfiguration();
    }

    /**
     * Per-site manifest file so multi-site installs do not share one web-root file.
     * Falls back to site.webmanifest when the identifier is empty.
     */
    public function resolveManifestFileName(string $siteIdentifier): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '', $siteIdentifier) ?? '';
        if ($safe === '') {
            return self::MANIFEST_NAME;
        }

        return 'pwa-' . $safe . '.webmanifest';
    }

    /**
     * @param array<string, mixed> $configurations
     * @param array<string, mixed> $manifestData
     */
    protected function addHeaderData(array $configurations, array $manifestData, string $manifestFileName): void
    {
        $normalizedParams = $this->request->getAttribute('normalizedParams');
        if ($normalizedParams === null) {
            return;
        }

        $siteUrl = $normalizedParams->getSiteUrl();
        // Stable cache-buster: changes only when manifest content changes (not every request).
        $manifestUrl = $siteUrl . $manifestFileName . '?' . substr(hash('sha256', (string)json_encode($manifestData)), 0, 12);
        $configurationsName = htmlspecialchars((string)($configurations['name'] ?? ''));
        $configurationsIcon = $this->escapeHtmlUrl($this->sanitizePublicUrl((string)($configurations['icon'] ?? '')));
        $configurationsColor = htmlspecialchars((string)($configurations['theme_color'] ?? ''));

        $headerData = "<link rel='manifest' href='" . htmlspecialchars($manifestUrl) . "'>";
        $headerData .= '<meta name="apple-mobile-web-app-capable" content="yes">';
        $headerData .= '<meta name="apple-mobile-web-app-status-bar-style" content="black">';
        $headerData .= "<meta name='apple-mobile-web-app-title' content='{$configurationsName}'>";
        if ($configurationsIcon !== '') {
            $headerData .= "<link rel='apple-touch-icon' href='{$configurationsIcon}'>";
            $headerData .= "<meta name='msapplication-TileImage' content='{$configurationsIcon}'>";
        }
        $headerData .= "<meta name='theme-color' content='{$configurationsColor}'>";
        $headerData .= "<meta name='msapplication-TileColor' content='{$configurationsColor}'>";
        $this->pageRenderer->addHeaderData($headerData);
    }

    /**
     * @param array<string, mixed> $configurations
     * @return array<string, mixed>
     */
    public function prepareJsonData(array $configurations): array
    {
        $data = [
            'short_name' => (string)($configurations['short_name'] ?? ''),
            'name' => (string)($configurations['name'] ?? ''),
            'icons' => [
                [
                    'src' => $this->sanitizePublicUrl((string)($configurations['icon_192'] ?? '')),
                    'sizes' => '192x192',
                    'type' => (string)($configurations['icon_192_type'] ?? ''),
                    'density' => 4,
                ],
                [
                    'src' => $this->sanitizePublicUrl((string)($configurations['icon_512'] ?? '')),
                    'sizes' => '512x512',
                    'type' => (string)($configurations['icon_512_type'] ?? ''),
                ],
                [
                    'src' => $this->sanitizePublicUrl((string)($configurations['icon_144'] ?? '')),
                    'sizes' => '144x144',
                    'type' => (string)($configurations['icon_144_type'] ?? ''),
                    'purpose' => 'maskable',
                ],
            ],
            'start_url' => $this->sanitizeManifestPath((string)($configurations['start_url'] ?? ''), '/'),
            'background_color' => (string)($configurations['background_color'] ?? ''),
            'display' => (string)($configurations['display'] ?? ''),
            'scope' => $this->sanitizeManifestPath((string)($configurations['scope'] ?? ''), '/'),
            'theme_color' => (string)($configurations['theme_color'] ?? ''),
        ];

        if (!empty($configurations['ss_icon_desktop'])) {
            $data['screenshots'][] = [
                'src' => $this->sanitizePublicUrl((string)$configurations['ss_icon_desktop']),
                'sizes' => (string)($configurations['ss_icon_size_desktop'] ?? ''),
                'type' => (string)($configurations['ss_icon_desktop_type'] ?? ''),
                'form_factor' => 'wide',
                'label' => 'For Desktop',
            ];
        }
        if (!empty($configurations['ss_icon_mobile'])) {
            $data['screenshots'][] = [
                'src' => $this->sanitizePublicUrl((string)$configurations['ss_icon_mobile']),
                'sizes' => (string)($configurations['ss_icon_size_mobile'] ?? ''),
                'type' => (string)($configurations['ss_icon_mobile_type'] ?? ''),
                'form_factor' => 'narrow',
                'label' => 'For Mobile',
            ];
        }

        return $data;
    }

    /**
     * Writes the site-specific manifest only when missing or content changed.
     * Default icons are copied only when fileadmin/pwa is empty (not on every request).
     *
     * @param array<string, mixed> $data
     */
    public function processFiles(array $data, string $manifestFileName = self::MANIFEST_NAME): void
    {
        $pwaFileadminPath = Environment::getPublicPath() . '/fileadmin/pwa';
        if (!is_dir($pwaFileadminPath) && !GeneralUtility::mkdir($pwaFileadminPath) && !is_dir($pwaFileadminPath)) {
            return;
        }

        if ($this->isDirectoryEmpty($pwaFileadminPath)) {
            $iconSource = Environment::isComposerMode()
                ? Environment::getProjectPath() . '/vendor/nitsan/ns-basetheme/Resources/Public/pwa/icons/'
                : Environment::getPublicPath() . '/typo3conf/ext/ns_basetheme/Resources/Public/pwa/icons/';
            $this->copyfolder($iconSource, $pwaFileadminPath . '/');
        }

        $jsonFile = Environment::getPublicPath() . '/' . $manifestFileName;
        $encoded = (string)json_encode($data);
        if (!$this->manifestNeedsUpdate($jsonFile, $encoded)) {
            return;
        }
        GeneralUtility::writeFile($jsonFile, $encoded);
    }

    public function manifestNeedsUpdate(string $jsonFile, string $encoded): bool
    {
        if (!is_file($jsonFile)) {
            return true;
        }
        $existing = @file_get_contents($jsonFile);
        return $existing === false || $existing !== $encoded;
    }

    /**
     * Copy default PWA icons only when the destination file is missing.
     * Preserves any custom files already present under fileadmin/pwa/.
     */
    public function copyfolder(string $from, string $to, string $ext = '*'): void
    {
        if (!is_dir($from)) {
            return;
        }
        if (!is_dir($to) && !@mkdir($to, 0775, true) && !is_dir($to)) {
            return;
        }

        $all = glob($from . $ext, GLOB_MARK) ?: [];
        foreach ($all as $entry) {
            $name = basename($entry);
            if (is_dir($entry)) {
                $this->copyfolder($from . $name . '/', $to . $name . '/');
                continue;
            }
            $target = $to . $name;
            if (is_file($target)) {
                continue;
            }
            @copy($entry, $target);
        }
    }

    /**
     * Allow relative and http(s) URLs used by existing site configs; block script schemes.
     * Returns the raw safe URL for JSON (json_encode handles escaping).
     */
    public function sanitizePublicUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || preg_match('#^(javascript|data|vbscript):#i', $url) === 1) {
            return '';
        }

        return $url;
    }

    /**
     * Restrict start_url / scope to same-document relative paths (or same-host http(s)).
     */
    public function sanitizeManifestPath(string $value, string $default = '/'): string
    {
        $value = trim($value);
        if ($value === '') {
            return $default;
        }
        if (preg_match('#^(javascript|data|vbscript):#i', $value) === 1) {
            return $default;
        }

        // Relative app path: /camino/ — reject protocol-relative //evil
        if (str_starts_with($value, '/') && !str_starts_with($value, '//')) {
            return $value;
        }

        if (preg_match('#^https?://#i', $value) !== 1) {
            return $default;
        }

        $host = parse_url($value, PHP_URL_HOST);
        $path = parse_url($value, PHP_URL_PATH);
        $requestHost = $this->requestHost();
        if ($host === null || $host === '' || $requestHost === '' || strcasecmp((string)$host, $requestHost) !== 0) {
            return $default;
        }

        return is_string($path) && $path !== '' ? $path : $default;
    }

    protected function escapeHtmlUrl(string $url): string
    {
        return $url === '' ? '' : htmlspecialchars($url, ENT_QUOTES | ENT_HTML5);
    }

    protected function isDirectoryEmpty(string $directory): bool
    {
        if (!is_dir($directory)) {
            return true;
        }
        $entries = scandir($directory);
        if ($entries === false) {
            return true;
        }
        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                return false;
            }
        }

        return true;
    }

    protected function requestHost(): string
    {
        if (!isset($this->request)) {
            return '';
        }
        $normalizedParams = $this->request->getAttribute('normalizedParams');
        if ($normalizedParams === null) {
            return '';
        }

        return (string)$normalizedParams->getHttpHost();
    }
}
