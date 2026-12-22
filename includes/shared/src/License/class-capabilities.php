<?php
/**
 * 機能可否の窓口（ライセンス判定・Mangatica 共通）。
 *
 * @package Mangatica\Shared
 */

namespace Mangatica\Shared\License;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 製品ごとの機能可否の唯一の窓口（PLAN §14）。
 *
 * - 許可の条件: 応答の product が自製品と一致 AND 現在日 <= expires_at（猶予なし）。
 * - 再検証は成功後 1 日 1 回・失敗後 1 時間 1 回まで。
 * - 通信障害時は最後に成功した検証情報を継承する（既知の期限は延長しない＝判定は現在日で行う）。
 * - 停止時もデータは保持する（停止するのは新規ジョブ・有料工程の実行のみ）。
 * - 製品 slug とエンドポイント差し替え（定数名・フィルタ名）は引数で受け取る。
 */
final class Capabilities {

	/**
	 * 契約が有効か。
	 *
	 * @param string $product 製品 slug。
	 * @return bool
	 */
	public static function isActive( string $product ): bool {
		return Status::STATE_ACTIVE === self::state( $product );
	}

	/**
	 * 現在の状態コードを返す（必要なら再検証する）。
	 *
	 * @param string $product  製品 slug。
	 * @param string $constant エンドポイント差し替え用の定数名。
	 * @param string $filter   エンドポイント差し替え用のフィルタ名。
	 * @return string Status::STATE_* のいずれか。
	 */
	public static function state( string $product, string $constant = '', string $filter = '' ): string {
		$stored    = Store::get( $product );
		$licenseId = isset( $stored['license_id'] ) && is_string( $stored['license_id'] ) ? trim( $stored['license_id'] ) : '';
		if ( '' === $licenseId ) {
			return Status::STATE_NONE;
		}
		if ( Status::shouldRecheck( $stored ) ) {
			$stored = self::verify( $product, $licenseId, $stored, $constant, $filter );
		}
		return self::evaluateStored( $product, $stored );
	}

	/**
	 * ライセンスキーを保存して即時に検証する（管理画面）。
	 *
	 * 空文字を渡すとライセンスを削除する。
	 *
	 * @param string $product   製品 slug。
	 * @param string $licenseId ライセンスキー。
	 * @param string $constant  エンドポイント差し替え用の定数名。
	 * @param string $filter    エンドポイント差し替え用のフィルタ名。
	 * @return array 更新後の保存データ。
	 */
	public static function setLicense( string $product, string $licenseId, string $constant = '', string $filter = '' ): array {
		$licenseId = trim( $licenseId );
		$stored    = Store::get( $product );
		if ( '' === $licenseId ) {
			Store::clear( $product );
			return array();
		}
		$stored['license_id']   = $licenseId;
		$stored['attempted_at'] = 0;
		Store::save( $product, $stored );
		return self::refresh( $product, $constant, $filter );
	}

	/**
	 * 強制的に再検証する（再検証間隔を無視する）。
	 *
	 * @param string $product  製品 slug。
	 * @param string $constant エンドポイント差し替え用の定数名。
	 * @param string $filter   エンドポイント差し替え用のフィルタ名。
	 * @return array 更新後の保存データ。
	 */
	public static function refresh( string $product, string $constant = '', string $filter = '' ): array {
		$stored    = Store::get( $product );
		$licenseId = isset( $stored['license_id'] ) && is_string( $stored['license_id'] ) ? trim( $stored['license_id'] ) : '';
		if ( '' === $licenseId ) {
			return $stored;
		}
		return self::verify( $product, $licenseId, $stored, $constant, $filter );
	}

	/**
	 * 管理画面向けの状態サマリを返す（ライセンスキーはマスクする）。
	 *
	 * @param string $product 製品 slug。
	 * @return array
	 */
	public static function summary( string $product ): array {
		$stored    = Store::get( $product );
		$licenseId = isset( $stored['license_id'] ) && is_string( $stored['license_id'] ) ? trim( $stored['license_id'] ) : '';
		$state     = '' === $licenseId ? Status::STATE_NONE : self::state( $product );
		$stored    = Store::get( $product );
		return array(
			'has_license'  => '' !== $licenseId,
			'license'      => Store::mask( $licenseId ),
			'state'        => $state,
			'product'      => isset( $stored['product'] ) ? (string) $stored['product'] : '',
			'expires_at'   => isset( $stored['expires_at'] ) && is_string( $stored['expires_at'] ) ? $stored['expires_at'] : null,
			'attempted_at' => isset( $stored['attempted_at'] ) ? (int) $stored['attempted_at'] : 0,
			'verified_at'  => isset( $stored['verified_at'] ) ? (int) $stored['verified_at'] : 0,
			'last_error'   => isset( $stored['last_error'] ) ? (string) $stored['last_error'] : '',
			'product_slug' => $product,
		);
	}

	/**
	 * 検証 API を呼んで保存を更新する。
	 *
	 * @param string $product   製品 slug。
	 * @param string $licenseId ライセンスキー。
	 * @param array  $stored    現在の保存データ。
	 * @param string $constant  エンドポイント差し替え用の定数名。
	 * @param string $filter    エンドポイント差し替え用のフィルタ名。
	 * @return array 更新後の保存データ。
	 */
	private static function verify( string $product, string $licenseId, array $stored, string $constant = '', string $filter = '' ): array {
		$response = Client::verify( $licenseId, function_exists( 'home_url' ) ? home_url( '/' ) : '', $constant, $filter );
		$now      = time();

		$stored['license_id']   = $licenseId;
		$stored['attempted_at'] = $now;

		if ( is_wp_error( $response ) ) {
			// 通信障害・サーバーエラー: 最後の検証情報（product / expires_at）を保持し、試行時刻だけ更新する。
			$stored['last_error'] = (string) $response->get_error_code();
			$stored['last_state'] = self::evaluateStored( $product, $stored );
			Store::save( $product, $stored );
			return $stored;
		}

		$state = Status::evaluate( $response, $product, $now );

		$stored['product']    = $response['product'];
		$stored['expires_at'] = $response['expires_at'];
		$stored['last_state'] = $state;
		$stored['last_error'] = '';
		if ( Status::STATE_ACTIVE === $state ) {
			$stored['verified_at'] = $now;
		}
		Store::save( $product, $stored );
		return $stored;
	}

	/**
	 * 保存済みの product / expires_at を現在日で判定する。
	 *
	 * 判定を保存値に固定しない（既知の期限を猶予で延長しない）。
	 *
	 * @param string $product 製品 slug。
	 * @param array  $stored  保存データ。
	 * @return string 状態コード。
	 */
	private static function evaluateStored( string $product, array $stored ): string {
		$result = array(
			'product'    => isset( $stored['product'] ) && is_string( $stored['product'] ) ? $stored['product'] : '',
			'expires_at' => isset( $stored['expires_at'] ) && is_string( $stored['expires_at'] ) ? $stored['expires_at'] : null,
		);
		return Status::evaluate( $result, $product );
	}
}
