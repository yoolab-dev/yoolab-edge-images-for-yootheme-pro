<?php

/**
 * Installer script: refuses to install or update below PHP 8.4, or below the minimum of the site's own Joomla line. Joomla
 * ignores a minimum PHP in the install manifest, so this is the only guard; the plugin's code targets PHP 8.4 and would
 * break every request on older PHP with a parse error. Keep this file to syntax older PHP parses.
 */

defined('_JEXEC') or exit;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\CMS\Language\Text;

return new class () implements InstallerScriptInterface {
    /**
     * The latest patch of every line that Joomla still maintains, on the day of the release: each site is held to
     * the minimum of its own line. The update file names the same lines (bin/build.sh, <targetplatform>).
     */
    public const JOOMLA = [5 => '5.4.12', 6 => '6.2.2'];

    public function install(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function update(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function uninstall(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type === 'uninstall') {
            return true;
        }

        // Joomla's console looks for these texts beside the package's folder, not in it, and would show their keys.
        Factory::getApplication()->getLanguage()->load('plg_system_edgeimages.sys', __DIR__);

        $problems = [];
        if (PHP_VERSION_ID < 80400) {
            $problems[] = Text::sprintf('PLG_SYSTEM_EDGEIMAGES_NEEDS_VERSION', 'PHP', '8.4', PHP_VERSION);
        }
        $joomla = $this->lacks(JVERSION);
        if ($joomla !== null) {
            $problems[] = $joomla;
        }
        if ($problems === []) {
            return true;
        }

        Factory::getApplication()->enqueueMessage(
            htmlspecialchars(Text::sprintf('PLG_SYSTEM_EDGEIMAGES_NEEDS', count($problems) === 2 ? Text::sprintf('PLG_SYSTEM_EDGEIMAGES_NEEDS_BOTH', ...$problems) : $problems[0]), ENT_QUOTES, 'UTF-8'),
            'error',
        );

        return false;
    }

    /**
     * What a site on this Joomla lacks, or null. A line older than the listed ones needs the oldest of them. A newer
     * line (7) is let in: this is a minimum, the update file is what limits the lines, and a refusal here would lock
     * the plugin out on the day that line comes out.
     */
    public function lacks(string $joomla): ?string
    {
        $line = (int) $joomla;
        $oldest = min(array_keys(self::JOOMLA));
        $minimum = self::JOOMLA[$line] ?? ($line < $oldest ? self::JOOMLA[$oldest] : null);

        return $minimum !== null && version_compare($joomla, $minimum, '<') ? Text::sprintf('PLG_SYSTEM_EDGEIMAGES_NEEDS_VERSION', 'Joomla', $minimum, $joomla) : null;
    }

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        return true;
    }
};
