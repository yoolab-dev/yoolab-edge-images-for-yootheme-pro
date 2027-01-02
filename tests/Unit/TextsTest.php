<?php

declare(strict_types=1);

use YooEdge\Texts;
use YooEdge\CustomizerField;
use YooEdge\Http;
use YooEdge\Mode;
use YooEdge\R2\Check;
use YooEdge\R2\Client;
use YooEdge\R2\Settings;
use YooEdge\Tests\Support\Site;
use YooEdge\ThemeVersion;
use YooEdge\UsageMeter;
use YooEdge\ZoneCheck;

const TEXT_ROOT = __DIR__ . '/../..';
const TEXT_LANGUAGES = ['pt_BR', 'es_ES', 'de_DE'];

/** @return list<string> the texts between single quotes that the pattern finds (%s stands for one), as PHP reads them */
function textsIn(string $file, string ...$patterns): array
{
    $found = [];
    foreach ($patterns as $pattern) {
        preg_match_all('/' . str_replace('%s', "'((?:[^'\\\\]|\\\\.)*+)'", $pattern) . '/', (string) file_get_contents($file), $match);
        array_push($found, ...$match[1]);
    }

    return array_map(static fn(string $text): string => str_replace(["\\'", '\\\\'], ["'", '\\'], $text), $found);
}

/** @return list<string> */
function textSources(string $folder): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(TEXT_ROOT . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }

    return $files;
}

/** @return list<string> every text that is shown through Texts, as written in the source */
function ownTexts(): array
{
    $texts = [CustomizerField::CACHE_NEEDS_PRETTY_URLS];
    foreach ([...textSources('modules'), ...textSources('build')] as $file) {
        array_push($texts, ...textsIn($file, 'texts(?:\(\))?->get\(\s*%s'));
    }
    // The reasons of the checks: written and stored in English, translated where they are shown (Texts::message).
    foreach (['ZoneCheck', 'R2/Check', 'R2/Settings'] as $class) {
        $reasons = textsIn(TEXT_ROOT . "/modules/yooedge/src/{$class}.php", 'sprintf\(%s', '=> %s', '\? %s');
        array_push($texts, ...array_filter($reasons, static fn(string $text): bool => str_contains($text, ' ')));
    }

    return array_values(array_unique($texts));
}

/** @return array<string, string> */
function textsOf(string $locale): array
{
    return json_decode((string) file_get_contents(TEXT_ROOT . "/modules/yooedge/languages/{$locale}.json"), true, flags: JSON_THROW_ON_ERROR);
}

/** @return list<string> in their order: sprintf fills them by it */
function placeholders(string $text): array
{
    preg_match_all('/%(?:\.\d)?[sdf%]/', $text, $match);

    return $match[0];
}

/** @return array<string, string> the English texts of a .mo file and their translations */
function textsOfMo(string $file): array
{
    // A table of lengths and offsets for the English texts, one for the translations.
    $mo = (string) file_get_contents($file);
    $head = unpack('Vmagic/Vrevision/Vcount/Venglish/Vtexts', $mo) ?: [];
    $text = static function (int $table, int $i) use ($mo): string {
        $at = unpack('Vlength/Voffset', $mo, $table + 8 * $i) ?: ['length' => 0, 'offset' => 0];

        return substr($mo, $at['offset'], $at['length']);
    };
    $strings = [];
    for ($i = 0; $i < $head['count']; $i++) {
        $strings[$text($head['english'], $i)] = $text($head['texts'], $i);
    }

    return $strings;
}

/** @return array<string, string> a file of Joomla's */
function textsOfIni(string $tag, string $suffix): array
{
    return (array) parse_ini_file(TEXT_ROOT . "/build/joomla/language/{$tag}/plg_system_edgeimages{$suffix}", false, INI_SCANNER_RAW);
}

it('picks the language file', function (string $locale, ?string $expected) {
    $file = Texts::file($locale);

    expect($file === null ? null : basename($file))->toBe($expected);
})->with([
    ['pt_BR', 'pt_BR.json'], ['pt-BR', 'pt_BR.json'], ['pt_PT', 'pt_BR.json'], ['pt', 'pt_BR.json'],
    ['es_ES', 'es_ES.json'], ['es_MX', 'es_ES.json'], ['es-AR', 'es_ES.json'],
    ['de-DE', 'de_DE.json'], ['de_AT', 'de_DE.json'], ['de_DE_formal', 'de_DE.json'],
    ['en_US', null], ['nl_NL', null], ['', null], ['PT', null],
    ['../pt', null], ['pt/../../pt_BR', null], ["pt_BR\n", null], ["pt_BR\0", null], ['pt_*', null],
]);

it('has every text of ours in every language, with the same placeholders', function (string $locale) {
    $strings = textsOf($locale);

    expect(array_keys($strings))->toEqualCanonicalizing(ownTexts());
    foreach ($strings as $english => $text) {
        expect(trim($text))->not->toBe('', $english)->and(placeholders($text))->toBe(placeholders($english));
    }
})->with(TEXT_LANGUAGES);

it('translates, fills in the values, and leaves the rest in English', function () {
    $texts = new Texts('pt-BR');

    expect($texts->get('Off'))->toBe('Desativado')
        ->and($texts->get('could not reach R2 (%s)', '100 %'))->toBe('não foi possível acessar o R2 (100 %)')
        ->and($texts->get('Not one of ours, 100 %'))->toBe('Not one of ours, 100 %')
        ->and($texts->number(1234567))->toBe('1.234.567')
        ->and(new Texts('en_GB')->get('could not reach R2 (%s)', 'x'))->toBe('could not reach R2 (x)')
        ->and(new Texts('en_GB')->number(1234567))->toBe('1,234,567');
});

it('stays in English when the language file is missing or damaged', function (?string $json) {
    $folder = sys_get_temp_dir() . '/texts-' . bin2hex(random_bytes(6));
    mkdir($folder . '/src', 0o755, true);
    mkdir($folder . '/languages');
    if ($json !== null) {
        file_put_contents($folder . '/languages/pt_BR.json', $json);
    }
    // The class looks beside itself, so a copy of it under another name stands beside the damaged file.
    $name = 'Texts' . bin2hex(random_bytes(6));
    file_put_contents($folder . '/src/Texts.php', str_replace('final class Texts', 'final class ' . $name, (string) file_get_contents(TEXT_ROOT . '/modules/yooedge/src/Texts.php')));
    require $folder . '/src/Texts.php';
    $class = 'YooEdge\\' . $name;

    expect(new $class('pt_BR')->get('Off'))->toBe('Off')
        ->and(new $class('pt_BR')->get('Up to %s', 'here'))->toBe('Up to here');
    array_map(unlink(...), [...(glob($folder . '/*/*') ?: [])]);
    array_map(rmdir(...), [$folder . '/src', $folder . '/languages', $folder]);
})->with(['missing' => [null], 'empty' => [''], 'cut short' => ['{"Off": "Um'], 'no list' => ['"text"'], 'no text' => ['{"Off": ["x"]}']]);

it('ships every WordPress text translated, in the file WordPress reads', function (string $locale) {
    $entry = TEXT_ROOT . '/build/wordpress/yoolab-edge-images-for-yootheme-pro.php';
    preg_match('/^ \* Description: (.+)$/m', (string) file_get_contents($entry), $description);
    $english = [$description[1]];
    foreach ([...textSources('modules'), ...textSources('build/wordpress')] as $file) {
        array_push($english, ...textsIn($file, '\b(?:esc_html__|esc_attr__|__)\(\s*%s'));
    }
    $mo = textsOfMo(TEXT_ROOT . "/build/wordpress/languages/yoolab-edge-images-for-yootheme-pro-{$locale}.mo");

    // The source of the .mo, one line per text.
    preg_match_all('/^msgid (".*")\nmsgstr (".*")$/m', (string) file_get_contents(TEXT_ROOT . "/build/wordpress/languages/yoolab-edge-images-for-yootheme-pro-{$locale}.po"), $po);
    $texts = array_filter(array_combine(array_map(json_decode(...), $po[1]), array_map(json_decode(...), $po[2])), strlen(...), ARRAY_FILTER_USE_KEY);

    unset($mo['']); // its header
    expect(array_keys($mo))->toEqualCanonicalizing(array_values(array_unique($english)))
        ->and($mo)->toEqualCanonicalizing($texts);
    foreach ($mo as $text) {
        expect(trim($text))->not->toBe('');
    }
})->with(TEXT_LANGUAGES);

it('ships the texts Joomla reads in every language, in the words of the other files', function (string $locale, string $suffix) {
    $english = textsOfIni('en-GB', $suffix);
    $texts = textsOfIni(str_replace('_', '-', $locale), $suffix);
    $own = textsOf($locale);

    expect(array_keys($texts))->toBe(array_keys($english));
    foreach ($texts as $key => $text) {
        expect(trim($text))->not->toBe('', $key)->and(placeholders($text))->toBe(placeholders($english[$key]))
            ->and($text)->toBe($own[$english[$key]] ?? $text);
    }
})->with(TEXT_LANGUAGES)->with(['.ini', '.sys.ini']);

it('has each text of the manifest and of the installer in English', function () {
    $manifest = (string) file_get_contents(TEXT_ROOT . '/build/joomla/edgeimages.xml');
    preg_match_all('/PLG_SYSTEM_\w+/', $manifest, $shown);
    preg_match_all('/PLG_SYSTEM_\w+/', (string) file_get_contents(TEXT_ROOT . '/build/joomla/script.php'), $installer);

    expect(array_keys(textsOfIni('en-GB', '.ini')))->toEqualCanonicalizing($shown[0])
        ->and(array_keys(textsOfIni('en-GB', '.sys.ini')))->toEqualCanonicalizing([$shown[0][0], ...array_unique($installer[0])])
        ->and($manifest)->toContain('<folder>language</folder>')
        // A label written into the manifest would stay in English.
        ->and(preg_match('/(?:label|description)="(?!PLG_SYSTEM_)/', $manifest))->toBe(0);
});

it('finds the text of a reason, whose values are already in it', function (string $english, string $expected) {
    expect(new Texts('pt_BR')->message($english))->toBe($expected);
})->with([
    ['Cloudflare transformed a test image', 'o Cloudflare transformou uma imagem de teste'],
    ['unexpected answer (HTTP 502)', 'resposta inesperada (HTTP 502)'],
    ['unexpected answer (HTTP many)', 'unexpected answer (HTTP many)'],
    ["could not reach R2 (line 1\nline 2)", "não foi possível acessar o R2 (line 1\nline 2)"],
    ['EDGE_IMAGES_R2_PREFIX (letters, digits, . _ - and /)', 'EDGE_IMAGES_R2_PREFIX (letras, dígitos, . _ - e /)'],
    ['Something else.', 'Something else.'],
]);

/** The reasons are stored and logged in English; each one the checks can give must be found when it is shown. */
it('knows every reason of the checks', function (string $locale) {
    $texts = new Texts($locale);
    $answer = static fn(int $status, string $error = '', string $body = ''): array => ['status' => $status, 'type' => 'text/plain', 'body' => $body, 'error' => $error];
    $reasons = [
        ZoneCheck::interpret($answer(0, 'timeout'))['reason'],
        ZoneCheck::interpret($answer(404))['reason'],
        ZoneCheck::interpret($answer(502))['reason'],
        ZoneCheck::interpret(['type' => 'application/json'] + $answer(200, '', '{}'))['reason'],
        ZoneCheck::status(null, null, static fn(): array => [], 1)['reason'],
        ...Settings::resolve(static fn(): ?string => null, static fn(): ?string => null)->problems(),
        ...edgeR2Settings(['EDGE_IMAGES_R2_PREFIX' => '../x'])->problems(),
    ];
    $settings = edgeR2Settings();
    $log = [];
    $good = $answer(200);
    foreach ([[$answer(0), $good], [$answer(0, 'timeout'), $good], [$answer(403), $good], [$answer(404), $good], [$answer(500), $good], [$good, $answer(404)], [$good, $answer(0, 'timeout')], [$good, $answer(200, '', 'edge-images 7')]] as [$put, $get]) {
        edgeR2Transport(static fn(): array => $put, $log);
        $reasons[] = Check::run($settings, new Client($settings), static fn(): array => $get, 7)['reason'];
    }
    Http::useTransport(null);

    expect($reasons)->toHaveCount(19);
    foreach ($reasons as $reason) {
        // Two of the settings are named without a hint: there is nothing to translate.
        expect($texts->message($reason) === $reason)->toBe(in_array($reason, ['EDGE_IMAGES_R2_ACCESS_KEY_ID', 'EDGE_IMAGES_R2_SECRET_ACCESS_KEY'], true), $reason);
    }
})->with(TEXT_LANGUAGES);

it('speaks the administrator\'s language in the customizer, and English in the log', function () {
    $site = new Site(['locale.code' => 'de_DE', CustomizerField::SITE_URL_KEY => 'https://example.com/', 'app.sef' => false, 'customizer.panels.advanced.fields' => ['image_urls' => []]]);
    Http::useTransport(static fn(): array => ['status' => 404, 'type' => '', 'body' => '', 'error' => '']);
    new CustomizerField($site->config)->handle();
    $field = $site->config->get('customizer.panels.advanced.fields')['edge_images'];
    $log = $site->log();
    $site->close();

    expect($field['label'])->toBe('Edge Images')
        ->and($field['options'])->toBe(CustomizerField::field(new Texts('de_DE'))['options'])
        ->and(array_keys($field['options'])[0])->toBe('Aus')
        ->and(array_values($field['options']))->toBe(['', 'test', 'on', 'cache', 'r2'])
        ->and($field['description'])->toContain('Zonenprüfung: funktioniert nicht – die Anfrage hat diesen Server erreicht', 'von Cloudflare: 5.000/Monat', 'Die Modi Cache und R2 sind auf dieser Website inaktiv')
        ->not->toContain('Zone check', 'Usage')
        ->and($log[0]['reason'])->toStartWith('the request reached this server');
});

it('translates the state of R2', function (?Settings $settings, string $expected) {
    $site = new Site(['locale.code' => 'es_ES', Mode::CONFIG_KEY => Mode::R2, 'customizer.panels.advanced.fields' => []]);
    Settings::use($settings);
    new CustomizerField($site->config)->handle();
    $description = $site->config->get('customizer.panels.advanced.fields')['edge_images']['description'];
    $site->close();

    expect($description)->toEndWith($expected);
})->with([
    'none' => fn() => [null, ' R2: no disponible en este sitio.'],
    'a wrong bucket' => fn() => [edgeR2Settings(['EDGE_IMAGES_R2_BUCKET' => 'X']), ' R2: no funciona, las imágenes se quedan en este servidor (falta o no es válido: '
        . 'EDGE_IMAGES_R2_BUCKET (de 3 a 63 letras minúsculas, dígitos, guiones)). Defina EDGE_IMAGES_R2_* en wp-config.php, en las variables de entorno o en las opciones del plugin en Joomla.'],
]);

it('translates what a site on an old YOOtheme Pro reads, and the count of the month', function () {
    $texts = new Texts('pt_BR');

    expect(ThemeVersion::message(null, $texts))->toContain('precisa do YOOtheme Pro 5.0.60 ou mais recente, e este site usa uma versão desconhecida.')
        ->and(UsageMeter::describe(['count' => 6000, 'capped' => true, 'month' => '2026-12'], $texts))->toStartWith('Uso em 2026-12 (UTC): até 6.000+ transformações')->toContain('Acima da franquia gratuita')
        ->and(UsageMeter::describe(['count' => 4200, 'capped' => false, 'month' => '2026-12'], $texts))->toEndWith(' Perto do limite da franquia gratuita.')
        ->and(CustomizerField::r2Describe(['ok' => true, 'reason' => 'OK — bucket b, served from https://x/y/', 'at' => 1], 1234, $texts))->toBe('OK — bucket b, servido a partir de https://x/y/. Variantes enviadas até agora: 1.234; as novas são copiadas depois da primeira visualização.');
});

it('escapes after the translation', function () {
    expect(ZoneCheck::describe(['ok' => false, 'reason' => 'the site could not reach itself (<b>)', 'at' => 0, 'fresh' => false], new Texts('de_DE')))
        ->toBe('Zonenprüfung: funktioniert nicht – die Website konnte sich selbst nicht erreichen (&lt;b&gt;).');
});
