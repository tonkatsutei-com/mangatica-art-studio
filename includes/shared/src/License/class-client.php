<?php
/**
 * ライセンス検証 API のクライアント（Mangatica 共通）。
 *
 * @package Mangatica\Shared
 */

namespace Mangatica\Shared\License;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 販売サイトの検証 API（`POST /license/verify.php`）を呼ぶ（docs/api/README.md・PLAN §14）。
 *
 * - 署名なし（license_id を本文で送る。Bearer もサーバーが受け付けるが本文を優先する）。
 * - TLS の証明書検証は常に有効（無効化のフォールバックを作らない）。
 * - ライセンスキーはエラーメッセージ・ログへ含めない。
 * - 検証 API の URL は製品ごとの定数名・フィルタ名で差し替えられる（引数で受け取る）。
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
	 * 検証 API の URL を返す（製品ごとの定数・フィルタで差し替え可）。
	 *
	 * https 以外は許可しない（http へのフォールバックを作らない）。
	 *
	 * @param string $constant エンドポイント差し替え用の定数名。
	 * @param string $filter   エンドポイント差し替え用のフィルタ名。
	 * @return string
	 */
	public static function endpoint( string $constant = '', string $filter = '' ): string {
		$url = ( '' !== $constant && defined( $constant ) ) ? (string) constant( $constant ) : self::DEFAULT_ENDPOINT;
		if ( '' !== $filter ) {
			$url = (string) apply_filters( $filter, $url );
		}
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
	 * @param string $constant  エンドポイント差し替え用の定数名。
	 * @param string $filter    エンドポイント差し替え用のフィルタ名。
	 * @return array{product:string,expires_at:?string}|\WP_Error
	 */
	public static function verify( string $licenseId, string $siteUrl = '', string $constant = '', string $filter = '' ) {
		$licenseId = trim( $licenseId );
		if ( '' === $licenseId ) {
			return new \WP_Error( 'license_id_required', 'ライセンスキーが入力されていません。' );
		}
		if ( '' === $siteUrl && function_exists( 'home_url' ) ) {
			$siteUrl = home_url( '/' );
		}

		$response = wp_remote_post(
			self::endpoint( $constant, $filter ),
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
