<?php
/**
 * Plugin Name:       GitHub README Block
 * Plugin URI:        https://github.com/chrismccoy/github-readme-block
 * Description:       Embed a GitHub repository README as a Gutenberg block. Stores Markdown in block attributes and server-renders cached, sanitized HTML.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Chris McCoy
 * Author URI:        https://github.com/chrismccoy
 * Text Domain:       github-readme-block
 * Domain Path:       /languages
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

/**
 * GitHub README Block
 */
final class GRB_GitHub_Readme_Block {

	/**
	 * Plugin version.
	 */
	private const VERSION = '1.0.0';

	/**
	 * REST namespace.
	 */
	private const REST_NS = 'github-readme/v1';

	/**
	 * TTL for cached fetched README payloads (repo/ref/markdown).
	 */
	private const README_FETCH_CACHE_TTL = 3600; // 1 hour.

	/**
	 * TTL for cached rendered HTML body.
	 */
	private const HTML_CACHE_TTL = 604800; // 1 week.

	/**
	 * TTL for cached GitHub API failures
	 */
	private const ERROR_CACHE_TTL = 300; // 5 minutes.

	/**
	 * Hard cap on markdown size
	 */
	private const MAX_MARKDOWN_BYTES = 65536; // 64 KB.

	/**
	 * Largest rendered HTML body written to a transient.
	 */
	private const MAX_CACHED_HTML_BYTES = 262144; // 256 KB.

	private const SRI_HASHES = [
		'grb-marked'    => 'sha384-/TQbtLCAerC3jgaim+N78RZSDYV7ryeoBCVqTuzRrFec2akfBkHS7ACQ3PQhvMVi',
		'grb-dompurify' => 'sha384-cwS6YdhLI7XS60eoDiC+egV0qHp8zI+Cms46R0nbn8JrmoAzV9uFL60etMZhAnSu',
	];

	/**
	 * Cleanup cron hook
	 */
	private const PURGE_HOOK = 'grb_purge_expired_transients';

	/**
	 * Rows removed per purge run, so the cron never holds a long DELETE.
	 */
	private const PURGE_BATCH = 200;

	/**
	 * Singleton instance.
	 */
	private static $instance = null;

	/**
	 * Plugin base filesystem path.
	 */
	private $base_path;

	/**
	 * Plugin base URL.
	 */
	private $base_url;

	/**
	 * Get singleton instance.
	 */
	public static function instance(): self {
		if (null === self::$instance) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		$this->base_path = plugin_dir_path(__FILE__);
		$this->base_url  = plugin_dir_url(__FILE__);

		add_action('init', [$this, 'register_block_and_assets']);
		add_action('rest_api_init', [$this, 'register_rest_routes']);

		add_action(self::PURGE_HOOK, [$this, 'purge_expired_transients']);
	}

	/**
	 * Activation: schedule expired-transient cleanup.
	 */
	public static function activate(): void {
		self::schedule_purge();
	}

	/**
	 * Deactivation: unschedule cleanup and drop this plugin's cached rows.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook(self::PURGE_HOOK);
		self::purge_plugin_transients();
	}

	/**
	 * Schedule this plugin's transient cleanup if it is not already queued.
	 */
	private static function schedule_purge(): void {
		if (wp_using_ext_object_cache()) {
			return;
		}
		if (!wp_next_scheduled(self::PURGE_HOOK)) {
			wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::PURGE_HOOK);
		}
	}

	/**
	 * Cron: delete this plugin's expired transients
	 */
	public function purge_expired_transients(): void {
		if (wp_using_ext_object_cache()) {
			return;
		}

		global $wpdb;

		$timeouts = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options}
				 WHERE option_name LIKE %s AND option_value < %d
				 LIMIT %d",
				$wpdb->esc_like('_transient_timeout_grb_') . '%',
				time(),
				self::PURGE_BATCH
			)
		);

		if (empty($timeouts)) {
			return;
		}

		$prefix_len = strlen('_transient_timeout_');
		$names      = [];

		foreach ($timeouts as $timeout_name) {
			$names[] = $timeout_name;
			$names[] = '_transient_' . substr((string) $timeout_name, $prefix_len);
		}

		$placeholders = implode(',', array_fill(0, count($names), '%s'));

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name IN ({$placeholders})",
				$names
			)
		);

		if (count($timeouts) >= self::PURGE_BATCH) {
			wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::PURGE_HOOK);
		}
	}

	/**
	 * Delete every transient owned by this plugin (fetch, render, error caches).
	 */
	private static function purge_plugin_transients(): void {
		if (wp_using_ext_object_cache()) {
			return;
		}

		global $wpdb;

		$like = $wpdb->esc_like('_transient_grb_') . '%';
		$time = $wpdb->esc_like('_transient_timeout_grb_') . '%';

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$like,
				$time
			)
		);
	}

	/**
	 * Register scripts/styles and the dynamic block.
	 */
	public function register_block_and_assets(): void {
		if (is_admin() || wp_is_json_request()) {
			$this->register_editor_assets();
			self::schedule_purge();
		}

		wp_register_style(
			'grb-frontend',
			$this->base_url . 'assets/css/frontend.css',
			[],
			self::VERSION
		);

		register_block_type(__DIR__, [
			'render_callback' => [$this, 'render_block'],
		]);
	}

	/**
	 * Register editor scripts/styles.
	 */
	private function register_editor_assets(): void {
		add_filter('script_loader_tag', [$this, 'add_sri_attributes'], 10, 2);

		wp_register_script(
			'grb-marked',
			'https://cdn.jsdelivr.net/npm/marked@12.0.2/marked.min.js',
			[],
			'12.0.2',
			true
		);

		wp_register_script(
			'grb-dompurify',
			'https://cdn.jsdelivr.net/npm/dompurify@3.0.6/dist/purify.min.js',
			[],
			'3.0.6',
			true
		);

		wp_register_script(
			'grb-block',
			$this->base_url . 'assets/js/block.js',
			[
				'wp-blocks',
				'wp-element',
				'wp-i18n',
				'wp-block-editor',
				'wp-components',
				'wp-api-fetch',
				'wp-url',
				'grb-marked',
				'grb-dompurify',
			],
			self::VERSION,
			true
		);

		wp_add_inline_script(
			'grb-block',
			'window.GRB_SETTINGS = ' . wp_json_encode([
				'restNamespace' => self::REST_NS,
				'textDomain'    => 'github-readme-block',
			]) . ';',
			'before'
		);

		wp_register_style(
			'grb-block',
			$this->base_url . 'assets/css/block.css',
			['wp-edit-blocks'],
			self::VERSION
		);
	}

	/**
	 * Add integrity/crossorigin attributes to CDN-hosted editor dependencies.
	 */
	public function add_sri_attributes(string $tag, string $handle): string {
		if (!isset(self::SRI_HASHES[$handle])) {
			return $tag;
		}

		return str_replace(
			' src=',
			' integrity="' . esc_attr(self::SRI_HASHES[$handle]) . '" crossorigin="anonymous" src=',
			$tag
		);
	}

	/**
	 * Register REST routes.
	 */
	public function register_rest_routes(): void {
		register_rest_route(self::REST_NS, '/fetch', [
			'methods'             => 'POST',
			'callback'            => [$this, 'rest_fetch_readme'],
			'permission_callback' => static function (): bool {
				return current_user_can('edit_posts');
			},
			'args' => [
				'repo' => [
					'required'          => true,
					'sanitize_callback' => [$this, 'sanitize_repo'],
					'validate_callback' => [$this, 'validate_repo'],
				],
				'ref' => [
					'required'          => false,
					'sanitize_callback' => [$this, 'sanitize_ref'],
					'validate_callback' => [$this, 'validate_ref'],
				],
				'refresh' => [
					'required'          => false,
					'sanitize_callback' => 'sanitize_text_field',
				],
			],
		]);
	}

	/**
	 * Apply a regex replacement, falling back to the input
	 */
	private function safe_preg_replace(string $pattern, string $replacement, string $subject): string {
		$result = preg_replace($pattern, $replacement, $subject);
		return is_string($result) ? $result : $subject;
	}

	/**
	 * Callback variant of safe_preg_replace().
	 */
	private function safe_preg_replace_callback(string $pattern, callable $callback, string $subject): string {
		$result = preg_replace_callback($pattern, $callback, $subject);
		return is_string($result) ? $result : $subject;
	}

	/**
	 * Sanitize repository.
	 *
	 * Accepts:
	 * - owner/repo
	 * - https://github.com/owner/repo
	 * - github.com/owner/repo
	 */
	public function sanitize_repo($value): string {
		$v = trim((string) $value);
		$v = $this->safe_preg_replace('#^https?://#i', '', $v);
		$v = $this->safe_preg_replace('#^www\.#i', '', $v);
		$v = $this->safe_preg_replace('#^github\.com/#i', '', $v);
		$v = $this->safe_preg_replace('#\.git$#i', '', $v);
		$v = trim($v, "/ \t\n\r\0\x0B");

		$parts = explode('/', $v);
		if (count($parts) >= 2) {
			$v = $parts[0] . '/' . $parts[1];
		}

		return sanitize_text_field($v);
	}

	/**
	 * Validate repository format.
	 */
	public function validate_repo($value, WP_REST_Request $request, string $param): bool {
		return (bool) preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', (string) $value);
	}

	/**
	 * Sanitize ref (branch/tag/SHA). Empty allowed.
	 */
	public function sanitize_ref($value): string {
		return sanitize_text_field(trim((string) $value));
	}

	/**
	 * Validate ref. Empty allowed.
	 */
	public function validate_ref($value, WP_REST_Request $request, string $param): bool {
		$v = (string) $value;
		if ($v === '') {
			return true;
		}
		return (bool) preg_match('#^[A-Za-z0-9._/-]{1,128}$#', $v);
	}

	/**
	 * REST handler: fetch README markdown from GitHub.
	 */
	public function rest_fetch_readme(WP_REST_Request $request) {
		$repo    = (string) $request->get_param('repo');
		$ref     = (string) $request->get_param('ref');
		$refresh = (string) $request->get_param('refresh');

		$fetch_cache_key = $this->fetch_cache_key($repo, $ref);
		$error_cache_key = $this->error_cache_key($repo, $ref);

		$cached_error = get_transient($error_cache_key);
		if (is_array($cached_error) && isset($cached_error['code'], $cached_error['message'])) {
			if ($refresh === '' || $cached_error['code'] === 'rate_limited') {
				return new WP_Error(
					(string) $cached_error['code'],
					(string) $cached_error['message'],
					['status' => (int) ($cached_error['status'] ?? 500)]
				);
			}
		}

		if ($refresh === '') {
			$cached = get_transient($fetch_cache_key);
			if (is_array($cached) && isset($cached['repo'], $cached['ref'], $cached['markdown'])) {
				return rest_ensure_response($cached);
			}
		}

		$parts = explode('/', $repo, 2);
		$owner = $parts[0] ?? '';
		$name  = $parts[1] ?? '';

		if ($owner === '' || $name === '') {
			return new WP_Error(
				'invalid_repo',
				__('Invalid repository format. Use owner/repo.', 'github-readme-block'),
				['status' => 400]
			);
		}

		$base_url = sprintf(
			'https://api.github.com/repos/%s/%s/readme',
			rawurlencode($owner),
			rawurlencode($name)
		);

		$url = ($ref !== '')
			? $base_url . '?ref=' . rawurlencode($ref)
			: $base_url;

		$response = wp_remote_get($url, [
			'headers' => [
				'User-Agent' => 'WordPress-GitHub-README-Block',
				'Accept'     => 'application/vnd.github+json',
			],
			'timeout' => 5,
		]);

		if (is_wp_error($response)) {
			return $this->cache_error($error_cache_key, new WP_Error(
				'request_failed',
				__('GitHub request failed. Please check your connection.', 'github-readme-block'),
				['status' => 500]
			));
		}

		$code = (int) wp_remote_retrieve_response_code($response);
		$body = (string) wp_remote_retrieve_body($response);
		$hdrs = wp_remote_retrieve_headers($response);

		if ($code !== 200) {
			$decoded = json_decode($body, true);
			$gh_msg  = (is_array($decoded) && !empty($decoded['message'])) ? (string) $decoded['message'] : '';

			$remaining = isset($hdrs['x-ratelimit-remaining']) ? (int) $hdrs['x-ratelimit-remaining'] : null;
			if ($code === 403 && $remaining === 0) {
				return $this->cache_error($error_cache_key, new WP_Error('rate_limited', __('GitHub API rate limit exceeded. Try again later.', 'github-readme-block'), ['status' => 429]));
			}

			if ($code === 404) {
				$msg = ($ref !== '')
					? __('Repository/README not found for that ref. Try a different branch/tag.', 'github-readme-block')
					: __('Repository or README not found.', 'github-readme-block');

				if ($gh_msg !== '') {
					$msg .= ' ' . sprintf(__('GitHub says: %s', 'github-readme-block'), $gh_msg);
				}

				return $this->cache_error($error_cache_key, new WP_Error('not_found', $msg, ['status' => 404]));
			}

			if ($code === 403) {
				$msg = ($gh_msg !== '')
					? sprintf(__('GitHub API forbidden: %s', 'github-readme-block'), $gh_msg)
					: __('GitHub API forbidden (possibly private repo).', 'github-readme-block');

				return $this->cache_error($error_cache_key, new WP_Error('forbidden', $msg, ['status' => 403]));
			}

			$msg = ($gh_msg !== '')
				? sprintf(__('GitHub API error: %s', 'github-readme-block'), $gh_msg)
				: __('GitHub API error.', 'github-readme-block');

			return $this->cache_error($error_cache_key, new WP_Error('github_error', $msg, ['status' => ($code >= 400 && $code <= 599) ? $code : 502]));
		}

		$data = json_decode($body, true);
		if (!is_array($data) || empty($data['content'])) {
			return $this->cache_error($error_cache_key, new WP_Error('invalid_payload', __('GitHub returned an unexpected README payload.', 'github-readme-block'), ['status' => 502]));
		}

		$markdown = base64_decode((string) $data['content'], true);
		if (!is_string($markdown) || $markdown === '') {
			return $this->cache_error($error_cache_key, new WP_Error('decode_failed', __('Could not decode README content.', 'github-readme-block'), ['status' => 502]));
		}

		if (strlen($markdown) > self::MAX_MARKDOWN_BYTES) {
			return $this->cache_error($error_cache_key, new WP_Error(
				'readme_too_large',
				sprintf(
					/* translators: 1: actual README size, 2: maximum supported size. */
					__('README is %1$s, which exceeds the %2$s limit for this block.', 'github-readme-block'),
					size_format(strlen($markdown)),
					size_format(self::MAX_MARKDOWN_BYTES)
				),
				['status' => 413]
			));
		}

		$payload = [
			'repo'     => $repo,
			'ref'      => $ref,
			'markdown' => $markdown,
		];

		delete_transient($error_cache_key);
		set_transient($fetch_cache_key, $payload, self::README_FETCH_CACHE_TTL);

		return rest_ensure_response($payload);
	}

	/**
	 * Store a failure in the cache
	 */
	private function cache_error(string $key, WP_Error $error): WP_Error {
		$data = $error->get_error_data();

		set_transient($key, [
			'code'    => $error->get_error_code(),
			'message' => $error->get_error_message(),
			'status'  => (int) (is_array($data) && isset($data['status']) ? $data['status'] : 500),
		], self::ERROR_CACHE_TTL);

		return $error;
	}

	/**
	 * Render callback.
	 */
	public function render_block(array $attributes): string {
		$repo       = isset($attributes['repo']) ? (string) $attributes['repo'] : '';
		$ref        = isset($attributes['ref']) ? (string) $attributes['ref'] : '';
		$markdown   = isset($attributes['markdown']) ? (string) $attributes['markdown'] : '';
		$show_title = !empty($attributes['showHeading']);

		if ($repo === '' || $markdown === '') {
			return '';
		}

		if (strlen($markdown) > self::MAX_MARKDOWN_BYTES) {
			return sprintf(
				'<div class="grb-readme grb-readme-oversized"><p>%s</p></div>',
				esc_html__('README too large to render.', 'github-readme-block')
			);
		}

		$body_cache_key = 'grb_html_' . $this->fast_hash(
			$repo . '|' . $ref . '|' . ($show_title ? '1' : '0') . '|' . $markdown
		);

		$cached = get_transient($body_cache_key);
		if (is_string($cached) && $cached !== '') {
			return $cached;
		}

		$body_html = $this->markdown_to_conservative_html($this->normalize_markdown($markdown));
		$body_html = $this->rewrite_relative_urls($body_html, $repo, $ref);
		$body_html = $this->harden_anchors($body_html);
		$body_html = wp_kses($body_html, self::ALLOWED_HTML);

		$heading_html = '';
		if ($show_title) {
			$heading_html = sprintf(
				'<div class="grb-heading"><a class="grb-heading-link" href="%s" target="_blank" rel="noopener noreferrer">%s</a></div>',
				esc_url('https://github.com/' . $repo),
				esc_html($repo)
			);
		}

		$html = '<div class="grb-readme">' . $heading_html . $body_html . '</div>';

		if (wp_using_ext_object_cache() || strlen($html) <= self::MAX_CACHED_HTML_BYTES) {
			set_transient($body_cache_key, $html, self::HTML_CACHE_TTL);
		}

		return $html;
	}

	/**
	 * Hash cache key
	 */
	private function fast_hash(string $value): string {
		static $algo = null;

		if (null === $algo) {
			$algo = in_array('xxh128', hash_algos(), true) ? 'xxh128' : 'sha1';
		}

		return hash($algo, $value);
	}

	/**
	 * Normalize markdown line endings before rendering.
	 */
	private function normalize_markdown(string $markdown): string {
		$md = str_replace(["\r\n", "\r"], "\n", $markdown);
		return rtrim($md);
	}

	/**
	 * Convert markdown to HTML
	 */
	private function markdown_to_conservative_html(string $markdown): string {
		$md = esc_html($markdown);

		$code_blocks = [];
		$extracted   = preg_replace_callback(
			'/```([a-zA-Z0-9_-]+)?\n(.*?)\n```/s',
			function ($m) use (&$code_blocks) {
				$lang = isset($m[1]) ? trim((string) $m[1]) : '';
				$code = isset($m[2]) ? (string) $m[2] : '';
				$key  = '%%GRB_CODE_' . count($code_blocks) . '%%';

				$code_blocks[$key] = sprintf(
					'<pre><code%s>%s</code></pre>',
					$lang !== '' ? ' class="language-' . esc_attr($lang) . '"' : '',
					$code
				);

				return $key;
			},
			$md
		);

		if (is_string($extracted)) {
			$md = $extracted;
		} else {
			$code_blocks = [];
		}

		$lines = explode("\n", $md);
		$out   = [];
		$in_ul = false;

		foreach ($lines as $line) {
			$trim = trim($line);

			if ($trim === '') {
				if ($in_ul) {
					$out[] = '</ul>';
					$in_ul = false;
				}
				continue;
			}

			if ($code_blocks && strncmp($trim, '%%GRB_CODE_', 11) === 0 && substr($trim, -2) === '%%') {
				if ($in_ul) {
					$out[] = '</ul>';
					$in_ul = false;
				}
				$out[] = $trim;
				continue;
			}

			if (preg_match('/^(#{1,3})\s+(.*)$/', $trim, $hm)) {
				if ($in_ul) {
					$out[] = '</ul>';
					$in_ul = false;
				}
				$level = strlen($hm[1]);
				$text  = $this->inline_markdown((string) $hm[2]);
				$out[] = sprintf('<h%d>%s</h%d>', $level, $text, $level);
				continue;
			}

			if (preg_match('/^[-*]\s+(.*)$/', $trim, $lm)) {
				if (!$in_ul) {
					$out[] = '<ul>';
					$in_ul = true;
				}
				$item = $this->inline_markdown((string) $lm[1]);
				$out[] = '<li>' . $item . '</li>';
				continue;
			}

			if ($in_ul) {
				$out[] = '</ul>';
				$in_ul = false;
			}
			$out[] = '<p>' . $this->inline_markdown($trim) . '</p>';
		}

		if ($in_ul) {
			$out[] = '</ul>';
		}

		$html = implode("\n", $out);

		if (!empty($code_blocks)) {
			$html = strtr($html, $code_blocks);
		}

		return $html;
	}

	/**
	 * Inline markdown transforms: `code`, **strong**, *em*, ![alt](url), [label](url).
	 */
	private function inline_markdown(string $text): string {
		$has_code    = strpos($text, '`') !== false;
		$has_star    = strpos($text, '*') !== false;
		$has_bracket = strpos($text, '[') !== false;

		if (!$has_code && !$has_star && !$has_bracket) {
			return $text;
		}

		if ($has_code) {
			$text = $this->safe_preg_replace('~`([^`]+)`~u', '<code>$1</code>', $text);
		}

		if ($has_star) {
			$text = $this->safe_preg_replace('~\*\*([^\*]+)\*\*~u', '<strong>$1</strong>', $text);
			$text = $this->safe_preg_replace('~\*([^\*]+)\*~u', '<em>$1</em>', $text);
		}

		if (!$has_bracket) {
			return $text;
		}

		$text = (strpos($text, '![') === false) ? $text : $this->safe_preg_replace_callback(
			'~!\[(?<alt>[^\]]*)\]\((?<url>[^)\s]+)(?:\s+(?:&quot;|")(?<title>[^)]*?)(?:&quot;|"))?\)~u',
			function (array $m): string {
				$url = isset($m['url']) ? (string) $m['url'] : '';

				if ($url === '') {
					return $m[0] ?? '';
				}

				$alt   = isset($m['alt']) ? (string) $m['alt'] : '';
				$title = isset($m['title']) ? (string) $m['title'] : '';

				return sprintf(
					'<img src="%s" alt="%s"%s loading="lazy" decoding="async" />',
					$this->escape_attr_url($url),
					esc_attr(html_entity_decode($alt, ENT_QUOTES, 'UTF-8')),
					($title !== '') ? ' title="' . esc_attr(html_entity_decode($title, ENT_QUOTES, 'UTF-8')) . '"' : ''
				);
			},
			$text
		);

		$text = $this->safe_preg_replace_callback(
			'~\[(?<label>[^\]]+)\]\((?<url>[^)\s]+)(?:\s+(?:&quot;|")(?<title>[^)]*?)(?:&quot;|"))?\)~u',
			function (array $m): string {
				$label = isset($m['label']) ? (string) $m['label'] : '';
				$url   = isset($m['url']) ? (string) $m['url'] : '';
				$title = isset($m['title']) ? (string) $m['title'] : '';

				if ($url === '') {
					return $m[0] ?? '';
				}

				$title_attr = ($title !== '') ? ' title="' . esc_attr(html_entity_decode($title, ENT_QUOTES, 'UTF-8')) . '"' : '';

				return sprintf(
					'<a href="%s"%s>%s</a>',
					$this->escape_attr_url($url),
					$title_attr,
					$label
				);
			},
			$text
		);

		return $text;
	}

	/**
	 * Escape a URL for an HTML attribute
	 */
	private function escape_attr_url(string $url): string {
		return esc_attr(html_entity_decode($url, ENT_QUOTES, 'UTF-8'));
	}

	/**
	 * Rewrite relative links/images to GitHub blob/raw URLs.
	 */
	private function rewrite_relative_urls(string $html, string $repo, string $ref): string {
		if (strpos($html, 'href=') === false && strpos($html, 'src=') === false) {
			return $html;
		}

		$safe_ref  = ($ref !== '') ? $ref : 'main';
		$base_blob = 'https://github.com/' . $repo . '/blob/' . $safe_ref . '/';
		$base_raw  = 'https://raw.githubusercontent.com/' . $repo . '/' . $safe_ref . '/';

		return $this->safe_preg_replace_callback(
			'#<a\s+[^>]*href="([^"]+)"[^>]*>|<img\s+[^>]*src="([^"]+)"[^>]*>#i',
			function ($m) use ($base_blob, $base_raw) {
				$is_img = isset($m[2]) && $m[2] !== '';
				$url    = $is_img ? (string) $m[2] : (string) ($m[1] ?? '');

				if ($url === '') {
					return $m[0];
				}

				$decoded = html_entity_decode($url, ENT_QUOTES, 'UTF-8');

				if (!$this->is_relative_url($decoded)) {
					return $m[0];
				}

				$path = ltrim($this->normalize_relative_path($decoded), '/');
				$new  = esc_attr(($is_img ? $base_raw : $base_blob) . $path);
				$attr = $is_img ? 'src' : 'href';

				return str_replace(
					$attr . '="' . $url . '"',
					$attr . '="' . $new . '"',
					$m[0]
				);
			},
			$html
		);
	}

	/**
	 * Determine if a URL is relative.
	 */
	private function is_relative_url(string $url): bool {
		$url = trim($url);

		if ($url === '' || substr($url, 0, 1) === '#') {
			return false;
		}
		if (preg_match('#^(https?:)?//#i', $url)) {
			return false;
		}
		if (preg_match('#^(mailto:|tel:)#i', $url)) {
			return false;
		}

		$parts = wp_parse_url($url);
		return empty($parts['scheme']) && empty($parts['host']);
	}

	/**
	 * Normalize relative paths.
	 */
	private function normalize_relative_path(string $path): string {
		$path = trim($path);
		$path = $this->safe_preg_replace('#^\./#', '', $path);
		$path = $this->safe_preg_replace('#^(\.\./)+#', '', $path);
		$path = $this->safe_preg_replace('#/\.(/|$)#', '/', $path);
		return $path;
	}

	/**
	 * If target="_blank" exists, ensure rel includes noopener noreferrer.
	 */
	private function harden_anchors(string $html): string {
		if (strpos($html, 'target=') === false) {
			return $html;
		}

		return $this->safe_preg_replace_callback(
			'#<a([^>]+)>#i',
			static function ($m) {
				$tag   = $m[0];
				$attrs = $m[1] ?? '';

				if (!preg_match('#target="_blank"#i', $attrs)) {
					return $tag;
				}

				if (preg_match('#rel="([^"]*)"#i', $attrs, $rm)) {
					$rel  = $rm[1];
					$rels = array_filter(array_map('trim', preg_split('/\s+/', $rel) ?: []));
					if (!in_array('noopener', $rels, true)) {
						$rels[] = 'noopener';
					}
					if (!in_array('noreferrer', $rels, true)) {
						$rels[] = 'noreferrer';
					}
					$new_rel = implode(' ', array_unique($rels));
					return str_replace($rm[0], 'rel="' . esc_attr($new_rel) . '"', $tag);
				}

				$tag = rtrim($tag, '>');
				return $tag . ' rel="noopener noreferrer">';
			},
			$html
		);
	}

	/**
	 * Allowed HTML for wp_kses.
	 */
	private const ALLOWED_HTML = [
		'div'    => ['class' => true],
		'p'      => [],
		'br'     => [],
		'ul'     => [],
		'ol'     => [],
		'li'     => [],
		'em'     => [],
		'strong' => [],
		'code'   => ['class' => true],
		'pre'    => [],
		'h1'     => [],
		'h2'     => [],
		'h3'     => [],
		'a'      => [
			'href'   => true,
			'title'  => true,
			'target' => true,
			'rel'    => true,
			'class'  => true,
		],
		'img'    => [
			'src'      => true,
			'alt'      => true,
			'title'    => true,
			'width'    => true,
			'height'   => true,
			'loading'  => true,
			'decoding' => true,
		],
	];

	/**
	 * Build transient key for fetch-cache.
	 */
	private function fetch_cache_key(string $repo, string $ref): string {
		return 'grb_fetch_' . md5($repo . '|' . $ref);
	}

	/**
	 * Build transient key for the negative (failure) cache.
	 */
	private function error_cache_key(string $repo, string $ref): string {
		return 'grb_err_' . md5($repo . '|' . $ref);
	}
}

register_activation_hook(__FILE__, ['GRB_GitHub_Readme_Block', 'activate']);
register_deactivation_hook(__FILE__, ['GRB_GitHub_Readme_Block', 'deactivate']);

// Woot
GRB_GitHub_Readme_Block::instance();
