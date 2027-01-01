<?php

declare(strict_types=1);

// The packages have no third-party code, so this replaces Composer's vendor/ folder.
spl_autoload_register(static function (string $class): void {
    $prefix = 'YooEdge\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// All of it or nothing: an update that stopped halfway leaves files out or cuts them short. The entry files catch this
// and leave the images to YOOtheme.
foreach ([
    'CacheHeaders', 'CustomizerField', 'Guard', 'Http', 'Log', 'Mode', 'OriginFallback', 'ResolveListener', 'SourceGuard', 'Texts', 'ThemeVersion',
    'TransformUrl', 'Typed', 'Urls', 'UsageMeter', 'ZoneCheck', 'R2\\Check', 'R2\\Client', 'R2\\Index', 'R2\\Settings', 'R2\\SigV4', 'R2\\Uploader',
] as $name) {
    class_exists('YooEdge\\' . $name) || throw new RuntimeException("Missing file: {$name}.php");
}
