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
use TYPO3\CMS\Backend\Controller\Event\ModifyGenericBackendMessagesEvent;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Page\Event\AbstractBeforeAssetRenderingEvent;
use TYPO3\CMS\Core\Page\Event\BeforeJavaScriptsRenderingEvent;
use TYPO3\CMS\Core\Page\Event\BeforeStylesheetsRenderingEvent;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class AssetRendererEventListener
{
    public function __construct(
        private readonly Minifier $minifier,
        private readonly Context $context,
    ) {}

    public function beforeStyleSheetsRendering(BeforeStylesheetsRenderingEvent $event): void
    {
        $compressFile = $this->minifier->shouldMinifyStylesheets();
        $compressInline = $this->minifier->shouldMinifyInlineStylesheets();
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
        $compressFile = $this->minifier->shouldMinifyJavaScripts();
        $compressInline = $this->minifier->shouldMinifyInlineJavaScripts();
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
     * Warns admins when compress/minify toggles are on but matthiasmullie/minify is missing.
     */
    public function notifyMissingMinifyLibrary(ModifyGenericBackendMessagesEvent $event): void
    {
        if (!$this->context->getAspect('backend.user')->isAdmin()) {
            return;
        }
        if (!$this->minifier->isAnyToggleEnabled()) {
            return;
        }
        if ($this->minifier->isLibraryAvailable()) {
            return;
        }

        $event->addMessage(new FlashMessage(
            'ns_basetheme Compress/Minify is enabled, but Composer package matthiasmullie/minify is not installed. '
            . 'CSS/JS will stay uncompressed until you run: composer require matthiasmullie/minify. '
            . 'Disable the Theme Option "Compress & Minify CSS/JS" and Extension Settings → Minify toggles to clear this notice.',
            'ns_basetheme: minify library missing',
            ContextualFeedbackSeverity::WARNING,
            false
        ));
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
}
