<?php

declare(strict_types=1);

namespace NITSAN\NsBasetheme\EventListener;

/*  | This extension is made with ❤ for TYPO3 CMS and is licensed
 *  | under GNU General Public License.
 *  |
 *  | (c) 2022-2024 Armin Vieweg <armin@v.ieweg.de>
 *  |     2023-2024 Joel Mai <mai@iwkoeln.de>
 */
use NITSAN\NsBasetheme\Minifier;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Page\Event\AbstractBeforeAssetRenderingEvent;
use TYPO3\CMS\Core\Page\Event\BeforeJavaScriptsRenderingEvent;
use TYPO3\CMS\Core\Page\Event\BeforeStylesheetsRenderingEvent;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class AssetRendererEventListener
{
    public function __construct(
        private readonly Minifier $minifier,
        private readonly ExtensionConfiguration $extensionConfiguration,
    ) {}

    public function beforeStyleSheetsRendering(BeforeStylesheetsRenderingEvent $event): void
    {
        $compressFile = $this->isCompressionEnabled('compressCss');
        $compressInline = $this->isCompressionEnabled('compressInlineCss');
        if ((!$event->isInline() && !$compressFile) || ($event->isInline() && !$compressInline)) {
            return;
        }

        $sources = $event->isInline()
            ? $event->getAssetCollector()->getInlineStyleSheets()
            : $event->getAssetCollector()->getStyleSheets();

        $assets = $this->buildMinifierAssetsArray($sources, $event);

        if (!empty($assets)) {
            $result = $this->minifier->minifyFiles($assets, Minifier::TYPE_STYLESHEET, $event->isInline(), true);
            foreach ($result as $uniqueIdentifier => $compressedAsset) {
                if ($event->isInline()) {
                    $event->getAssetCollector()->removeInlineStyleSheet($uniqueIdentifier);
                    $event->getAssetCollector()->addInlineStyleSheet(
                        $uniqueIdentifier,
                        $compressedAsset['code'],
                        $sources[$uniqueIdentifier]['attributes'],
                        $sources[$uniqueIdentifier]['options']
                    );
                } else {
                    $event->getAssetCollector()->removeStyleSheet($uniqueIdentifier);
                    // @extensionScannerIgnoreLine
                    $event->getAssetCollector()->addStyleSheet(
                        $uniqueIdentifier,
                        $compressedAsset['file'],
                        $sources[$uniqueIdentifier]['attributes'],
                        $sources[$uniqueIdentifier]['options']
                    );
                }
            }
        }
    }

    public function beforeJavaScriptsRendering(BeforeJavaScriptsRenderingEvent $event): void
    {
        $compressFile = $this->isCompressionEnabled('compressJs');
        $compressInline = $this->isCompressionEnabled('compressInlineJs');
        if ((!$event->isInline() && !$compressFile) || ($event->isInline() && !$compressInline)) {
            return;
        }

        $sources = $event->isInline()
            ? $event->getAssetCollector()->getInlineJavaScripts()
            : $event->getAssetCollector()->getJavaScripts();

        $assets = $this->buildMinifierAssetsArray($sources, $event);

        if (!empty($assets)) {
            $result = $this->minifier->minifyFiles($assets, Minifier::TYPE_JAVASCRIPT, $event->isInline(), true);
            foreach ($result as $uniqueIdentifier => $compressedAsset) {
                if ($event->isInline()) {
                    $event->getAssetCollector()->removeInlineJavaScript($uniqueIdentifier);
                    $event->getAssetCollector()->addInlineJavaScript(
                        $uniqueIdentifier,
                        $compressedAsset['code'],
                        $sources[$uniqueIdentifier]['attributes'],
                        $sources[$uniqueIdentifier]['options']
                    );
                } else {
                    $event->getAssetCollector()->removeJavaScript($uniqueIdentifier);
                    $event->getAssetCollector()->addJavaScript(
                        $uniqueIdentifier,
                        $compressedAsset['file'],
                        $sources[$uniqueIdentifier]['attributes'],
                        $sources[$uniqueIdentifier]['options']
                    );
                }
            }
        }
    }

    /**
     * Converts given assets to Minifier array. Also removes file paths from instruction set, which are not existing.
     *
     * @param array $sources
     * @param AbstractBeforeAssetRenderingEvent $event
     * @return array
     */
    private function buildMinifierAssetsArray(array $sources, AbstractBeforeAssetRenderingEvent $event): array
    {
        $assets = [];
        foreach ($sources as $uniqueIdentifier => $asset) {
            if (($asset['options']['priority'] ?? false) !== $event->isPriority()) {
                continue;
            }
            if ($event->isInline()) {
                $assets[$uniqueIdentifier] = [
                    'compress' => true,
                    'code' => $asset['source'],
                ];
            } else {
                $path = GeneralUtility::getFileAbsFileName($asset['source']);
                if ($path && file_exists($path)) {
                    $assets[$uniqueIdentifier] = [
                        'compress' => true,
                        'file' => $path,
                    ];
                }
            }
        }
        return $assets;
    }

    /**
     * Extension Settings assetCollector.* take precedence when enabled.
     * Theme Option compress_cssjs enables all types when matthiasmullie/minify is available.
     * Default remains off — no FE change until a toggle is explicitly enabled.
     */
    private function isCompressionEnabled(string $assetCollectorKey): bool
    {
        $assetCollectorConf = $this->getAssetCollectorConfiguration();
        if (!empty($assetCollectorConf[$assetCollectorKey])) {
            return true;
        }

        if (!$this->isSiteCompressCssJsEnabled()) {
            return false;
        }

        return class_exists(\MatthiasMullie\Minify\CSS::class)
            && class_exists(\MatthiasMullie\Minify\JS::class);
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
}
