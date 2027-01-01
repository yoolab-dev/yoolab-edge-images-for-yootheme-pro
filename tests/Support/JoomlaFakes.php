<?php

declare(strict_types=1);

// Joomla as its installer script (build/joomla/script.php) needs it, written by hand after Joomla's public API.

namespace Joomla\CMS\Installer {
    defined('_JEXEC') || define('_JEXEC', 1);
    defined('JVERSION') || define('JVERSION', '4.4.14'); // a site the script refuses

    class InstallerAdapter {}

    interface InstallerScriptInterface
    {
        public function install(InstallerAdapter $adapter): bool;

        public function update(InstallerAdapter $adapter): bool;

        public function uninstall(InstallerAdapter $adapter): bool;

        public function preflight(string $type, InstallerAdapter $adapter): bool;

        public function postflight(string $type, InstallerAdapter $adapter): bool;
    }
}

namespace Joomla\CMS {
    /** The application collects the installer's messages. */
    class Factory
    {
        /** @var list<array{string, string}> */
        public static array $messages = [];

        public static function getApplication(): object
        {
            return new class {
                public function enqueueMessage(string $message, string $type = 'message'): void
                {
                    Factory::$messages[] = [$message, $type];
                }
            };
        }
    }
}
