<?php

declare(strict_types=1);

namespace NITSAN\NsBasetheme;

use NITSAN\NsLicense\Service\LicenseService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Package\PackageManager;
use TYPO3\CMS\Core\Settings\Type\StringType;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteSettingsService;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Handles post-activation / site-import setup for NITSAN packages.
 *
 * Invoked from two distinct lifecycle events (both required):
 * - AfterPackageActivationEvent (PackageActivationSiteImportListener)
 * - AfterExtensionSiteFilesHaveBeenImportedEvent (this class tagged in Services.yaml)
 *
 * Site import is idempotent: existing destination config skips a second copy.
 */
class Setup
{
    protected string $siteRoot = '';

    protected LoggerInterface $logger;

    public function __construct(
        private readonly PackageManager $packageManager,
        private readonly LicenseService $licenseService,
        LogManager $logManager,
    ) {
        $this->logger = $logManager->getLogger(self::class);
    }

    public function executeOnSignalAfter(mixed $extname = null): void
    {
        if (is_object($extname) && method_exists($extname, 'getPackageKey')) {
            $extname = $extname->getPackageKey();
        }

        $extname = (string)$extname;
        if ($extname === '' || !$this->shouldHandleExtension($extname)) {
            return;
        }

        $this->siteRoot = Environment::getPublicPath();
        $packageName = str_replace('_', '-', $extname);
        $extFolder = Environment::isComposerMode()
            ? Environment::getProjectPath() . '/vendor/nitsan/' . $packageName . '/'
            : $this->siteRoot . '/typo3conf/ext/' . $extname . '/';

        if (str_contains($extname, 'ns_theme_')) {
            $sqlFile = $extFolder . 'ext_tables_static+adt.sql';
            if (file_exists($sqlFile)) {
                rename($sqlFile, $extFolder . 'ext_tables_static+adt..sql');
            }
        }

        if ($this->packageManager->isPackageActive('ns_license') && str_contains($extname, 'ns_theme_')) {
            $this->licenseService->connectToServer($extname, 1, 'checkTheme');
        }

        $this->importSiteConfiguration($extname);
    }

    public function shouldHandleExtension(string $extname): bool
    {
        return str_contains($extname, 'ns_')
            && $extname !== 'ns_license'
            && $extname !== 'ns_basetheme';
    }

    protected function importSiteConfiguration(string $extname): void
    {
        $siteKeyConfig = is_dir(Environment::getPublicPath() . '/typo3conf/ext/' . $extname . '/Initialisation/Site/ns_basetheme/')
            ? 'ns_basetheme'
            : $extname;

        if (Environment::isComposerMode()) {
            $folder = Environment::getProjectPath() . '/config/sites/' . $siteKeyConfig . '/';
            $composerKey = str_replace('_', '-', $siteKeyConfig);
            $sConfig = Environment::getProjectPath() . '/vendor/nitsan/' . $composerKey . '/Initialisation/Site/' . $siteKeyConfig . '/config.yaml';
            $dConfig = Environment::getProjectPath() . '/config/sites/' . $siteKeyConfig . '/config.yaml';
        } else {
            $folder = Environment::getPublicPath() . '/typo3conf/sites/' . $siteKeyConfig . '/';
            $sConfig = Environment::getPublicPath() . '/typo3conf/ext/' . $extname . '/Initialisation/Site/' . $siteKeyConfig . '/config.yaml';
            $dConfig = Environment::getPublicPath() . '/typo3conf/sites/' . $siteKeyConfig . '/config.yaml';
        }

        if (file_exists($dConfig) || !file_exists($sConfig)) {
            $this->logger->info('Site configuration is already configured.');
            return;
        }

        if (!is_dir($folder)) {
            GeneralUtility::mkdir_deep($folder);
        } else {
            $this->logger->info('Permission error to create site configuration.');
        }

        if (!copy($sConfig, $dConfig)) {
            $this->logger->info('Site configuration failed to import.');
            return;
        }

        $this->logger->info('Site configuration successfully imported.');
    }
}

/**
 * Flushes the pages cache group after Theme Option / site settings writes.
 * Kept in Setup.php (no extra class file). Constructor must match Core so
 * Objects XCLASS / makeInstanceForDi keep working.
 */
readonly class CachingSiteSettingsService extends SiteSettingsService
{
    /**
     * Site Settings are exported as TypoScript constants. Raw newlines in a
     * value break the whole constants tree (and can surface as missing logo etc.).
     *
     * @var list<string>
     */
    private const MULTILINE_SAFE_SETTING_KEYS = [
        'ns_basetheme.website.settings.integration_custom_css',
        'ns_basetheme.website.settings.integration_code_head',
        'ns_basetheme.website.settings.integration_code_body',
        'ns_basetheme.website.settings.seo_meta_description',
        'ns_basetheme.website.settings.maintenance_message',
    ];

    public function writeSettings(Site $site, array $settings): void
    {
        foreach (self::MULTILINE_SAFE_SETTING_KEYS as $key) {
            if (isset($settings[$key]) && is_string($settings[$key])) {
                $settings[$key] = str_replace(["\r\n", "\r", "\n"], ' ', $settings[$key]);
            }
        }
        parent::writeSettings($site, $settings);
        try {
            GeneralUtility::makeInstance(CacheManager::class)->flushCachesInGroup('pages');
        } catch (\Throwable) {
            // Cache may be unavailable during early bootstrap / install tool.
        }
    }
}

/**
 * Site Settings type that renders a multiline textarea in the settings editor.
 * Core type "text" still uses the single-line string.js widget in TYPO3 14.3.
 * Kept in Setup.php (no extra class/JS/import-map files). The ES module is
 * written to typo3temp on demand; getJavaScriptModule() returns that public path
 * so the settings editor can import() it without Configuration/JavaScriptModules.php.
 */
#[AsTaggedItem(index: 'textarea')]
readonly class TextareaSettingsType extends StringType
{
    private const MODULE_RELATIVE = 'typo3temp/assets/ns_basetheme/TextareaSettingsType.js';

    /**
     * Lit custom element used by the Site Settings editor (same behaviour as Core string.js,
     * but with a <textarea> instead of <input type="text">).
     */
    private const MODULE_SOURCE = <<<'JS'
import { html as s, nothing as m } from 'lit';
import { property as f, customElement as d } from 'lit/decorators.js';
import { live as p } from 'lit/directives/live.js';
import { BaseElement as $ } from '@typo3/backend/settings/type/base.js';
var c = function (i, e, t, o) {
  var r = arguments.length,
    n = r < 3 ? e : o === null ? (o = Object.getOwnPropertyDescriptor(e, t)) : o,
    l;
  if (typeof Reflect == 'object' && typeof Reflect.decorate == 'function') {
    n = Reflect.decorate(i, e, t, o);
  } else {
    for (var h = i.length - 1; h >= 0; h--) {
      (l = i[h]) && (n = (r < 3 ? l(n) : r > 3 ? l(e, t, n) : l(e, t)) || n);
    }
  }
  return r > 3 && n && Object.defineProperty(e, t, n), n;
};
const u = 'typo3-backend-settings-type-textarea';
let a = class extends $ {
  handleChange(e) {
    const t = e.target;
    t.reportValidity() && (this.value = t.value);
  }
  render() {
    return s`<textarea id=${this.formid} class="form-control font-monospace" rows="8" ?readonly=${this.readonly} .value=${p(this.value)} minlength=${this.options.min ?? m} maxlength=${this.options.max ?? m} @change=${this.handleChange}></textarea>`;
  }
};
c([f({ type: String })], a.prototype, 'value', void 0);
a = c([d(u)], a);
export { a as TextareaTypeElement, u as componentName };
JS;

    public function getJavaScriptModule(): string
    {
        $absolute = Environment::getPublicPath() . '/' . self::MODULE_RELATIVE;
        if (!is_file($absolute) || (string)file_get_contents($absolute) !== self::MODULE_SOURCE) {
            GeneralUtility::mkdir_deep(dirname($absolute));
            GeneralUtility::writeFile($absolute, self::MODULE_SOURCE, true);
        }

        // Rooted path: browser import() works without an extension import-map entry.
        return '/' . self::MODULE_RELATIVE . '?' . substr(sha1(self::MODULE_SOURCE), 0, 8);
    }
}
