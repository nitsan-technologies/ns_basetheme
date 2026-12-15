<?php

declare(strict_types=1);

namespace NITSAN\NsBasetheme;

use TYPO3\CMS\Backend\Controller\Event\ModifyNewContentElementWizardItemsEvent;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Package\PackageManager;
use TYPO3\CMS\Core\Page\AssetCollector;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class NsBasethemeUtility
{
    public function __construct(
        private readonly PackageManager $packageManager,
        private readonly AssetCollector $assetCollector,
        private readonly ExtensionConfiguration $extensionConfiguration,
    ) {}

    /**
     * Whether legacy FlexForm CType registration / wizard items should run.
     *
     * Obsolete on v14 Content Block themes without Mask (Agency-style): even if the
     * Extension Setting is enabled, registration is skipped so FE/BE stay CB-first.
     * Still honored for EXT:mask setups and for classic FlexForm-only sites (no CB).
     */
    public function isLegacyFlexFormRegistrationEnabled(): bool
    {
        try {
            $enabled = (string)($this->extensionConfiguration->get('ns_basetheme')['enable_mask_flexform'] ?? '0') === '1';
        } catch (\Throwable) {
            return false;
        }
        if (!$enabled) {
            return false;
        }

        $maskLoaded = ExtensionManagementUtility::isLoaded('mask');
        $contentBlocksLoaded = ExtensionManagementUtility::isLoaded('content_blocks');

        // Content Blocks without Mask: setting is legacy/obsolete — no registration.
        if ($contentBlocksLoaded && !$maskLoaded) {
            return false;
        }

        return true;
    }

    /**
     * Adds legacy FlexForm custom elements to the new-content wizard when enabled.
     */
    public function addFlexFormElementsToWizard(ModifyNewContentElementWizardItemsEvent $event): void
    {
        if (!$this->isLegacyFlexFormRegistrationEnabled()) {
            return;
        }

        $allComponents = $this->getChildThemeComponents($this->getInstalledChildTheme());
        if ($allComponents === []) {
            return;
        }

        if (!$event->hasWizardItem('extra')) {
            $event->setWizardItem('extra', [
                'header' => 'Custom Elements',
            ]);
        }

        foreach ($allComponents as $extKey => $components) {
            foreach ($components as $theComponent) {
                $title = sprintf('LLL:EXT:%s/Resources/Private/Language/locallang_db.xlf:wizard.%s', $extKey, $theComponent);
                $event->setWizardItem(
                    'extra_' . $theComponent,
                    [
                        'iconIdentifier' => str_replace('_', '-', $theComponent),
                        'title' => $title,
                        'description' => $title . '.desc',
                        'defaultValues' => [
                            'CType' => $theComponent,
                        ],
                    ],
                    ['after' => 'extra']
                );
            }
        }
    }

    public function getInstalledChildTheme(): array
    {
        $arrAllExtensions = [];
        $activePackages = $this->packageManager->getActivePackages();
        foreach ($activePackages as $package) {
            $packageKey = $package->getPackageKey();
            if (str_starts_with($packageKey, 'ns_theme_')) {
                $arrAllExtensions[] = $packageKey;
            }
        }

        return $arrAllExtensions;
    }

    /**
     * Discover FlexForm-based custom elements from ns_basetheme + active ns_theme_* extensions.
     * Replaces the historical ALL_COMPONENTS constant.
     *
     * @param list<string> $arrAllExtensions
     * @return array<string, list<string>>
     */
    public function getChildThemeComponents(array $arrAllExtensions = []): array
    {
        if ($arrAllExtensions === []) {
            $arrAllExtensions = $this->getInstalledChildTheme();
        }

        $arrAllComponents = [];
        $baseFlexFormPath = $this->getDirectoryPath('ns_basetheme', 'Configuration/FlexForms');
        if (is_dir($baseFlexFormPath)) {
            $scanned = scandir($baseFlexFormPath);
            if (is_array($scanned)) {
                $arrAllComponents['ns_basetheme'] = $scanned;
            }
        }

        foreach ($arrAllExtensions as $extKey) {
            if (!str_starts_with($extKey, 'ns_theme_')) {
                continue;
            }
            $directoryPath = $this->getDirectoryPath($extKey, 'Configuration/FlexForms');
            if (!is_dir($directoryPath)) {
                continue;
            }
            $scanned = scandir($directoryPath);
            if (is_array($scanned)) {
                $arrAllComponents[$extKey] = $scanned;
            }
        }

        // Keep EXT:ns_theme_extend last (historical merge order).
        if (array_key_exists('ns_theme_extend', $arrAllComponents)) {
            $themeExtend = $arrAllComponents['ns_theme_extend'];
            unset($arrAllComponents['ns_theme_extend']);
            $arrAllComponents['ns_theme_extend'] = $themeExtend;
        }

        $allComponents = [];
        foreach ($arrAllComponents as $extKey => $extValue) {
            if (!is_array($extValue)) {
                continue;
            }
            foreach ($extValue as $value) {
                if ($value === '.' || $value === '..' || !str_contains((string)$value, '.xml')) {
                    continue;
                }
                $theComponentName = str_replace('.xml', '', (string)$value);
                if ($theComponentName !== '') {
                    $allComponents[$extKey][] = $theComponentName;
                }
            }
        }

        return $allComponents;
    }

    public function setupBackendPreviewCssJs(array $arrAllExtensions, string $siteRoot): void
    {
        if ($arrAllExtensions === []) {
            return;
        }

        $basethemeKey = 'ns_basetheme';
        $renderer = $this->assetCollector;

        foreach ($arrAllExtensions as $extKey) {
            $rExtkey = $extKey;
            if (Environment::isComposerMode()) {
                $basethemeKey = str_replace('_', '-', $basethemeKey);
                $extKey = str_replace('_', '-', $extKey);
            }

            if (!str_starts_with($rExtkey, 'ns_theme_')) {
                continue;
            }

            $css = $siteRoot . $extKey . '/Resources/Public/css/Backend.css';
            if (file_exists($css)) {
                $renderer->addStyleSheet('Base', 'EXT:ns_basetheme/Resources/Public/css/Backend.css');
            }

            $jsNaBaseThemeImagePreview = $siteRoot . $basethemeKey . '/Resources/Public/JavaScript/ImagePreview.js';
            if (file_exists($jsNaBaseThemeImagePreview)) {
                $renderer->addJavaScript('Bastheme-ImagePreview-Js', 'EXT:ns_basetheme/Resources/Public/JavaScript/ImagePreview.js');
            }

            $js = $siteRoot . $extKey . '/Resources/Public/Backend/JavaScript/ThemeBackend.js';
            if (file_exists($js)) {
                $renderer->addJavaScript('ChildbaseJS', 'EXT:' . $rExtkey . '/Resources/Public/Backend/JavaScript/ThemeBackend.js');
            }

            $jsNaBaseThemeBackend = $siteRoot . $basethemeKey . '/Resources/Public/JavaScript/Backend.js';
            if (file_exists($jsNaBaseThemeBackend)) {
                $renderer->addJavaScript('Bastheme-Backend-Js', 'EXT:ns_basetheme/Resources/Public/JavaScript/Backend.js');
            }

            $childCss = $siteRoot . $extKey . '/Resources/Public/Backend/Css/Backend.css';
            if (file_exists($childCss)) {
                $renderer->addStyleSheet('Childbase', 'EXT:' . $rExtkey . '/Resources/Public/Backend/Css/Backend.css');
            }
        }
    }

    /**
     * @param array<string, array<int, string>> $allComponents
     * @param bool $skipContentBlockEquivalents When false, all FlexForm components are listed
     *                                          (used when enable_mask_flexform explicitly enables them).
     */
    public function prepareWizardPageTSConfig(array $allComponents, bool $skipContentBlockEquivalents = true): string
    {
        $collectComponent = '';
        $listComponent = '';
        $contentBlockIdentifiers = $skipContentBlockEquivalents
            ? $this->getContentBlockIdentifiers($allComponents)
            : [];

        foreach ($allComponents as $extKey => $extValue) {
            if (!is_array($extValue) || $extValue === []) {
                continue;
            }
            foreach ($extValue as $theComponent) {
                if (in_array($theComponent, $contentBlockIdentifiers, true)) {
                    continue;
                }

                $iconIdentifier = str_replace('_', '-', (string)$theComponent);
                $collectComponent .= '
                        ' . $theComponent . ' {
                            iconIdentifier = ' . $iconIdentifier . '
                            title = LLL:EXT:' . $extKey . '/Resources/Private/Language/locallang_db.xlf:wizard.' . $theComponent . '
                            description = LLL:EXT:' . $extKey . '/Resources/Private/Language/locallang_db.xlf:wizard.' . $theComponent . '.desc
                            tt_content_defValues {
                                CType = ' . $theComponent . '
                            }
                        }
                        ';
                $listComponent .= $theComponent . ',';
            }
        }

        return '
            # Add new custom wizard for our Components
            mod.wizards.newContentElement.wizardItems.extra {
            header = Custom Elements
            icon =
            elements {
                    ' . $collectComponent . '
            }
            show := addToList(' . $listComponent . ')
            }
        ';
    }

    public function setupComponentWiseTypoScript(array $allComponents): string
    {
        unset($allComponents);
        return '';
    }

    public function getDirectoryPath(string $extensionKey, string $pathName): string
    {
        if (Environment::isComposerMode()) {
            $extensionKey = str_replace('_', '-', $extensionKey);
            return Environment::getProjectPath() . '/vendor/nitsan/' . $extensionKey . '/' . $pathName;
        }

        return Environment::getPublicPath() . '/typo3conf/ext/' . $extensionKey . '/' . $pathName;
    }

    /**
     * FlexForm component names that already have a Content Block equivalent.
     * Used so Content Blocks stay the v14 source of truth unless the toggle
     * explicitly re-enables legacy FlexForm CTypes.
     *
     * @param array<string, array<int, string>> $allComponents
     * @return list<string>
     */
    public function getContentBlockIdentifiers(array $allComponents): array
    {
        $contentBlockIdentifiers = [];
        try {
            $contentBlocksLoaded = ExtensionManagementUtility::isLoaded('content_blocks');
        } catch (\Throwable) {
            $contentBlocksLoaded = false;
        }
        if (!$contentBlocksLoaded) {
            return $contentBlockIdentifiers;
        }

        foreach ($allComponents as $extKey => $extValue) {
            foreach ($extValue as $theComponent) {
                $candidates = [
                    (string)$theComponent,
                    str_replace('_', '-', (string)$theComponent),
                ];
                foreach (array_unique($candidates) as $folderName) {
                    $contentBlockConfigPath = GeneralUtility::getFileAbsFileName(
                        'EXT:' . $extKey . '/ContentBlocks/ContentElements/' . $folderName . '/config.yaml'
                    );
                    if (!$contentBlockConfigPath || !file_exists($contentBlockConfigPath)) {
                        continue;
                    }
                    // Skip the FlexForm component name itself when a CB folder exists.
                    $contentBlockIdentifiers[] = (string)$theComponent;
                    $configContent = (string)file_get_contents($contentBlockConfigPath);
                    if (preg_match('/^typeName:\s*([a-zA-Z0-9_]+)/m', $configContent, $matches)) {
                        $contentBlockIdentifiers[] = $matches[1];
                    }
                    break;
                }
            }
        }

        return array_values(array_unique($contentBlockIdentifiers));
    }
}
