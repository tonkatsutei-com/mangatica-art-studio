<?php
/**
 * ライセンス検証 API のクライアント。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\License;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 販売サイトの検証 API（`POST /license/verify.php`）を呼ぶ（docs/api/README.md・PLAN §14）。
 *
 * - 署名なし（license_id を本文で送る。Bearer もサーバーが受け付けるが本文を優先する）。
 * - TLS の証明書検証は常に有効（無効化のフォールバックを作らない）。
 * - ライセンスキーはエラーメッセージ・ログへ含めない。
 */
final class Client {

	/**
	 * 検証 API の既定エンドポイント（サーバーゲート）。
	 */
	public const DEFAULT_ENDPOINT = 'https://tonkatsutei.com/tools_api/mangatica/license/verify.php';

	/**
	 * 通信タイムアウト（秒）。
	 */
	public const TIMEOUT = 10;

	/**
	 * 検証 API の URL を返す（`MANGATICA_ART_STUDIO_VERIFY_URL` 定数・フィルタで差し替え可）。
	 *
	 * https 以外は許可しない（http へのフォールバックを作らない）。
	 *
	 * @return string
	 */
	public static function endpoint(): string {
		$url = defined( 'MANGATICA_ART_STUDIO_VERIFY_URL' ) ? (string) MANGATICA_ART_STUDIO_VERIFY_URL : self::DEFAULT_ENDPOINT;
		$url = (string) apply_filters( 'mangatica_art_studio_verify_url', $url );
		if ( 0 !== strpos( $url, 'https://' ) ) {
			$url = self::DEFAULT_ENDPOINT;
		}
		return $url;
	}

	/**
	 * ライセンスを検証する。
	 *
	 * @param string $licenseId ライセンスキー。
	 * @param string $siteUrl   サイト URL（ログ用途。空なら home_url）。
	 * @return array{product:string,expires_at:?string}|\WP_Error
	 */
	public static function verify( string $licenseId, string $siteUrl = '' ) {
		$licenseId = trim( $licenseId );
		if ( '' === $licenseId ) {
			return new \WP_Error( 'license_id_required', 'ライセンスキーが入力されていません。' );
		}
		if ( '' === $siteUrl && function_exists( 'home_url' ) ) {
			$siteUrl = home_url( '/' );
		}

		$response = wp_remote_post(
			self::endpoint(),
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode(
					array(
						'license_id' => $licenseId,
						'site_url'   => $siteUrl,
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			// 通信障害。ライセンスキーは含めない。
			return new \WP_Error( 'network_error', 'ライセンスの検証に失敗しました（通信障害）。前回の検証結果を維持します。' );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $status || ! is_array( $data ) ) {
			$error = is_array( $data ) && isset( $data['error'] ) && is_string( $data['error'] ) ? $data['error'] : 'http_' . $status;
			return new \WP_Error(
				'verify_failed',
				sprintf( 'ライセンスの検証に失敗しました（%s）。前回の検証結果を維持します。', $error ),
				array(
					'status' => $status,
					'error'  => $error,
				)
			);
		}

		$product   = isset( $data['product'] ) && is_string( $data['product'] ) ? trim( $data['product'] ) : '';
		$expiresAt = isset( $data['expires_at'] ) && is_string( $data['expires_at'] ) ? trim( $data['expires_at'] ) : '';
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $expiresAt ) ) {
			$expiresAt = null;
		}

		return array(
			'product'    => $product,
			'expires_at' => $expiresAt,
		);
	}
}
