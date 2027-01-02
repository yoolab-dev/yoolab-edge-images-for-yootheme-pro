<?php

declare(strict_types=1);

// The WordPress functions that the plugin's entry file calls, written by hand after WordPress's public API. They keep what
// they get, and answer, in $GLOBALS['wp_entry']. The doubles of UpdatesTest stand in the namespace of its own class.

defined('ABSPATH') || define('ABSPATH', '/');

/** What is_wp_error() knows here. */
final class EdgeRequestError
{
    public function __construct(private readonly string $message) {}

    public function get_error_message(): string
    {
        return $this->message;
    }
}

function add_action(string $hook, callable $callback, int $priority = 10, int $arguments = 1): true
{
    $GLOBALS['wp_entry']['actions'][$hook][] = $callback;

    return true;
}

function add_filter(string $hook, callable $callback, int $priority = 10, int $arguments = 1): true
{
    return true;
}

function plugin_basename(string $file): string
{
    return basename(dirname($file)) . '/' . basename($file);
}

function get_option(string $name, mixed $default = false): mixed
{
    return $GLOBALS['wp_entry']['options'][$name] ?? $default;
}

function is_multisite(): bool
{
    return false;
}

function current_user_can(string $capability): bool
{
    return $GLOBALS['wp_entry']['may'] ?? true;
}

function esc_html(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES);
}

/** WordPress in the language of the test: no .mo file is read. */
function esc_html__(string $text, string $domain): string
{
    return esc_html($text);
}

function get_user_locale(): string
{
    return $GLOBALS['wp_entry']['locale'] ?? 'en_US';
}

function home_url(string $path = ''): string
{
    return 'https://site.example' . $path;
}

/** @param array<string, mixed> $args */
function wp_remote_request(string $url, array $args = []): mixed
{
    $GLOBALS['wp_entry']['requests'][] = [$url, $args];

    return $GLOBALS['wp_entry']['answer'];
}

function is_wp_error(mixed $thing): bool
{
    return $thing instanceof EdgeRequestError;
}

/** @param array<string, mixed> $response */
function wp_remote_retrieve_response_code(array $response): int|string
{
    return $response['code'];
}

/** @param array<string, mixed> $response */
function wp_remote_retrieve_body(array $response): string
{
    return $response['body'];
}

/** @param array<string, mixed> $response @return string|list<string> */
function wp_remote_retrieve_header(array $response, string $name): string|array
{
    return $response['headers'][$name] ?? '';
}
