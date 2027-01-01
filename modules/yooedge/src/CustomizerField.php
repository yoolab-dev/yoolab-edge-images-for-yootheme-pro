<?php

declare(strict_types=1);

namespace YooEdge;

use YooEdge\R2\Check;
use YooEdge\R2\Client;
use YooEdge\R2\Index;
use YooEdge\R2\Settings;
use YOOtheme\Config;
use YOOtheme\Path;
use YOOtheme\Storage;
use YOOtheme\Url;

use function YOOtheme\app;

/** Adds the setting to Settings → Advanced, right below YOOtheme's own "Image URLs". */
final class CustomizerField
{
    public const NAME = 'edge_images';
    /** A product name: the same in every language. */
    private const LABEL = 'Edge Images';
    /** Public site root URL, set by the CMS adapters (YOOtheme only keeps the base path). */
    public const SITE_URL_KEY = 'edgeimages.siteUrl';
    /** The administrator's language, `pt_BR` on both CMSs (YOOtheme's own setting). */
    private const LOCALE_KEY = 'locale.code';
    private const FIELDS = 'customizer.panels.advanced.fields';
    public const R2_STORAGE_KEY = 'edge_images.r2_check';
    public const CACHE_NEEDS_PRETTY_URLS = 'Cache and R2 modes are inactive on this site: they need WordPress permalinks or Joomla SEF URLs with URL rewriting.';

    public function __construct(private Config $config) {}

    /** A fault costs this setting, not the customizer. */
    public function handle(): void
    {
        Guard::run('customizer field', $this->add(...));
    }

    private function add(): void
    {
        $fields = $this->config->get(self::FIELDS);

        if (!is_array($fields)) {
            return;
        }

        $texts = new Texts(Typed::string($this->config->get(self::LOCALE_KEY, '')));
        $field = self::field($texts);
        $fields = self::insert(Typed::map($fields), $texts);
        $version = $this->config->get(ThemeVersion::CONFIG_KEY);

        if (!ThemeVersion::supported($version)) {
            // The setting stays visible (and saved); the checks below would describe an inactive plugin.
            $fields[self::NAME] = ['description' => htmlspecialchars(ThemeVersion::message($version, $texts), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')] + $field;
            $this->config->set(self::FIELDS, $fields);

            return;
        }

        $r2 = $this->config->get(Mode::CONFIG_KEY) === Mode::R2;
        // R2 mode does not use Image Transformations: its own status replaces the zone check and quota.
        $field['description'] .= ' ' . ($r2 ? $this->r2Status($texts) : ZoneCheck::describe($this->zoneStatus(), $texts)
            . ' ' . UsageMeter::describe(UsageMeter::usage(ResolveListener::usageDir($this->config), time()), $texts));

        if (!$this->config->get(Mode::PRETTY_URLS_KEY)) {
            $field['description'] .= ' ' . self::e($texts->get(self::CACHE_NEEDS_PRETTY_URLS));
        }
        $fields[self::NAME] = $field;
        $this->config->set(self::FIELDS, $fields);
    }

    /** @return array{ok: bool|null, reason: string, at: int, fresh: bool} */
    private function zoneStatus(): array
    {
        $storage = app(Storage::class);
        $cached = self::checked($storage->get(ZoneCheck::STORAGE_KEY));
        $image = self::absolute(
            (string) Url::to(Path::relative('~', '~assets/images/element-image-placeholder.png')),
            Typed::string($this->config->get(self::SITE_URL_KEY, '')),
        );
        $status = ZoneCheck::status($cached, ZoneCheck::probeUrl($image), [Http::class, 'get'], time());

        if ($status['fresh']) {
            $storage->set(ZoneCheck::STORAGE_KEY, ['ok' => $status['ok'], 'reason' => $status['reason'], 'at' => $status['at']]);

            if ($status['ok'] === false) {
                Log::warn('zone_check_failed', ['reason' => $status['reason']]);
            }
        }

        return $status;
    }

    /** Only when R2 mode is selected: the check writes a probe object (one Class A operation). */
    private function r2Status(Texts $texts): string
    {
        $settings = Settings::current();

        if ($settings === null) {
            return self::e($texts->get('R2: not available on this site.'));
        }
        if (!$settings->usable()) {
            $problems = array_map($texts->message(...), $settings->problems());

            return 'R2: ' . self::r2Describe(['ok' => false, 'reason' => $texts->get('missing or invalid: %s', implode(', ', $problems)), 'at' => 0], 0, $texts);
        }

        $storage = app(Storage::class);
        $stored = $storage->get(self::R2_STORAGE_KEY);
        $cached = is_array($stored) && ($stored['fingerprint'] ?? '') === $settings->fingerprint() ? self::checked($stored) : null;
        $now = time();

        if ($cached === null || $now - $cached['at'] > ($cached['ok'] ? ZoneCheck::TTL_OK : ZoneCheck::TTL_FAIL)) {
            $result = Check::run($settings, new Client($settings), [Check::class, 'fetch'], $now);
            $cached = ['ok' => $result['ok'], 'reason' => $result['reason'], 'at' => $now];
            $storage->set(self::R2_STORAGE_KEY, $cached + ['fingerprint' => $settings->fingerprint()]);

            if (!$result['ok']) {
                Log::warn('r2_check_failed', ['reason' => Log::clip($result['reason'])]);
            }
        }

        $index = Index::forSettings(ResolveListener::usageDir($this->config), $settings);

        return 'R2: ' . self::r2Describe($cached, $index->count(), $texts);
    }

    /** @param array{ok: bool, reason: string, at: int} $status */
    public static function r2Describe(array $status, int $uploaded, Texts $texts = new Texts('')): string
    {
        $reason = $texts->message($status['reason']);
        $text = $status['ok']
            ? $texts->get('%s. %s variants uploaded so far; new ones are copied after their first view.', $reason, $texts->number($uploaded))
            : $texts->get('not working, images stay on this server (%s). Set EDGE_IMAGES_R2_* in wp-config.php, the environment, or the Joomla plugin options.', $reason);

        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Url::to returns a path; complete it with the site's scheme and host. */
    public static function absolute(string $url, string $siteUrl): string
    {
        if (!str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return $url;
        }

        $base = Urls::parse($siteUrl);

        return isset($base['scheme'], $base['host'])
            ? "{$base['scheme']}://{$base['host']}" . (isset($base['port']) ? ":{$base['port']}" : '') . $url
            : $url;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public static function insert(array $fields, Texts $texts = new Texts('')): array
    {
        $out = [];

        foreach ($fields as $name => $field) {
            if ($name !== self::NAME) {
                $out[$name] = $field;
            }

            if ($name === 'image_urls') {
                $out[self::NAME] = self::field($texts);
            }
        }

        return $out + [self::NAME => self::field($texts)];
    }

    /**
     * The result of an earlier check, as this class stored it; null when it is something else.
     *
     * @return array{ok: bool, reason: string, at: int}|null
     */
    private static function checked(mixed $stored): ?array
    {
        return is_array($stored) && is_bool($stored['ok'] ?? null)
            ? ['ok' => $stored['ok'], 'reason' => Typed::string($stored['reason'] ?? ''), 'at' => Typed::int($stored['at'] ?? 0)]
            : null;
    }

    /** @return array{label: string, attrs: array<string, string>, description: string, type: string, options: array<string, string>} */
    public static function field(Texts $texts = new Texts('')): array
    {
        return [
            'label' => self::LABEL,
            // YOOtheme names a text field, not a select: a screen reader would say "combo box" and not which one.
            'attrs' => ['aria-label' => self::LABEL],
            'description' => self::e($texts->get('Test/On serve resized images through Cloudflare Image Transformations instead of generating them on this server; enable Transformations for the zone in Cloudflare first. Test only changes requests that send the X-Edge-Images header. Cache keeps YOOtheme\'s images but gives each one a stable URL that any CDN or page cache can keep for a year. R2 also copies each variant to your Cloudflare R2 bucket and serves it from the bucket\'s domain.')),
            'type' => 'select',
            'options' => [
                $texts->get('Off') => Mode::OFF,
                $texts->get('Test (X-Edge-Images header only)') => Mode::TEST,
                // Not just "On": that is YOOtheme's own word, which it leaves in English in some languages.
                $texts->get('On (Cloudflare Image Transformations)') => Mode::ON,
                $texts->get('Cache (stable, long-lived image URLs)') => Mode::CACHE,
                $texts->get('R2 (cache mode + copy variants to a Cloudflare R2 bucket)') => Mode::R2,
            ],
        ];
    }

    /** YOOtheme renders a field's description as HTML. */
    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
