<?php

declare(strict_types=1);

defined('TYPO3') or die();

use NITSAN\NsBasetheme\NsBasethemeUtility;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

call_user_func(static function (): void {
    // enable_mask_flexform is LEGACY (see ext_conf_template.txt):
    // - Default off.
    // - On v14 Content Block themes without Mask (Agency-style) it is obsolete:
    //   isLegacyFlexFormRegistrationEnabled() returns false → no FlexForm CTypes,
    //   no FE HTML change (Content Blocks remain the source of truth).
    // - Still used for EXT:mask setups and classic FlexForm-only sites (no Content Blocks).
    $nsBasethemeUtility = GeneralUtility::makeInstance(NsBasethemeUtility::class);
    $registerFlexFormElements = $nsBasethemeUtility->isLegacyFlexFormRegistrationEnabled();

    if ($registerFlexFormElements) {
        $allComponents = $nsBasethemeUtility->getChildThemeComponents($nsBasethemeUtility->getInstalledChildTheme());

        // Keep ALL_COMPONENTS for any legacy code that still reads the constant.
        if ($allComponents !== [] && !defined('ALL_COMPONENTS')) {
            define('ALL_COMPONENTS', $allComponents);
        }

        foreach ($allComponents as $extKey => $extValue) {
            foreach ($extValue as $theComponent) {
                ExtensionManagementUtility::addTcaSelectItem(
                    'tt_content',
                    'CType',
                    [
                        'LLL:EXT:' . $extKey . '/Resources/Private/Language/locallang_db.xlf:wizard.' . $theComponent,
                        $theComponent,
                        'content-image',
                    ],
                    'header',
                    'after'
                );
            }
        }

        $typeIcon = $GLOBALS['TCA']['tt_content']['ctrl']['typeicon_classes']['textmedia'] ?? 'content-textmedia';
        foreach ($allComponents as $extKey => $extValue) {
            foreach ($extValue as $theComponent) {
                $GLOBALS['TCA']['tt_content']['ctrl']['typeicon_classes'][$theComponent] = $typeIcon;
            }
        }

        foreach ($allComponents as $extKey => $extValue) {
            foreach ($extValue as $theComponent) {
                $flexFormDs = 'FILE:EXT:' . $extKey . '/Configuration/FlexForms/' . $theComponent . '.xml';
                $GLOBALS['TCA']['tt_content']['types'][$theComponent] = [
                    'showitem' => '
                        --palette--;LLL:EXT:' . $extKey . '/Resources/Private/Language/locallang_db.xlf:palette.general;general,
                        --palette--;;visibility,
                        --palette--;LLL:EXT:' . $extKey . '/Resources/Private/Language/locallang_db.xlf:tca.tab.elements;,pi_flexform,
                        --div--;LLL:EXT:frontend/Resources/Private/Language/locallang_ttc.xlf:tabs.appearance,space_before_class,space_after_class,
                        --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:language,
                            --palette--;;language,
                        --div--;LLL:EXT:' . $extKey . '/Resources/Private/Language/locallang_db.xlf:palette.access,
                        --palette--;LLL:EXT:' . $extKey . '/Resources/Private/Language/locallang_db.xlf:palette.access;access,
                    ',
                    'columnsOverrides' => [
                        'pi_flexform' => [
                            'config' => [
                                'ds' => $flexFormDs,
                            ],
                        ],
                    ],
                ];
            }
        }

        $imageManipulation = [
            'image' => 'image',
            'textmedia' => 'assets',
            'textpic' => 'image',
        ];

        $imgLl = 'LLL:EXT:core/Resources/Private/Language/locallang_wizards.xlf:';

        foreach ($imageManipulation as $key => $value) {
            $GLOBALS['TCA']['tt_content']['types'][$key]['columnsOverrides'][$value]['config']['overrideChildTca']['columns']['crop']['config'] = [
                'type' => 'imageManipulation',
                'cropVariants' => [
                    'specialMobile' => [
                        'title' => 'ns_basetheme.db:imageManipulation.mobile',
                        'allowedAspectRatios' => [
                            'NaN' => [
                                'title' => $imgLl . 'imwizard.ratio.free',
                                'value' => 0.0,
                            ],
                        ],
                    ],
                    'specialTablet' => [
                        'title' => 'ns_basetheme.db:imageManipulation.tablet',
                        'allowedAspectRatios' => [
                            'NaN' => [
                                'title' => $imgLl . 'imwizard.ratio.free',
                                'value' => 0.0,
                            ],
                        ],
                    ],
                    'default' => [
                        'title' => 'ns_basetheme.db:imageManipulation.desktop',
                        'allowedAspectRatios' => [
                            'NaN' => [
                                'title' => $imgLl . 'imwizard.ratio.free',
                                'value' => 0.0,
                            ],
                        ],
                    ],
                ],
            ];
        }
    }

    // Special code for EXT.container (if installed)
    if (ExtensionManagementUtility::isLoaded('container')) {
        GeneralUtility::makeInstance(\B13\Container\Tca\Registry::class)->configureContainer(
            (
                new \B13\Container\Tca\ContainerConfiguration(
                    'ns_base_container',
                    'ns_basetheme.db:grid.container',
                    'ns_basetheme.db:grid.container.des',
                    [
                        [
                            ['name' => 'ns_basetheme.db:grid.content', 'colPos' => 101],
                        ],
                    ]
                )
            )
            ->setIcon('EXT:ns_basetheme/Resources/Public/Icons/Container/container.svg')
            ->setSaveAndCloseInNewContentElementWizard(false)
        );
        GeneralUtility::makeInstance(\B13\Container\Tca\Registry::class)->configureContainer(
            (
                new \B13\Container\Tca\ContainerConfiguration(
                    'ns_base_2Cols',
                    'ns_basetheme.db:grid.2column',
                    'ns_basetheme.db:grid.2column.des',
                    [
                        [
                            ['name' => 'ns_basetheme.db:grid.content', 'colPos' => 101],
                            ['name' => 'ns_basetheme.db:grid.content', 'colPos' => 102],
                        ],
                    ]
                )
            )
            ->setIcon('EXT:ns_basetheme/Resources/Public/Icons/Container/container-2col.svg')
            ->setSaveAndCloseInNewContentElementWizard(false)
        );
        GeneralUtility::makeInstance(\B13\Container\Tca\Registry::class)->configureContainer(
            (
                new \B13\Container\Tca\ContainerConfiguration(
                    'ns_base_3Cols',
                    'ns_basetheme.db:grid.3column',
                    'ns_basetheme.db:grid.3column.des',
                    [
                        [
                            ['name' => 'ns_basetheme.db:grid.content', 'colPos' => 101],
                            ['name' => 'ns_basetheme.db:grid.content', 'colPos' => 102],
                            ['name' => 'ns_basetheme.db:grid.content', 'colPos' => 103],
                        ],
                    ]
                )
            )
            ->setIcon('EXT:ns_basetheme/Resources/Public/Icons/Container/container-3col.svg')
            ->setSaveAndCloseInNewContentElementWizard(false)
        );

        GeneralUtility::makeInstance(\B13\Container\Tca\Registry::class)->configureContainer(
            (
                new \B13\Container\Tca\ContainerConfiguration(
                    'ns_base_4Cols',
                    'ns_basetheme.db:grid.4column',
                    'ns_basetheme.db:grid.4column.des',
                    [
                        [
                            ['name' => 'ns_basetheme.db:grid.content', 'colPos' => 101],
                            ['name' => 'ns_basetheme.db:grid.content', 'colPos' => 102],
                            ['name' => 'ns_basetheme.db:grid.content', 'colPos' => 103],
                            ['name' => 'ns_basetheme.db:grid.content', 'colPos' => 104],
                        ],
                    ]
                )
            )
            ->setIcon('EXT:ns_basetheme/Resources/Public/Icons/Container/container-4col.svg')
            ->setSaveAndCloseInNewContentElementWizard(false)
        );

        $nsbasethemeUtility = GeneralUtility::makeInstance(NsBasethemeUtility::class);
        $installedTheme = $nsbasethemeUtility->getInstalledChildTheme();

        $checkFile = false;
        $basePath = '';
        if ($installedTheme) {
            if (Environment::isComposerMode()) {
                $themeKey = str_replace('_', '-', $installedTheme[0]);
                $basePath = Environment::getProjectPath() . '/vendor/nitsan/' . $themeKey . '/Resources/Public/CheckBootstrapVersion';
            } else {
                $basePath = Environment::getPublicPath() . '/typo3conf/ext/' . $installedTheme[0] . '/Resources/Public/CheckBootstrapVersion';
            }
            $checkFile = @file_exists($basePath);
        }
        $CheckBootstrapVersion = '';
        if ($checkFile && $basePath !== '') {
            $CheckBootstrapVersion = (string)file_get_contents($basePath);
        }
        $grids = ['ns_base_2Cols', 'ns_base_3Cols', 'ns_base_4Cols'];
        foreach ($grids as $grid) {
            $flexFormFolder = $CheckBootstrapVersion == 'Bootstrap5'
                ? 'Container_Bootstrap5'
                : 'Container';
            $flexFormDs = 'FILE:EXT:ns_basetheme/Configuration/FlexForms/' . $flexFormFolder . '/' . $grid . '.xml';

            $GLOBALS['TCA']['tt_content']['types'][$grid]['columnsOverrides']['pi_flexform']['config']['ds'] = $flexFormDs;
            $GLOBALS['TCA']['tt_content']['types'][$grid]['showitem'] = '
                --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:general,
                    --palette--;;general,
                    header,pi_flexform;LLL:EXT:frontend/Resources/Private/Language/locallang_ttc.xlf:header.ALT.div_formlabel,
                --div--;LLL:EXT:frontend/Resources/Private/Language/locallang_ttc.xlf:tabs.appearance,
                    --palette--;;frames,
                    --palette--;;appearanceLinks,
                --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:language,
                    --palette--;;language,
                --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:access,
                    --palette--;;hidden,
                    --palette--;;access,
                --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:categories,
                    categories,
                --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:notes,
                    rowDescription,
                --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:extended,
                ';
        }
    }
});
