<?php

declare(strict_types=1);

use YooEdge\ResolveListener;

/** Without YOOtheme its container does not exist, so every image address fails here. */
it('leaves the image to YOOtheme after a fault, and logs once per page view', function () {
    $log = (string) tempnam(sys_get_temp_dir(), 'edgeimages');
    ini_set('error_log', $log);
    $calls = [];
    $next = function (string $path) use (&$calls): string {
        $calls[] = $path;

        return '/native';
    };

    foreach (['image:/a.jpg?resize=1,1', 'image:/b.jpg?resize=1,1', 'theme/other.css'] as $path) {
        expect(ResolveListener::resolve($path, [], null, $next))->toBe('/native');
    }

    expect($calls)->toBe(['image:/a.jpg?resize=1,1', 'image:/b.jpg?resize=1,1', 'theme/other.css']);
    expect(substr_count((string) file_get_contents($log), '"where":"image address"'))->toBe(1);
    unlink($log);
});
