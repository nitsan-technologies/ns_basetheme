<?php

declare(strict_types=1);

namespace NITSAN\NsBasetheme;

/*  | This extension is made with ❤ for TYPO3 CMS and is licensed
 *  | under GNU General Public License.
 *  |
 *  | (c) 2016-2024 Armin Vieweg <armin@v.ieweg.de>
 *  |     2023 Joel Mai <mai@iwkoeln.de>
 */
use MatthiasMullie\Minify;
use NITSAN\NsBasetheme\Helper\ResourceCompressorPath;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Minifier for JS and CSS
 * using "matthiasmullie/minify" library
 *
 * Also resolves Theme Option + Extension Settings minify toggles
 * (defaults stay off; library remains optional via Composer suggest).
 */
class Minifier
{
    public const TYPE_STYLESHEET = 'CSS';
    public const TYPE_JAVASCRIPT = 'JS';

    public function __construct(
        private readonly ResourceCompressorPath $resourceCompressor,
        private readonly ExtensionConfiguration $extensionConfiguration,
    ) {}

    public function isLibraryAvailable(): bool
    {
        return class_exists(\MatthiasMullie\Minify\CSS::class)
            && class_exists(\MatthiasMullie\Minify\JS::class);
    }

    public function isAnyToggleEnabled(): bool
    {
        return $this->isSiteCompressCssJsEnabled()
            || $this->isCompressCssJsEnabledOnAnySite()
            || $this->isExtensionToggleEnabled('compressCss')
            || $this->isExtensionToggleEnabled('compressInlineCss')
            || $this->isExtensionToggleEnabled('compressJs')
            || $this->isExtensionToggleEnabled('compressInlineJs');
    }

    /**
     * Stylesheets from AssetCollector and page.includeCSS / cssLibs.
     */
    public function shouldMinifyStylesheets(): bool
    {
        if (!$this->isLibraryAvailable()) {
            return false;
        }
        if ($this->isExtensionToggleEnabled('compressCss')) {
            return true;
        }
        return $this->isSiteCompressCssJsEnabled();
    }

    /**
     * JavaScript from AssetCollector and page.includeJS* / jsLibs.
     */
    public function shouldMinifyJavaScripts(): bool
    {
        if (!$this->isLibraryAvailable()) {
            return false;
        }
        if ($this->isExtensionToggleEnabled('compressJs')) {
            return true;
        }
        return $this->isSiteCompressCssJsEnabled();
    }

    public function shouldMinifyInlineStylesheets(): bool
    {
        if (!$this->isLibraryAvailable()) {
            return false;
        }
        if ($this->isExtensionToggleEnabled('compressInlineCss')) {
            return true;
        }
        return $this->isSiteCompressCssJsEnabled();
    }

    public function shouldMinifyInlineJavaScripts(): bool
    {
        if (!$this->isLibraryAvailable()) {
            return false;
        }
        if ($this->isExtensionToggleEnabled('compressInlineJs')) {
            return true;
        }
        return $this->isSiteCompressCssJsEnabled();
    }

    /**
     * PageRenderer render-preProcess: minify page.includeCSS / includeJS* when toggles are on.
     * Core FE compress handlers were removed in v14 (Breaking #108055); this replaces that path.
     *
     * @param array<string, mixed> $params
     */
    public function pageRendererPreProcess(array &$params, mixed $ref = null): void
    {
        if ($this->shouldMinifyStylesheets()) {
            if (!empty($params['cssLibs']) && is_array($params['cssLibs'])) {
                $params['cssLibs'] = $this->minifyPageRendererFiles($params['cssLibs'], self::TYPE_STYLESHEET);
            }
            if (!empty($params['cssFiles']) && is_array($params['cssFiles'])) {
                $params['cssFiles'] = $this->minifyPageRendererFiles($params['cssFiles'], self::TYPE_STYLESHEET);
            }
        }
        if ($this->shouldMinifyJavaScripts()) {
            if (!empty($params['jsLibs']) && is_array($params['jsLibs'])) {
                $params['jsLibs'] = $this->minifyPageRendererFiles($params['jsLibs'], self::TYPE_JAVASCRIPT);
            }
            if (!empty($params['jsFiles']) && is_array($params['jsFiles'])) {
                $params['jsFiles'] = $this->minifyPageRendererFiles($params['jsFiles'], self::TYPE_JAVASCRIPT);
            }
            if (!empty($params['jsFooterFiles']) && is_array($params['jsFooterFiles'])) {
                $params['jsFooterFiles'] = $this->minifyPageRendererFiles($params['jsFooterFiles'], self::TYPE_JAVASCRIPT);
            }
        }
    }

    /**
     * @param array<string, array<string, mixed>> $files
     * @return array<string, array<string, mixed>>
     */
    private function minifyPageRendererFiles(array $files, string $type): array
    {
        $prepared = [];
        foreach ($files as $key => $config) {
            if (!is_array($config)) {
                continue;
            }
            $file = (string)($config['file'] ?? '');
            // Skip already-minified vendor bundles and non-local URLs.
            if ($file === '' || preg_match('/\.min\.(css|js)(\?|$)/i', $file) || preg_match('#^(https?:)?//#i', $file)) {
                $prepared[$key] = $config;
                continue;
            }
            $config['compress'] = true;
            $prepared[$key] = $config;
        }

        return $this->minifyFiles($prepared, $type, false, true);
    }

    /**
     * Method called by "jsCompressHandler"
     */
    public function minifyJavaScript(array &$parameters): void
    {
        $parameters['jsLibs'] = $this->minifyFiles($parameters['jsLibs']);
        $parameters['jsFiles'] = $this->minifyFiles($parameters['jsFiles']);
        $parameters['jsFooterFiles'] = $this->minifyFiles($parameters['jsFooterFiles']);
        $parameters['jsInline'] = $this->minifyFiles($parameters['jsInline'], self::TYPE_JAVASCRIPT, true);
        $parameters['jsFooterInline'] = $this->minifyFiles($parameters['jsFooterInline'], self::TYPE_JAVASCRIPT, true);
    }

    /**
     * Method called by "cssCompressHandler"
     */
    public function minifyStylesheet(array &$parameters): void
    {
        $parameters['cssLibs'] = $this->minifyFiles($parameters['cssLibs'], self::TYPE_STYLESHEET);
        $parameters['cssFiles'] = $this->minifyFiles($parameters['cssFiles'], self::TYPE_STYLESHEET);
        $parameters['cssInline'] = $this->minifyFiles($parameters['cssInline'], self::TYPE_STYLESHEET);
    }

    /**
     * Minifies given files
     */
    public function minifyFiles(
        array $files,
        string $type = self::TYPE_JAVASCRIPT,
        bool $isInline = false,
        bool $isAssetCollector = false
    ): array {
        $filesAfterCompression = [];
        $minifierClassName = '\\MatthiasMullie\\Minify\\' . $type;
        if (!class_exists($minifierClassName)) {
            return $files;
        }

        foreach ($files as $key => $config) {
            // Do not proceed, if compression is disabled for current file
            if (!$config['compress']) {
                $filesAfterCompression[$key] = $config;
                continue;
            }

            // If key "code" is existing, this is not a file, it's inline code
            if (array_key_exists('code', $config)) {
                /** @var Minify\CSS|Minify\JS $minifier */
                $minifier = new $minifierClassName();
                if ($type === self::TYPE_STYLESHEET) {
                    $minifier->setImportExtensions([]);
                }
                $code = $config['code'];
                if ($type === self::TYPE_STYLESHEET) {
                    $code = $this->compressCss($code);
                }
                $minifier->add($code);

                // Trailing ";" only for inline JS (CSS would become ".rule{…};").
                $minified = $minifier->minify();
                if ($isInline && $type === self::TYPE_JAVASCRIPT) {
                    $minified .= ';';
                }
                $config['code'] = $minified;
                $config['compress'] = false;
                $filesAfterCompression[$key] = $config;
                continue;
            }

            // Process with file and build target filename for minified result
            $sitePath = $this->getSitePath();
            $targetFilename = $this->generateTargetFilename($config['file'], $isAssetCollector);

            // Compress the file
            /** @var Minify\CSS|Minify\JS $minifier */
            $minifier = new $minifierClassName();
            $sourceFilePath = GeneralUtility::getFileAbsFileName($config['file']);

            if (!file_exists($sourceFilePath)) {
                // Do not proceed, if file is missing
                $filesAfterCompression[$key] = $config;
                continue;
            }

            // Check for gzipped assets
            $file = fopen($sourceFilePath, 'rb');
            $firstBytes = fread($file, 2);
            fclose($file);
            if ($firstBytes === "\x1F\x8B") {
                // Do not proceed, if given asset is gzipped
                $filesAfterCompression[$key] = $config;
                continue;
            }

            if ($type === self::TYPE_STYLESHEET) {
                $minifier->setImportExtensions([]);
            }
            $minifier->add($sourceFilePath);

            // FE.compressionLevel / Core gzip asset delivery was removed in TYPO3 v14 (Breaking #107943).
            $minifier->minify($sitePath . $targetFilename);

            if ($type === self::TYPE_STYLESHEET) {
                $minifiedCss = file_get_contents($sitePath . $targetFilename);
                if (!$isInline) {
                    $relativeSourceFilePath = substr($sourceFilePath, strlen($sitePath));
                    $minifiedCss = $this->resourceCompressor->fixRelativeUrlPathsInCssCode($minifiedCss, $relativeSourceFilePath);
                }
                file_put_contents($sitePath . $targetFilename, $this->compressCss($minifiedCss));
            }

            $config['compress'] = false;
            $config['file'] = $targetFilename;

            $filesAfterCompression[$isAssetCollector ? $key : $targetFilename] = $config;
        }
        return $filesAfterCompression;
    }

    private function isExtensionToggleEnabled(string $assetCollectorKey): bool
    {
        $conf = $this->getAssetCollectorConfiguration();
        return !empty($conf[$assetCollectorKey]);
    }

    private function isSiteCompressCssJsEnabled(): bool
    {
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        if (!$request instanceof ServerRequestInterface) {
            return false;
        }
        $site = $request->getAttribute('site');
        if (!$site instanceof Site) {
            return false;
        }
        try {
            return (bool)$site->getSettings()->get('ns_basetheme.website.settings.compress_cssjs', false);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Backend / CLI: Theme Option may be on for a site even when the request has no site attribute.
     */
    private function isCompressCssJsEnabledOnAnySite(): bool
    {
        try {
            foreach (GeneralUtility::makeInstance(SiteFinder::class)->getAllSites() as $site) {
                if ((bool)$site->getSettings()->get('ns_basetheme.website.settings.compress_cssjs', false)) {
                    return true;
                }
            }
        } catch (\Throwable) {
            return false;
        }
        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function getAssetCollectorConfiguration(): array
    {
        try {
            $extensionConfiguration = $this->extensionConfiguration->get('ns_basetheme');
        } catch (\Throwable) {
            return [];
        }
        return is_array($extensionConfiguration['assetCollector'] ?? null)
            ? $extensionConfiguration['assetCollector']
            : [];
    }

    private function getSitePath(): string
    {
        return Environment::getPublicPath() . DIRECTORY_SEPARATOR;
    }

    private function generateTargetFilename(string $filepath, bool $isAssetCollector): string
    {
        $compressorPath = $this->resolveCompressorRelativePath();
        $absoluteCompressorDir = $this->getSitePath() . $compressorPath;
        if (!is_dir($absoluteCompressorDir)) {
            GeneralUtility::mkdir_deep($absoluteCompressorDir);
        }
        $pathInfo = pathinfo($filepath);
        $pathInfoFilename = $pathInfo['filename'];
        if ($isAssetCollector) {
            $pathInfoFilename .= '-' . md5($filepath);
        }

        return $compressorPath . $pathInfoFilename . '-min.' . $pathInfo['extension'];
    }

    /**
     * Ensures a public-relative directory (defensive if an absolute path is ever injected).
     */
    private function resolveCompressorRelativePath(): string
    {
        $compressorPath = str_replace('\\', '/', (string)$this->resourceCompressor);
        $publicPath = rtrim(str_replace('\\', '/', Environment::getPublicPath()), '/') . '/';
        if (str_starts_with($compressorPath, $publicPath)) {
            $compressorPath = substr($compressorPath, strlen($publicPath));
        }
        $compressorPath = ltrim($compressorPath, '/');
        if ($compressorPath === '') {
            $compressorPath = 'typo3temp/assets/';
        }

        return rtrim($compressorPath, '/') . '/';
    }

    /**
     * Applies TYPO3's default minifier to CSS code
     *
     * @see \TYPO3\CMS\Core\Resource\ResourceCompressor::compressCssFile
     */
    private function compressCss(string $cssCode): string
    {
        $cssCode = str_replace(CR, '', $cssCode);
        // Strip any and all carriage returns.
        // Match and process strings, comments and everything else, one chunk at a time.
        // To understand this regex, read: "Mastering Regular Expressions 3rd Edition" chapter 6.
        $compressedCss = preg_replace_callback(
            '%
				# One-regex-to-rule-them-all! - version: 20100220_0100
				# Group 1: Match a double quoted string.
				("[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+") |  # or...
				# Group 2: Match a single quoted string.
				(\'[^\'\\\\]*+(?:\\\\.[^\'\\\\]*+)*+\') |  # or...
				# Group 3: Match a regular non-MacIE5-hack comment.
				(/\\*[^\\\\*]*+\\*++(?:[^\\\\*/][^\\\\*]*+\\*++)*+/) |  # or...
				# Group 4: Match a MacIE5-type1 comment.
				(/\\*(?:[^*\\\\]*+\\**+(?!/))*+\\\\[^*]*+\\*++(?:[^*/][^*]*+\\*++)*+/(?<!\\\\\\*/)) |  # or...
				# Group 5: Match a MacIE5-type2 comment.
				(/\\*[^*]*\\*+(?:[^/*][^*]*\\*+)*/(?<=\\\\\\*/))  # folllowed by...
				# Group 6: Match everything up to final closing regular comment
				([^/]*+(?:(?!\\*)/[^/]*+)*?)
				%Ssx',
            [self::class, 'compressCssPregCallback'],
            $cssCode
        );

        // Strip leading whitespace
        $compressedCss = preg_replace('/[ \\t]*+\\n\\s*+/S', "\n", ltrim($compressedCss));

        // Consolidate multi-lines space
        return preg_replace('/(?<!\\s)\\s*+$/S', "\n", $compressedCss);
    }

    /**
     * Callback function for preg_replace
     * Copy from TYPO3 CMS, where it is deprecated since version 7, and removed in version 8
     *
     * @see \TYPO3\CMS\Core\Resource\ResourceCompressor::compressCssFile
     */
    private function compressCssPregCallback(array $matches): string
    {
        if ($matches[1]) {
            // Group 1: Double quoted string.
            return $matches[1];
        }
        if ($matches[2]) {
            // Group 2: Single quoted string.
            return $matches[2];
        }
        if ($matches[3]) {
            // Group 3: Regular non-MacIE5-hack comment.
            return "\n";
        }
        if ($matches[4]) {
            // Group 4: MacIE5-hack-type-1 comment.
            return "\n" . '/*\\T1*/' . "\n";
        }
        if ($matches[5]) {
            // Group 5,6,7: MacIE5-hack-type-2 comment
            $matches[6] = preg_replace('/\\s++([+>{};,)])/S', '$1', $matches[6]);
            // Clean pre-punctuation.
            $matches[6] = preg_replace('/([+>{}:;,(])\\s++/S', '$1', $matches[6]);
            // Clean post-punctuation.
            $matches[6] = preg_replace('/;?\\}/S', '}' . "\n", $matches[6]);

            return "\n" . '/*T2\\*/' . $matches[6] . "\n" . '/*T2E*/' . "\n";
        }
        if ($matches[8]) {
            // Group 8: calc function (see http://www.w3.org/TR/2006/WD-css3-values-20060919/#calc)
            return 'calc' . $matches[8];
        }
        if (isset($matches[9])) {
            // Group 9: Non-string, non-comment. Safe to clean whitespace here.
            $matches[9] = ltrim($matches[9]);
            // Strip all leading whitespace.
            $matches[9] = rtrim($matches[9]);
            // Strip all trailing whitespace.
            $matches[9] = preg_replace('/\\s{2,}+/', ' ', $matches[9]);
            // Consolidate multiple whitespace.
            $matches[9] = preg_replace('/\\s++([+>{};,)])/S', '$1', $matches[9]);
            // Clean pre-punctuation.
            $matches[9] = preg_replace('/([+>{}:;,(])\\s++/S', '$1', $matches[9]);
            // Clean post-punctuation.
            $matches[9] = preg_replace('/;?\\}/S', '}' . "\n", $matches[9]);

            return $matches[9];
        }

        return $matches[0] . "\n" . '/* ERROR! Unexpected _proccess_css_minify() parameter */' . "\n";
    }
}
