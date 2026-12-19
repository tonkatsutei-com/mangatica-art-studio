<?php
/**
 * 機能可否の窓口（ライセンス判定）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\License;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Art Studio の機能可否の唯一の窓口（PLAN §14）。
 *
 * - 許可の条件: 応答の product が自製品と一致 AND 現在日 <= expires_at（猶予なし）。
 * - 再検証は成功後 1 日 1 回・失敗後 1 時間 1 回まで。
 * - 通信障害時は最後に成功した検証情報を継承する（既知の期限は延長しない＝判定は現在日で行う）。
 * - 停止時もデータは保持する（停止するのは新規ジョブ・有料工程の実行のみ）。
 */
final class Capabilities {

	/**
	 * 自製品の slug。
	 */
	public const PRODUCT = 'art-studio';

	/**
	 * 契約が有効か。
	 *
	 * @return bool
	 */
	public static function isActive(): bool {
		return Status::STATE_ACTIVE === self::state();
	}

	/**
	 * 現在の状態コードを返す（必要なら再検証する）。
	 *
	 * @return string Status::STATE_* のいずれか。
	 */
	public static function state(): string {
		$stored    = Store::get( self::PRODUCT );
		$licenseId = isset( $stored['license_id'] ) && is_string( $stored['license_id'] ) ? trim( $stored['license_id'] ) : '';
		if ( '' === $licenseId ) {
			return Status::STATE_NONE;
		}
		if ( Status::shouldRecheck( $stored ) ) {
			$stored = self::verify( $licenseId, $stored );
		}
		return self::evaluateStored( $stored );
	}

	/**
	 * ライセンスキーを保存して即時に検証する（管理画面）。
	 *
	 * 空文字を渡すとライセンスを削除する。
	 *
	 * @param string $licenseId ライセンスキー。
	 * @return array 更新後の保存データ。
	 */
	public static function setLicense( string $licenseId ): array {
		$licenseId = trim( $licenseId );
		$stored    = Store::get( self::PRODUCT );
		if ( '' === $licenseId ) {
			Store::clear( self::PRODUCT );
			return array();
		}
		$stored['license_id']   = $licenseId;
		$stored['attempted_at'] = 0;
		Store::save( self::PRODUCT, $stored );
		return self::refresh();
	}

	/**
	 * 強制的に再検証する（再検証間隔を無視する）。
	 *
	 * @return array 更新後の保存データ。
	 */
	public static function refresh(): array {
		$stored    = Store::get( self::PRODUCT );
		$licenseId = isset( $stored['license_id'] ) && is_string( $stored['license_id'] ) ? trim( $stored['license_id'] ) : '';
		if ( '' === $licenseId ) {
			return $stored;
		}
		return self::verify( $licenseId, $stored );
	}

	/**
	 * 管理画面向けの状態サマリを返す（ライセンスキーはマスクする）。
	 *
	 * @return array
	 */
	public static function summary(): array {
		$stored    = Store::get( self::PRODUCT );
		$licenseId = isset( $stored['license_id'] ) && is_string( $stored['license_id'] ) ? trim( $stored['license_id'] ) : '';
		$state     = '' === $licenseId ? Status::STATE_NONE : self::state();
		$stored    = Store::get( self::PRODUCT );
		return array(
			'has_license'  => '' !== $licenseId,
			'license'      => Store::mask( $licenseId ),
			'state'        => $state,
			'product'      => isset( $stored['product'] ) ? (string) $stored['product'] : '',
			'expires_at'   => isset( $stored['expires_at'] ) && is_string( $stored['expires_at'] ) ? $stored['expires_at'] : null,
			'attempted_at' => isset( $stored['attempted_at'] ) ? (int) $stored['attempted_at'] : 0,
			'verified_at'  => isset( $stored['verified_at'] ) ? (int) $stored['verified_at'] : 0,
			'last_error'   => isset( $stored['last_error'] ) ? (string) $stored['last_error'] : '',
			'product_slug' => self::PRODUCT,
		);
	}

	/**
	 * 検証 API を呼んで保存を更新する。
	 *
	 * @param string $licenseId ライセンスキー。
	 * @param array  $stored    現在の保存データ。
	 * @return array 更新後の保存データ。
	 */
	private static function verify( string $licenseId, array $stored ): array {
		$response = Client::verify( $licenseId, function_exists( 'home_url' ) ? home_url( '/' ) : '' );
		$now      = time();

		$stored['license_id']   = $licenseId;
		$stored['attempted_at'] = $now;

		if ( is_wp_error( $response ) ) {
			// 通信障害・サーバーエラー: 最後の検証情報（product / expires_at）を保持し、試行時刻だけ更新する。
			$stored['last_error'] = (string) $response->get_error_code();
			$stored['last_state'] = self::evaluateStored( $stored );
			Store::save( self::PRODUCT, $stored );
			return $stored;
		}

		$state = Status::evaluate( $response, self::PRODUCT, $now );

		$stored['product']    = $response['product'];
		$stored['expires_at'] = $response['expires_at'];
		$stored['last_state'] = $state;
		$stored['last_error'] = '';
		if ( Status::STATE_ACTIVE === $state ) {
			$stored['verified_at'] = $now;
		}
		Store::save( self::PRODUCT, $stored );
		return $stored;
	}

	/**
	 * 保存済みの product / expires_at を現在日で判定する。
	 *
	 * 判定を保存値に固定しない（既知の期限を猶予で延長しない）。
	 *
	 * @param array $stored 保存データ。
	 * @return string 状態コード。
	 */
	private static function evaluateStored( array $stored ): string {
		$result = array(
			'product'    => isset( $stored['product'] ) && is_string( $stored['product'] ) ? $stored['product'] : '',
			'expires_at' => isset( $stored['expires_at'] ) && is_string( $stored['expires_at'] ) ? $stored['expires_at'] : null,
		);
		return Status::evaluate( $result, self::PRODUCT );
	}
}
