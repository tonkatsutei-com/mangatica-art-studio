<?php
/**
 * ライセンス状態の判定（Mangatica 共通）。
 *
 * @package Mangatica\Shared
 */

namespace Mangatica\Shared\License;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 応答の `product` / `expires_at` から利用可否を判定する（docs/api/README.md・PLAN §14）。
 *
 * - 許可の条件: 応答の product が自製品と一致 AND 現在日（UTC）<= expires_at。
 * - **猶予なし**（O-02 決定 2026-12-19）。期限切れは即停止する。
 * - expires_at が無い（null・不正）場合は期限を判断できないため停止（安全側）。
 * - 再検証は成功後 1 日 1 回・失敗後 1 時間 1 回まで。
 */
final class Status {

	public const STATE_ACTIVE     = 'active';
	public const STATE_EXPIRED    = 'expired';
	public const STATE_MISMATCH   = 'mismatch';
	public const STATE_UNVERIFIED = 'unverified';
	public const STATE_NONE       = 'none';

	/**
	 * 再検証間隔（成功＝有効を確認後 1 日）。
	 */
	public const SUCCESS_INTERVAL = 86400;

	/**
	 * 再検証間隔（失敗＝無効・通信障害後 1 時間）。
	 */
	public const FAILURE_INTERVAL = 3600;

	/**
	 * 応答から状態を判定する。
	 *
	 * @param array    $result  `product` / `expires_at` を持つ配列。
	 * @param string   $product 自製品の slug。
	 * @param int|null $now     現在時刻（検証用。省略時は time()）。
	 * @return string 状態コード。
	 */
	public static function evaluate( array $result, string $product, ?int $now = null ): string {
		$now    = null === $now ? time() : $now;
		$remote = isset( $result['product'] ) && is_string( $result['product'] ) ? trim( $result['product'] ) : '';
		if ( '' === $remote || $remote !== $product ) {
			return self::STATE_MISMATCH;
		}
		$expiresAt = isset( $result['expires_at'] ) && is_string( $result['expires_at'] ) ? trim( $result['expires_at'] ) : '';
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $expiresAt ) ) {
			return self::STATE_UNVERIFIED;
		}
		return gmdate( 'Y-m-d', $now ) <= $expiresAt ? self::STATE_ACTIVE : self::STATE_EXPIRED;
	}

	/**
	 * 有効か（product 一致 かつ 期限内）。
	 *
	 * @param array    $result  `product` / `expires_at` を持つ配列。
	 * @param string   $product 自製品の slug。
	 * @param int|null $now     現在時刻（検証用）。
	 * @return bool
	 */
	public static function isValid( array $result, string $product, ?int $now = null ): bool {
		return self::STATE_ACTIVE === self::evaluate( $result, $product, $now );
	}

	/**
	 * 再検証が必要か（成功後 1 日・失敗後 1 時間）。
	 *
	 * @param array    $stored 保存済みデータ。
	 * @param int|null $now    現在時刻（検証用）。
	 * @return bool
	 */
	public static function shouldRecheck( array $stored, ?int $now = null ): bool {
		$now         = null === $now ? time() : $now;
		$attemptedAt = isset( $stored['attempted_at'] ) ? (int) $stored['attempted_at'] : 0;
		if ( $attemptedAt <= 0 ) {
			return true;
		}
		$lastState = isset( $stored['last_state'] ) ? (string) $stored['last_state'] : '';
		$lastError = isset( $stored['last_error'] ) ? (string) $stored['last_error'] : '';
		$interval  = ( self::STATE_ACTIVE === $lastState && '' === $lastError ) ? self::SUCCESS_INTERVAL : self::FAILURE_INTERVAL;
		return ( $now - $attemptedAt ) >= $interval;
	}
}
