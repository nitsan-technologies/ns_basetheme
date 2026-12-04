<?php

declare(strict_types=1);

defined('TYPO3') or die();

use NITSAN\NsBasetheme\Setup;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Utility\GeneralUtility;

GeneralUtility::makeInstance(ExtensionConfiguration::class)->get('ns_basetheme');

// Load Setup.php (also defines CachingSiteSettingsService in the same file).
class_exists(Setup::class);

// Replace Core SiteSettingsService so Theme Option saves also flush the pages cache group.
// ServiceProvider factories call makeInstanceForDi(); Objects map is applied there.
$GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][\TYPO3\CMS\Core\Site\SiteSettingsService::class] = [
    'className' => \NITSAN\NsBasetheme\CachingSiteSettingsService::class,
];

if (empty($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['backend']['loginBackgroundImage'])) {
    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['backend']['loginBackgroundImage']
        = 'EXT:ns_basetheme/Resources/Public/Images/BackendLogin/TYPO3-Rise-Background-2022.png';
}
