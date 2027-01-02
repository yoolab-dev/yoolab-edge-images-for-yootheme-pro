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

        /** @var list<array{string, string}> the language files the script asked for, and where */
        public static array $loaded = [];

        public static function getApplication(): object
        {
            return new class {
                public function enqueueMessage(string $message, string $type = 'message'): void
                {
                    Factory::$messages[] = [$message, $type];
                }

                public function getLanguage(): object
                {
                    return new class {
                        public function load(string $extension, string $base): bool
                        {
                            Factory::$loaded[] = [$extension, $base];

                            return true;
                        }
                    };
                }
            };
        }
    }
}

namespace Joomla\CMS\Language {
    /** Joomla's translator in English: it reads the package's own file, as Joomla does before it calls the installer script. */
    class Text
    {
        public static function sprintf(string $key, string|int ...$values): string
        {
            static $texts = null;
            $texts ??= (array) parse_ini_file((glob(dirname(__DIR__, 2) . '/build/joomla/language/en-GB/*.sys.ini') ?: [''])[0], false, INI_SCANNER_RAW);

            return sprintf($texts[$key] ?? $key, ...$values);
        }
    }
}
