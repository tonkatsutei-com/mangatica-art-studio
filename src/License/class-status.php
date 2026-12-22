<?php
/**
 * ライセンス状態の判定（Art Studio 用ラッパー）。
 *
 * 実体は共通ライブラリ `shared/src/License`（Mangatica\Shared\License\Status）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\License;

use Mangatica\Shared\License\Status as SharedStatus;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 応答の `product` / `expires_at` から利用可否を判定する（docs/api/README.md・PLAN §14）。
 */
final class Status {

	public const STATE_ACTIVE     = SharedStatus::STATE_ACTIVE;
	public const STATE_EXPIRED    = SharedStatus::STATE_EXPIRED;
	public const STATE_MISMATCH   = SharedStatus::STATE_MISMATCH;
	public const STATE_UNVERIFIED = SharedStatus::STATE_UNVERIFIED;
	public const STATE_NONE       = SharedStatus::STATE_NONE;

	public const SUCCESS_INTERVAL = SharedStatus::SUCCESS_INTERVAL;
	public const FAILURE_INTERVAL = SharedStatus::FAILURE_INTERVAL;

	/**
	 * 応答から状態を判定する。
	 *
	 * @param array    $result  `product` / `expires_at` を持つ配列。
	 * @param string   $product 自製品の slug。
	 * @param int|null $now     現在時刻（検証用。省略時は time()）。
	 * @return string 状態コード。
	 */
	public static function evaluate( array $result, string $product, ?int $now = null ): string {
		return SharedStatus::evaluate( $result, $product, $now );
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
		return SharedStatus::isValid( $result, $product, $now );
	}

	/**
	 * 再検証が必要か（成功後 1 日・失敗後 1 時間）。
	 *
	 * @param array    $stored 保存済みデータ。
	 * @param int|null $now    現在時刻（検証用）。
	 * @return bool
	 */
	public static function shouldRecheck( array $stored, ?int $now = null ): bool {
		return SharedStatus::shouldRecheck( $stored, $now );
	}
}
