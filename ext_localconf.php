<?php

declare(strict_types=1);

defined('TYPO3') or die();

use NITSAN\NsBasetheme\Setup;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

$nsBasethemeExtConf = GeneralUtility::makeInstance(ExtensionConfiguration::class)->get('ns_basetheme');

// Load Setup.php (also defines CachingSiteSettingsService in the same file).
class_exists(Setup::class);

// FE HTML marker when enable_mask_flexform=1 so toggle 0 vs 1 is verifiable in page source.
// Does not by itself register FlexForm CTypes (that still goes through isLegacyFlexFormRegistrationEnabled).
if ((string)($nsBasethemeExtConf['enable_mask_flexform'] ?? '0') === '1') {
    $maskLoaded = ExtensionManagementUtility::isLoaded('mask');
    $contentBlocksLoaded = ExtensionManagementUtility::isLoaded('content_blocks');
    if ($maskLoaded || !$contentBlocksLoaded) {
        $maskFlexformFeStatus = 'active';
    } elseif ($contentBlocksLoaded && !$maskLoaded) {
        $maskFlexformFeStatus = 'ignored-content-blocks-without-mask';
    } else {
        $maskFlexformFeStatus = 'enabled';
    }
    ExtensionManagementUtility::addTypoScriptSetup(
        'page.headerData.1796711095 = TEXT' . LF
        . 'page.headerData.1796711095.value = <meta name="ns-basetheme-enable-mask-flexform" content="'
        . $maskFlexformFeStatus
        . '" />'
    );
}

// Replace Core SiteSettingsService so Theme Option saves also flush the pages cache group.
// ServiceProvider factories call makeInstanceForDi(); Objects map is applied there.
$GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][\TYPO3\CMS\Core\Site\SiteSettingsService::class] = [
    'className' => \NITSAN\NsBasetheme\CachingSiteSettingsService::class,
];

// Minify page.includeCSS / includeJS* (Core FE compress handlers removed in v14).
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_pagerenderer.php']['render-preProcess']['ns_basetheme_minify']
    = \NITSAN\NsBasetheme\Minifier::class . '->pageRendererPreProcess';

if (empty($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['backend']['loginBackgroundImage'])) {
    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['backend']['loginBackgroundImage']
        = 'EXT:ns_basetheme/Resources/Public/Images/BackendLogin/TYPO3-Rise-Background-2022.png';
}
