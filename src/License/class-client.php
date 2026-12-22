<?php
/**
 * ライセンス検証 API のクライアント（Art Studio 用ラッパー）。
 *
 * 実体は共通ライブラリ `shared/src/License`（Mangatica\Shared\License\Client）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\License;

use Mangatica\Shared\License\Client as SharedClient;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 販売サイトの検証 API（`POST /license/verify.php`）を呼ぶ（docs/api/README.md・PLAN §14）。
 */
final class Client {

	/**
	 * 検証 API の既定エンドポイント（サーバーゲート）。
	 */
	public const DEFAULT_ENDPOINT = SharedClient::DEFAULT_ENDPOINT;

	/**
	 * 通信タイムアウト（秒）。
	 */
	public const TIMEOUT = SharedClient::TIMEOUT;

	/**
	 * 検証 API の URL を返す（`MANGATICA_ART_STUDIO_VERIFY_URL` 定数・フィルタで差し替え可）。
	 *
	 * @return string
	 */
	public static function endpoint(): string {
		return SharedClient::endpoint( 'MANGATICA_ART_STUDIO_VERIFY_URL', 'mangatica_art_studio_verify_url' );
	}

	/**
	 * ライセンスを検証する。
	 *
	 * @param string $licenseId ライセンスキー。
	 * @param string $siteUrl   サイト URL（ログ用途。空なら home_url）。
	 * @return array{product:string,expires_at:?string}|\WP_Error
	 */
	public static function verify( string $licenseId, string $siteUrl = '' ) {
		return SharedClient::verify( $licenseId, $siteUrl, 'MANGATICA_ART_STUDIO_VERIFY_URL', 'mangatica_art_studio_verify_url' );
	}
}
