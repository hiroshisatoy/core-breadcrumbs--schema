<?php
/**
 * Plugin Name:       Core Breadcrumbs JSON-LD
 * Plugin URI:        https://github.com/pixelium-jp/core-breadcrumbs-jsonld
 * Description:       Adds BreadcrumbList JSON-LD structured data for the WordPress core Breadcrumbs block.
 * Version:           1.0.0
 * Requires at least: 7.0
 * Requires PHP:      8.0
 * Author:            Pixelium
 * Author URI:        https://pixelium.jp
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       core-breadcrumbs-jsonld
 *
 * @package CoreBreadcrumbsJsonLd
 */

declare( strict_types=1 );

namespace Pixelium\CoreBreadcrumbsJsonLd;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const MINIMUM_WP_VERSION = '7.0';
const HEAD_PLACEHOLDER   = '<!-- core-breadcrumbs-jsonld -->';

add_action( 'admin_notices', __NAMESPACE__ . '\notice_requires_wp70' );
add_action( 'template_redirect', __NAMESPACE__ . '\start_output_buffer', 0 );
add_action( 'wp_head', __NAMESPACE__ . '\print_jsonld', 99 );
add_filter( 'block_core_breadcrumbs_items', __NAMESPACE__ . '\capture_items' );

/**
 * サポート対象外の WordPress バージョンで管理画面に警告を表示する。
 */
function notice_requires_wp70(): void {
	global $wp_version;

	if ( version_compare( (string) $wp_version, MINIMUM_WP_VERSION, '>=' ) ) {
		return;
	}

	printf(
		'<div class="notice notice-error"><p>%s</p></div>',
		esc_html__(
			'Core Breadcrumbs JSON-LD requires WordPress 7.0 or higher. Please update WordPress.',
			'core-breadcrumbs-jsonld'
		)
	);
}

/**
 * JSON-LD を head 内へ配置するため、フロントエンド HTML の出力バッファリングを開始する。
 *
 * Breadcrumbs ブロックのフィルターはブロック描画時に実行されるため、通常は wp_head より後になる。
 * head 内のプレースホルダーを後から差し替えることで、最終的な script を document head 内に保持する。
 */
function start_output_buffer(): void {
	if ( is_admin() || wp_doing_ajax() || wp_is_json_request() || is_feed() || is_robots() || is_trackback() ) {
		return;
	}

	ob_start( __NAMESPACE__ . '\inject_jsonld_into_head' );
}

/**
 * レンダリング完了時に JSON-LD へ差し替えるための head プレースホルダーを出力する。
 */
function print_jsonld(): void {
	echo HEAD_PLACEHOLDER . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}

/**
 * Core Breadcrumbs ブロックのパンくずアイテムを、変更せずにキャプチャする。
 *
 * 各アイテムは以下の値を持つ想定。
 * - label      string       パンくずのテキスト。
 * - url        string|unset パンくずの URL。
 * - allow_html bool|unset   ブロック側でラベル HTML が許可されているか。
 *
 * @param array $items block_core_breadcrumbs_items から渡されるパンくずアイテム.
 * @return array 変更していないパンくずアイテム。
 */
function capture_items( array $items ): array {
	$schema = build_schema( $items );

	if ( ! empty( $schema['itemListElement'] ) ) {
		collected_schemas( $schema );
	}

	return $items;
}

/**
 * WP head 内のプレースホルダーを JSON-LD script に差し替える。
 *
 * @param string $html バッファリングされたページ全体の HTML.
 * @return string 更新後のページ HTML。
 */
function inject_jsonld_into_head( string $html ): string {
	try {
		$script = build_jsonld_script();
	} catch ( \Throwable $throwable ) {
		return $html;
	}

	if ( str_contains( $html, HEAD_PLACEHOLDER ) ) {
		return str_replace( HEAD_PLACEHOLDER, $script, $html );
	}

	if ( '' === $script ) {
		return $html;
	}

	return preg_replace( '/<\/head>/i', $script . "\n</head>", $html, 1 ) ?? $html;
}

/**
 * 収集済みパンくずスキーマから JSON-LD の script タグを生成する。
 *
 * @return string script タグ。出力するものがない場合は空文字列。
 */
function build_jsonld_script(): string {
	$payload = build_jsonld_payload();

	if ( empty( $payload ) ) {
		return '';
	}

	$json = wp_json_encode(
		$payload,
		JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
	);

	if ( false === $json ) {
		return '';
	}

	return sprintf(
		"<script type=\"application/ld+json\">\n%s\n</script>",
		$json
	);
}

/**
 * 収集済みスキーマから JSON-LD ペイロードを生成する。
 *
 * @return array JSON-LD ペイロード。
 */
function build_jsonld_payload(): array {
	$schemas = unique_schemas( collected_schemas() );

	if ( empty( $schemas ) ) {
		return array();
	}

	if ( 1 === count( $schemas ) ) {
		return $schemas[0];
	}

	$graph = array_map(
		static function ( array $schema ): array {
			unset( $schema['@context'] );
			return $schema;
		},
		$schemas
	);

	return array(
		'@context' => 'https://schema.org',
		'@graph'   => $graph,
	);
}

/**
 * 重複した BreadcrumbList スキーマを除去する。
 *
 * @param array $schemas 収集済みスキーマ.
 * @return array 重複除去後のスキーマ。
 */
function unique_schemas( array $schemas ): array {
	$unique = array();

	foreach ( $schemas as $schema ) {
		if ( empty( $schema['itemListElement'] ) || ! is_array( $schema['itemListElement'] ) ) {
			continue;
		}

		$encoded = wp_json_encode(
			$schema['itemListElement'],
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);

		if ( false === $encoded ) {
			continue;
		}

		$unique[ hash( 'sha256', $encoded ) ] = $schema;
	}

	return array_values( $unique );
}

/**
 * ブロックアイテムから BreadcrumbList スキーマを生成する。
 *
 * @param array $items block_core_breadcrumbs_items から渡されるパンくずアイテム.
 * @return array BreadcrumbList スキーマ。有効なアイテムがない場合は空配列。
 */
function build_schema( array $items ): array {
	$valid_items = array();

	foreach ( $items as $item ) {
		if ( ! is_array( $item ) ) {
			continue;
		}

		$name = normalize_label( $item['label'] ?? '', (bool) ( $item['allow_html'] ?? false ) );

		if ( '' === $name ) {
			continue;
		}

		$valid_items[] = array(
			'name' => $name,
			'url'  => normalize_url( $item['url'] ?? '' ),
		);
	}

	if ( empty( $valid_items ) ) {
		return array();
	}

	$list_elements = array();
	$last_index    = count( $valid_items ) - 1;

	foreach ( $valid_items as $index => $item ) {
		$element = array(
			'@type'    => 'ListItem',
			'position' => $index + 1,
			'name'     => $item['name'],
		);

		if ( null !== $item['url'] ) {
			$element['item'] = $item['url'];
		} elseif ( $index === $last_index ) {
			// 末端アイテムだけ、構造化データを安定させるため現在ページ URL で補完する.
			$element['item'] = current_page_url();
		}

		$list_elements[] = $element;
	}

	return array(
		'@context'        => 'https://schema.org',
		'@type'           => 'BreadcrumbList',
		'itemListElement' => $list_elements,
	);
}

/**
 * JSON-LD 出力用にパンくずラベルを正規化する。
 *
 * @param mixed $label      元のラベル.
 * @param bool  $allow_html ブロック側で HTML が許可されているか.
 * @return string プレーンテキスト化したラベル。
 */
function normalize_label( mixed $label, bool $allow_html ): string {
	if ( ! is_scalar( $label ) ) {
		return '';
	}

	$label = (string) $label;

	if ( '' === $label ) {
		return '';
	}

	$plain_text = $allow_html
		? wp_strip_all_tags( wp_kses_post( $label ) )
		: wp_strip_all_tags( $label );

	return trim( html_entity_decode( $plain_text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), " \t\n\r\0\x0B\u{00A0}" );
}

/**
 * パンくず URL を正規化する。
 *
 * @param mixed $url 元のアイテム URL.
 * @return string|null 安全な URL。空または不正な場合は null。
 */
function normalize_url( mixed $url ): ?string {
	if ( is_scalar( $url ) && '' !== (string) $url ) {
		$safe_url = esc_url_raw( (string) $url );

		if ( '' !== $safe_url ) {
			return $safe_url;
		}
	}

	return null;
}

/**
 * 末端パンくずのフォールバックに使用する現在ページ URL を取得する。
 *
 * @return string 現在ページ URL。
 */
function current_page_url(): string {
	$permalink = get_permalink();

	if ( is_string( $permalink ) && '' !== $permalink ) {
		return esc_url_raw( $permalink );
	}

	$request_uri = isset( $_SERVER['REQUEST_URI'] )
		? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
		: '';

	return esc_url_raw( home_url( $request_uri ) );
}

/**
 * 現在のリクエスト内で収集したスキーマを保持する。
 *
 * @param array|null $add 追加するスキーマ。null の場合は既存スキーマを返す.
 * @return array 収集済みスキーマ。
 */
function collected_schemas( ?array $add = null ): array {
	static $schemas = array();

	if ( null !== $add ) {
		$schemas[] = $add;
	}

	return $schemas;
}
